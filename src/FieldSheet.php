<?php
declare(strict_types=1);

namespace App;

/**
 * The printable field service sheet for a ticket: what the crew needs on site (customer, address,
 * phone, system, the problem) and pictures to find it (the build sheet's layout on satellite, an
 * aerial with a pin, Street View, the ticket's own photos from Google Drive). Pictures are fetched
 * when the sheet opens and go into the page as data URIs; nothing is stored, and any picture that
 * can't be had is just left out.
 */
final class FieldSheet
{
	/** Ticket photos offered on the sheet, newest first; the first PRINTED start ticked. */
	private const PHOTOS = 4;
	private const PRINTED = 2;

	/** Everything the sheet shows besides the ticket row itself. */
	public static function data(array $t): array
	{
		$project = $t['project_id'] ? Db::one('SELECT * FROM projects WHERE id = ?', [(int) $t['project_id']]) : null;
		$eq = $project ? Projects::equipment((int) $project['id']) : ['modules' => [], 'inverters' => [], 'batteries' => []];
		$sites = $t['monitor_site_id']
			? Db::all('SELECT vendor, vendor_site_id, name FROM monitor_sites WHERE id = ?', [(int) $t['monitor_site_id']])
			: ($project ? Db::all('SELECT vendor, vendor_site_id, name FROM monitor_sites WHERE project_id = ? AND COALESCE(ignored, 0) = 0 ORDER BY vendor, name', [(int) $project['id']]) : []);
		$customer = $t['customer_id'] ? Db::one('SELECT * FROM organizations WHERE id = ?', [(int) $t['customer_id']]) : null;
		$contacts = $t['customer_id'] ? Db::all("SELECT name, role, phone, email FROM contacts WHERE owner_type = 'organization' AND owner_id = ? AND is_active = 1
			ORDER BY is_primary DESC, name LIMIT 3", [(int) $t['customer_id']]) : [];
		$visit = Db::one('SELECT visit_date, crew, plan FROM service_visits WHERE ticket_id = ? AND confirmed = 0 ORDER BY visit_date, id LIMIT 1', [(int) $t['id']]);
		return [
			'project' => $project,
			'system' => self::system($project, $eq),
			'sites' => $sites,
			'customer' => $customer,
			'contacts' => $contacts,
			'visit' => $visit,
			'pictures' => self::pictures($t, $project),
		];
	}

	/** Size and equipment lines, for example "8.4 kW DC / 7.6 kW AC" and "21 x Example 400 W". */
	private static function system(?array $project, array $eq): array
	{
		$dcW = 0.0;
		$acKw = 0.0;
		$lines = [];
		foreach ($eq['modules'] as $m) {
			$dcW += (int) $m['qty'] * (float) $m['watts'];
			$lines['Panels'][] = trim((int) $m['qty'] . ' x ' . trim((string) $m['description']) . ((float) $m['watts'] ? ' (' . rtrim(rtrim(number_format((float) $m['watts'], 1), '0'), '.') . ' W)' : ''));
		}
		foreach ($eq['inverters'] as $i) {
			$acKw += (int) $i['qty'] * (float) $i['ac_kw'];
			$lines['Inverters'][] = (int) $i['qty'] . ' x ' . trim((string) $i['description']);
		}
		foreach ($eq['batteries'] as $b) {
			$lines['Batteries'][] = (int) $b['qty'] . ' x ' . trim((string) $b['description']);
		}
		$fmt = static fn (float $n) => rtrim(rtrim(number_format($n, 2), '0'), '.');
		$size = trim(($dcW ? $fmt($dcW / 1000) . ' kW DC' : '') . ($dcW && $acKw ? ' / ' : '') . ($acKw ? $fmt($acKw) . ' kW AC' : ''));
		$mount = $project ? implode(', ', array_filter(array_map('trim', explode(',', (string) ($project['install_type'] ?? ''))))) : '';
		return ['size' => $size, 'lines' => $lines, 'mount' => $mount];
	}

	/**
	 * Pictures for the sheet, each ['key', 'label', 'src' (data URI) or 'svg', 'checked', 'wide'].
	 * @return list<array>
	 */
	private static function pictures(array $t, ?array $project): array
	{
		$out = [];
		$point = self::point($t, $project);
		// The sold build sheet's layout: satellite tiles with the panels drawn on
		$json = $project && $project['design_id'] ? Db::value('SELECT layout_json FROM presales_designs WHERE id = ?', [(int) $project['design_id']]) : null;
		$layout = Layout::decode($json ?: null);
		$drawing = $layout && Layout::panels($layout) ? Layout::aerial($layout) : null;
		if ($drawing) {
			$out[] = ['key' => 'layout', 'label' => 'Panel layout (from the build sheet)', 'svg' => $drawing['svg'], 'checked' => true, 'wide' => true];
		} elseif ($point) {
			$a = GoogleMaps::aerial($point[0], $point[1], 19, true);
			if ($a['ok']) {
				$out[] = ['key' => 'aerial', 'label' => 'Aerial view', 'src' => self::uri($a['type'], $a['bytes']), 'checked' => true, 'wide' => false];
			}
		}
		if ($point) {
			$s = GoogleMaps::streetView($point[0], $point[1]);
			if ($s['ok']) {
				$out[] = ['key' => 'street', 'label' => 'Street view' . ($s['date'] ? ' (' . $s['date'] . ')' : ''), 'src' => self::uri($s['type'], $s['bytes']), 'checked' => !$drawing, 'wide' => false];
			}
		}
		foreach (self::photos($t) as $i => $p) {
			$out[] = ['key' => 'photo-' . $i, 'label' => $p['name'], 'src' => $p['src'], 'checked' => $i < self::PRINTED, 'wide' => false];
		}
		return $out;
	}

	/** Latitude and longitude of the site: Google's rooftop match for the ticket address, else the project's lookup. */
	private static function point(array $t, ?array $project): ?array
	{
		$address = Geo::address($t['site_street'] ?? null, $t['site_city'] ?? null, $t['site_state'] ?? null, $t['site_zip'] ?? null);
		if ($address !== '' && GoogleMaps::configured()) {
			$key = 'google:' . strtolower($address);
			$hit = Db::one('SELECT result, fetched_at FROM geo_cache WHERE address_key = ?', [$key]);
			$r = $hit && strtotime((string) $hit['fetched_at']) > time() - 365 * 86400 ? json_decode((string) $hit['result'], true) : null;
			if (!is_array($r)) {
				$g = GoogleMaps::geocode($address);
				$r = $g['ok'] ? ['lat' => $g['lat'], 'lon' => $g['lon']] : ['lat' => null, 'lon' => null];
				if ($g['ok'] || !str_contains((string) ($g['error'] ?? ''), 'HTTP')) {
					Db::run('INSERT INTO geo_cache (address_key, result, fetched_at) VALUES (?, ?, ?)
						ON CONFLICT(address_key) DO UPDATE SET result = excluded.result, fetched_at = excluded.fetched_at', [$key, json_encode($r), now_utc()]);
				}
			}
			if (!empty($r['lat']) && !empty($r['lon'])) {
				return [(float) $r['lat'], (float) $r['lon']];
			}
		}
		if ($project && $project['geo_lat'] !== null && $project['geo_lon'] !== null) {
			return [(float) $project['geo_lat'], (float) $project['geo_lon']];
		}
		return null;
	}

	/** The ticket's photos in Google Drive (its folder and the dated Photos folders in it), newest first, as previews. */
	private static function photos(array $t): array
	{
		$folder = $t['drive_url'] ? GoogleDrive::folderId((string) $t['drive_url']) : null;
		if ($folder === null || !GoogleDrive::configured()) {
			return [];
		}
		$top = GoogleDrive::children($folder);
		if (!$top['ok']) {
			return [];
		}
		$images = [];
		foreach ($top['files'] as $f) {
			if (($f['mimeType'] ?? '') === GoogleDrive::FOLDER) {
				$sub = GoogleDrive::children((string) $f['id']);
				foreach ($sub['ok'] ? $sub['files'] : [] as $g) {
					if (str_starts_with((string) ($g['mimeType'] ?? ''), 'image/')) {
						$images[] = $g;
					}
				}
			} elseif (str_starts_with((string) ($f['mimeType'] ?? ''), 'image/')) {
				$images[] = $f;
			}
		}
		usort($images, static fn ($a, $b) => strcmp((string) ($b['modifiedTime'] ?? ''), (string) ($a['modifiedTime'] ?? '')));
		$out = [];
		foreach (array_slice($images, 0, self::PHOTOS) as $f) {
			$th = GoogleDrive::thumbnail((string) $f['id'], 1000);
			if ($th['ok']) {
				$out[] = ['name' => (string) $f['name'], 'src' => self::uri($th['type'], $th['bytes'])];
			}
		}
		return $out;
	}

	private static function uri(string $type, string $bytes): string
	{
		$type = preg_match('#^image/[\w.+-]+$#', $type) ? $type : 'image/jpeg';
		return 'data:' . $type . ';base64,' . base64_encode($bytes);
	}
}
