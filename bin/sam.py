#!/usr/bin/env python3
"""
Runs SAM (System Advisor Model) through PySAM for the app. App\\Sam starts it with the venv's Python
(/opt/sam/bin/python in the Docker image), writes one JSON request to stdin and reads one JSON reply
from stdout. Nothing is written to disk.

Request:  {"action": "check"}
Reply:    {"ok": true, ...} or {"ok": false, "error": "..."}

Actions:
	check     Versions, the CEC module and inverter libraries, and one run of SAM's detailed PV model
	          (Pvsamv1) on made-up clear-sky weather. Proves SAM is installed and runs; the kWh from
	          the made-up weather means nothing.
	weather   {"weather_file": path to an NSRDB CSV}: the file's point and yearly irradiance, and
	          SAM's default example system run on it fixed, single-axis and dual-axis (kWh per kW DC),
	          as a sanity check of the weather, with PVWatts v8 set up to match each case for
	          comparison. Not an estimate for any real system.
	bills     {"rates": [URDB rates], "monthly_kwh": n}: the annual no-solar bill of each, for
	          comparing a rate's versions over time.
	bill      {"rate": one URDB rate (OpenEI, full detail), "monthly_kwh": n}: the rate converted
	          for SAM (UtilityRateTools.URDBv8_to_ElectricityRates) and SAM's Utilityrate5 bill
	          for a flat use of n kWh every month with no solar, as a check that the rate reads right.
	system    One real system on a weather file: both SAM's detailed PV model (Pvsamv1) and PVWatts
	          v8, year one by month. Request:
	          {"weather_file",
	           "module": CEC library name, or {"spec": {watts, vmp, imp, voc, isc, alpha_isc_pct,
	              beta_voc_pct, gamma_pmp_pct, cells, noct, length_mm, width_mm, tech, bifacial}}
	              from a spec sheet (SAM's user-entered module model),
	           "inverter": CEC library name, or {"spec": {ac_w, eff_pct, vdc_nominal, mppt_low,
	              mppt_high, vdc_max}} (SAM's inverter datasheet model),
	           "inverter_count", "mlpe": "none" | "optimizers" | "micro" ("optimizers": true also
	              works), "arrays": [{"azimuth", "tilt", "modules", "mount": roof | ground | carport
	              | pole | tracker, "shading": percent}],
	           "losses": {"other", "inverter", "optimizer", "shading"} percent; or "total" in
	              place of "other", as an OpenSolar proposal states it (its total covers inverter,
	              optimizer and other losses; shading comes on top), "sam_adjust": extra percent
	              taken off the detailed model only}.
	          Other losses go in as one DC loss and shading as a flat loss (soiling slot), so both
	          models carry the same assumptions. Trackers are dual-axis (Trifecta sells no single-axis).
	          Optional "shade": trees and array geometry from the site layout (bin/shade.py); their
	          shading goes in hour by hour on top of the typed shading, and the reply's
	          "tree_shading" gives each array's yearly share of sunlight lost to them.
	shade       {"weather_file", "shade", "count"}: just the trees' yearly shading per array (the site
	          layout's save), no production run.
	yield_grid  {"weather_file", "mount", "losses", "inverter_eff"}: PVWatts v8 kWh per kW DC for a
	          grid of tilts and azimuths (or a tracker's one value), for the site layout's live
	          rough estimate.

SAM_LIB (environment) is the folder holding cec_modules.csv, cec_inverters.csv and VERSION.
"""
import datetime
import json
import math
import os
import platform
import resource
import sys
import time
import traceback

LIB = os.environ.get('SAM_LIB', '/opt/sam/lib')


def library(name):
	"""Row count of one CEC library file (SAM's files have three header rows)."""
	path = os.path.join(LIB, name)
	if not os.path.isfile(path):
		return {'file': name, 'found': False}
	with open(path, encoding='utf-8', errors='replace') as f:
		rows = sum(1 for line in f if line.strip()) - 3
	return {'file': name, 'found': True, 'rows': rows, 'bytes': os.path.getsize(path)}


def made_up_weather():
	"""A year of hourly clear-sky-ish weather: sun from 6 AM to 6 PM, 15 C, light wind."""
	cols = {k: [] for k in ('year', 'month', 'day', 'hour', 'minute', 'dn', 'df', 'gh', 'tdry', 'wspd')}
	start = datetime.datetime(2023, 1, 1)
	for h in range(8760):
		t = start + datetime.timedelta(hours=h)
		sun = math.sin(math.pi * (t.hour - 6) / 12) if 6 <= t.hour <= 18 else 0.0
		for k, v in (('year', 2023), ('month', t.month), ('day', t.day), ('hour', t.hour), ('minute', 30),
				('dn', 800 * sun), ('df', 100 * sun), ('gh', 700 * sun), ('tdry', 15.0), ('wspd', 2.0)):
			cols[k].append(v)
	cols.update({'lat': 40.0, 'lon': -76.0, 'tz': -5, 'elev': 100})
	return cols


def check(_req):
	import PySAM
	import PySAM.Pvsamv1 as pvsam

	version_file = os.path.join(LIB, 'VERSION')
	reply = {
		'python': platform.python_version(),
		'pysam': PySAM.__version__,
		'library_folder': LIB,
		'library_release': open(version_file).read().strip() if os.path.isfile(version_file) else None,
		'libraries': [library('cec_modules.csv'), library('cec_inverters.csv')],
	}
	t0 = time.time()
	m = pvsam.default('FlatPlatePVNone')
	m.SolarResource.solar_resource_data = made_up_weather()
	m.Losses.use_snow_weather_file = 0   # PySAM 8.0.0's default setup leaves this unset
	m.execute()
	reply['test_run'] = {
		'model': 'Pvsamv1 (detailed PV), SAM default example system, made-up weather',
		'system_kw_dc': round(m.value('system_capacity'), 1),
		'annual_kwh': round(m.Outputs.annual_energy),
		'seconds': round(time.time() - t0, 2),
	}
	return reply


def read_weather_summary(path):
	"""Point, row count and yearly irradiance and temperature from an NSRDB CSV (two metadata lines, then a header row)."""
	import csv
	with open(path, newline='', encoding='utf-8') as f:
		keys = next(csv.reader([f.readline()]))
		vals = next(csv.reader([f.readline()]))
		meta = dict(zip(keys, vals))
		rows = list(csv.DictReader(f))
	num = lambda r, k: float(r[k]) if r.get(k) not in (None, '') else 0.0
	temps = [num(r, 'Temperature') for r in rows]
	return {
		'location_id': meta.get('Location ID'),
		'lat': float(meta['Latitude']), 'lon': float(meta['Longitude']),
		'elevation_m': float(meta.get('Elevation') or 0), 'tz': float(meta.get('Local Time Zone') or meta.get('Time Zone') or 0),
		'hours': len(rows),
		'columns': list(rows[0].keys()) if rows else [],
		'ghi_kwh_m2': round(sum(num(r, 'GHI') for r in rows) / 1000),
		'dni_kwh_m2': round(sum(num(r, 'DNI') for r in rows) / 1000),
		'dhi_kwh_m2': round(sum(num(r, 'DHI') for r in rows) / 1000),
		'temp_avg_c': round(sum(temps) / len(temps), 1) if temps else None,
		'temp_min_c': min(temps) if temps else None,
		'temp_max_c': max(temps) if temps else None,
	}


# Mounting cases for the weather test, on SAM's default example system: [label, detailed model settings, PVWatts array_type]
# PVWatts array types: 0 fixed open rack, 1 fixed roof mount, 2 single-axis, 3 single-axis with backtracking, 4 dual-axis
WEATHER_CASES = [
	('Fixed, 30 degree tilt, due south', {'subarray1_track_mode': 0, 'subarray1_tilt': 30, 'subarray1_azimuth': 180}, 0),
	('Single-axis tracker (north-south axis, backtracking)', {'subarray1_track_mode': 1, 'subarray1_tilt': 0, 'subarray1_azimuth': 180, 'subarray1_backtrack': 1}, 3),
	('Dual-axis tracker', {'subarray1_track_mode': 2}, 4),
]


def pvwatts_like(m, path, array_type):
	"""PVWatts v8 set up to match a detailed-model run: same size, DC/AC ratio, tilt, azimuth and ground
	coverage, its losses combined into one percentage, the inverter's CEC efficiency, and the module's
	bifaciality. Returns kWh per kW DC for year one."""
	import PySAM.Pvwattsv8 as pvwatts

	soiling = sum(m.value('subarray1_soiling')) / 12
	parts = [soiling] + [m.value(k) for k in ('subarray1_mismatch_loss', 'subarray1_diodeconn_loss', 'subarray1_dcwiring_loss',
		'subarray1_tracking_loss', 'subarray1_nameplate_loss', 'dcoptimizer_loss', 'acwiring_loss', 'transmission_loss')]
	keep = 1.0
	for loss in parts:
		keep *= 1 - loss / 100
	kw = m.value('system_capacity')
	w = pvwatts.default('PVWattsNone')
	w.SolarResource.solar_resource_file = path
	sd = w.SystemDesign
	sd.system_capacity = kw
	sd.dc_ac_ratio = kw * 1000 / (m.value('inverter_count') * m.value('inv_snl_paco'))
	sd.array_type = array_type
	sd.tilt = m.value('subarray1_tilt')
	sd.azimuth = m.value('subarray1_azimuth')
	sd.gcr = m.value('subarray1_gcr')
	sd.inv_eff = m.value('inv_snl_eff_cec')
	sd.losses = (1 - keep) * 100
	sd.module_type = 1   # premium (about 21% efficient, like the example's module)
	sd.bifaciality = m.value('cec_bifaciality') if m.value('cec_is_bifacial') else 0
	w.execute()
	return w.Outputs.ac_annual / kw, sd.losses


def weather(req):
	"""Summarize one weather file and run SAM's example system on it for three mounting cases."""
	import PySAM.Pvsamv1 as pvsam

	path = req.get('weather_file')
	if not path or not os.path.isfile(path):
		raise ValueError('Weather file not found.')
	reply = {'weather': read_weather_summary(path), 'runs': []}
	for label, settings, array_type in WEATHER_CASES:
		t0 = time.time()
		m = pvsam.default('FlatPlatePVNone')
		m.SolarResource.solar_resource_file = path
		m.Losses.use_snow_weather_file = 0
		for k, v in settings.items():
			m.value(k, v)
		m.execute()
		kw = m.value('system_capacity')
		detailed = m.Outputs.annual_energy / kw
		seconds = time.time() - t0
		t1 = time.time()
		pvw, pvw_losses = pvwatts_like(m, path, array_type)
		reply['runs'].append({
			'case': label,
			'kwh_per_kw': round(detailed),
			'clip_loss_percent': round(m.Outputs.annual_ac_inv_clip_loss_percent, 1),
			'seconds': round(seconds, 2),
			'pvwatts_kwh_per_kw': round(pvw),
			'pvwatts_vs_detailed_percent': round((pvw - detailed) / detailed * 100, 1),
			'pvwatts_seconds': round(time.time() - t1, 2),
		})
		reply['pvwatts_losses'] = round(pvw_losses, 1)
	reply['system'] = 'SAM default example system: %.0f kW DC, DC/AC ratio %.2f, 5%% soiling' % (
		m.value('system_capacity'), m.value('system_capacity') * 1000 / (m.value('inverter_count') * m.value('inv_snl_paco')))
	return reply


def bill(req):
	"""Convert one URDB rate for SAM and bill a flat monthly use with no solar."""
	import PySAM.Utilityrate5 as utilityrate
	from PySAM.UtilityRateTools import URDBv8_to_ElectricityRates

	rate = req.get('rate')
	if not isinstance(rate, dict):
		raise ValueError('No rate given.')
	monthly_kwh = float(req.get('monthly_kwh') or 1000)
	rates = URDBv8_to_ElectricityRates(rate)
	m = utilityrate.new()
	m.ElectricityRates.assign(rates)
	m.ElectricityRates.rate_escalation = [0]
	m.Lifetime.analysis_period = 1
	m.Lifetime.system_use_lifetime_output = 0
	m.Lifetime.inflation_rate = 0
	m.SystemOutput.gen = [0] * 8760
	m.SystemOutput.degradation = [0]
	# the same use every hour, scaled so each 30-day month is monthly_kwh (31-day months use a bit more)
	m.Load.load = [monthly_kwh * 12 / 8760] * 8760
	m.execute()
	o = m.Outputs
	months = [round(e + f, 2) for e, f in zip(o.year1_monthly_ec_charge_without_system, o.year1_monthly_fixed_without_system)]
	tou = rates.get('ur_ec_tou_mat', [])
	return {
		'monthly_kwh': monthly_kwh,
		'annual_bill': round(o.utility_bill_wo_sys_year1, 2),
		'monthly_bills': months,
		'energy_charges': round(sum(o.year1_monthly_ec_charge_without_system), 2),
		'fixed_charges': round(sum(o.year1_monthly_fixed_without_system), 2),
		'sam_rate': {
			'periods': len({row[0] for row in tou}),
			'tiers': len(tou),
			'monthly_fixed': rates.get('ur_monthly_fixed_charge'),
			'metering': {0: 'Net metering', 2: 'Net billing, instantaneous', 3: 'Net billing, hourly', 4: 'Buy all, sell all'}.get(rates.get('ur_metering_option'), 'Other'),
			'demand_charges': bool(rates.get('ur_dc_enable')),
		},
	}


def cec_row(file_name, name):
	"""One row of a CEC library file as {SAM variable: value}, using the file's third header row."""
	import csv
	path = os.path.join(LIB, file_name)
	with open(path, newline='', encoding='utf-8', errors='replace') as f:
		r = csv.reader(f)
		next(r)
		next(r)
		keys = next(r)
		for row in r:
			if row and row[0] == name:
				out = {}
				for k, v in zip(keys, row):
					if not k or k == '[0]':
						continue
					try:
						out[k] = float(v)
					except ValueError:
						out[k] = v
				return out
	raise ValueError('Not in SAM\'s CEC library (%s): %s' % (file_name, name))


def weather_columns(path):
	"""Column names of an NSRDB CSV (the third line)."""
	import csv
	with open(path, newline='', encoding='utf-8') as f:
		f.readline()
		f.readline()
		return next(csv.reader([f.readline()]))


MOUNTS = ('roof', 'ground', 'carport', 'pole', 'tracker')


def group_arrays(arrays, default_shading=0.0):
	"""Arrays merged by orientation (same mount, tilt within 1 degree and azimuth within 3; trackers
	all together), shading averaged by modules, then the smallest groups folded into their nearest
	neighbor until at most 4 remain (SAM's subarray limit)."""
	groups = []
	for idx, a in enumerate(arrays):
		n = int(a.get('modules') or 0)
		if n <= 0:
			continue
		mount = a.get('mount') if a.get('mount') in MOUNTS else 'roof'
		az, tilt = float(a.get('azimuth') or 180) % 360, float(a.get('tilt') or 0)
		if mount == 'tracker':
			az, tilt = 180.0, 0.0
		shade = max(0.0, min(90.0, float(a['shading'] if a.get('shading') not in (None, '') else default_shading)))
		for g in groups:
			d = abs((g['azimuth'] - az + 180) % 360 - 180)
			if g['mount'] == mount and abs(g['tilt'] - tilt) <= 1 and d <= 3:
				g['shading'] = (g['shading'] * g['modules'] + shade * n) / (g['modules'] + n)
				g['modules'] += n
				g['members'].append(idx)
				break
		else:
			groups.append({'azimuth': az, 'tilt': tilt, 'modules': n, 'mount': mount, 'shading': shade, 'members': [idx]})
	merged = []
	while len(groups) > 4:
		groups.sort(key=lambda g: g['modules'])
		small = groups.pop(0)
		def dist(g):
			return abs((g['azimuth'] - small['azimuth'] + 180) % 360 - 180) + abs(g['tilt'] - small['tilt']) * 3 + (0 if g['mount'] == small['mount'] else 1000)
		target = min(groups, key=dist)
		merged.append('%d modules at %d/%d folded into %d/%d' % (small['modules'], small['azimuth'], small['tilt'], target['azimuth'], target['tilt']))
		target['shading'] = (target['shading'] * target['modules'] + small['shading'] * small['modules']) / (target['modules'] + small['modules'])
		target['modules'] += small['modules']
		target['members'] += small['members']
	for g in groups:
		g['shading'] = round(g['shading'], 2)
	return groups, merged


def monthly(hourly_or_monthly):
	return [round(v) for v in hourly_or_monthly]


CELL_TECH = {'mono': 0, 'poly': 1, 'cdte': 2, 'cis': 3, 'cigs': 4, 'amorphous': 5}


def spec_num(spec, key, label, low=None, high=None):
	try:
		v = float(spec.get(key))
	except (TypeError, ValueError):
		raise ValueError('Spec sheet: %s is missing.' % label)
	if (low is not None and v < low) or (high is not None and v > high):
		raise ValueError('Spec sheet: %s looks wrong (%g).' % (label, v))
	return v


def module_source(src):
	"""The module, from SAM's library or a spec sheet: {kind, values, w, vmp, voc, bifacial, label}."""
	if isinstance(src, dict) and isinstance(src.get('spec'), dict):
		sp = src['spec']
		vmp = spec_num(sp, 'vmp', 'Vmp', 1, 1500)
		imp = spec_num(sp, 'imp', 'Imp', 0.1, 50)
		voc = spec_num(sp, 'voc', 'Voc', 1, 1500)
		isc = spec_num(sp, 'isc', 'Isc', 0.1, 50)
		if vmp >= voc or imp >= isc:
			raise ValueError('Spec sheet: Vmp must be below Voc and Imp below Isc.')
		area = spec_num(sp, 'length_mm', 'length', 300, 4000) * spec_num(sp, 'width_mm', 'width', 300, 3000) / 1e6
		values = {
			'sixpar_celltech': CELL_TECH.get(str(sp.get('tech') or 'mono'), 0),
			'sixpar_vmp': vmp, 'sixpar_imp': imp, 'sixpar_voc': voc, 'sixpar_isc': isc,
			'sixpar_bvoc': spec_num(sp, 'beta_voc_pct', 'Voc temperature coefficient', -1.5, 0) / 100 * voc,
			'sixpar_aisc': spec_num(sp, 'alpha_isc_pct', 'Isc temperature coefficient', 0, 0.5) / 100 * isc,
			'sixpar_gpmp': spec_num(sp, 'gamma_pmp_pct', 'Pmax temperature coefficient', -1.5, 0),
			'sixpar_nser': int(spec_num(sp, 'cells', 'cells in series', 10, 400)),
			'sixpar_area': area,
			'sixpar_tnoct': spec_num(sp, 'noct', 'NOCT', 30, 70),
		}
		return {'kind': 'spec', 'values': values, 'w': vmp * imp, 'vmp': vmp, 'voc': voc,
			'bifacial': bool(sp.get('bifacial')), 'label': 'spec sheet'}
	name = str(src or '')
	row = cec_row('cec_modules.csv', name)
	return {'kind': 'cec', 'values': row, 'w': row['cec_v_mp_ref'] * row['cec_i_mp_ref'], 'vmp': row['cec_v_mp_ref'],
		'voc': row['cec_v_oc_ref'], 'bifacial': row.get('lib_is_bifacial') == 1, 'label': name}


def inverter_source(src):
	"""The inverter, from SAM's library or a spec sheet: {kind, values, paco, eff_pct, vdco, mppt_low, mppt_high, label}."""
	if isinstance(src, dict) and isinstance(src.get('spec'), dict):
		sp = src['spec']
		paco = spec_num(sp, 'ac_w', 'AC rating', 100, 2000000)
		eff = spec_num(sp, 'eff_pct', 'CEC efficiency', 80, 99.9)
		vdco = spec_num(sp, 'vdc_nominal', 'nominal DC voltage', 20, 1500)
		low = float(sp.get('mppt_low') or vdco * 0.6)
		high = float(sp.get('mppt_high') or vdco * 1.3)
		vmax = float(sp.get('vdc_max') or max(high, vdco) * 1.2)
		values = {'inv_ds_paco': paco, 'inv_ds_eff': eff, 'inv_ds_pnt': paco * 0.0005, 'inv_ds_pso': paco * 0.002,
			'inv_ds_vdco': vdco, 'inv_ds_vdcmax': vmax}
		return {'kind': 'spec', 'values': values, 'paco': paco, 'eff_pct': eff, 'vdco': vdco, 'mppt_low': low, 'mppt_high': high,
			'label': 'spec sheet'}
	name = str(src or '')
	row = cec_row('cec_inverters.csv', name)
	return {'kind': 'cec', 'values': row, 'paco': row['inv_snl_paco'], 'eff_pct': row['inv_snl_paco'] / row['inv_snl_pdco'] * 100,
		'vdco': row['inv_snl_vdco'], 'mppt_low': row['inv_snl_mppt_low'], 'mppt_high': row['inv_snl_mppt_hi'], 'label': name}


def scaled_inverter(inv, k):
	"""The inverter as k of itself (k may be a fraction): in Sandia's inverter model, which SAM uses
	for both library and datasheet inverters, n identical inverters sharing the DC equally make what
	one inverter with Paco, Pdco, Pso and Pnt times n and C0 divided by n makes. So a run can hold an
	exact share of the system's inverters when several runs share them."""
	v = dict(inv['values'])
	if inv['kind'] == 'cec':
		for key in ('inv_snl_paco', 'inv_snl_pdco', 'inv_snl_pso', 'inv_snl_pnt', 'inv_snl_idcmax'):
			if key in v:
				v[key] = v[key] * k
		if v.get('inv_snl_c0'):
			v['inv_snl_c0'] = v['inv_snl_c0'] / k
	else:
		for key in ('inv_ds_paco', 'inv_ds_pso', 'inv_ds_pnt'):
			v[key] = v[key] * k
	return dict(inv, values=v, paco=inv['paco'] * k)


def string_layout(modules, vmp, vdco, mppt_low, mppt_high):
	"""Equal strings that add up to exactly `modules` for a string inverter: (per_string, strings).
	Of the splits that do, the one whose string voltage is nearest the inverter's nominal DC voltage,
	preferring splits inside its MPPT window. A count with no workable split (a prime number, say)
	gets the nearest rounding; the caller scales the result by modules / (per_string * strings)."""
	ideal = max(1.0, vdco / vmp)
	best = None
	for n in range(1, modules + 1):
		if modules % n:
			continue
		per = modules // n
		inside = mppt_low <= per * vmp <= mppt_high if mppt_high > mppt_low else True
		off = abs(per - ideal) / ideal
		key = (0 if inside else 1, off)
		if off <= 0.35 and (best is None or key < best[0]):
			best = (key, per, n)
	if best:
		return best[1], best[2]
	per = max(1, round(ideal))
	return per, max(1, round(modules / per))


def tree_group(tree, g, arrays, strings, per_string):
	"""A SAM group's hourly tree shading from its arrays: the module-weighted beam share (%) per
	weather row, the diffuse share (%), and for a string inverter (strings > 0) each string's shaded
	area. Sets tree_beam (None when no member has trees), tree_diffuse and tree_strings on g."""
	res = [tree['arrays'][k] if k < len(tree['arrays']) else None for k in g['members']]
	if not any(res):
		g['tree_beam'] = None
		return
	rows = tree['rows']
	beam = [0.0] * rows
	diff = 0.0
	order = []
	total = 0
	for k, r in zip(g['members'], res):
		n = int(arrays[k].get('modules') or 0)
		total += n
		if r is None:
			order += [(None, 0)] * n
			continue
		have = r['area_modules'].shape[1]
		order += [(r, j % have) for j in range(n)]
		for h, v in enumerate(r['beam']):
			if v:
				beam[h] += v * n
		diff += r['diffuse'] * n
	g['tree_beam'] = [round(v / total, 2) for v in beam]
	g['tree_diffuse'] = round(diff / total, 2)
	g['tree_strings'] = tree['mod'].string_columns(rows, order, per_string, strings) if strings > 0 else None


def _shade_module():
	"""Load bin/shade.py by its path. App\\Sam runs this script with -I, which leaves the script's
	own folder off sys.path, so a plain "import shade" fails."""
	import importlib.util
	spec = importlib.util.spec_from_file_location('shade', os.path.join(os.path.dirname(os.path.abspath(__file__)), 'shade.py'))
	mod = importlib.util.module_from_spec(spec)
	spec.loader.exec_module(mod)
	return mod


def shade_only(req):
	"""The trees' yearly shading per array, for the site layout's save."""
	shade = _shade_module()
	path = req.get('weather_file')
	if not path or not os.path.isfile(path):
		raise ValueError('Weather file not found.')
	t0 = time.time()
	res = shade.compute(req.get('shade') or {}, shade.read_weather(path), int(req.get('count') or 0))
	return {'arrays': [{'annual': r['annual'], 'diffuse': r['diffuse']} if r else None for r in res], 'seconds': round(time.time() - t0, 2)}


def system(req):
	"""Year one of a real system. One kind of panel ('module') is one run. Several ('modules', with
	each array's 'module' an index into it) are a run per panel, since SAM's detailed model holds a
	single module, each with its share of the inverters by DC size, then added up."""
	mods = req.get('modules')
	if not mods:
		return system_one(req)
	arrays = req.get('arrays') or []
	shade = req.get('shade')
	for i, a in enumerate(arrays):
		k = a.get('module')
		if not isinstance(k, int) or isinstance(k, bool) or not 0 <= k < len(mods):
			raise ValueError('Array %d names no panel (module %r of %d).' % (i + 1, k, len(mods)))
	parts = []
	for k in range(len(mods)):
		idx = [i for i, a in enumerate(arrays) if a['module'] == k and int(a.get('modules') or 0) > 0]
		if idx:
			parts.append((k, idx))
	if not parts:
		raise ValueError('No arrays with modules.')
	dc = [module_source(mods[k])['w'] * sum(int(arrays[i]['modules']) for i in idx) for k, idx in parts]
	inv_count = float(req.get('inverter_units') or max(1, int(req.get('inverter_count') or 1)))
	runs = []
	for (k, idx), part_dc in zip(parts, dc):
		sub = {key: val for key, val in req.items() if key not in ('modules', 'shade', 'inverter_units')}
		sub['module'] = mods[k]
		sub['arrays'] = [{key: val for key, val in arrays[i].items() if key != 'module'} for i in idx]
		sub['inverter_scale'] = inv_count * part_dc / sum(dc)
		if shade:
			sa = shade.get('arrays') or []
			sub['shade'] = dict(shade, arrays=[sa[i] if i < len(sa) else None for i in idx])
		res = system_one(sub)
		res['panel_index'] = k   # which of the request's 'modules', so the caller can name the part
		runs.append((idx, res))
	return merge_runs(runs, len(arrays))


def merge_runs(runs, n_arrays):
	"""One reply from a run per kind of panel: totals added, each run's groups pointed back at the
	request's own array indices, and what differs between runs listed under 'parts'."""
	first = runs[0][1]
	out = {key: first[key] for key in ('other_loss_percent', 'sam_adjust_percent', 'snow_modeled', 'weather_columns', 'pysam', 'library_release')}
	kw_dc = sum(r['kw_dc'] for _, r in runs)
	kw_ac = sum(r['kw_ac'] for _, r in runs)
	groups, tree = [], [None] * n_arrays
	for idx, r in runs:
		for g in r['groups']:
			groups.append(dict(g, members=[idx[m] for m in g['members']], module_w=r['module_w']))
		for local, v in enumerate(r.get('tree_shading') or []):
			tree[idx[local]] = v
	det = [r['detailed'] for _, r in runs]
	pvw = [r['pvwatts'] for _, r in runs]
	add = lambda rows, key: [sum(x) for x in zip(*[row[key] for row in rows])]
	det_annual = sum(x['annual_kwh'] for x in det)
	mounting = [r['mounting'] for _, r in runs]
	out.update({
		'kw_dc': round(kw_dc, 3), 'kw_ac': round(kw_ac, 3), 'dc_ac': round(kw_dc / kw_ac, 3),
		'module_w': None, 'modules': sum(r['modules'] for _, r in runs),
		'module_source': '+'.join(sorted({r['module_source'] for _, r in runs})), 'inverter_source': first['inverter_source'],
		'mlpe': first['mlpe'], 'groups': groups, 'merged': [m for _, r in runs for m in r['merged']],
		'tree_shading': tree if any(v is not None for v in tree) else None,
		'tree_seconds': round(sum(r['tree_seconds'] or 0 for _, r in runs), 2) if any(r['tree_seconds'] for _, r in runs) else None,
		'detailed': {
			'model': det[0]['model'], 'annual_kwh': det_annual, 'monthly_kwh': add(det, 'monthly_kwh'),
			'strings': [s for x in det for s in x['strings']],
			'scaled': None,
			'clip_loss_percent': round(sum(x['clip_loss_percent'] * x['annual_kwh'] for x in det) / det_annual, 2) if det_annual else 0,
			'seconds': round(sum(x['seconds'] for x in det), 2),
		},
		'pvwatts': {
			'model': pvw[0]['model'], 'annual_kwh': sum(x['annual_kwh'] for x in pvw), 'monthly_kwh': add(pvw, 'monthly_kwh'),
			'inverter_eff_percent': pvw[0]['inverter_eff_percent'], 'seconds': round(sum(x['seconds'] for x in pvw), 2),
		},
		'mounting': {
			'tracking': next((m['tracking'] for m in mounting if m['tracking']), None),
			'bifacial_module': any(m['bifacial_module'] for m in mounting),
			'bifacial_detailed': any(m['bifacial_detailed'] for m in mounting),
			# In one run the detailed model's bifacial setting covers all its arrays; with a run per
			# panel it only spans roof and ground arrays when one panel is on both
			'bifacial_roof_counted': any(m['bifacial_detailed'] and m.get('has_roof') for m in mounting),
			'bifaciality': mounting[0]['bifaciality'],
			'clearance_m': next((m['clearance_m'] for m in mounting if m['clearance_m']), None),
			'rack': 'open rack' if any(m['rack'] == 'open rack' for m in mounting) else mounting[0]['rack'],
		},
		'parts': [{'module': r['module_label'], 'index': r['panel_index'], 'module_w': r['module_w'], 'modules': r['modules'], 'kw_dc': r['kw_dc'], 'kw_ac': r['kw_ac'],
			'kwh_detailed': r['detailed']['annual_kwh'], 'kwh_pvwatts': r['pvwatts']['annual_kwh'], 'strings': r['detailed']['strings'],
			'rack': r['mounting']['rack']} for _, r in runs],
	})
	return out


def system_one(req):
	"""Year one of a system with one kind of panel, detailed model and PVWatts v8 with the same assumptions."""
	import PySAM
	import PySAM.Pvsamv1 as pvsam
	import PySAM.Pvwattsv8 as pvwatts

	path = req.get('weather_file')
	if not path or not os.path.isfile(path):
		raise ValueError('Weather file not found.')
	L = req.get('losses') or {}
	groups, merged = group_arrays(req.get('arrays') or [], float(L.get('shading') or 0))
	if not groups:
		raise ValueError('No arrays with modules.')
	mod = module_source(req.get('module'))
	inv = inverter_source(req.get('inverter'))
	inv_count = max(1, int(req.get('inverter_count') or 1))
	scale = req.get('inverter_scale') or req.get('inverter_units')
	if scale:
		# This run's share of inverters it shares with runs for other panels (see system()), or a
		# fractional count standing for mixed inverters of the same total AC
		inv = scaled_inverter(inv, float(scale))
		inv_count = 1
	mlpe = req.get('mlpe') or ('optimizers' if req.get('optimizers') else 'none')
	fixed_v = mlpe in ('optimizers', 'micro')
	pct = lambda k: max(0.0, min(99.0, float(L.get(k) or 0)))
	inv_loss, opt_loss = pct('inverter'), pct('optimizer') if mlpe == 'optimizers' else 0.0
	if L.get('other') is not None:
		other = pct('other')
	else:
		# OpenSolar's stated total covers inverter, optimizer and other losses; shading is on top of it
		total = pct('total')
		keep_other = (1 - total / 100) / ((1 - inv_loss / 100) * (1 - opt_loss / 100)) if total else 1.0
		other = max(0.0, (1 - keep_other) * 100)
	sam_adjust = max(0.0, min(50.0, float(req.get('sam_adjust') or 0)))
	modules = sum(g['modules'] for g in groups)
	kw_dc = modules * mod['w'] / 1000
	kw_ac = inv_count * inv['paco'] / 1000
	cols = weather_columns(path)
	snow = any('snow' in c.lower() for c in cols)
	any_ground = any(g['mount'] != 'roof' for g in groups)
	tree = None
	if req.get('shade') and (req['shade'].get('trees') or []):
		shade = _shade_module()
		ts = time.time()
		wx = shade.read_weather(path)
		tree = {'arrays': shade.compute(req['shade'], wx, len(req.get('arrays') or [])), 'rows': len(wx['month']), 'mod': shade}
		tree['seconds'] = round(time.time() - ts, 2)

	# Detailed model
	t0 = time.time()
	m = pvsam.default('FlatPlatePVNone')
	m.SolarResource.solar_resource_file = path
	if mod['kind'] == 'cec':
		m.Module.module_model = 1
		cec = m.CECPerformanceModelWithModuleDatabase
		names = cec.export()
		for k, v in mod['values'].items():
			if k.startswith('cec_') and k in names:
				cec.__setattr__(k, v)
		cec.cec_is_bifacial = 1 if (any_ground and mod['bifacial']) else 0
		cec.cec_bifaciality = 0.7
		cec.cec_temp_corr_mode = 0
		cec.cec_standoff = 6 if any_ground else 1   # rack, or roof with more than 3.5 in. of standoff
		cec.cec_height = 1 if any_ground else 0
	else:
		m.Module.module_model = 2
		sx = m.CECPerformanceModelWithUserEnteredSpecifications
		for k, v in mod['values'].items():
			sx.__setattr__(k, v)
		sx.sixpar_standoff = 6 if any_ground else 1
		sx.sixpar_mounting = 0
		sx.sixpar_is_bifacial = 1 if (any_ground and mod['bifacial']) else 0
		sx.sixpar_bifaciality = 0.7
		sx.sixpar_bifacial_transmission_factor = 0.013
		sx.sixpar_bifacial_ground_clearance_height = 1
		sx.sixpar_transient_thermal_model_unit_mass = 11.0919
	if inv['kind'] == 'cec':
		m.Inverter.inverter_model = 0
		db = m.InverterCECDatabase
		names = db.export()
		for k, v in inv['values'].items():
			if k.startswith('inv_snl_') and k in names:
				db.__setattr__(k, v)
		if fixed_v:
			# Optimizers and micros hold the string at a fixed voltage: no voltage window to fall
			# out of, and the inverter's efficiency at its rated DC voltage.
			db.inv_snl_c1 = db.inv_snl_c2 = db.inv_snl_c3 = 0
			db.inv_snl_vdcmax = 100000
	else:
		m.Inverter.inverter_model = 1
		ds = m.InverterDatasheet
		for k, v in inv['values'].items():
			ds.__setattr__(k, v)
		if fixed_v:
			ds.inv_ds_vdcmax = 100000
	m.Inverter.mppt_low_inverter = 0 if fixed_v else inv['mppt_low']
	m.Inverter.mppt_hi_inverter = 100000 if fixed_v else inv['mppt_high']
	m.Inverter.inv_num_mppt = 1
	m.Inverter.inverter_count = inv_count
	sd = m.SystemDesign
	sd.enable_mismatch_vmax_calc = 0
	sd.inverter_count = inv_count
	for i in range(1, 5):
		g = groups[i - 1] if i <= len(groups) else None
		if i > 1:
			m.value('subarray%d_enable' % i, 1 if g else 0)
		if not g:
			continue
		if mlpe == 'micro':
			per_string, strings = 1, g['modules']
		elif fixed_v:
			per_string, strings = g['modules'], 1
		else:
			per_string, strings = string_layout(g['modules'], mod['vmp'], inv['vdco'], inv['mppt_low'], inv['mppt_high'])
		g['modeled'] = per_string * strings     # the panels SAM's detailed model holds for this group
		g['layout'] = '%d string%s of %d' % (strings, '' if strings == 1 else 's', per_string) if not (mlpe == 'micro' or fixed_v) else None
		tracker = g['mount'] == 'tracker'
		g['gcr'] = 0.35 if tracker else (0.4 if g['mount'] != 'roof' else 0.9)
		for k, v in (('modules_per_string', per_string), ('nstrings', strings), ('tilt', g['tilt']), ('azimuth', g['azimuth']),
				('track_mode', 2 if tracker else 0), ('backtrack', 0), ('rotlim', 52), ('mppt_input', 1),
				('gcr', g['gcr'])):
			m.value('subarray%d_%s' % (i, k), v)
		for k, v in (('mismatch_loss', 0), ('diodeconn_loss', 0), ('dcwiring_loss', other), ('tracking_loss', 0), ('nameplate_loss', 0),
				('rear_soiling_loss', 0), ('rack_shading', 0), ('electrical_mismatch', 0)):
			m.value('subarray%d_%s' % (i, k), v)
		m.value('subarray%d_soiling' % i, [g['shading']] * 12)
		if tree:
			tree_group(tree, g, req.get('arrays') or [], strings if not fixed_v else 0, per_string)
			if g.get('tree_beam') is not None:
				if g.get('tree_strings'):
					# String inverter: each string's shaded area, through SAM's partial shading model
					m.value('subarray%d_shading_en_string_option' % i, 1)
					m.value('subarray%d_shading_string_option' % i, 0)
					m.value('subarray%d_shading_timestep' % i, g['tree_strings'])
				else:
					m.value('subarray%d_shading_timestep' % i, [[v] for v in g['tree_beam']])
				m.value('subarray%d_shading_en_timestep' % i, 1)
				m.value('subarray%d_shading_diff' % i, g['tree_diffuse'])
				m.value('subarray%d_shading_en_diff' % i, 1)
	sd.system_capacity = kw_dc
	m.Losses.dcoptimizer_loss = opt_loss
	m.Losses.acwiring_loss = 0
	m.Losses.transmission_loss = 0
	m.Losses.calculate_rack_shading = 0
	m.Losses.en_snow_model = 1 if snow else 0
	m.Losses.use_snow_weather_file = 1 if snow else 0
	m.AdjustmentFactors.adjust_constant = sam_adjust
	bif_on = bool(any_ground and mod['bifacial'])
	clearance = m.value('cec_bifacial_ground_clearance_height' if mod['kind'] == 'cec' else 'sixpar_bifacial_ground_clearance_height')
	mounting = {
		'tracking': 'dual-axis, no backtracking' if any(g['mount'] == 'tracker' for g in groups) else None,
		'bifacial_module': bool(mod['bifacial']),
		'bifacial_detailed': bif_on,          # one setting for the whole system in the detailed model
		'bifaciality': 0.7,
		'clearance_m': round(float(clearance), 2) if bif_on else None,
		'rack': 'open rack' if any_ground else 'roof, more than 3.5 in. standoff',
		'has_roof': any(g['mount'] == 'roof' for g in groups),
	}
	m.execute()
	# Each group's part of the year, by its subarray's DC output (the AC total split the same way)
	dc = [sum(getattr(m.Outputs, 'subarray%d_dc_gross' % i)) for i in range(1, len(groups) + 1)]
	# A group SAM held with more or fewer panels than it has (no equal split) is scaled to its real count
	part = [v * g['modules'] / g['modeled'] for g, v in zip(groups, dc)]
	scale = sum(part) / sum(dc) if sum(dc) > 0 else 1.0
	annual = m.Outputs.annual_energy * scale
	for g, v in zip(groups, part):
		g['kwh_detailed'] = round(annual * v / sum(part)) if sum(part) > 0 else None
	detailed = {
		'model': 'Pvsamv1 (SAM detailed PV)',
		'annual_kwh': round(annual),
		'monthly_kwh': monthly([v * scale for v in m.Outputs.monthly_energy]),
		'strings': [g['layout'] for g in groups],
		'scaled': round(scale, 4) if abs(scale - 1) > 1e-9 else None,
		'clip_loss_percent': round(m.Outputs.annual_ac_inv_clip_loss_percent, 2),
		'seconds': round(time.time() - t0, 2),
	}

	# PVWatts v8: one run per group, added up
	t1 = time.time()
	inv_eff = 100 - inv_loss if inv_loss else inv['eff_pct']
	pv_monthly = [0.0] * 12
	for g in groups:
		keep = (1 - other / 100) * (1 - g['shading'] / 100) * (1 - opt_loss / 100)
		w = pvwatts.default('PVWattsNone')
		w.SolarResource.solar_resource_file = path
		s = w.SystemDesign
		s.system_capacity = kw_dc * g['modules'] / modules
		s.dc_ac_ratio = kw_dc / kw_ac
		s.array_type = 4 if g['mount'] == 'tracker' else (1 if g['mount'] == 'roof' else 0)
		s.tilt = g['tilt']
		s.azimuth = g['azimuth']
		s.gcr = 0.35 if g['mount'] == 'tracker' else 0.4
		s.inv_eff = min(99.5, max(90.0, inv_eff))
		s.losses = (1 - keep) * 100
		s.module_type = 1
		# Bifacial off a roof only, the same 0.7 as the detailed model (decided per array here)
		s.bifaciality = 0.7 if (mod['bifacial'] and g['mount'] != 'roof') else 0
		g['bifacial_pvwatts'] = s.bifaciality > 0
		if g.get('tree_beam') is not None:
			w.Shading.shading_en_timestep = 1
			w.Shading.shading_timestep = [[v] for v in g['tree_beam']]
			w.Shading.shading_en_diff = 1
			w.Shading.shading_diff = g['tree_diffuse']
		w.execute()
		g['kwh_pvwatts'] = round(w.Outputs.ac_annual)
		pv_monthly = [a + b for a, b in zip(pv_monthly, w.Outputs.ac_monthly)]
	pvw = {
		'model': 'PVWatts v8',
		'annual_kwh': round(sum(pv_monthly)),
		'monthly_kwh': monthly(pv_monthly),
		'inverter_eff_percent': round(inv_eff, 2),
		'seconds': round(time.time() - t1, 2),
	}
	version_file = os.path.join(LIB, 'VERSION')
	return {
		'kw_dc': round(kw_dc, 3), 'kw_ac': round(kw_ac, 3), 'dc_ac': round(kw_dc / kw_ac, 3),
		'module_w': round(mod['w'], 1), 'module_label': mod['label'], 'modules': modules, 'module_source': mod['kind'], 'inverter_source': inv['kind'],
		'mlpe': mlpe, 'groups': [{k: v for k, v in g.items() if not k.startswith('tree_') or k == 'tree_diffuse'} for g in groups], 'merged': merged,
		'tree_shading': [a['annual'] if a else None for a in tree['arrays']] if tree else None,
		'tree_seconds': tree['seconds'] if tree else None,
		'other_loss_percent': round(other, 2), 'sam_adjust_percent': sam_adjust,
		'snow_modeled': snow,
		'weather_columns': cols,
		'detailed': detailed, 'pvwatts': pvw, 'mounting': mounting,
		'pysam': PySAM.__version__,
		'library_release': open(version_file).read().strip() if os.path.isfile(version_file) else None,
	}


YIELD_TILTS = list(range(0, 70, 10))         # degrees, 0 to 60
YIELD_AZIMUTHS = list(range(0, 360, 30))     # degrees from true north


def yield_grid(req):
	"""PVWatts v8 year-one kWh per kW DC at a site, for the site layout's live rough estimate: a grid
	of tilts and azimuths for one mount ("roof" or "ground"), or the tracker's one value. One kW DC
	at a 1.2 DC/AC ratio with the given losses; shading is left out (the layout applies each
	array's own). About 0.08 s a run, so the grid is coarse and the layout interpolates.
	Request: {"weather_file", "mount": roof | ground | tracker, "losses": {"other", "optimizer"}
	percent, "inverter_eff": percent}."""
	import PySAM.Pvwattsv8 as pvwatts

	path = req.get('weather_file')
	mount = req.get('mount') or 'roof'
	if mount not in ('roof', 'ground', 'tracker'):
		raise ValueError('Unknown mount.')
	if path != 'made-up' and not (path and os.path.isfile(path)):
		raise ValueError('Weather file not found.')
	L = req.get('losses') or {}
	keep = 1.0
	for k in ('other', 'optimizer'):
		keep *= 1 - max(0.0, min(99.0, float(L.get(k) or 0))) / 100
	t0 = time.time()
	w = pvwatts.default('PVWattsNone')
	if path == 'made-up':
		w.SolarResource.solar_resource_data = made_up_weather()
	else:
		try:
			# Read once and keep in memory; reading the file on every run is slower
			from PySAM.ResourceTools import SAM_CSV_to_solar_data
			w.SolarResource.solar_resource_data = SAM_CSV_to_solar_data(path)
		except Exception:
			w.SolarResource.solar_resource_file = path
	s = w.SystemDesign
	s.system_capacity = 1.0
	s.dc_ac_ratio = 1.2
	s.inv_eff = min(99.5, max(90.0, float(req.get('inverter_eff') or 96)))
	s.losses = (1 - keep) * 100
	s.module_type = 1
	s.bifaciality = 0

	def run(array_type, tilt, azimuth, gcr=0.4):
		s.array_type = array_type
		s.tilt = tilt
		s.azimuth = azimuth
		s.gcr = gcr
		w.execute()
		return round(w.Outputs.ac_annual, 1)

	# PVWatts array types as the "system" action uses them: 1 roof mount, 0 open rack, 4 dual-axis tracker
	if mount == 'tracker':
		return {'mount': mount, 'value': run(4, 0, 180, 0.35), 'runs': 1, 'seconds': round(time.time() - t0, 2)}
	array_type = 1 if mount == 'roof' else 0
	flat = run(array_type, 0, 180)   # flat is the same in every direction
	grid = [[flat] * len(YIELD_AZIMUTHS) if t == 0 else [run(array_type, t, a) for a in YIELD_AZIMUTHS] for t in YIELD_TILTS]
	return {
		'mount': mount, 'tilts': YIELD_TILTS, 'azimuths': YIELD_AZIMUTHS, 'grid': grid,
		'runs': 1 + (len(YIELD_TILTS) - 1) * len(YIELD_AZIMUTHS),
		'seconds': round(time.time() - t0, 2),
	}


def bills(req):
	"""The no-solar annual bill for several rates at the same flat monthly use, for comparing a rate's
	versions over time. Each rate's error is reported on its own row."""
	import PySAM.Utilityrate5 as utilityrate
	from PySAM.UtilityRateTools import URDBv8_to_ElectricityRates

	monthly_kwh = float(req.get('monthly_kwh') or 1000)
	out = []
	for rate in req.get('rates') or []:
		try:
			m = utilityrate.new()
			m.ElectricityRates.assign(URDBv8_to_ElectricityRates(rate))
			m.ElectricityRates.rate_escalation = [0]
			m.Lifetime.analysis_period = 1
			m.Lifetime.system_use_lifetime_output = 0
			m.Lifetime.inflation_rate = 0
			m.SystemOutput.gen = [0] * 8760
			m.SystemOutput.degradation = [0]
			m.Load.load = [monthly_kwh * 12 / 8760] * 8760
			m.execute()
			out.append({'label': rate.get('label'), 'annual_bill': round(m.Outputs.utility_bill_wo_sys_year1, 2)})
		except Exception as e:
			out.append({'label': rate.get('label'), 'error': '%s: %s' % (type(e).__name__, e)})
	return {'monthly_kwh': monthly_kwh, 'bills': out}


ACTIONS = {'check': check, 'weather': weather, 'bill': bill, 'bills': bills, 'system': system, 'yield_grid': yield_grid,
	'shade': shade_only}


def main():
	started = time.time()
	try:
		req = json.loads(sys.stdin.read() or '{}')
		action = ACTIONS.get(req.get('action'))
		if action is None:
			raise ValueError('Unknown action. Use one of: ' + ', '.join(ACTIONS))
		reply = {'ok': True}
		reply.update(action(req))
	except Exception as e:
		reply = {'ok': False, 'error': '%s: %s' % (type(e).__name__, e), 'trace': traceback.format_exc(limit=5)}
	reply['seconds_total'] = round(time.time() - started, 2)
	reply['peak_memory_mb'] = round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024)
	sys.stdout.write(json.dumps(reply))


if __name__ == '__main__':
	main()
