<?php
declare(strict_types=1);

namespace App;

/**
 * A build sheet's site layout: panels drawn on the satellite view (public/assets/js/layout.js draws
 * and edits it; this class checks what it sends, keeps the build sheet's arrays in step and draws
 * the layout for the proposal).
 *
 * Coordinates are meters on a flat local map around the layout's origin point: x east, y south (as
 * on screen). An array is a grid of panel spots turned to face its azimuth: local x runs along the
 * eave, local y runs up the slope, and spot (row, column) holds a panel when it is in the array's
 * cells. Trackers are drawn flat (as stowed). Seen from above, a sloped run is shorter than it is on the roof, so the up-slope size of
 * each panel and row gap is multiplied by cos(pitch); along the eave nothing changes.
 */
final class Layout
{
	public const MAX_ARRAYS = 60;
	public const MAX_PANELS = 20000;
	public const MAX_MEASURES = 100;
	/** Version of bin/shade.py's tree shapes. Raise it when they change, so saved layouts and production runs calculate again (2: evergreens are paraboloids, 2026-12-09). */
	public const SHADE_MODEL = 2;
	public const MAX_TREES = 100;
	public const TREE_KINDS = ['deciduous' => 'Deciduous', 'evergreen' => 'Evergreen'];
	/** An array's height when none is typed (meters): a roof's lowest edge about a one-story eave, a ground mount's about 3 ft, a tracker's center 12 ft (a safe low end). */
	public const DEFAULT_HEIGHT = ['roof' => 3.048, 'ground' => 0.9144, 'tracker' => 3.6576];
	public const MONTHS = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

	/** Months deciduous trees are bare, from the Sales rates (default November through March), wrapping past December. */
	public static function leafOff(): array
	{
		$from = max(1, min(12, (int) Presales::num('production_leaf_off_from')));
		$to = max(1, min(12, (int) Presales::num('production_leaf_off_to')));
		$out = [];
		for ($m = $from; ; $m = $m % 12 + 1) {
			$out[] = $m;
			if ($m === $to || count($out) === 12) {
				break;
			}
		}
		return $out;
	}

	/** "November through March" */
	public static function leafOffText(): string
	{
		$m = self::leafOff();
		return count($m) === 1 ? self::MONTHS[$m[0]] : self::MONTHS[$m[0]] . ' through ' . self::MONTHS[end($m)];
	}
	private const EARTH = 156543.03392804097;   // meters per pixel at zoom 0 on the equator (256 px tiles)
	/** Width over height of the proposal's aerial box (7.3 by 3.1 in); the layout page's proposal view frame uses it too. */
	public const PROPOSAL_ASPECT = 7.3 / 3.1;

	/** Which module a line is: its catalog item, or (a custom line) its name. */
	public static function moduleKey(array $line): string
	{
		return !empty($line['catalog_item_id']) ? 'c' . (int) $line['catalog_item_id'] : 'n' . substr(md5((string) $line['name']), 0, 10);
	}

	/**
	 * The build sheet's modules, one entry per distinct module (lines of the same item add up), with
	 * the size in meters from the line, its spec values, the catalog item or SAM's library (null when
	 * none of them has it) and the quantity typed on the build sheet.
	 *
	 * @return list<array{key:string, name:string, watts:float, length:?float, width:?float, qty:float, manual:bool}>
	 */
	public static function modules(array $lines): array
	{
		$out = [];
		foreach ($lines as $l) {
			if (($l['category'] ?? '') !== 'modules') {
				continue;
			}
			$key = self::moduleKey($l);
			if (isset($out[$key])) {
				$out[$key]['qty'] += (float) ($l['qty'] ?? 0);
				continue;
			}
			$out[$key] = ['key' => $key] + self::size($l) + ['name' => (string) $l['name'], 'watts' => (float) ($l['watts'] ?? 0),
				'qty' => (float) ($l['qty'] ?? 0), 'manual' => ($l['qty_rule'] ?? 'manual') === 'manual'];
		}
		return array_values($out);
	}

	/** The first module (what older layouts were drawn with), or null. */
	public static function module(array $lines): ?array
	{
		return self::modules($lines)[0] ?? null;
	}

	/** @return array{length:?float, width:?float} meters */
	private static function size(array $m): array
	{
		$len = (float) ($m['length_mm'] ?? 0);
		$wid = (float) ($m['width_mm'] ?? 0);
		if (!$len || !$wid) {
			$spec = json_decode((string) ($m['spec'] ?? ''), true) ?: [];
			$len = (float) ($spec['length_mm'] ?? 0);
			$wid = (float) ($spec['width_mm'] ?? 0);
		}
		if ((!$len || !$wid) && !empty($m['catalog_item_id'])) {
			// Lines added before the catalog had the size: it isn't a price, so today's catalog value is fine
			$c = Db::one('SELECT length_mm, width_mm FROM catalog_items WHERE id = ?', [(int) $m['catalog_item_id']]);
			$len = (float) ($c['length_mm'] ?? 0);
			$wid = (float) ($c['width_mm'] ?? 0);
		}
		if ((!$len || !$wid) && ($m['cec_name'] ?? '') !== '') {
			[$len, $wid] = CecLibrary::moduleSize((string) $m['cec_name']) ?? [0, 0];
		}
		$ok = $len >= 300 && $wid >= 300;
		return ['length' => $ok ? max($len, $wid) / 1000 : null, 'width' => $ok ? min($len, $wid) / 1000 : null];
	}

	/** The module an array is drawn with (older layouts have one for all). */
	public static function moduleOf(array $layout, array $a): array
	{
		return $layout['modules'][$a['mod'] ?? ''] ?? $layout['module'];
	}

	/**
	 * Panels drawn per module key. Arrays from before modules had keys count as the first module.
	 *
	 * @return array<string, int>
	 */
	public static function counts(?array $layout, string $firstKey = ''): array
	{
		$out = [];
		foreach ($layout['arrays'] ?? [] as $a) {
			$k = $a['mod'] ?? $firstKey;
			$out[$k] = ($out[$k] ?? 0) + count($a['cells'] ?? []);
		}
		return $out;
	}

	/**
	 * The layout is the master for module counts: once it has panels, each module line with a typed
	 * quantity gets the number drawn with it (0 when none). Lines of the same module share it: the
	 * first gets the count, the rest 0. Returns the lines.
	 */
	public static function applyCounts(?array $layout, array $lines): array
	{
		if (!self::panels($layout)) {
			return $lines;
		}
		$first = self::module($lines)['key'] ?? '';
		$counts = self::counts($layout, $first);
		$done = [];
		foreach ($lines as &$l) {
			if (($l['category'] ?? '') !== 'modules' || ($l['qty_rule'] ?? 'manual') !== 'manual') {
				continue;
			}
			$k = self::moduleKey($l);
			$l['qty'] = isset($done[$k]) ? 0 : ($counts[$k] ?? 0);
			$done[$k] = true;
		}
		unset($l);
		return $lines;
	}

	/** A saved layout, or null. */
	public static function decode(?string $json): ?array
	{
		$l = json_decode((string) $json, true);
		return is_array($l) && isset($l['arrays']) ? $l : null;
	}

	/** Total panels drawn. */
	public static function panels(?array $layout): int
	{
		$n = 0;
		foreach ($layout['arrays'] ?? [] as $a) {
			$n += count($a['cells'] ?? []);
		}
		return $n;
	}

	/**
	 * Read and check what the layout page sent. Throws with a readable message.
	 */
	public static function fromInput(string $json): array
	{
		$in = json_decode($json, true);
		if (!is_array($in)) {
			throw new \InvalidArgumentException('The layout could not be read. Reload the page and try again.');
		}
		$num = static function (mixed $v, float $low, float $high, string $what): float {
			if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) {
				throw new \InvalidArgumentException('The layout has a bad value (' . $what . ').');
			}
			$v = (float) $v;
			if (!is_finite($v) || $v < $low || $v > $high) {
				throw new \InvalidArgumentException('The layout has a value out of range (' . $what . ').');
			}
			return $v;
		};
		$out = [
			'v' => 1,
			'origin' => ['lat' => $num($in['origin']['lat'] ?? null, -85, 85, 'origin'), 'lon' => $num($in['origin']['lon'] ?? null, -180, 180, 'origin')],
			'module' => [
				'name' => mb_substr(trim((string) ($in['module']['name'] ?? '')), 0, 200),
				'watts' => $num($in['module']['watts'] ?? 0, 0, 2000, 'module watts'),
				'length' => $num($in['module']['length'] ?? null, 0.3, 4, 'module length'),
				'width' => $num($in['module']['width'] ?? null, 0.3, 4, 'module width'),
			],
			'gap' => ['panel' => $num($in['gap']['panel'] ?? 0, 0, 0.3, 'panel gap'), 'row' => $num($in['gap']['row'] ?? 0, 0, 3.05, 'row gap')],
			'view' => ['cx' => $num($in['view']['cx'] ?? 0, -5000, 5000, 'view'), 'cy' => $num($in['view']['cy'] ?? 0, -5000, 5000, 'view'),
				'mpp' => $num($in['view']['mpp'] ?? 0.05, 0.002, 20, 'view')],
			'maxz' => (int) $num($in['maxz'] ?? 21, 10, 23, 'imagery zoom'),
			'arrays' => [],
			'measures' => [],
			'roof' => null,
			'roof_shown' => !array_key_exists('roof_shown', $in) || !empty($in['roof_shown']),
			'pview' => self::pviewFrom($in['pview'] ?? null),
		];
		if ($out['module']['width'] > $out['module']['length']) {
			[$out['module']['length'], $out['module']['width']] = [$out['module']['width'], $out['module']['length']];
		}
		$out['modules'] = [];
		foreach (array_slice((array) ($in['modules'] ?? []), 0, 12, true) as $k => $m) {
			if (!is_array($m) || !preg_match('/^(c\d{1,10}|n[0-9a-f]{10})$/', (string) $k)) {
				continue;
			}
			$len = $num($m['length'] ?? null, 0.3, 4, 'module length');
			$wid = $num($m['width'] ?? null, 0.3, 4, 'module width');
			$out['modules'][(string) $k] = ['name' => mb_substr(trim((string) ($m['name'] ?? '')), 0, 200), 'watts' => $num($m['watts'] ?? 0, 0, 2000, 'module watts'),
				'length' => max($len, $wid), 'width' => min($len, $wid)];
		}
		$firstMod = (string) (array_key_first($out['modules']) ?? '');
		$keys = [];
		$names = [];
		$total = 0;
		foreach ((array) ($in['arrays'] ?? []) as $a) {
			if (!is_array($a)) {
				continue;
			}
			$key = (string) ($a['key'] ?? '');
			if (!preg_match('/^[a-z0-9]{1,16}$/', $key) || isset($keys[$key])) {
				throw new \InvalidArgumentException('The layout has two arrays with the same key. Reload the page and try again.');
			}
			$cells = [];
			foreach ((array) ($a['cells'] ?? []) as $c) {
				if (!is_array($c) || count($c) !== 2) {
					continue;
				}
				$r = (int) $num($c[0], -500, 500, 'panel row');
				$col = (int) $num($c[1], -500, 500, 'panel column');
				$cells[$r . ',' . $col] = [$r, $col];
			}
			if (!$cells) {
				continue;  // an array with no panels left is dropped
			}
			$keys[$key] = true;
			$total += count($cells);
			$name = trim(preg_replace('/\s+/', ' ', (string) ($a['name'] ?? '')) ?? '');
			if ($name !== '' && isset($names[mb_strtolower($name)])) {
				throw new \InvalidArgumentException('Two arrays are called "' . $name . '". Give each array its own name.');
			}
			$names[mb_strtolower($name)] = true;
			$out['arrays'][] = [
				'key' => $key,
				'name' => mb_substr($name !== '' ? $name : 'Array ' . (count($out['arrays']) + 1), 0, 60),
				'mount' => in_array($a['mount'] ?? '', ['ground', 'tracker'], true) ? $a['mount'] : 'roof',
				'pitch' => ($a['mount'] ?? '') === 'tracker' ? 0.0 : round($num($a['pitch'] ?? 0, 0, 75, 'pitch'), 2),
				'az' => round(fmod(fmod($num($a['az'] ?? 180, -720, 720, 'azimuth'), 360) + 360, 360), 2),
				'x' => round($num($a['x'] ?? 0, -5000, 5000, 'position'), 4),
				'y' => round($num($a['y'] ?? 0, -5000, 5000, 'position'), 4),
				'orient' => ($a['orient'] ?? '') === 'landscape' ? 'landscape' : 'portrait',
				'mod' => isset($out['modules'][(string) ($a['mod'] ?? '')]) ? (string) $a['mod'] : $firstMod,
				'face' => isset($a['face']) && $a['face'] !== null && $a['face'] !== '' ? (int) $num($a['face'], 0, 199, 'roof face') : null,
				'material' => array_key_exists((string) ($a['material'] ?? ''), Projects::ROOF_MATERIALS) ? (string) $a['material'] : null,
				'shade' => isset($a['shade']) && $a['shade'] !== null && $a['shade'] !== '' ? round($num($a['shade'], 0, 90, 'shading (0 to 90%)'), 1) : null,
				'shade_note' => mb_substr(trim((string) ($a['shade_note'] ?? '')), 0, 200) ?: null,
				// Height above the ground: the lowest edge (a tracker: its center); null uses DEFAULT_HEIGHT
				'h' => isset($a['h']) && $a['h'] !== null && $a['h'] !== '' ? round($num($a['h'], 0, 60, 'array height'), 3) : null,
				'cells' => array_values($cells),
			];
		}
		if (count($out['arrays']) > self::MAX_ARRAYS) {
			throw new \InvalidArgumentException('A layout can have up to ' . self::MAX_ARRAYS . ' arrays.');
		}
		if ($total > self::MAX_PANELS) {
			throw new \InvalidArgumentException('A layout can have up to ' . number_format(self::MAX_PANELS) . ' panels.');
		}
		foreach (array_slice((array) ($in['measures'] ?? []), 0, self::MAX_MEASURES) as $m) {
			if (!is_array($m)) {
				continue;
			}
			$out['measures'][] = [
				'x1' => round($num($m['x1'] ?? null, -5000, 5000, 'measurement'), 4), 'y1' => round($num($m['y1'] ?? null, -5000, 5000, 'measurement'), 4),
				'x2' => round($num($m['x2'] ?? null, -5000, 5000, 'measurement'), 4), 'y2' => round($num($m['y2'] ?? null, -5000, 5000, 'measurement'), 4),
				'pitch' => round($num($m['pitch'] ?? 0, 0, 75, 'measurement pitch'), 2), 'az' => round($num($m['az'] ?? 0, -720, 720, 'measurement azimuth'), 2),
				'src' => preg_match('/^(flat|typed|arr:[a-z0-9]{1,16}|face:\d{1,3})$/', (string) ($m['src'] ?? '')) ? (string) $m['src'] : 'flat',
			];
			if (($m['show'] ?? false) === true) {   // drawn on the proposal's aerial
				$out['measures'][array_key_last($out['measures'])]['show'] = true;
			}
		}
		$out['trees'] = [];
		$treeKeys = [];
		foreach (array_slice((array) ($in['trees'] ?? []), 0, self::MAX_TREES) as $t) {
			if (!is_array($t)) {
				continue;
			}
			$key = (string) ($t['key'] ?? '');
			if (!preg_match('/^[a-z0-9]{1,16}$/', $key) || isset($treeKeys[$key])) {
				throw new \InvalidArgumentException('The layout has two trees with the same key. Reload the page and try again.');
			}
			$treeKeys[$key] = true;
			$out['trees'][] = [
				'key' => $key,
				'kind' => isset(self::TREE_KINDS[$t['kind'] ?? '']) ? (string) $t['kind'] : 'deciduous',
				'x' => round($num($t['x'] ?? null, -5000, 5000, 'tree position'), 3),
				'y' => round($num($t['y'] ?? null, -5000, 5000, 'tree position'), 3),
				'rx' => round($num($t['rx'] ?? null, 0.3, 30, 'tree width'), 3),
				'ry' => round($num($t['ry'] ?? null, 0.3, 30, 'tree width'), 3),
				'h' => round($num($t['h'] ?? null, 1, 60, 'tree height'), 3),
			];
		}
		$roof = $in['roof'] ?? null;
		if (is_array($roof) && is_array($roof['segments'] ?? null)) {
			$segs = [];
			foreach (array_slice($roof['segments'], 0, 200) as $s) {
				if (!is_array($s) || !is_array($s['box'] ?? null) || count($s['box']) !== 4) {
					continue;
				}
				$segs[] = ['pitch' => round($num($s['pitch'] ?? 0, 0, 90, 'roof pitch'), 2), 'azimuth' => round($num($s['azimuth'] ?? 0, 0, 360, 'roof azimuth'), 2),
					'area_m2' => round($num($s['area_m2'] ?? 0, 0, 1e6, 'roof area'), 1),
					'box' => array_map(static fn ($v) => round($num($v, -180, 180, 'roof box'), 7), array_values($s['box'])),
					'hull' => is_array($s['hull'] ?? null) ? array_map(static fn ($pt) => !is_array($pt) ? throw new \InvalidArgumentException('The layout has a bad roof outline.') : [round($num($pt[0] ?? null, -85, 85, 'roof outline'), 7),
						round($num($pt[1] ?? null, -180, 180, 'roof outline'), 7)], array_slice(array_values($s['hull']), 0, 80)) : null,
					'bld' => preg_match('/^-?\d{1,3}\.\d{1,7},-?\d{1,3}\.\d{1,7}$/', (string) ($s['bld'] ?? '')) ? (string) $s['bld'] : null];
			}
			$blds = [];
			foreach (array_slice((array) ($roof['buildings'] ?? []), 0, 20) as $b) {
				if (is_array($b)) {
					$blds[] = ['lat' => $num($b['lat'] ?? null, -85, 85, 'building point'), 'lon' => $num($b['lon'] ?? null, -180, 180, 'building point'),
						'quality' => mb_substr((string) ($b['quality'] ?? ''), 0, 20), 'date' => mb_substr((string) ($b['date'] ?? ''), 0, 10)];
				}
			}
			$out['roof'] = ['quality' => mb_substr((string) ($roof['quality'] ?? ''), 0, 20), 'date' => mb_substr((string) ($roof['date'] ?? ''), 0, 10),
				'lat' => $num($roof['lat'] ?? 0, -85, 85, 'roof point'), 'lon' => $num($roof['lon'] ?? 0, -180, 180, 'roof point'), 'segments' => $segs] + ($blds ? ['buildings' => $blds] : []);
		}
		return $out;
	}

	/**
	 * One array's grid on the plan: panel size along the eave (u) and up the slope as seen from
	 * above (v), and the step from one spot to the next.
	 *
	 * @return array{u:float, v:float, su:float, sv:float}
	 */
	public static function grid(array $layout, array $a): array
	{
		$m = self::moduleOf($layout, $a);
		[$along, $slope] = $a['orient'] === 'landscape' ? [$m['length'], $m['width']] : [$m['width'], $m['length']];
		$cos = cos(deg2rad((float) $a['pitch']));
		$v = $slope * $cos;
		return ['u' => $along, 'v' => $v, 'su' => $along + $layout['gap']['panel'], 'sv' => $v + $layout['gap']['row'] * $cos];
	}

	/** Local (array) point to map meters. */
	public static function toMap(array $a, float $lx, float $ly): array
	{
		$t = deg2rad((float) $a['az']);
		return [$a['x'] + $lx * cos($t) - $ly * sin($t), $a['y'] + $lx * sin($t) + $ly * cos($t)];
	}

	/** An array's height above the ground in meters: typed, else the mount's default. */
	public static function height(array $a): float
	{
		return isset($a['h']) && $a['h'] !== null ? (float) $a['h'] : self::DEFAULT_HEIGHT[$a['mount'] ?? 'roof'] ?? self::DEFAULT_HEIGHT['roof'];
	}

	/**
	 * What bin/shade.py needs to shade the layout's arrays with its trees: the trees, and per array
	 * key its panels as bypass-diode substrings of sample points (map meters, x east, y south, z
	 * up). A fixed array rises from its lowest edge at its height by its tilt; a tracker's points
	 * are offsets on its table around a center at its height. Null when there are no trees.
	 *
	 * @return array{trees: list<array>, arrays: array<string, array>}|null
	 */
	public static function shadeGeometry(?array $layout): ?array
	{
		if (!$layout || empty($layout['trees']) || !self::panels($layout)) {
			return null;
		}
		$fine = self::panels($layout) <= 1500;   // two points per substring, else one (big jobs)
		$at = $fine ? [0.25, 0.75] : [0.5];
		$arrays = [];
		foreach ($layout['arrays'] as $a) {
			$m = self::moduleOf($layout, $a);
			$g = self::grid($layout, $a);
			$portrait = ($a['orient'] ?? '') !== 'landscape';
			$tracker = $a['mount'] === 'tracker';
			$tan = tan(deg2rad((float) $a['pitch']));
			$cos = cos(deg2rad((float) $a['pitch'])) ?: 1.0;
			$rows = array_column($a['cells'], 0);
			$cols = array_column($a['cells'], 1);
			$lyLow = min($rows) * $g['sv'];          // plan distance of the lowest edge up the slope
			$h = self::height($a);
			// Tracker table center, in local coordinates
			$cu = (min($cols) * $g['su'] + max($cols) * $g['su'] + $g['u']) / 2;
			$cv = (min($rows) * $g['sv'] + max($rows) * $g['sv'] + $g['v']) / 2;
			$mods = [];
			foreach ($a['cells'] as [$r, $c]) {
				$x0 = $c * $g['su'];
				$y0 = $r * $g['sv'];
				$subs = [];
				for ($s = 0; $s < 3; $s++) {
					$pts = [];
					foreach ($at as $f) {
						// Substrings run along the module's long side: up the slope in portrait, along the eave in landscape
						[$fu, $fv] = $portrait ? [($s + 0.5) / 3, $f] : [$f, ($s + 0.5) / 3];
						$lx = $x0 + $fu * $g['u'];
						$ly = $y0 + $fv * $g['v'];
						if ($tracker) {
							$pts[] = [round($lx - $cu, 3), round(($ly - $cv) / $cos, 3)];
						} else {
							[$mx, $my] = self::toMap($a, $lx, $ly);
							$pts[] = [round($mx, 3), round($my, 3), round($h + ($ly - $lyLow) * $tan, 3)];
						}
					}
					$subs[] = $pts;
				}
				$mods[] = $subs;
			}
			if ($tracker) {
				[$mx, $my] = self::toMap($a, $cu, $cv);
				$arrays[$a['key']] = ['kind' => 'tracker', 'center' => [round($mx, 3), round($my, 3), round($h, 3)], 'modules' => $mods];
			} else {
				$arrays[$a['key']] = ['kind' => 'fixed', 'tilt' => (float) $a['pitch'], 'azimuth' => (float) $a['az'], 'modules' => $mods];
			}
		}
		$trees = array_map(static fn ($t) => ['kind' => $t['kind'], 'x' => $t['x'], 'y' => $t['y'], 'rx' => $t['rx'], 'ry' => $t['ry'], 'h' => $t['h']], $layout['trees']);
		return ['trees' => $trees, 'arrays' => $arrays];
	}

	/**
	 * How the trees' shading was worked out, for the shading notes: "Modeled from 3 trees drawn on
	 * the site layout (2 deciduous, 1 evergreen): ...". Empty without trees.
	 */
	public static function treeMethod(?array $layout): string
	{
		$trees = $layout['trees'] ?? [];
		if (!$trees) {
			return '';
		}
		$dec = count(array_filter($trees, static fn ($t) => ($t['kind'] ?? '') !== 'evergreen'));
		$ever = count($trees) - $dec;
		$kinds = implode(', ', array_filter([$dec ? $dec . ' deciduous' : null, $ever ? $ever . ' evergreen' : null]));
		return 'Modeled from ' . count($trees) . ' ' . (count($trees) === 1 ? 'tree' : 'trees') . ' drawn on the site layout (' . $kinds . '): the sun\'s position every hour of the site\'s typical weather year, '
			. 'traced from points on each panel past each tree, with the panels\' bypass-diode sections and the light from the open sky counted'
			. ($dec ? '; deciduous trees bare ' . self::leafOffText() . ', still blocking ' . rtrim(rtrim(number_format(Presales::num('production_bare_branch_pct'), 1), '0'), '.') . '% of direct sun' : '') . '.';
	}

	/** The settings bin/shade.py applies to deciduous trees: bare-branch share and leaf-off months. */
	public static function shadeSettings(): array
	{
		return ['model' => self::SHADE_MODEL, 'bare' => max(0.0, min(100.0, Presales::num('production_bare_branch_pct'))) / 100, 'leaf_off' => self::leafOff()];
	}

	/**
	 * Each array's yearly share of sunlight lost to the layout's trees (percent, by array key), from
	 * SAM's weather year at the site; arrays come back null without trees. Returns ['ok', 'pct' =>
	 * [key => float|null], 'error'].
	 */
	public static function treeShading(array $layout, float $lat, float $lon): array
	{
		$geo = self::shadeGeometry($layout);
		if (!$geo) {
			return ['ok' => true, 'pct' => array_fill_keys(array_column($layout['arrays'], 'key'), null)];
		}
		if (!Sam::installed() || !SolarResource::configured()) {
			return ['ok' => false, 'error' => 'SAM or the weather data is not set up on this server.'];
		}
		$file = SolarResource::forPoint($lat, $lon);
		if (!$file['ok']) {
			return ['ok' => false, 'error' => 'Weather: ' . $file['error']];
		}
		$keys = array_keys($geo['arrays']);
		$reply = Sam::call(['action' => 'shade', 'weather_file' => $file['path'], 'count' => count($keys),
			'shade' => ['trees' => $geo['trees'], 'arrays' => array_values($geo['arrays'])] + self::shadeSettings()], 120);
		if (!$reply['ok']) {
			return ['ok' => false, 'error' => (string) ($reply['error'] ?? 'SAM failed.')];
		}
		$pct = [];
		foreach ($keys as $i => $k) {
			$pct[$k] = isset($reply['arrays'][$i]['annual']) ? round((float) $reply['arrays'][$i]['annual'], 1) : null;
		}
		return ['ok' => true, 'pct' => $pct];
	}

	/** The four corners of every panel, in map meters: [array index => list of 4 [x, y]]. */
	public static function outlines(array $layout): array
	{
		$out = [];
		foreach ($layout['arrays'] as $i => $a) {
			$g = self::grid($layout, $a);
			foreach ($a['cells'] as [$r, $c]) {
				$x0 = $c * $g['su'];
				$y0 = $r * $g['sv'];
				$out[$i][] = [self::toMap($a, $x0, $y0), self::toMap($a, $x0 + $g['u'], $y0), self::toMap($a, $x0 + $g['u'], $y0 + $g['v']), self::toMap($a, $x0, $y0 + $g['v'])];
			}
		}
		return $out;
	}

	/**
	 * An array's perimeter in meters, as a tape measure around its panels would read: the gaps
	 * between neighboring panels count, up-slope lengths are true (not shortened), and holes left by
	 * removed panels inside it don't add to it. (layout.js has the same.)
	 */
	public static function perimeter(array $layout, array $a): float
	{
		$m = self::moduleOf($layout, $a);
		[$u, $v] = ($a['orient'] ?? '') === 'landscape' ? [$m['length'], $m['width']] : [$m['width'], $m['length']];
		$su = $u + $layout['gap']['panel'];
		$sv = $v + $layout['gap']['row'];
		$has = [];
		foreach ($a['cells'] as [$r, $c]) {
			$has[$r . ',' . $c] = true;
		}
		$on = static fn (int $r, int $c): bool => isset($has[$r . ',' . $c]);
		$rects = [];
		foreach ($a['cells'] as [$r, $c]) {
			$rects[] = [$c * $su, $c * $su + $u, $r * $sv, $r * $sv + $v];
			if ($on($r, $c + 1)) {
				$rects[] = [$c * $su + $u, ($c + 1) * $su, $r * $sv, $r * $sv + $v];
			}
			if ($on($r + 1, $c)) {
				$rects[] = [$c * $su, $c * $su + $u, $r * $sv + $v, ($r + 1) * $sv];
			}
			if ($on($r, $c + 1) && $on($r + 1, $c) && $on($r + 1, $c + 1)) {
				$rects[] = [$c * $su + $u, ($c + 1) * $su, $r * $sv + $v, ($r + 1) * $sv];
			}
		}
		if (!$rects) {
			return 0.0;
		}
		$key = static fn (float $x): string => sprintf('%.6F', $x);
		$axis = static function (array $vals) use ($key): array {
			$u = [];
			foreach ($vals as $x) {
				$u[$key($x)] = (float) $key($x);
			}
			sort($u);
			return array_values($u);
		};
		$xs = $axis(array_merge(array_column($rects, 0), array_column($rects, 1)));
		$ys = $axis(array_merge(array_column($rects, 2), array_column($rects, 3)));
		$xi = array_flip(array_map($key, $xs));
		$yi = array_flip(array_map($key, $ys));
		$w = count($xs) + 1;
		$h = count($ys) + 1;
		$fill = array_fill(0, $w * $h, false);
		foreach ($rects as [$x1, $x2, $y1, $y2]) {
			for ($i = $xi[$key($x1)] + 1; $i < $xi[$key($x2)] + 1; $i++) {
				for ($j = $yi[$key($y1)] + 1; $j < $yi[$key($y2)] + 1; $j++) {
					$fill[$j * $w + $i] = true;
				}
			}
		}
		$out = array_fill(0, $w * $h, false);
		$out[0] = true;
		$stack = [0];
		while ($stack) {
			$k = array_pop($stack);
			$i = $k % $w;
			$j = intdiv($k, $w);
			foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$di, $dj]) {
				$ni = $i + $di;
				$nj = $j + $dj;
				$nk = $nj * $w + $ni;
				if ($ni >= 0 && $nj >= 0 && $ni < $w && $nj < $h && !$out[$nk] && !$fill[$nk]) {
					$out[$nk] = true;
					$stack[] = $nk;
				}
			}
		}
		$cw = static fn (int $i): float => $i <= 0 || $i >= $w - 1 ? 0.0 : $xs[$i] - $xs[$i - 1];
		$ch = static fn (int $j): float => $j <= 0 || $j >= $h - 1 ? 0.0 : $ys[$j] - $ys[$j - 1];
		$len = 0.0;
		for ($j = 0; $j < $h; $j++) {
			for ($i = 0; $i < $w; $i++) {
				if (!$fill[$j * $w + $i]) {
					continue;
				}
				$len += ($i + 1 < $w && $out[$j * $w + $i + 1] ? $ch($j) : 0) + ($i > 0 && $out[$j * $w + $i - 1] ? $ch($j) : 0)
					+ ($j + 1 < $h && $out[($j + 1) * $w + $i] ? $cw($i) : 0) + ($j > 0 && $out[($j - 1) * $w + $i] ? $cw($i) : 0);
			}
		}
		return $len;
	}

	/**
	 * Panel area and perimeter of each build sheet array (by index) and their totals, in square
	 * meters and meters. Area is the panels' own surface (count x module length x width, true size
	 * on a slope); drawn arrays use their module, typed ones the first module. Perimeter needs the
	 * drawing, so typed arrays have none.
	 *
	 * @return array{rows: array<int, array{area: ?float, perimeter: ?float}>, area: ?float, perimeter: ?float}
	 */
	public static function arrayStats(?array $layout, array $arrays, array $lines): array
	{
		$drawn = [];
		foreach ($layout['arrays'] ?? [] as $la) {
			$drawn[$la['key']] = $la;
		}
		$first = self::module($lines);
		$byKey = array_column(self::modules($lines), null, 'key');
		$rows = [];
		foreach (array_values($arrays) as $i => $a) {
			$la = $drawn[$a['layout_key'] ?? ''] ?? null;
			if ($la) {
				$m = self::moduleOf($layout, $la);
				$rows[$i] = ['area' => $m['length'] && $m['width'] ? count($la['cells']) * $m['length'] * $m['width'] : null,
					'perimeter' => self::perimeter($layout, $la)];
			} else {
				// A typed array's own panel when it names one (sheets with more than one), else the first
				$m = $byKey[(string) ($a['module_key'] ?? '')] ?? $first;
				$rows[$i] = ['area' => $m && $m['length'] && $m['width'] ? (int) ($a['panels'] ?? 0) * $m['length'] * $m['width'] : null,
					'perimeter' => null];
			}
		}
		$sum = static function (string $k) use ($rows): ?float {
			$v = array_column($rows, $k);
			return $v && !in_array(null, $v, true) ? (float) array_sum($v) : null;
		};
		return ['rows' => $rows, 'area' => $sum('area'), 'perimeter' => $sum('perimeter')];
	}

	/** Square feet, whole. */
	public static function sqft(float $m2): string
	{
		return number_format($m2 * 10.7639104) . ' sq ft';
	}

	/** Feet and inches, rounded down to the inch, like the layout page's measurements ("0' 7"" reads 7"). */
	public static function feetDown(float $m): string
	{
		$in = (int) floor($m / 0.0254 + 1e-6);
		return $in >= 12 ? intdiv($in, 12) . "' " . ($in % 12) . '"' : $in . '"';
	}

	/**
	 * A measurement's length in meters along the roof, as layout.js trueLength() reads it: the
	 * saved slope (pitch and the direction it faces) stretches the part of the line running up it.
	 * A typed pitch slopes up the line itself.
	 */
	public static function measureLength(array $m): float
	{
		$dx = (float) $m['x2'] - (float) $m['x1'];
		$dy = (float) $m['y2'] - (float) $m['y1'];
		$src = (string) ($m['src'] ?? 'flat');
		$pitch = $src === 'flat' ? 0.0 : (float) ($m['pitch'] ?? 0);
		if ($pitch <= 0) {
			return hypot($dx, $dy);
		}
		$t = $src === 'typed' ? atan2(-$dx, $dy) : deg2rad((float) ($m['az'] ?? 0));
		$across = $dx * cos($t) + $dy * sin($t);
		$up = -$dx * sin($t) + $dy * cos($t);
		return hypot($across, $up / cos(deg2rad($pitch)));
	}

	/**
	 * Measurements ticked "Show on proposal".
	 *
	 * @return list<array{0:float, 1:float, 2:float, 3:float, 4:string}>  x1, y1, x2, y2 in map meters, label
	 */
	public static function shownMeasures(array $layout): array
	{
		$out = [];
		foreach ((array) ($layout['measures'] ?? []) as $m) {
			if (is_array($m) && !empty($m['show']) && isset($m['x1'], $m['y1'], $m['x2'], $m['y2'])) {
				$out[] = [(float) $m['x1'], (float) $m['y1'], (float) $m['x2'], (float) $m['y2'], self::feetDown(self::measureLength($m))];
			}
		}
		return $out;
	}

	/** Feet and inches, rounded up to the inch (material lengths). */
	public static function feetUp(float $m): string
	{
		$in = (int) ceil($m / 0.0254 - 1e-6);
		return intdiv($in, 12) . "' " . ($in % 12) . '"';
	}

	/**
	 * A tracker's sweep: the circle its panel table can reach as it turns, centered on the table
	 * and out to its farthest panel corner. [x, y, radius] in map meters.
	 *
	 * @return list<array{0:float, 1:float, 2:float}>
	 */
	public static function sweeps(array $layout): array
	{
		$out = [];
		foreach (self::outlines($layout) as $i => $panels) {
			if (($layout['arrays'][$i]['mount'] ?? '') !== 'tracker') {
				continue;
			}
			$pts = array_merge(...$panels);
			$cx = (min(array_column($pts, 0)) + max(array_column($pts, 0))) / 2;
			$cy = (min(array_column($pts, 1)) + max(array_column($pts, 1))) / 2;
			$r = 0.0;
			foreach ($pts as [$x, $y]) {
				$r = max($r, hypot($x - $cx, $y - $cy));
			}
			$out[] = [$cx, $cy, $r];
		}
		return $out;
	}

	/**
	 * Bring the build sheet in line with the layout, which is the master once it has panels: drawn
	 * arrays (name, mount, direction, tilt, panels, roof material and shading) are updated, added and
	 * removed, typed arrays are removed, and module lines with a typed quantity get the count drawn
	 * with that module. Returns what changed, for the log.
	 *
	 * @return list<string>
	 */
	public static function syncArrays(array $d, array $layout): array
	{
		$id = (int) $d['id'];
		$have = [];
		foreach (Db::all('SELECT * FROM presales_design_arrays WHERE design_id = ? AND layout_key IS NOT NULL', [$id]) as $r) {
			$have[$r['layout_key']] = $r;
		}
		$changes = [];
		$sort = (int) Db::value('SELECT COALESCE(MAX(sort_order), 0) FROM presales_design_arrays WHERE design_id = ?', [$id]);
		$seen = [];
		foreach ($layout['arrays'] as $a) {
			$seen[$a['key']] = true;
			$fixed = $a['mount'] !== 'tracker';  // trackers have no fixed tilt or azimuth
			$row = ['name' => $a['name'], 'mount' => $a['mount'], 'azimuth' => $fixed ? ((int) round($a['az'])) % 360 : null,
				'tilt' => $fixed ? round((float) $a['pitch'], 1) : null, 'panels' => count($a['cells']),
				'material' => $a['mount'] === 'roof' ? ($a['material'] ?? null) : null, 'shading_pct' => $a['shade'] ?? null, 'shading_note' => $a['shade_note'] ?? null,
				'tree_shading_pct' => $a['tree'] ?? null, 'module_key' => ($a['mod'] ?? '') !== '' ? (string) $a['mod'] : null];
			$old = $have[$a['key']] ?? null;
			if (!$old) {
				Db::insert('presales_design_arrays', $row + ['design_id' => $id, 'layout_key' => $a['key'], 'sort_order' => ++$sort]);
				$changes[] = 'added ' . $a['name'] . ' (' . $row['panels'] . ' panels)';
				continue;
			}
			$diff = [];
			if ((string) $old['name'] !== $row['name']) {
				$diff[] = 'renamed from ' . $old['name'];
			}
			if ((int) $old['panels'] !== $row['panels']) {
				$diff[] = (int) $old['panels'] . ' to ' . $row['panels'] . ' panels';
			}
			if (($old['module_key'] ?? null) !== null && $old['module_key'] !== $row['module_key']) {
				$diff[] = 'panel changed';
			}
			$oldAz = $old['azimuth'] === null ? null : (int) $old['azimuth'];
			$tiltMoved = ($old['tilt'] === null) !== ($row['tilt'] === null) || abs((float) $old['tilt'] - (float) $row['tilt']) > 0.05;
			if ($oldAz !== $row['azimuth'] || $tiltMoved || $old['mount'] !== $row['mount']) {
				$diff[] = 'tilt or direction changed';
			}
			if ((string) $old['shading_pct'] !== (string) $row['shading_pct'] && !($old['shading_pct'] !== null && $row['shading_pct'] !== null && abs((float) $old['shading_pct'] - $row['shading_pct']) < 0.05)) {
				$diff[] = 'shading ' . ($old['shading_pct'] === null ? 'none' : (float) $old['shading_pct'] . '%') . ' to ' . ($row['shading_pct'] === null ? 'none' : $row['shading_pct'] . '%');
			}
			$oldTree = $old['tree_shading_pct'] ?? null;
			// A first calculation that finds no shade ("none" to 0%) is saved without a mention
			$treeZero = abs((float) $oldTree) < 0.05 && abs((float) $row['tree_shading_pct']) < 0.05;
			$treeMoved = ($oldTree === null) !== ($row['tree_shading_pct'] === null) || abs((float) $oldTree - (float) $row['tree_shading_pct']) >= 0.05;
			if ($treeMoved && !$treeZero) {
				$diff[] = 'tree shading ' . ($oldTree === null ? 'none' : (float) $oldTree . '%') . ' to ' . ($row['tree_shading_pct'] === null ? 'none' : $row['tree_shading_pct'] . '%');
			}
			$quiet = (string) $old['material'] !== (string) $row['material'] || (string) $old['shading_note'] !== (string) $row['shading_note']
				|| ($treeMoved && $treeZero) || (($old['module_key'] ?? null) === null && $row['module_key'] !== null);
			if ($diff || $quiet) {
				Db::update('presales_design_arrays', (int) $old['id'], $row);
			}
			if ($diff) {
				$changes[] = $a['name'] . ' ' . implode(', ', $diff);
			}
		}
		foreach ($have as $key => $old) {
			if (!isset($seen[$key])) {
				Db::run('DELETE FROM presales_design_arrays WHERE id = ?', [(int) $old['id']]);
				$changes[] = 'removed ' . $old['name'];
			}
		}
		if (self::panels($layout)) {
			// The drawing is the master: typed arrays go, and module quantities follow it
			foreach (Db::all('SELECT id, name FROM presales_design_arrays WHERE design_id = ? AND layout_key IS NULL', [$id]) as $t) {
				Db::run('DELETE FROM presales_design_arrays WHERE id = ?', [(int) $t['id']]);
				$changes[] = 'removed typed array ' . ($t['name'] ?: '(no name)');
			}
			$lines = Db::all('SELECT * FROM presales_design_lines WHERE design_id = ? ORDER BY sort_order, id', [$id]);
			foreach (self::applyCounts($layout, $lines) as $i => $l) {
				if ($l['category'] === 'modules' && (float) $l['qty'] !== (float) $lines[$i]['qty']) {
					Db::update('presales_design_lines', (int) $l['id'], ['qty' => $l['qty']]);
					$changes[] = $l['name'] . ' ' . (int) round((float) $lines[$i]['qty']) . ' to ' . (int) $l['qty'];
				}
			}
		}
		return $changes;
	}

	/** Meters per pixel of a zoom level's tiles at a latitude. */
	public static function resolution(int $z, float $lat): float
	{
		return self::EARTH * cos(deg2rad($lat)) / (2 ** $z);
	}

	/** Web Mercator pixel position of a point at a zoom level. */
	public static function world(float $lat, float $lon, int $z): array
	{
		$n = 256 * (2 ** $z);
		$s = sin(deg2rad(max(-85.05, min(85.05, $lat))));
		return [($lon + 180) / 360 * $n, (0.5 - log((1 + $s) / (1 - $s)) / (4 * M_PI)) * $n];
	}

	/** Map meters back to latitude and longitude. */
	public static function latLon(array $origin, float $x, float $y): array
	{
		$z = 20;
		[$wx0, $wy0] = self::world($origin['lat'], $origin['lon'], $z);
		$k = self::resolution($z, $origin['lat']);
		$n = 256 * (2 ** $z);
		$wx = $wx0 + $x / $k;
		$wy = $wy0 + $y / $k;
		return [rad2deg(atan(sinh(M_PI * (1 - 2 * $wy / $n)))), $wx / $n * 360 - 180];
	}

	/**
	 * The proposal view saved on the layout page: the center and width (map meters) of what the
	 * proposal's aerial shows. Null means automatic framing on the arrays. Throws when it can't be read.
	 *
	 * @return array{cx:float, cy:float, w:float}|null
	 */
	public static function pviewFrom(mixed $v): ?array
	{
		if ($v === null || $v === '' || $v === false) {
			return null;
		}
		$ok = static fn (mixed $n, float $lo, float $hi): bool => (is_int($n) || is_float($n) || (is_string($n) && is_numeric($n))) && is_finite((float) $n) && (float) $n >= $lo && (float) $n <= $hi;
		if (!is_array($v) || !$ok($v['cx'] ?? null, -5000, 5000) || !$ok($v['cy'] ?? null, -5000, 5000) || !$ok($v['w'] ?? null, 5, 2000)) {
			throw new \InvalidArgumentException('The proposal view could not be read (it can show 5 m to 2 km across).');
		}
		return ['cx' => round((float) $v['cx'], 3), 'cy' => round((float) $v['cy'], 3), 'w' => round((float) $v['w'], 3)];
	}

	/**
	 * The box the proposal's aerial shows, in map meters [x, y, width, height]: the saved proposal
	 * view, else the arrays (tracker sweep circles and measurements shown on the proposal too) with
	 * a margin, widened to the aspect.
	 * Null when there are no panels. (layout.js has the same automatic framing.)
	 */
	public static function proposalBox(array $layout, float $aspect = self::PROPOSAL_ASPECT): ?array
	{
		$outlines = self::outlines($layout);
		if (!$outlines) {
			return null;
		}
		$pv = $layout['pview'] ?? null;
		if (is_array($pv) && isset($pv['cx'], $pv['cy'], $pv['w'])) {
			$w = (float) $pv['w'];
			$h = $w / $aspect;
			return [(float) $pv['cx'] - $w / 2, (float) $pv['cy'] - $h / 2, $w, $h];
		}
		$xs = $ys = [];
		foreach ($outlines as $panels) {
			foreach ($panels as $p) {
				foreach ($p as [$x, $y]) {
					$xs[] = $x;
					$ys[] = $y;
				}
			}
		}
		foreach (self::sweeps($layout) as [$cx, $cy, $r]) {
			array_push($xs, $cx - $r, $cx + $r);
			array_push($ys, $cy - $r, $cy + $r);
		}
		foreach (self::shownMeasures($layout) as [$x1, $y1, $x2, $y2]) {
			array_push($xs, $x1, $x2);
			array_push($ys, $y1, $y2);
		}
		$pad = max(4.0, 0.15 * max(max($xs) - min($xs), max($ys) - min($ys)));
		$x0 = min($xs) - $pad;
		$y0 = min($ys) - $pad;
		$w = max($xs) - min($xs) + 2 * $pad;
		$h = max($ys) - min($ys) + 2 * $pad;
		if ($w / $h < $aspect) {
			$x0 -= ($h * $aspect - $w) / 2;
			$w = $h * $aspect;
		} else {
			$y0 -= ($w / $aspect - $h) / 2;
			$h = $w / $aspect;
		}
		return [$x0, $y0, $w, $h];
	}

	/** Panels that fall outside the saved proposal view (0 with automatic framing). */
	public static function panelsOutsideView(array $layout): int
	{
		$box = !empty($layout['pview']) ? self::proposalBox($layout) : null;
		if (!$box) {
			return 0;
		}
		[$x0, $y0, $w, $h] = $box;
		$n = 0;
		foreach (self::outlines($layout) as $panels) {
			foreach ($panels as $p) {
				foreach ($p as [$x, $y]) {
					if ($x < $x0 || $x > $x0 + $w || $y < $y0 || $y > $y0 + $h) {
						$n++;
						break;
					}
				}
			}
		}
		return $n;
	}

	/** Measurements shown on the proposal with an end outside the saved proposal view (0 with automatic framing). */
	public static function measuresOutsideView(array $layout): int
	{
		$box = !empty($layout['pview']) ? self::proposalBox($layout) : null;
		if (!$box) {
			return 0;
		}
		[$x0, $y0, $w, $h] = $box;
		$out = static fn (float $x, float $y): bool => $x < $x0 || $x > $x0 + $w || $y < $y0 || $y > $y0 + $h;
		return count(array_filter(self::shownMeasures($layout), static fn ($m) => $out($m[0], $m[1]) || $out($m[2], $m[3])));
	}

	/**
	 * The proposal's aerial: drawing() on Google's satellite tiles (fetched now, never stored), with
	 * Google's attribution and whether trackers (sweep circles) are on it. Null when nothing is drawn.
	 */
	public static function aerial(array $layout): ?array
	{
		$drawing = self::drawing($layout, self::PROPOSAL_ASPECT, static function (int $z, int $x, int $y): ?array {
			$t = GoogleMaps::tile($z, $x, $y);
			return $t['ok'] ? [$t['bytes'], $t['type']] : null;
		});
		if (!$drawing) {
			return null;
		}
		if (GoogleMaps::configured()) {
			[$bx, $by, $bw, $bh] = $drawing['box'];
			[$n, $w] = self::latLon($layout['origin'], $bx, $by);
			[$s, $e] = self::latLon($layout['origin'], $bx + $bw, $by + $bh);
			$vp = GoogleMaps::tileViewport($drawing['zoom'], $n, $s, $e, $w);
			$drawing['attribution'] = (string) ($vp['copyright'] ?? '');   // the Google Maps logo is on the drawing
		}
		$drawing['trackers'] = (bool) self::sweeps($layout);
		return $drawing;
	}

	/**
	 * The layout for the proposal: satellite tiles under the panels, framed by proposalBox(), as an SVG
	 * (images inline, so the PDF needs nothing else). $tile fetches one tile's bytes and type, or
	 * returns null (then the photo is left gray). Returns the SVG and the tile zoom it used.
	 *
	 * @param callable(int,int,int):?array{0:string,1:string} $tile  bytes, content type
	 * @return array{svg:string, zoom:int, box:array}|null  null when there are no panels; box is x, y, width, height in map meters
	 */
	public static function drawing(array $layout, float $aspect, callable $tile, int $pixelsAcross = 1400): ?array
	{
		$box = self::proposalBox($layout, $aspect);
		if (!$box) {
			return null;
		}
		[$x0, $y0, $w, $h] = $box;
		$outlines = self::outlines($layout);
		$sweeps = self::sweeps($layout);
		$lat = $layout['origin']['lat'];
		$z = (int) floor(log(self::EARTH * cos(deg2rad($lat)) / ($w / $pixelsAcross), 2));
		$z = max(15, min((int) ($layout['maxz'] ?? 21), 21, $z));
		$k = self::resolution($z, $lat);
		[$wx0, $wy0] = self::world($lat, $layout['origin']['lon'], $z);
		$tx1 = (int) floor(($wx0 + $x0 / $k) / 256);
		$tx2 = (int) floor(($wx0 + ($x0 + $w) / $k) / 256);
		$ty1 = (int) floor(($wy0 + $y0 / $k) / 256);
		$ty2 = (int) floor(($wy0 + ($y0 + $h) / $k) / 256);
		$f = static fn (float $v): string => rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" class="layout-drawing" viewBox="' . $f($x0) . ' ' . $f($y0) . ' ' . $f($w) . ' ' . $f($h) . '" preserveAspectRatio="xMidYMid slice" role="img" aria-label="Panel layout on the satellite view">';
		$svg .= '<rect x="' . $f($x0) . '" y="' . $f($y0) . '" width="' . $f($w) . '" height="' . $f($h) . '" fill="#cfd6d2"/>';
		if (($tx2 - $tx1 + 1) * ($ty2 - $ty1 + 1) <= 48) {
			for ($tx = $tx1; $tx <= $tx2; $tx++) {
				for ($ty = $ty1; $ty <= $ty2; $ty++) {
					$img = $tile($z, $tx, $ty);
					if (!$img) {
						continue;
					}
					// A hair of overlap hides seams between tiles
					$svg .= '<image x="' . $f(($tx * 256 - $wx0) * $k) . '" y="' . $f(($ty * 256 - $wy0) * $k) . '" width="' . $f(256 * $k + 0.02) . '" height="' . $f(256 * $k + 0.02)
						. '" preserveAspectRatio="none" href="data:' . e($img[1]) . ';base64,' . base64_encode($img[0]) . '"/>';
				}
			}
		}
		$stroke = $f(max(0.03, $w / 900));
		foreach ($outlines as $panels) {
			foreach ($panels as $p) {
				$svg .= '<polygon points="' . implode(' ', array_map(static fn ($pt) => $f($pt[0]) . ',' . $f($pt[1]), $p)) . '" fill="#14243a" fill-opacity="0.92" stroke="#dfe7ee" stroke-width="' . $stroke . '"/>';
			}
		}
		foreach ($sweeps as [$cx, $cy, $r]) {
			$svg .= '<circle cx="' . $f($cx) . '" cy="' . $f($cy) . '" r="' . $f($r) . '" fill="none" stroke="#d62d20" stroke-width="' . $f(max(0.06, $w / 500)) . '" stroke-dasharray="' . $f(max(0.3, $w / 120)) . ' ' . $f(max(0.2, $w / 200)) . '"/>';
		}
		$u = $w / 100;
		// Measurements ticked "Show on proposal": a yellow line with a dark edge, end ticks, and the
		// length in a white box at the middle (rounded down to the inch, as on the layout page)
		$fs = 1.2 * $u;   // about 6 pt on the printed frame, smaller than the scale bar's text
		foreach (self::shownMeasures($layout) as [$x1, $y1, $x2, $y2, $label]) {
			$len = hypot($x2 - $x1, $y2 - $y1);
			if ($len < 0.01) {
				continue;
			}
			[$nx, $ny] = [-($y2 - $y1) / $len * 0.9 * $u, ($x2 - $x1) / $len * 0.9 * $u];   // tick half-length, across the line
			$path = 'M' . $f($x1) . ' ' . $f($y1) . ' L' . $f($x2) . ' ' . $f($y2)
				. ' M' . $f($x1 + $nx) . ' ' . $f($y1 + $ny) . ' L' . $f($x1 - $nx) . ' ' . $f($y1 - $ny)
				. ' M' . $f($x2 + $nx) . ' ' . $f($y2 + $ny) . ' L' . $f($x2 - $nx) . ' ' . $f($y2 - $ny);
			$svg .= '<g><path d="' . $path . '" fill="none" stroke="#1c2830" stroke-width="' . $f(0.5 * $u) . '" stroke-linecap="round"/>'
				. '<path d="' . $path . '" fill="none" stroke="#ffd400" stroke-width="' . $f(0.22 * $u) . '" stroke-linecap="round"/>';
			$mx = ($x1 + $x2) / 2;
			$my = ($y1 + $y2) / 2;
			$bw = mb_strlen($label) * 0.56 * $fs + 0.8 * $u;
			$svg .= '<rect x="' . $f($mx - $bw / 2) . '" y="' . $f($my - 1.0 * $u) . '" width="' . $f($bw) . '" height="' . $f(1.9 * $u) . '" rx="' . $f(0.4 * $u)
				. '" fill="#ffffff" fill-opacity="0.9" stroke="#1c2830" stroke-width="' . $f(0.08 * $u) . '"/>'
				. '<text x="' . $f($mx) . '" y="' . $f($my + 0.42 * $u) . '" font-size="' . $f($fs) . '" font-family="Liberation Sans, Arial, sans-serif" font-weight="bold" text-anchor="middle" fill="#1c2830">' . e($label) . '</text></g>';
		}
		// North arrow and a scale bar, sized to the frame
		$nx = $x0 + $w - 4 * $u;
		$ny = $y0 + 3 * $u;
		$svg .= '<g><circle cx="' . $f($nx) . '" cy="' . $f($ny + 2.2 * $u) . '" r="' . $f(2.6 * $u) . '" fill="#ffffff" fill-opacity="0.85"/>'
			. '<path d="M' . $f($nx) . ' ' . $f($ny) . ' L' . $f($nx + 1.2 * $u) . ' ' . $f($ny + 3.4 * $u) . ' L' . $f($nx) . ' ' . $f($ny + 2.6 * $u) . ' L' . $f($nx - 1.2 * $u) . ' ' . $f($ny + 3.4 * $u) . ' Z" fill="#025586"/>'
			. '<text x="' . $f($nx) . '" y="' . $f($ny + 4.6 * $u) . '" font-size="' . $f(1.7 * $u) . '" font-family="Liberation Sans, Arial, sans-serif" font-weight="bold" text-anchor="middle" fill="#025586">N</text></g>';
		$feet = [10, 20, 25, 50, 100, 200, 250, 500];
		$ft = $feet[0];
		foreach ($feet as $c) {
			if ($c * 0.3048 <= $w * 0.18) {
				$ft = $c;
			}
		}
		$len = $ft * 0.3048;
		$sx = $x0 + $w - 3 * $u - $len;   // scale bar bottom right; Google's logo bottom left
		$sy = $y0 + $h - 3 * $u;
		$svg .= '<g><rect x="' . $f($sx - $u) . '" y="' . $f($sy - 3.2 * $u) . '" width="' . $f($len + 2 * $u) . '" height="' . $f(4.4 * $u) . '" rx="' . $f(0.6 * $u) . '" fill="#ffffff" fill-opacity="0.85"/>'
			. '<rect x="' . $f($sx) . '" y="' . $f($sy) . '" width="' . $f($len) . '" height="' . $f(0.5 * $u) . '" fill="#1c2830"/>'
			. '<text x="' . $f($sx + $len / 2) . '" y="' . $f($sy - 0.9 * $u) . '" font-size="' . $f(1.6 * $u) . '" font-family="Liberation Sans, Arial, sans-serif" text-anchor="middle" fill="#1c2830">' . $ft . ' ft</text></g>';
		// Google Maps logo (required attribution): 18 px tall on the printed frame, 10 px clear of the edges
		$logo = APP_ROOT . '/public/assets/img/google-maps-logo-4x.png';
		if (is_file($logo)) {
			$px = $w / (7.3 * 96);
			$lh = 18 * $px;
			$svg .= '<image x="' . $f($x0 + 10 * $px) . '" y="' . $f($y0 + $h - 6 * $px - $lh) . '" width="' . $f($lh * 105 / 22) . '" height="' . $f($lh)
				. '" href="data:image/png;base64,' . base64_encode((string) file_get_contents($logo)) . '"><title>Google Maps</title></image>';
		}
		$svg .= '</svg>';
		return ['svg' => $svg, 'zoom' => $z, 'box' => [$x0, $y0, $w, $h]];
	}
}
