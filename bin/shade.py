"""
Shading from trees drawn on a site layout, hour by hour over a typical weather year (bin/sam.py
uses it; it needs numpy, which lives in the same venv as PySAM).

Frame: meters on the layout's flat local map, x east, y south, z up (the layout's own x and y,
with heights added). Ground is level: a tree's height and an array's height are both measured from
the same ground.

Request part ("shade"):
- trees: [{kind: deciduous | evergreen, x, y, rx, ry, h}]; rx and ry are the crown's radius east-west
	and north-south, h the top of the tree.
- arrays: one per array sent to SAM, in the same order, or null when the array has no geometry.
	Fixed: {kind: "fixed", tilt, azimuth, modules: [[[x, y, z], ...] per substring] per module}.
	Tracker: {kind: "tracker", center: [x, y, z], modules: [[[u, v], ...] per substring]} (u across
	the table, v up it, meters from its center; the table faces the sun).
- bare: share of direct sun a bare deciduous tree still blocks (0 to 1).
- leaf_off: months (1 to 12) the deciduous trees are bare.

Shapes: a deciduous crown is an ellipsoid from 35% of the tree's height to its top; an evergreen
is a paraboloid (widest at the bottom, full through the middle, rounded to a point at the top) from
10% of its height to its top. Trunks are left out.

Panels: each module is split into its bypass-diode substrings. A substring counts as shaded as
deeply as its most shaded sample point (a shaded cell pulls the substring down through its bypass
diode), and the module's loss is the average of its substrings. That "electrical" share is what
goes into SAM for systems with optimizers or microinverters. String inverters get the plain shaded
area per string, and SAM's partial shading model (from NREL) turns that into the string's loss.
"""
import math

import numpy as np

CROWN_FROM = 0.35      # deciduous crown starts at this share of the height
EVERGREEN_FROM = 0.10  # evergreen foliage starts at this share of the height
SKY_DIRS = 160         # sky directions for the diffuse share


def sun_positions(times, lat, lon, tz):
	"""Sun azimuth (degrees from north, clockwise) and elevation (degrees) for local standard times
	given as (year, month, day, hour + minute / 60) rows. NOAA's general solar position formulas,
	within about half a degree."""
	out_az = np.zeros(len(times))
	out_el = np.zeros(len(times))
	for i, (y, mo, d, hr) in enumerate(times):
		doy = (np.datetime64('%04d-%02d-%02d' % (y, mo, d)) - np.datetime64('%04d-01-01' % y)).astype(int) + 1
		days = 366 if (y % 4 == 0 and (y % 100 != 0 or y % 400 == 0)) else 365
		g = 2 * math.pi / days * (doy - 1 + (hr - 12) / 24)
		eqt = 229.18 * (0.000075 + 0.001868 * math.cos(g) - 0.032077 * math.sin(g) - 0.014615 * math.cos(2 * g) - 0.040849 * math.sin(2 * g))
		decl = (0.006918 - 0.399912 * math.cos(g) + 0.070257 * math.sin(g) - 0.006758 * math.cos(2 * g) + 0.000907 * math.sin(2 * g)
			- 0.002697 * math.cos(3 * g) + 0.00148 * math.sin(3 * g))
		tst = hr * 60 + eqt + 4 * lon - 60 * tz
		ha = math.radians(tst / 4 - 180)
		la = math.radians(lat)
		cz = math.sin(la) * math.sin(decl) + math.cos(la) * math.cos(decl) * math.cos(ha)
		zen = math.acos(max(-1.0, min(1.0, cz)))
		el = 90 - math.degrees(zen)
		sz = math.sin(zen)
		if sz < 1e-9:
			az = 180.0
		else:
			ca = (math.sin(la) * math.cos(zen) - math.sin(decl)) / (math.cos(la) * sz)
			az = math.degrees(math.acos(max(-1.0, min(1.0, ca))))
			az = (az + 180) % 360 if ha > 0 else (540 - az) % 360
		out_az[i] = az
		out_el[i] = el
	return out_az, out_el


def sun_vector(az, el):
	"""Unit vectors toward the sun in the x east, y south, z up frame (arrays of degrees in)."""
	a = np.radians(az)
	e = np.radians(el)
	return np.stack([np.sin(a) * np.cos(e), -np.cos(a) * np.cos(e), np.sin(e)], axis=-1)


def _ellipsoid_hit(p, s, t):
	"""For points p (..., 3) and sun directions s (..., 3): does the ray toward the sun cross the
	tree's crown ellipsoid ahead of the point?"""
	cz = t['h'] * (1 - CROWN_FROM) / 2
	c = np.array([t['x'], t['y'], t['h'] - cz])
	r = np.array([t['rx'], t['ry'], cz])
	q = (p - c) / r
	d = s / r
	a = np.sum(d * d, axis=-1)
	b = 2 * np.sum(q * d, axis=-1)
	cc = np.sum(q * q, axis=-1) - 1
	disc = b * b - 4 * a * cc
	ok = disc >= 0
	root = np.sqrt(np.where(ok, disc, 0))
	t_far = (-b + root) / (2 * a)
	return ok & (t_far > 0)


def _paraboloid_hit(p, s, t):
	"""The same for an evergreen (elliptical, from EVERGREEN_FROM of its height to the top). With x
	and y scaled by the crown radii it is round, and inside it x^2 + y^2 <= (h - z) / (h - z0): the
	radius shrinks with the square root of the distance to the top. Along the ray that difference is
	a quadratic in t that opens upward; the ray crosses the tree if it dips to zero or below while the
	ray is between the foliage's base and the top, ahead of the point: its lowest value on that
	stretch is at an end or at the vertex."""
	z0 = t['h'] * EVERGREEN_FROM
	k = 1.0 / (t['h'] - z0)
	px = (p[..., 0] - t['x']) / t['rx']
	py = (p[..., 1] - t['y']) / t['ry']
	hz = t['h'] - p[..., 2]
	dx = s[..., 0] / t['rx']
	dy = s[..., 1] / t['ry']
	dz = np.maximum(s[..., 2], 1e-6)
	a = dx * dx + dy * dy
	b = 2 * (px * dx + py * dy) + k * dz
	c = px * px + py * py - k * hz
	lo = np.maximum(0.0, (z0 - p[..., 2]) / dz)
	hi = hz / dz
	f = lambda tt: (a * tt + b) * tt + c
	vert = np.where(a > 0, -b / (2 * np.where(a > 0, a, 1.0)), lo)
	vert = np.clip(vert, lo, np.maximum(lo, hi))
	low = np.minimum(np.minimum(f(lo), f(np.maximum(lo, hi))), f(vert))
	return (hi > lo) & (low <= 0)


def _blocked(p, s, trees, bare_now):
	"""Share of direct sun blocked at each point (..., ) for sun directions s: 1 behind a leafy or
	evergreen tree, `bare_now` behind a bare one, combined over trees as 1 - product of what gets
	through. bare_now is a number or an array matching the leading dimension (per hour)."""
	through = np.ones(np.broadcast_shapes(p.shape, s.shape)[:-1])
	for t in trees:
		if t['kind'] == 'evergreen':
			hit = _paraboloid_hit(p, s, t)
			through *= np.where(hit, 0.0, 1.0)
		else:
			hit = _ellipsoid_hit(p, s, t)
			block = bare_now if np.ndim(bare_now) == 0 else bare_now.reshape(bare_now.shape + (1,) * (hit.ndim - 1))
			through *= np.where(hit, 1 - block, 1.0)
	return 1 - through


def _reach(trees):
	"""Bounding box of all trees (x0, x1, y0, y1, top) for a quick reject."""
	return (min(t['x'] - t['rx'] for t in trees), max(t['x'] + t['rx'] for t in trees),
		min(t['y'] - t['ry'] for t in trees), max(t['y'] + t['ry'] for t in trees), max(t['h'] for t in trees))


def _normal(tilt, azimuth):
	b = math.radians(tilt)
	g = math.radians(azimuth)
	return np.array([math.sin(b) * math.sin(g), -math.sin(b) * math.cos(g), math.cos(b)])


def _sky_dirs():
	"""Directions over the upper half of the sky, evenly spread (Fibonacci), as unit vectors."""
	n = SKY_DIRS
	i = np.arange(n) + 0.5
	z = i / n                                       # uniform in height over the hemisphere
	phi = math.pi * (1 + 5 ** 0.5) * i
	r = np.sqrt(1 - z * z)
	return np.stack([r * np.cos(phi), r * np.sin(phi), z], axis=-1)


def _tracker_points(arr, sv):
	"""A dual-axis table's sample points for each sun direction (hours, points, 3)."""
	c = np.array(arr['center'], dtype=float)
	up = np.array([0.0, 0.0, 1.0])
	e1 = np.cross(up, sv)                           # horizontal, across the table
	n1 = np.linalg.norm(e1, axis=-1, keepdims=True)
	e1 = np.where(n1 > 1e-9, e1 / np.maximum(n1, 1e-9), np.array([1.0, 0.0, 0.0]))
	e2 = np.cross(sv, e1)                           # up the table
	uv = np.array([pt for mod in arr['modules'] for sub in mod for pt in sub], dtype=float)
	return c + uv[None, :, 0:1] * e1[:, None, :] + uv[None, :, 1:2] * e2[:, None, :]


def _window(pts, t, sv):
	"""Daylight hours in which tree t could stand between the sun and any of the points: the sun's
	direction must fall within the tree's span as seen from the points' footprint, and no higher
	than its top seen from the nearest, lowest point. A cheap test that skips most hours."""
	cx, cy = pts[:, 0], pts[:, 1]
	r = max(t['rx'], t['ry'])
	dx = t['x'] - cx
	dy = t['y'] - cy
	dist = np.hypot(dx, dy)
	if np.any(dist <= r):
		return np.ones(len(sv), dtype=bool)          # under or beside the crown: test every hour
	top = t['h'] - pts[:, 2].min()
	if top <= 0:
		return np.zeros(len(sv), dtype=bool)         # lower than every point
	max_el = math.degrees(math.atan2(top, max(0.01, dist.min() - r)))
	# Directions (azimuth from north, clockwise; y is south) from each point to the tree's center, give or take its width
	az_c = np.degrees(np.arctan2(dx, -dy)) % 360
	half = np.degrees(np.arcsin(np.clip(r / dist, 0, 1)))
	sun_az = np.degrees(np.arctan2(sv[:, 0], -sv[:, 1])) % 360
	sun_el = np.degrees(np.arcsin(np.clip(sv[:, 2], -1, 1)))
	# Against a sample of points (the corners and middle of the footprint are enough for the window)
	idx = np.unique(np.concatenate([np.argsort(cx)[[0, -1]], np.argsort(cy)[[0, -1]], [len(cx) // 2]]))
	ok = np.zeros(len(sv), dtype=bool)
	for i in idx:
		d = np.abs((sun_az - az_c[i] + 180) % 360 - 180)
		ok |= d <= half[i] + 2
	# Between the sampled points the window spans their range: widen by the spread of directions
	lo, hi = az_c[idx].min(), az_c[idx].max()
	if hi - lo < 180:
		ok |= (sun_az >= lo - half.max() - 2) & (sun_az <= hi + half.max() + 2)
	else:
		ok[:] = True
	return ok & (sun_el <= max_el + 1)


def array_shading(arr, trees, sv, bare_hour, chunk=None):
	"""Hourly shading for one array over daylight hours: per module, the electrical loss (bypass
	substrings) and the plain shaded area, each (hours, modules) 0..1 as float32. Works through the
	hours in chunks and keeps only the per-module results, so a big array stays small in memory."""
	mods = arr['modules']
	sub_sizes = np.array([len(sub) for mod in mods for sub in mod])
	sub_starts = np.concatenate([[0], np.cumsum(sub_sizes)[:-1]])
	subs_per_mod = np.array([len(mod) for mod in mods])
	mod_sub_starts = np.concatenate([[0], np.cumsum(subs_per_mod)[:-1]])
	pts_per_mod = np.array([sum(len(sub) for sub in mod) for mod in mods])
	mod_pt_starts = np.concatenate([[0], np.cumsum(pts_per_mod)[:-1]])
	hours = len(sv)
	if chunk is None:   # about a million point-hours at a time keeps the working arrays under ~100 MB
		chunk = max(20, min(300, int(1e6 / max(1, int(sub_sizes.sum())))))
	per_mod = np.zeros((hours, len(mods)), dtype=np.float32)
	area_mod = np.zeros((hours, len(mods)), dtype=np.float32)
	tracker = arr['kind'] == 'tracker'
	if not tracker:
		pts = np.array([pt for mod in mods for sub in mod for pt in sub], dtype=float)
		windows = [_window(pts, t, sv) for t in trees]
	for a in range(0, hours, chunk):
		b = min(hours, a + chunk)
		if tracker:
			shade = _blocked(_tracker_points(arr, sv[a:b]), sv[a:b, None, :], trees, bare_hour[a:b])
		else:
			through = np.ones((b - a, len(pts)))
			for t, win in zip(trees, windows):
				h = np.where(win[a:b])[0]
				if len(h):
					through[h] *= 1 - _blocked(pts[None, :, :], sv[a + h, None, :], [t], bare_hour[a + h])
			shade = 1 - through
		# Substrings take their deepest shade; modules average their substrings (electrical) and their points (area)
		sub_max = np.maximum.reduceat(shade, sub_starts, axis=1)
		per_mod[a:b] = np.add.reduceat(sub_max, mod_sub_starts, axis=1) / subs_per_mod
		area_mod[a:b] = np.add.reduceat(shade, mod_pt_starts, axis=1) / pts_per_mod
	return per_mod, area_mod


def diffuse_loss(arr, trees, bare_share):
	"""Share of the sky's diffuse light the trees block for the array (0..1), at its module
	centers, sky weighted by how squarely it faces the panels; bare trees count by `bare_share`,
	the year's average for them."""
	dirs = _sky_dirs()
	if arr['kind'] == 'tracker':
		n = np.array([0.0, 0.0, 1.0])
		centers = np.array([arr['center']], dtype=float)
	else:
		n = _normal(arr['tilt'], arr['azimuth'])
		centers = np.array([np.mean([pt for sub in mod for pt in sub], axis=0) for mod in arr['modules']], dtype=float)
	w = dirs @ n
	keep = w > 0
	dirs, w = dirs[keep], w[keep]
	if len(dirs) == 0:
		return 0.0
	if len(centers) > 60:      # big arrays: a spread-out sample is plenty for the diffuse share
		centers = centers[np.linspace(0, len(centers) - 1, 60).astype(int)]
	blocked = _blocked(centers[None, :, :], dirs[:, None, :], trees, bare_share)   # (dirs, centers)
	return float((blocked.mean(axis=1) * w).sum() / w.sum())


def compute(shade, weather, n_arrays):
	"""Hourly shading for each array. weather: dict with lat, lon, tz and lists year, month, day,
	hour, minute, dni, dhi (all 8760 or so). Returns per array: {beam (list per weather row, %),
	area_modules (hours x modules, 0..1, daylight only, for string grouping), diffuse (%), annual
	(% of the sunlight on the array lost), plus 'daylight' row indexes}."""
	trees = []
	for t in shade.get('trees') or []:
		trees.append({'kind': 'evergreen' if t.get('kind') == 'evergreen' else 'deciduous',
			'x': float(t['x']), 'y': float(t['y']), 'rx': max(0.2, float(t['rx'])), 'ry': max(0.2, float(t['ry'])),
			'h': max(0.5, float(t['h']))})
	bare = max(0.0, min(1.0, float(shade.get('bare', 0.75))))
	leaf_off = set(int(m) for m in (shade.get('leaf_off') or [11, 12, 1, 2, 3]))
	rows = len(weather['month'])
	times = [(weather['year'][i], weather['month'][i], weather['day'][i],
		weather['hour'][i] + (weather['minute'][i] if weather['minute'][i] else 30) / 60) for i in range(rows)]
	az, el = sun_positions(times, weather['lat'], weather['lon'], weather['tz'])
	dni = np.array(weather['dni'], dtype=float)
	dhi = np.array(weather['dhi'], dtype=float)
	day = np.where((el > 0.5) & ((dni > 0) | (dhi > 0)))[0]
	sv = sun_vector(az[day], el[day])
	months = np.array(weather['month'])[day]
	bare_hour = np.where(np.isin(months, list(leaf_off)), bare, 1.0)
	share_off = sum(1 for m in weather['month'] if int(m) in leaf_off) / rows
	bare_avg = share_off * bare + (1 - share_off)
	out = []
	for k in range(n_arrays):
		arr = (shade.get('arrays') or [None] * n_arrays)[k] if k < len(shade.get('arrays') or []) else None
		if not arr or not trees or not arr.get('modules'):
			out.append(None)
			continue
		per_mod, area_mod = array_shading(arr, trees, sv, bare_hour)
		beam_day = per_mod.mean(axis=1)
		diff = diffuse_loss(arr, trees, bare_avg)
		# Sunlight on the array: direct by the angle to the panels, diffuse from the sky it sees
		if arr['kind'] == 'tracker':
			cos_aoi = np.ones(len(day))
			sky = 1.0
		else:
			n = _normal(arr['tilt'], arr['azimuth'])
			cos_aoi = np.clip(sv @ n, 0, None)
			sky = (1 + n[2]) / 2
		direct = dni[day] * cos_aoi
		diffuse = dhi[day] * sky
		total = direct.sum() + diffuse.sum()
		lost = (direct * beam_day).sum() + diffuse.sum() * diff
		beam = np.zeros(rows)
		beam[day] = beam_day * 100
		out.append({'beam': [round(float(v), 2) for v in beam], 'area_modules': area_mod, 'day': day,
			'diffuse': round(diff * 100, 2), 'annual': round(float(lost / total * 100), 2) if total > 0 else 0.0})
	return out


def read_weather(path):
	"""The rows shading needs from an NSRDB CSV (two metadata lines, then a header row)."""
	import csv
	with open(path, newline='', encoding='utf-8') as f:
		keys = next(csv.reader([f.readline()]))
		vals = next(csv.reader([f.readline()]))
		meta = dict(zip(keys, vals))
		rows = list(csv.DictReader(f))
	num = lambda r, k: float(r[k]) if r.get(k) not in (None, '') else 0.0
	return {
		'lat': float(meta['Latitude']), 'lon': float(meta['Longitude']),
		'tz': float(meta.get('Local Time Zone') or meta.get('Time Zone') or 0),
		'year': [int(num(r, 'Year')) for r in rows], 'month': [int(num(r, 'Month')) for r in rows],
		'day': [int(num(r, 'Day')) for r in rows], 'hour': [int(num(r, 'Hour')) for r in rows],
		'minute': [int(num(r, 'Minute')) for r in rows],
		'dni': [num(r, 'DNI') for r in rows], 'dhi': [num(r, 'DHI') for r in rows],
	}


def string_columns(rows, modules_in_order, per_string, strings):
	"""For a string-inverter group: each string's shaded area share per weather row (%), strings
	filled with the group's modules in order. modules_in_order: list of (array result or None,
	module index) for every module in the group."""
	cols = []
	for s in range(strings):
		members = modules_in_order[s * per_string:(s + 1) * per_string] or modules_in_order[-per_string:]
		acc = np.zeros(rows)
		for res, mi in members:
			if res is not None:
				acc[res['day']] += res['area_modules'][:, mi]
		cols.append(acc / max(1, len(members)) * 100)
	return [[round(float(cols[c][h]), 2) for c in range(strings)] for h in range(rows)]
