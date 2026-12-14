<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Activity;
use App\Auth;
use App\Db;
use App\Designs;
use App\Geo;
use App\GoogleMaps;
use App\Layout;
use App\Presales;
use App\SoldProject;
use App\Projects;
use App\View;

/**
 * The site layout page (panels drawn on the satellite view) and what it calls: save, Google's roof
 * faces, satellite tiles and their attribution. Tiles and roof data come through the server so the
 * Google key stays here and the Content Security Policy stays as it is.
 */
final class LayoutController
{
	public function show(int $id, int $designId): void
	{
		[$o, $d] = $this->find($id, $designId);
		$lines = Designs::lines($designId);
		$module = Layout::module($lines);
		$layout = Layout::decode($d['layout_json']);
		$failed = Layout::decode($_SESSION['layout_failed'][$designId] ?? null);
		unset($_SESSION['layout_failed'][$designId]);
		if ($failed && isset($failed['origin']['lat'], $failed['origin']['lon'])) {
			$layout = $failed;   // shown as unsaved changes
		}
		$origin = $layout['origin'] ?? null;
		$originNote = '';
		if (!$origin && $o['site_lat'] !== null && $o['site_lon'] !== null) {
			$origin = ['lat' => (float) $o['site_lat'], 'lon' => (float) $o['site_lon']];
		}
		if (!$origin && GoogleMaps::configured()) {
			$address = Geo::address($o['site_street'], $o['site_city'], $o['site_state'], $o['site_zip']);
			$g = $address !== '' ? GoogleMaps::geocode($address) : ['ok' => false];
			if ($g['ok']) {
				$origin = ['lat' => $g['lat'], 'lon' => $g['lon']];
				$originNote = 'Started from the site address, since the opportunity has no map point.';
			}
		}
		$base = '/presales/' . $id . '/designs/' . $designId;
		$config = [
			'origin' => $origin,
			'module' => $module,
			'modules' => Layout::modules($lines),
			'materials' => Projects::ROOF_MATERIALS,
			'autoRoof' => GoogleMaps::configured() && empty($layout['roof']),
			'gap' => ['panel' => Presales::num('layout_gap_in') * 0.0254, 'row' => Presales::num('layout_row_gap_in') * 0.0254],
			'layout' => $layout,
			'unsaved' => (bool) $failed,
			'tiles' => '/presales/layout-tiles/',
			'viewport' => '/presales/layout-viewport',
			'roof' => $base . '/layout/roof',
			'pviewUrl' => $base . '/layout/view',
			'yieldUrl' => $base . '/layout/yield',
			'aspect' => Layout::PROPOSAL_ASPECT,
			// Trees: the system losses' size, bare-branch shade, default array heights (meters), leaf-off months
			'shade' => ['other' => Presales::num('production_other_loss'), 'bare' => Presales::num('production_bare_branch_pct'),
				'heights' => Layout::DEFAULT_HEIGHT, 'leafOff' => Layout::leafOff(), 'leafText' => Layout::leafOffText()],
			'placeholder' => !GoogleMaps::configured(),
			'locked' => SoldProject::locked($o, $d),
		];
		View::render('presales/layout', [
			'title' => 'Site layout - ' . $d['name'], 'wide' => true,
			'locked' => $config['locked'],
			'o' => $o, 'd' => $d, 'base' => $base, 'config' => $config, 'module' => $module, 'origin' => $origin, 'originNote' => $originNote,
			'who' => $d['layout_by'] ? Db::value('SELECT name FROM users WHERE id = ?', [(int) $d['layout_by']]) : null,
			// Opened from the project page (?from=project): the back link returns there
			'backProject' => ($_GET['from'] ?? '') === 'project' && $o['project_id']
				? Db::one('SELECT id, project_number, name FROM projects WHERE id = ?', [(int) $o['project_id']]) : null,
		], 'layout');
	}

	/**
	 * Each array's tree shading onto the layout (arrays' "tree", percent), calculated with SAM's
	 * weather year when the trees, the arrays or the bare-branch setting changed since the last
	 * save, else carried over. Returns a problem to show, or null.
	 */
	private static function treeShading(array $o, array &$layout, ?array $before): ?string
	{
		$geo = Layout::shadeGeometry($layout);
		if (!$geo) {
			unset($layout['tree_calc']);
			return null;
		}
		$lat = $o['site_lat'] !== null ? (float) $o['site_lat'] : (float) $layout['origin']['lat'];
		$lon = $o['site_lon'] !== null ? (float) $o['site_lon'] : (float) $layout['origin']['lon'];
		$key = substr(sha1(json_encode([$geo, Layout::shadeSettings(), round($lat, 4), round($lon, 4)])), 0, 16);
		$old = $before['tree_calc'] ?? null;
		if (is_array($old) && ($old['key'] ?? '') === $key) {
			$pct = (array) $old['pct'];
		} else {
			$r = Layout::treeShading($layout, $lat, $lon);
			if (!$r['ok']) {
				foreach ($layout['arrays'] as &$a) {
					$a['tree'] = null;
				}
				unset($a, $layout['tree_calc']);
				return 'Tree shading could not be calculated: ' . $r['error'];
			}
			$pct = $r['pct'];
		}
		$layout['tree_calc'] = ['key' => $key, 'pct' => $pct, 'at' => now_utc()];
		foreach ($layout['arrays'] as &$a) {
			$a['tree'] = $pct[$a['key']] ?? null;
		}
		unset($a);
		return null;
	}

	public function save(int $id, int $designId): void
	{
		[$o, $d] = $this->find($id, $designId);
		DesignController::refuseLocked($o, $d, '/layout');
		$base = '/presales/' . $id . '/designs/' . $designId;
		try {
			$layout = Layout::fromInput((string) ($_POST['layout'] ?? ''));
		} catch (\InvalidArgumentException $e) {
			// Keep the drawing as it was sent, so a problem doesn't throw away the work
			$_SESSION['layout_failed'][$designId] = mb_substr((string) ($_POST['layout'] ?? ''), 0, 2000000);
			flash('error', $e->getMessage() . ' Nothing was saved yet; fix it and save again.');
			redirect($base . '/layout');
		}
		$before = Layout::decode($d['layout_json']);
		$treeNote = self::treeShading($o, $layout, $before);
		$changes = Db::transaction(static function () use ($d, $layout): array {
			// The sheet as it was, to say why the price moved
			$was = Designs::calc($d, Designs::lines((int) $d['id']), Designs::arrays((int) $d['id']));
			Db::update('presales_designs', (int) $d['id'], ['layout_json' => json_encode($layout), 'layout_at' => now_utc(), 'layout_by' => Auth::id()]);
			$changes = Layout::syncArrays($d, $layout);
			// Price and size follow the new panel count
			$fresh = Designs::find((int) $d['id']);
			$arrays = Designs::arrays((int) $d['id']);
			// The arrays set the install type (a sheet whose layout has no panels keeps the one picked)
			$install = $arrays ? Projects::installValue(array_column($arrays, 'mount')) : $fresh['install_type'];
			$calc = Designs::calc(['install_type' => $install] + $fresh, Designs::lines((int) $d['id']), $arrays);
			Db::update('presales_designs', (int) $d['id'], ['price_total' => $calc['price'], 'dc_watts' => $calc['dc_watts'], 'install_type' => $install,
				'updated_by' => Auth::id(), 'updated_at' => now_utc()]);
			if ((string) $install !== (string) $fresh['install_type']) {
				$changes[] = 'install type ' . Projects::installLabel($fresh['install_type'], 'not set') . ' to ' . Projects::installLabel($install, 'not set');
			}
			$changes = [...$changes, ...Designs::priceChanges((float) $d['price_total'], $was, $calc)];
			Db::update('presales_opportunities', (int) $d['opportunity_id'], ['updated_at' => now_utc()]);
			return $changes;
		});
		$n = Layout::panels($layout);
		$what = $before ? 'saved' : 'drawn';
		Activity::event('presales', $id, 'Site layout for "' . $d['name'] . '" ' . $what . ': ' . $n . ' panels on ' . count($layout['arrays']) . ' '
			. (count($layout['arrays']) === 1 ? 'array' : 'arrays') . ($changes ? '; ' . implode(', ', $changes) : ''));
		flash('success', 'Layout saved: ' . $n . ' panels.' . ($changes ? ' Build sheet updated (' . implode(', ', $changes) . ').' : ''));
		if ($treeNote !== null) {
			flash('error', $treeNote);
		}
		redirect(($_POST['then'] ?? '') === 'sheet' ? $base . '#sec-arrays' : $base . '/layout');
	}

	/**
	 * Save or clear the proposal view (JSON for the layout page). Only the saved layout's proposal
	 * view changes: the drawing, the build sheet and the layout's saved time stay as they are.
	 */
	public function saveView(int $id, int $designId): void
	{
		[$o, $d] = $this->find($id, $designId);
		header('Content-Type: application/json');
		if (SoldProject::locked($o, $d)) {
			echo json_encode(['ok' => false, 'error' => 'This build sheet sold and is locked.']);
			return;
		}
		$layout = Layout::decode($d['layout_json']);
		if (!$layout || !Layout::panels($layout)) {
			echo json_encode(['ok' => false, 'error' => 'Save the layout with its panels first, then set the proposal view.']);
			return;
		}
		$clear = ($_POST['clear'] ?? '') === '1';
		try {
			$pview = $clear ? null : Layout::pviewFrom(json_decode((string) ($_POST['pview'] ?? ''), true));
		} catch (\InvalidArgumentException $e) {
			echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
			return;
		}
		if (!$clear && !$pview) {
			echo json_encode(['ok' => false, 'error' => 'No proposal view was sent.']);
			return;
		}
		if (($layout['pview'] ?? null) != $pview) {
			$layout['pview'] = $pview;
			Db::update('presales_designs', (int) $d['id'], ['layout_json' => json_encode($layout)]);
			Activity::event('presales', $id, 'Proposal view for "' . $d['name'] . '" ' . ($pview ? 'saved' : 'set back to automatic (framed on the arrays)'));
		}
		$out = Layout::panelsOutsideView($layout);
		echo json_encode(['ok' => true, 'pview' => $pview, 'outside' => $out]);
	}

	/** Google's roof faces for the building nearest a point (JSON for the layout page). */
	/** The live rough production estimate's grids and scale (App\YieldEstimate). Can take 20 s the first time at a site. */
	public function yield(int $id, int $designId): void
	{
		[$o, $d] = $this->find($id, $designId);
		session_write_close();   // map tiles keep loading meanwhile
		set_time_limit(300);
		$mounts = array_filter(explode(',', (string) ($_GET['mounts'] ?? 'roof')));
		header('Content-Type: application/json');
		echo json_encode(\App\YieldEstimate::forLayout($o, $d, $mounts));
	}

	public function roof(int $id, int $designId): void
	{
		$this->find($id, $designId);
		session_write_close();
		$lat = (float) ($_GET['lat'] ?? 0);
		$lon = (float) ($_GET['lon'] ?? 0);
		header('Content-Type: application/json');
		if (abs($lat) > 85 || abs($lon) > 180 || ($lat == 0.0 && $lon == 0.0)) {
			echo json_encode(['ok' => false, 'error' => 'No point to look up.']);
			return;
		}
		$r = GoogleMaps::buildingInsights($lat, $lon);
		if (!$r['ok']) {
			echo json_encode(['ok' => false, 'error' => $r['error']]);
			return;
		}
		$b = $r['building'];
		echo json_encode(['ok' => true, 'roof' => [
			'quality' => $b['quality'], 'date' => $b['imagery_date'], 'lat' => $b['center_lat'], 'lon' => $b['center_lon'],
			'segments' => array_values(array_filter(array_map(static fn ($s) => $s['box'] ? ['pitch' => round($s['pitch'], 2),
				'azimuth' => round($s['azimuth'], 2), 'area_m2' => round($s['area_m2'], 1), 'box' => $s['box'], 'hull' => $s['hull']] : null, $b['segments']))),
		]]);
	}

	/** One satellite tile, passed through from Google (or a plain placeholder without a key). */
	public function tile(int $z, int $x, int $y): void
	{
		Presales::requireUse();
		session_write_close();  // tiles load in parallel; don't hold the session lock
		$n = 2 ** min($z, 30);
		if ($z < 1 || $z > 22 || $x < 0 || $y < 0 || $x >= $n || $y >= $n) {
			http_response_code(404);
			return;
		}
		if (!GoogleMaps::configured()) {
			header('Content-Type: image/svg+xml');
			header('Cache-Control: private, max-age=3600');
			echo self::placeholderTile($z, $x, $y);
			return;
		}
		$r = GoogleMaps::tile($z, $x, $y);
		if (!$r['ok']) {
			http_response_code($r['status']);
			header('Content-Type: text/plain; charset=utf-8');
			echo $r['error'];
			return;
		}
		header('Content-Type: ' . $r['type']);
		header('Content-Length: ' . strlen($r['bytes']));
		header('Cache-Control: ' . (preg_match('/^[\w ,=-]+$/', $r['cache']) ? 'private, ' . preg_replace('/\b(public|private),?\s*/', '', $r['cache']) : 'private, max-age=86400'));
		echo $r['bytes'];
	}

	/** Attribution and the deepest imagery zoom for the part of the map in view (JSON). */
	public function viewport(): void
	{
		Presales::requireUse();
		session_write_close();
		header('Content-Type: application/json');
		$z = (int) ($_GET['z'] ?? 0);
		$b = array_map(static fn ($k) => (float) ($_GET[$k] ?? 0), ['n' => 'n', 's' => 's', 'e' => 'e', 'w' => 'w']);
		if (!GoogleMaps::configured()) {
			echo json_encode(['ok' => true, 'copyright' => 'Placeholder map: no Google key on this server', 'max_zoom' => 21]);
			return;
		}
		if ($z < 1 || $z > 22 || $b['n'] <= $b['s'] || abs($b['n']) > 85 || abs($b['s']) > 85) {
			echo json_encode(['ok' => false, 'error' => 'Bad area.']);
			return;
		}
		echo json_encode(GoogleMaps::tileViewport($z, $b['n'], $b['s'], $b['e'], $b['w']));
	}

	/** A gray tile with a grid every 5 m, for working on the page without a Google key. */
	private static function placeholderTile(int $z, int $x, int $y): string
	{
		$shade = ($x + $y) % 2 ? '#d9ded8' : '#d2d8d1';
		return '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="256" viewBox="0 0 256 256"><rect width="256" height="256" fill="' . $shade . '"/>'
			. '<path d="M0 0H256V256" fill="none" stroke="#b6beb4" stroke-width="1"/>'
			. '<text x="8" y="20" font-family="sans-serif" font-size="12" fill="#8a948a">' . $z . '/' . $x . '/' . $y . '</text></svg>';
	}

	private function find(int $oppId, int $id): array
	{
		Presales::requireUse();
		$o = Db::one('SELECT * FROM presales_opportunities WHERE id = ?', [$oppId]);
		$d = $o ? Db::one('SELECT * FROM presales_designs WHERE id = ? AND opportunity_id = ?', [$id, $oppId]) : null;
		if (!$o || !$d || !Presales::canSee($o)) {
			View::render('errors/404', ['title' => 'Not found'], 'layout', 404);
			exit;
		}
		return [$o, $d];
	}
}
