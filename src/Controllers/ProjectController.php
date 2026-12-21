<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Activity;
use App\Auth;
use App\CustomerNotices;
use App\Db;
use App\Municipalities;
use App\Geo;
use App\Projects;
use App\Tasks;
use App\View;

final class ProjectController
{
	/** Fields tracked in the project log, with labels. */
	private const TRACKED = [
		'project_number' => 'Project #', 'name' => 'Project name', 'customer_id' => 'Customer',
		'salesperson_id' => 'Salesperson', 'customer_type' => 'Customer type', 'is_agricultural' => 'Agricultural',
		'install_type' => 'Install type', 'racking' => 'Racking / tracker', 'inverter_internet' => 'Inverter internet', 'has_pv' => 'Solar PV',
		'has_batteries' => 'Batteries', 'tax_exempt' => 'Tax exempt', 'contract_price_cents' => 'Contract price',
		'est_annual_kwh' => 'Est. annual kWh', 'funding_note' => 'Funding note',
		'site_street' => 'Site street', 'site_city' => 'Site city', 'site_state' => 'Site state', 'site_zip' => 'Site ZIP',
		'utility_id' => 'Utility', 'municipality_id' => 'Municipality', 'srec_provider' => 'SREC provider',
		'bill_name' => 'Name on utility bill', 'utility_account' => 'Utility account #', 'utility_meter' => 'Meter #',
		'utility_tariff' => 'Utility rate', 'service_address' => 'Service address', 'annual_usage_kwh' => 'Last 12 months usage (kWh)',
		'designer_org_id' => 'Designer', 'installer_org_id' => 'Installer', 'drive_url' => 'Drive folder',
		'status_note' => 'Status note', 'hold_state' => 'Hold / cancel', 'hold_reason' => 'Hold reason',
		'archived_at' => 'Marked completed', 'quote_number' => 'Quote #',
	];

	// ------------------------------------------------------------------ list

	public function index(): void
	{
		$users = Projects::users();
		$filter = [
			'phase' => match ($ph = $_GET['phase'] ?? 'active') { 'archived' => 'complete', 'clear' => 'pre_install', default => $ph }, // old links
			'sales' => $this->salesFilter(array_map('intval', array_column($users, 'id'))),
			'q'     => trim((string) ($_GET['q'] ?? '')),
		];
		if ($filter['q'] !== '') {
			$filter['phase'] = 'all'; // a search always looks across every project
		}
		$sql = 'SELECT p.*, u.initials AS sales_initials, u.name AS sales_name, m.name AS municipality_name,
					   co.name AS county_name, c.name AS customer_name
				FROM projects p
				LEFT JOIN users u ON u.id = p.salesperson_id
				LEFT JOIN municipalities m ON m.id = p.municipality_id
				LEFT JOIN counties co ON co.id = m.county_id
				LEFT JOIN organizations c ON c.id = p.customer_id
				WHERE 1 = 1';
		$params = [];
		if ($filter['sales']) {
			$sql .= ' AND p.salesperson_id = ?';
			$params[] = $filter['sales'];
		}
		if ($filter['q'] !== '') {
			[$addrSql, $addrParams] = \App\Address::searchLike(['p.site_street', 'p.site_city', 'p.site_zip'], $filter['q']);
			$sql .= ' AND (p.name LIKE ? OR p.project_number LIKE ? OR c.name LIKE ? OR m.name LIKE ? OR ' . $addrSql . ')';
			array_push($params, ...array_fill(0, 4, '%' . $filter['q'] . '%'), ...$addrParams);
		}
		$sql .= ' ORDER BY p.project_number';
		$projects = Db::all($sql, $params);
		CustomerNotices::syncAll();
		$noticeCounts = CustomerNotices::pendingCounts();

		$tasks = Tasks::forProjects(array_column($projects, 'id'));
		$kw = Projects::dcKwMap();
		$battKwh = Projects::batteryKwhMap();
		$overdueTodos = \App\Overdue::todos(array_column($projects, 'id'));
		$counts = ['active' => 0, 'pre_install' => 0, 'installation' => 0, 'closeout' => 0, 'complete' => 0, 'cancelled' => 0, 'on_hold' => 0, 'all' => 0, 'notify' => 0, 'overdue' => 0];
		$rows = [];
		foreach ($projects as $p) {
			$st = Tasks::status($p, $tasks[(int) $p['id']] ?? []);
			unset($st['tree']);
			$flagged = \App\Overdue::applies($p, $st['phase']);
			$missed = $flagged ? \App\Overdue::missed($tasks[(int) $p['id']] ?? []) : [];
			$p['missed'] = count($missed);
			$p['missed_late'] = \App\Overdue::late($missed);
			$p['overdue_todos'] = $flagged ? count($overdueTodos[(int) $p['id']] ?? []) : 0;
			$p['status'] = $st;
			$p['dc_kw'] = $kw[(int) $p['id']] ?? null;
			$p['batt_kwh'] = $battKwh[(int) $p['id']] ?? null;
			$p['notices'] = $p['hold_state'] === 'cancelled' ? 0 : ($noticeCounts[(int) $p['id']] ?? 0);
			$onHold = $p['hold_state'] === 'on_hold';
			$isOpen = !in_array($st['phase'], ['complete', 'cancelled'], true);
			$isActive = $isOpen && !$onHold; // on-hold jobs live on their own tab

			$counts['all']++;
			if (!($onHold && $isOpen)) { $counts[$st['phase']]++; } // on-hold jobs only count on their own tab
			if ($isActive) { $counts['active']++; }
			if ($onHold && $isOpen) { $counts['on_hold']++; }
			if ($p['notices']) { $counts['notify']++; }
			if ($p['missed'] || $p['overdue_todos']) { $counts['overdue']++; }

			$keep = match ($filter['phase']) {
				'all'     => true,
				'active'  => $isActive,
				'on_hold' => $onHold && $isOpen,
				'notify'  => $p['notices'] > 0,
				'overdue' => $p['missed'] || $p['overdue_todos'],
				default   => $st['phase'] === $filter['phase'] && !($onHold && $isOpen),
			};
			if ($keep) {
				$rows[] = $p;
			}
		}

		// Remember this list (tab, salesperson, search) so a project's back link returns to it.
		$_SESSION['projects_list'] = '/projects' . (($q = (string) ($_SERVER['QUERY_STRING'] ?? '')) !== '' ? '?' . $q : '');

		View::render('projects/index', [
			'title' => 'Projects', 'projects' => $rows, 'counts' => $counts, 'filter' => $filter,
			'users' => $users,
		]);
	}

	/**
	 * The salesperson filter sticks per user: picking one (or All) saves it to their account, and
	 * a Projects link without one (top nav, dashboard, back link) restores it on any device.
	 * A view preference, not project data, so it isn't written to the activity log.
	 *
	 * @param int[] $activeIds active users offered in the salesperson menu
	 */
	private function salesFilter(array $activeIds): int
	{
		$userId = (int) Auth::id();
		$saved = (int) Db::value('SELECT projects_sales_id FROM users WHERE id = ?', [$userId]);
		if (!array_key_exists('sales', $_GET)) {
			return in_array($saved, $activeIds, true) ? $saved : 0; // a deactivated salesperson falls back to All
		}
		$sales = (int) $_GET['sales'];
		if ($sales && !in_array($sales, $activeIds, true)) {
			$sales = 0;
		}
		if ($sales !== $saved) {
			Db::run('UPDATE users SET projects_sales_id = ? WHERE id = ?', [$sales ?: null, $userId]);
		}
		return $sales;
	}

	// ------------------------------------------------------------------ create / edit

	public function create(): void
	{
		$p = [
			'project_number' => Projects::nextNumber(), 'site_state' => 'PA', 'has_pv' => 1, 'has_batteries' => 0,
			'salesperson_id' => null, 'customer_type' => null, 'tax_exempt' => null,
		];
		$this->form($p, null);
	}

	public function edit(int $id): void
	{
		$p = $this->find($id);
		$p['funding_ids'] = array_map('intval', array_column(Db::all('SELECT funding_source_id FROM project_funding WHERE project_id = ?', [$id]), 'funding_source_id'));
		$this->form($p + Projects::equipment($id) + ['roofs' => Projects::roofs($id)], $id);
	}

	private function form(array $p, ?int $id): void
	{
		if ($old = $_SESSION['old_project'] ?? null) {
			$p = array_merge($p, $old);
			unset($_SESSION['old_project']);
		}
		$geo = null;
		if ($id !== null) {
			$saved = Projects::find($id);
			$address = Geo::addressOf($saved);
			$geo = Geo::forClient(Geo::stored($saved)) + [
				// first visit since the address was entered or changed: the page asks for the one-time check
				'pending' => $address !== '' && $address !== (string) $saved['geo_address'],
				'mismatch' => Geo::mismatch($saved),
				'confirmed_id' => $saved['muni_confirmed_id'] !== null ? (int) $saved['muni_confirmed_id'] : null,
			];
		}
		View::render('projects/form', [
			'title' => $id ? 'Edit ' . $p['name'] : 'New project',
			'p' => $p, 'id' => $id, 'geo' => $geo,
			'users' => Projects::users(),
			'customers' => Projects::orgs('customer'),
			'agencies' => Projects::orgs('agency'),
			'designers' => Projects::orgs('designer'),
			'contractors' => Projects::orgs('contractor'),
			'utilities' => Projects::utilities(),
			'fundingSources' => Projects::fundingSources(),
			'municipalities' => Projects::municipalities(),
			'counties' => Projects::counties(),
			'racking' => array_column(Projects::rackingSuggestions(), 'racking'),
		]);
	}

	public function store(): void
	{
		$address = Geo::address($_POST['site_street'] ?? '', $_POST['site_city'] ?? '', $_POST['site_state'] ?? '', $_POST['site_zip'] ?? '');
		$lookup = $address !== '' ? Geo::lookup($_POST['site_street'], $_POST['site_city'] ?? '', $_POST['site_state'] ?? '', $_POST['site_zip'] ?? '') : null;
		try {
			$id = Db::transaction(function () use ($address, $lookup) {
				[$data, $equipment, $funding, $roofs] = $this->input(null);
				$data['created_by'] = Auth::id();
				if ($data['municipality_id']) {
					$data = Projects::municipalityDefaults($data);
				}
				$id = Db::insert('projects', $data);
				if ($lookup) {
					// Picking a different municipality than the lookup suggested on this page is an override
					$geoCols = Geo::columns($lookup, $address);
					$overridden = Geo::mismatch(['municipality_id' => $data['municipality_id'], 'muni_confirmed_id' => null], $lookup);
					Db::update('projects', $id, $geoCols + ['muni_confirmed_id' => $overridden ? $data['municipality_id'] : null]);
				}
				$this->saveEquipment($id, $equipment);
				$this->saveRoofs($id, $roofs);
				$this->saveFunding($id, $funding);
				Tasks::instantiate($id, (bool) $data['has_pv'], (bool) $data['has_batteries']);

				$signed = \App\Projects::parseDate($_POST['contract_signed'] ?? '');
				if ($signed) {
					Db::run("UPDATE project_tasks SET done_date = ? WHERE project_id = ? AND gate = 'start_clock'", [$signed, $id]);
				}
				Activity::event('project', $id, 'Created project ' . $data['project_number'] . ' ' . $data['name']);
				return $id;
			});
		} catch (\InvalidArgumentException $e) {
			$_SESSION['old_project'] = $_POST;
			flash('error', $e->getMessage());
			redirect('/projects/new');
		}
		flash('success', 'Project created with the standard task list. Adjust tasks below as needed.');
		$this->roofCountNotice($id);
		redirect('/projects/' . $id);
	}

	public function update(int $id): void
	{
		$before = $this->find($id);
		$beforeEq = Projects::equipment($id);
		$beforeFunding = $this->fundingNames($id);
		$beforeRoofs = $this->roofSummary(Projects::roofs($id));
		$address = Geo::address($_POST['site_street'] ?? '', $_POST['site_city'] ?? '', $_POST['site_state'] ?? '', $_POST['site_zip'] ?? '');
		$lookup = $address !== '' && $address !== (string) $before['geo_address']
			? Geo::lookup($_POST['site_street'], $_POST['site_city'] ?? '', $_POST['site_state'] ?? '', $_POST['site_zip'] ?? '')
			: null;
		try {
			Db::transaction(function () use ($id, $before, $beforeEq, $beforeFunding, $beforeRoofs, $address, $lookup) {
				[$data, $equipment, $funding, $roofs] = $this->input($id);
				if ($data['municipality_id'] && (int) $data['municipality_id'] !== (int) $before['municipality_id']) {
					$data = Projects::municipalityDefaults($data, true);
				}
				$this->saveGeo($id, $before, $data, $address, $lookup);
				Db::update('projects', $id, $data + ['updated_at' => now_utc()]);
				Activity::changes('project', $id, $before, $data, self::TRACKED + Municipalities::providerLabels(), $this->formatters());

				$this->saveEquipment($id, $equipment);
				$afterEq = Projects::equipment($id);
				foreach (['modules' => 'Modules', 'inverters' => 'Inverters', 'batteries' => 'Batteries'] as $k => $label) {
					Activity::changes('project', $id, [$k => $this->eqSummary($k, $beforeEq[$k])], [$k => $this->eqSummary($k, $afterEq[$k])], [$k => $label]);
				}
				$this->saveRoofs($id, $roofs);
				Activity::changes('project', $id, ['r' => $beforeRoofs], ['r' => $this->roofSummary(Projects::roofs($id))], ['r' => 'Arrays']);
				$this->saveFunding($id, $funding);
				Activity::changes('project', $id, ['f' => $beforeFunding], ['f' => $this->fundingNames($id)], ['f' => 'Funding']);

				foreach (['has_pv' => 'pv', 'has_batteries' => 'storage'] as $flag => $scope) {
					if ($data[$flag] && !(int) $before[$flag]) {
						$added = Tasks::addScope($id, $scope);
						if ($added) {
							Activity::event('project', $id, 'Added ' . ($scope === 'pv' ? 'Solar PV' : 'battery') . ' tasks: ' . implode(', ', $added));
						}
					}
				}
			});
		} catch (\InvalidArgumentException $e) {
			$_SESSION['old_project'] = $_POST;
			flash('error', $e->getMessage());
			redirect('/projects/' . $id . '/edit');
		}
		flash('success', 'Project saved.');
		$this->roofCountNotice($id);
		redirect('/projects/' . $id);
	}

	/** @return array{0:array,1:array,2:int[],3:array} */
	private function input(?int $id): array
	{
		$s = static fn (string $k) => ($v = trim((string) ($_POST[$k] ?? ''))) === '' ? null : $v;
		$int = static fn (string $k) => ($v = (int) ($_POST[$k] ?? 0)) > 0 ? $v : null;
		$tri = static fn (string $k) => match ($_POST[$k] ?? '') { '1' => 1, '0' => 0, default => null };
		$enum = static fn (string $k, array $allowed) => in_array($_POST[$k] ?? '', $allowed, true) ? $_POST[$k] : null;

		$data = [
			'project_number' => $s('project_number'),
			'name' => $s('name'),
			'customer_id' => $int('customer_id'),
			'salesperson_id' => $int('salesperson_id'),
			'customer_type' => $enum('customer_type', array_keys(Projects::CUSTOMER_TYPES)),
			'is_agricultural' => empty($_POST['is_agricultural']) ? 0 : 1,
			'install_type' => Projects::installValue(array_map('strval', array_filter((array) ($_POST['install_type'] ?? []), 'is_string'))),
			'racking' => $s('racking'),
			'inverter_internet' => $enum('inverter_internet', array_keys(Projects::INVERTER_INTERNET)),
			'has_pv' => empty($_POST['has_pv']) ? 0 : 1,
			'has_batteries' => empty($_POST['has_batteries']) ? 0 : 1,
			'tax_exempt' => $tri('tax_exempt'),
			'contract_price_cents' => Projects::parseMoney($_POST['contract_price'] ?? ''),
			'est_annual_kwh' => ($k = Projects::parseNumber($_POST['est_annual_kwh'] ?? '')) === null ? null : (int) round($k),
			'funding_note' => $s('funding_note'),
			'site_street' => $s('site_street'), 'site_city' => $s('site_city'),
			'site_state' => strtoupper((string) $s('site_state')) ?: null, 'site_zip' => $s('site_zip'),
			'utility_id' => $int('utility_id'),
			'bill_name' => $s('bill_name'), 'utility_account' => $s('utility_account'), 'utility_meter' => $s('utility_meter'),
			'utility_tariff' => $s('utility_tariff'), 'service_address' => $s('service_address'),
			'annual_usage_kwh' => ($k = Projects::parseNumber($_POST['annual_usage_kwh'] ?? '')) === null ? null : (int) round($k),
			'municipality_id' => $int('municipality_id'),
			'srec_provider' => $enum('srec_provider', array_keys(Projects::SREC_PROVIDERS)),
			'designer_org_id' => $int('designer_org_id'),
			'installer_org_id' => $int('installer_org_id'),
			'drive_url' => $s('drive_url'),
			'status_note' => $s('status_note'),
			'hold_state' => $enum('hold_state', ['on_hold', 'cancelled']),
			'hold_reason' => $s('hold_reason'),
			'quote_number' => $s('quote_number'),
		];
		// Keep the original archive timestamp when it stays checked
		$wasArchived = $id ? Db::value('SELECT archived_at FROM projects WHERE id = ?', [$id]) : null;
		$data['archived_at'] = empty($_POST['archived']) ? null : ($wasArchived ?: now_utc());
		if ($id !== null) {
			$data += Municipalities::providerInput();
		}

		if (!$data['project_number'] || !preg_match('/^[0-9A-Za-z\-]{2,12}$/', $data['project_number'])) {
			throw new \InvalidArgumentException('Project # is required (letters/numbers, e.g. 26036).');
		}
		if (!$data['name']) {
			throw new \InvalidArgumentException('Project name is required.');
		}
		if (Db::value('SELECT id FROM projects WHERE project_number = ? AND id <> ?', [$data['project_number'], $id ?? 0])) {
			throw new \InvalidArgumentException('Project # ' . $data['project_number'] . ' is already used.');
		}
		if (Db::value('SELECT id FROM projects WHERE name = ? COLLATE NOCASE AND id <> ?', [$data['name'], $id ?? 0])) {
			throw new \InvalidArgumentException('Another project is already named "' . $data['name'] . '". Project names must be unique.');
		}
		if ($error = link_error('The Drive folder link', $data['drive_url'])) {
			throw new \InvalidArgumentException($error);
		}

		// New customer typed inline
		if (($_POST['customer_id'] ?? '') === 'new') {
			$name = trim((string) ($_POST['new_customer_name'] ?? ''));
			if ($name === '') {
				throw new \InvalidArgumentException('Enter the new customer\'s name.');
			}
			$dupe = Db::value("SELECT id FROM organizations WHERE type = 'customer' AND name = ? COLLATE NOCASE", [$name]);
			$data['customer_id'] = $dupe ?: Db::insert('organizations', [
				'type' => 'customer', 'name' => $name,
				'phone' => trim((string) ($_POST['new_customer_phone'] ?? '')) ?: null,
				'email' => trim((string) ($_POST['new_customer_email'] ?? '')) ?: null,
				'created_by' => Auth::id(),
			]);
			if (!$dupe) {
				Activity::event('organization', (int) $data['customer_id'], 'Customer added from project form');
			}
		}

		// New municipality typed inline
		if (($_POST['municipality_id'] ?? '') === 'new') {
			$m = Municipalities::findOrCreate((string) ($_POST['new_muni_name'] ?? ''), (int) ($_POST['new_muni_county_id'] ?? 0));
			$data['municipality_id'] = $m['id'];
			if (!$m['created']) {
				flash('info', $m['name'] . ' already existed in that county, so the existing entry was used.');
			}
		}

		$equipment = [
			'modules' => $this->rows('modules', ['qty', 'watts', 'description']),
			'inverters' => $this->rows('inverters', ['qty', 'ac_kw', 'description']),
			'batteries' => $this->rows('batteries', ['qty', 'kwh', 'kw', 'description']),
		];
		$funding = array_values(array_filter(array_map('intval', (array) ($_POST['funding'] ?? []))));
		return [$data, $equipment, $funding, $this->roofRows()];
	}

	/** Array lines (roof faces and ground arrays) from the form; a line with nothing filled in is skipped. */
	private function roofRows(): array
	{
		$out = [];
		$num = static function ($v, float $max): ?float {
			$v = trim((string) $v);
			return $v !== '' && is_numeric($v) && (float) $v >= 0 && (float) $v <= $max ? (float) $v : null;
		};
		foreach ((array) ($_POST['roofs'] ?? []) as $r) {
			$r = (array) $r;
			$name = trim((string) ($r['name'] ?? '')) ?: null;
			$mount = isset(\App\Presales::MOUNTS[$r['mount'] ?? '']) ? $r['mount'] : 'roof';
			$material = $mount === 'roof' && isset(Projects::ROOF_MATERIALS[$r['material'] ?? '']) ? $r['material'] : null;
			$azRaw = trim(str_replace('°', '', (string) ($r['azimuth'] ?? '')));
			$panelsRaw = trim((string) ($r['panels'] ?? ''));
			$tilt = Projects::parseTilt((string) ($r['tilt'] ?? ''));
			if ($name === null && $material === null && $azRaw === '' && $tilt === null && $panelsRaw === '') {
				continue;
			}
			$label = $name ?? 'Array ' . (count($out) + 1);
			if ($azRaw !== '' && (!preg_match('/^\d{1,3}$/', $azRaw) || (int) $azRaw > 360)) {
				throw new \InvalidArgumentException($label . ': azimuth should be 0 to 359 degrees (180 is due south).');
			}
			if ($panelsRaw !== '' && !preg_match('/^\d{1,5}$/', $panelsRaw)) {
				throw new \InvalidArgumentException($label . ': panels should be a whole number.');
			}
			$out[] = [
				'name' => $name, 'mount' => $mount, 'material' => $material,
				'azimuth' => $azRaw === '' || $mount === 'tracker' ? null : (int) $azRaw % 360,
				'tilt' => $mount === 'tracker' ? null : $tilt,
				'panels' => $panelsRaw === '' ? null : (int) $panelsRaw,
				'shading_pct' => $num($r['shading_pct'] ?? '', 90),
				'tree_shading_pct' => $num($r['tree_shading_pct'] ?? '', 90),
				'area_m2' => $num($r['area_m2'] ?? '', 1e6),
				'perimeter_m' => $num($r['perimeter_m'] ?? '', 1e5),
			];
		}
		return $out;
	}

	private function saveRoofs(int $id, array $roofs): void
	{
		Db::run('DELETE FROM project_roofs WHERE project_id = ?', [$id]);
		foreach ($roofs as $i => $row) {
			Db::insert('project_roofs', $row + ['project_id' => $id, 'sort_order' => $i]);
		}
	}

	/** One line per array for the project log, e.g. "East face: 18 panels, Asphalt shingle, az 180, tilt 26.6" (mount named when not a roof). */
	private function roofSummary(array $roofs): string
	{
		$parts = [];
		foreach ($roofs as $i => $r) {
			$bits = array_filter([
				$r['panels'] !== null ? $r['panels'] . ' panels' : null,
				($r['mount'] ?? 'roof') !== 'roof' ? (\App\Presales::MOUNTS[$r['mount']] ?? null) : null,
				Projects::ROOF_MATERIALS[$r['material'] ?? ''] ?? null,
				$r['azimuth'] !== null ? 'az ' . $r['azimuth'] : null,
				$r['tilt'] !== null ? 'tilt ' . rtrim(rtrim(number_format((float) $r['tilt'], 1), '0'), '.') : null,
			]);
			$parts[] = ($r['name'] ?: 'Array ' . ($i + 1)) . ($bits ? ': ' . implode(', ', $bits) : '');
		}
		return implode('; ', $parts);
	}

	/** After a save, point out when the arrays don't add up to the panel count. */
	private function roofCountNotice(int $id): void
	{
		$roofs = Projects::roofs($id);
		$allocated = array_sum(array_map(static fn ($r) => (int) $r['panels'], $roofs));
		if (!$roofs || $allocated === 0) {
			return;
		}
		$panels = Projects::totals(Projects::equipment($id), null)['panels'];
		if ($allocated !== $panels) {
			flash('info', 'Arrays add up to ' . $allocated . ' panels, but the module lines total ' . $panels . '.');
		}
	}

	private function rows(string $key, array $cols): array
	{
		$out = [];
		foreach ((array) ($_POST[$key] ?? []) as $r) {
			$qty = (int) ($r['qty'] ?? 0);
			if ($qty <= 0) {
				continue;
			}
			$row = ['qty' => $qty];
			foreach ($cols as $c) {
				if ($c === 'qty') { continue; }
				$row[$c] = $c === 'description' ? (trim((string) ($r[$c] ?? '')) ?: null) : Projects::parseNumber($r[$c] ?? '');
			}
			if ($key === 'modules' && !$row['watts']) {
				throw new \InvalidArgumentException('Each module line needs a wattage.');
			}
			if ($key === 'inverters' && !$row['ac_kw']) {
				throw new \InvalidArgumentException('Each inverter line needs its AC kW rating.');
			}
			$out[] = $row;
		}
		return $out;
	}

	private function saveEquipment(int $id, array $eq): void
	{
		foreach (['modules' => 'project_modules', 'inverters' => 'project_inverters', 'batteries' => 'project_batteries'] as $k => $table) {
			Db::run("DELETE FROM $table WHERE project_id = ?", [$id]);
			foreach ($eq[$k] as $i => $row) {
				Db::insert($table, $row + ['project_id' => $id, 'sort_order' => $i]);
			}
		}
	}

	private function saveFunding(int $id, array $ids): void
	{
		Db::run('DELETE FROM project_funding WHERE project_id = ?', [$id]);
		foreach (array_unique($ids) as $fid) {
			Db::insert('project_funding', ['project_id' => $id, 'funding_source_id' => $fid]);
		}
	}

	private function fundingNames(int $id): string
	{
		$names = array_column(Db::all('SELECT f.name FROM project_funding pf JOIN funding_sources f ON f.id = pf.funding_source_id WHERE pf.project_id = ? ORDER BY f.sort_order', [$id]), 'name');
		return implode(', ', $names);
	}

	private function eqSummary(string $type, array $rows): string
	{
		$parts = [];
		foreach ($rows as $r) {
			$parts[] = match ($type) {
				'modules'   => $r['qty'] . ' x ' . rtrim(rtrim(number_format((float) $r['watts'], 1), '0'), '.') . 'W',
				'inverters' => $r['qty'] . ' x ' . rtrim(rtrim(number_format((float) $r['ac_kw'], 2), '0'), '.') . ' kW',
				default     => $r['qty'] . ' x ' . ($r['kwh'] ? rtrim(rtrim(number_format((float) $r['kwh'], 1), '0'), '.') . ' kWh' : 'battery'),
			} . ($r['description'] ? ' ' . $r['description'] : '');
		}
		return implode('; ', $parts);
	}

	private function formatters(): array
	{
		$lookup = static fn (string $sql) => static fn ($v) => $v === null || $v === '' ? '' : (string) (Db::value($sql, [$v]) ?? "#$v");
		$org = $lookup('SELECT name FROM organizations WHERE id = ?');
		$yn = static fn ($v) => $v === null || $v === '' ? '' : ((int) $v ? 'Yes' : 'No');
		return Municipalities::providerFormatters() + [
			'customer_id' => $org, 'designer_org_id' => $org, 'installer_org_id' => $org,
			'salesperson_id' => $lookup('SELECT name FROM users WHERE id = ?'),
			'utility_id' => $lookup('SELECT name FROM utilities WHERE id = ?'),
			'municipality_id' => $lookup("SELECT m.name || ' (' || c.name || ' Co.)' FROM municipalities m JOIN counties c ON c.id = m.county_id WHERE m.id = ?"),
			'customer_type' => static fn ($v) => Projects::CUSTOMER_TYPES[$v] ?? (string) $v,
			'install_type' => static fn ($v) => Projects::installLabel($v === null ? null : (string) $v),
			'inverter_internet' => static fn ($v) => Projects::INVERTER_INTERNET[$v] ?? (string) $v,
			'srec_provider' => static fn ($v) => Projects::SREC_PROVIDERS[$v] ?? (string) $v,
			'is_agricultural' => $yn, 'has_pv' => $yn, 'has_batteries' => $yn, 'tax_exempt' => $yn,
			'contract_price_cents' => static fn ($v) => Projects::money($v === null ? null : (int) $v),
			'hold_state' => static fn ($v) => ['on_hold' => 'On hold', 'cancelled' => 'Cancelled'][$v] ?? 'Active',
			'archived_at' => static fn ($v) => $v ? 'Yes' : 'No',
		];
	}

	/**
	 * After an edit: store a new lookup when the address changed (a new address clears an earlier
	 * "keep mine"), and record "keep mine" when the user ticked it for a mismatch.
	 */
	private function saveGeo(int $id, array $before, array $data, string $address, ?array $lookup): void
	{
		$cols = [];
		if ($address === '' && $before['geo_address'] !== null) {
			$cols = ['geo_address' => null, 'geo_checked_at' => null, 'geo_status' => null, 'geo_muni' => null, 'geo_county' => null,
				'geo_state' => null, 'geo_lat' => null, 'geo_lon' => null, 'geo_source' => null, 'muni_confirmed_id' => null];
		} elseif ($lookup) {
			$cols = Geo::columns($lookup, $address) + ['muni_confirmed_id' => null];
		}
		$after = array_merge($before, $cols, ['municipality_id' => $data['municipality_id']]);
		$r = Geo::stored($after);
		if (!empty($_POST['muni_keep']) && $data['municipality_id'] && Geo::mismatch(array_merge($after, ['muni_confirmed_id' => null]), $r)) {
			$cols['muni_confirmed_id'] = $data['municipality_id'];
			$m = Geo::match($r);
			Activity::event('project', $id, 'Kept the municipality '
				. Db::value("SELECT m.name || ' (' || c.name || ' Co.)' FROM municipalities m JOIN counties c ON c.id = m.county_id WHERE m.id = ?", [$data['municipality_id']])
				. ' over the address lookup (' . ($m['name'] ?? 'no municipality') . ', ' . $m['county_label'] . ')');
		}
		if ($cols) {
			Db::update('projects', $id, $cols);
		}
	}

	/** JSON: the lookup for an address typed on the project form (not stored). */
	public function geoLookup(): void
	{
		header('Content-Type: application/json');
		$g = static fn (string $k) => trim((string) ($_GET[$k] ?? ''));
		if (Geo::address($g('street'), $g('city'), $g('state'), $g('zip')) === '') {
			echo json_encode(['ok' => false, 'reason' => 'incomplete']);
			return;
		}
		echo json_encode(Geo::forClient(Geo::lookup($g('street'), $g('city'), $g('state'), $g('zip'))));
	}

	/** JSON: a one-line address split, found on the map, with its municipality and the utilities OpenEI lists there. */
	public function addressLookup(): void
	{
		header('Content-Type: application/json');
		$q = trim((string) ($_GET['q'] ?? ''));
		if (mb_strlen($q) < 5 || mb_strlen($q) > 300) {
			echo json_encode(['ok' => false, 'error' => 'Type the whole address.']);
			return;
		}
		echo json_encode(\App\Address::lookup($q));
	}

	/** JSON: the one-time lookup for a saved project's address, stored on the project. */
	public function geoCheck(int $id): void
	{
		header('Content-Type: application/json');
		$p = $this->find($id);
		$address = Geo::addressOf($p);
		if ($address === '') {
			echo json_encode(['ok' => false, 'reason' => 'incomplete']);
			return;
		}
		if ($address !== (string) $p['geo_address']) {
			$r = Geo::lookup((string) $p['site_street'], (string) $p['site_city'], (string) $p['site_state'], (string) $p['site_zip']);
			if ($r === null) {
				echo json_encode(['ok' => false, 'reason' => 'unavailable']);
				return;
			}
			Db::update('projects', $id, Geo::columns($r, $address) + ['muni_confirmed_id' => null]);
			$p = Projects::find($id);
		}
		echo json_encode(Geo::forClient(Geo::stored($p)) + ['mismatch' => Geo::mismatch($p)]);
	}

	// ------------------------------------------------------------------ detail

	public function show(int $id): void
	{
		$p = $this->find($id);
		$notices = CustomerNotices::sync($id);
		$rows = Tasks::forProjects([$id])[$id] ?? [];
		$status = Tasks::status($p, $rows);
		$eq = Projects::equipment($id);
		$commentsOnly = Activity::commentsOnlyView('project', $id);
		$contacts = Db::all("SELECT * FROM contacts WHERE owner_type = 'organization' AND owner_id = ? AND is_active = 1 ORDER BY is_primary DESC, name", [$p['customer_id'] ?? 0]);
		$templateTasks = Db::all('SELECT id, name, phase FROM task_templates WHERE parent_id IS NULL AND is_active = 1 ORDER BY phase, sort_order');

		$noteDraft = $_SESSION['notes_draft'][$id] ?? null;
		unset($_SESSION['notes_draft'][$id]);

		View::render('projects/show', [
			'title' => $p['project_number'] . ' ' . $p['name'],
			'listUrl' => ($_SESSION['projects_list'] ?? '/projects') . '#project-' . $id,
			'todos' => \App\Todos::forProject($id),
			'p' => $p, 'status' => $status, 'tree' => $status['tree'], 'eq' => $eq,
			'roofs' => Projects::roofs($id), 'noteDraft' => $noteDraft,
			'totals' => Projects::totals($eq, $p['contract_price_cents'] !== null ? (int) $p['contract_price_cents'] : null),
			'funding' => $this->fundingNames($id),
			'contacts' => $contacts,
			'users' => Projects::users(),
			'templateTasks' => $templateTasks,
			'activity' => Activity::feed('project', $id, $commentsOnly),
			'uploads' => \App\ProjectDocs::pending($id),
			'lastComment' => Activity::latestComment('project', $id),
			'updateClock' => CustomerNotices::clock($id),
			'commentsOnly' => $commentsOnly,
			'commission' => \App\Commissions::forProject($id),
			'production' => \App\ProductionCheck::forProject($p, \App\ProductionCheck::startFor($p, \App\Warranties::datesFor([$id])[$id]), \App\ProductionCheck::guaranteesFor($id)),
			'warranty' => [
				'lines' => \App\Warranties::forProject($p),
				'program' => \App\Warranties::program($p, \App\Warranties::datesFor([$id])[$id]),
				'stored' => array_column(Db::all('SELECT * FROM project_warranties WHERE project_id = ?', [$id]), null, 'id'),
			],
			'sold' => self::soldFrom($p),
			'notices' => $notices,
			'noticeHistory' => CustomerNotices::history($id),
			'noticeRules' => CustomerNotices::rules(),
			'overdueFlags' => \App\Overdue::forClient(\App\Overdue::forProject($p, $status['phase'], $rows)),
			'openPhases' => self::openPhases($id),
		]);
	}

	/** The phase sections this person last left open on the project, or null to use the page defaults. */
	private static function openPhases(int $id): ?array
	{
		$json = Db::value('SELECT open_phases FROM project_view_prefs WHERE user_id = ? AND project_id = ?', [(int) Auth::id(), $id]);
		$keys = is_string($json) ? json_decode($json, true) : null;
		return is_array($keys) ? array_values(array_intersect(array_keys(Tasks::PHASES), $keys)) : null;
	}

	/**
	 * Remember which phase sections are open for this person on this project (JSON).
	 * A viewing choice, not project data, so it stays out of the project log.
	 */
	public function savePhases(int $id): void
	{
		header('Content-Type: application/json');
		$this->find($id);
		$sent = array_filter(explode(',', (string) ($_POST['open'] ?? '')), 'strlen');
		$open = array_values(array_intersect(array_keys(Tasks::PHASES), $sent));
		Db::run('INSERT INTO project_view_prefs (user_id, project_id, open_phases, updated_at) VALUES (?, ?, ?, ?)
			ON CONFLICT (user_id, project_id) DO UPDATE SET open_phases = excluded.open_phases, updated_at = excluded.updated_at',
			[(int) Auth::id(), $id, json_encode($open), now_utc()]);
		echo json_encode(['ok' => true]);
	}

	/** The sold build sheet's site layout on satellite tiles, for the print summary; null without one. */
	private function aerial(array $p): ?array
	{
		$json = $p['design_id'] ? Db::value('SELECT layout_json FROM presales_designs WHERE id = ?', [(int) $p['design_id']]) : null;
		$layout = \App\Layout::decode($json ?: null);
		return $layout && \App\Layout::panels($layout) ? \App\Layout::aerial($layout) : null;
	}

	/** The sold build sheet the project came from, or null; links only for people who can open the opportunity. */
	private static function soldFrom(array $p): ?array
	{
		$d = $p['design_id'] ? Db::one('SELECT d.id, d.name, d.quote_number, d.opportunity_id, d.layout_json, o.salesperson_id, o.created_by
			FROM presales_designs d JOIN presales_opportunities o ON o.id = d.opportunity_id WHERE d.id = ?', [(int) $p['design_id']]) : null;
		if (!$d) {
			return null;
		}
		$layout = \App\Layout::decode($d['layout_json']);
		unset($d['layout_json']);
		// Catalog extras sold with it (critter guard, meters, service upgrades), shown so they aren't missed
		$extras = array_values(array_filter(Db::all('SELECT category, catalog_item_id, name, qty FROM presales_design_lines
			WHERE design_id = ? ORDER BY sort_order, id', [(int) $d['id']]), [\App\Proposal::class, 'isExtra']));
		return $d + ['can_see' => \App\Presales::canSee($d), 'has_layout' => $layout && \App\Layout::panels($layout) > 0, 'extras' => $extras];
	}

	/** Mark the customer update lines shown on the project as notified or not notified. */
	public function clearNotices(int $id): void
	{
		$this->find($id);
		$outcome = (string) ($_POST['outcome'] ?? '');
		$ids = array_map('intval', (array) ($_POST['ids'] ?? []));
		$note = trim((string) ($_POST['note'] ?? ''));
		$note = $note === '' ? null : mb_substr($note, 0, 200);
		$n = CustomerNotices::clear($id, $ids, $outcome, $note);
		if ($n) {
			flash('success', ($outcome === 'notified' ? 'Marked notified' : 'Marked not notified') . ' (' . $n . ' ' . ($n === 1 ? 'update' : 'updates') . ').');
		}
		redirect('/projects/' . $id . '#customer-updates');
	}

	/**
	 * Printable project summary for the designer at kickoff: customer and contacts, site and
	 * jurisdiction, contract basics, equipment, arrays and the Notes field. No phases, steps
	 * or dates. The contract price shows unless ?price=0 hides it.
	 */
	public function summary(int $id): void
	{
		$p = $this->find($id);
		$rows = Tasks::forProjects([$id])[$id] ?? [];
		$status = Tasks::status($p, $rows);
		$eq = Projects::equipment($id);
		$showPrice = ($_GET['price'] ?? '') !== '0';

		View::render('projects/summary', [
			'title' => $p['project_number'] . ' ' . $p['name'] . ' summary',
			'p' => $p, 'eq' => $eq, 'tree' => $status['tree'],
			'roofs' => Projects::roofs($id),
			'totals' => Projects::totals($eq, $p['contract_price_cents'] !== null ? (int) $p['contract_price_cents'] : null),
			'funding' => $this->fundingNames($id),
			'customer' => $p['customer_id'] ? Db::one('SELECT * FROM organizations WHERE id = ?', [$p['customer_id']]) : null,
			'contacts' => Db::all("SELECT * FROM contacts WHERE owner_type = 'organization' AND owner_id = ? AND is_active = 1 ORDER BY is_primary DESC, name", [$p['customer_id'] ?? 0]),
			'showPrice' => $showPrice,
			'aerial' => $this->aerial($p),
		], 'print_layout');
	}

	/**
	 * Save the project notes. The form carries the notes_updated_at it was loaded with; if someone
	 * else saved in the meantime, nothing is overwritten and the user's text comes back as a draft
	 * next to the saved version, so a second Save is a deliberate overwrite.
	 */
	public function saveNotes(int $id): void
	{
		$p = $this->find($id);
		$notes = rtrim(str_replace("\r\n", "\n", (string) ($_POST['notes'] ?? '')));
		$notes = $notes === '' ? null : $notes;
		if (mb_strlen((string) $notes) > 100000) {
			flash('error', 'Notes are limited to 100,000 characters.');
			redirect('/projects/' . $id . '#notes');
		}
		$seen = (string) ($_POST['notes_seen'] ?? '');
		if ($seen !== (string) ($p['notes_updated_at'] ?? '') && (string) $notes !== (string) ($p['notes'] ?? '')) {
			$_SESSION['notes_draft'][$id] = (string) $notes;
			flash('error', ($p['notes_updated_by_name'] ?? 'Someone') . ' saved the notes while you were editing. Your text is below, next to the saved version. Merge them and Save again.');
			redirect('/projects/' . $id . '#notes');
		}
		if ((string) $notes !== (string) ($p['notes'] ?? '')) {
			Db::update('projects', $id, ['notes' => $notes, 'notes_updated_by' => Auth::id(), 'notes_updated_at' => now_utc(), 'updated_at' => now_utc()]);
			Activity::changes('project', $id, ['notes' => $p['notes']], ['notes' => $notes], ['notes' => 'Notes']);
			flash('success', 'Notes saved.');
		}
		redirect('/projects/' . $id . '#notes');
	}

	// ------------------------------------------------------------------ tasks (JSON + forms)

	/** Inline save of one task field. Responds with JSON. */
	public function updateTask(int $id, int $taskId): void
	{
		header('Content-Type: application/json');
		$p = $this->find($id);
		$t = Db::one('SELECT * FROM project_tasks WHERE id = ? AND project_id = ?', [$taskId, $id]);
		$field = (string) ($_POST['field'] ?? '');
		$raw = $_POST['value'] ?? '';
		if (!$t || !in_array($field, ['needed', 'target_date', 'done_date', 'ordered_date', 'reference', 'owner_id', 'note', 'name'], true)) {
			http_response_code(400);
			echo json_encode(['ok' => false, 'error' => 'Invalid request']);
			return;
		}

		$value = match ($field) {
			'needed' => match ((string) $raw) { '1' => 1, '0' => 0, default => null },
			'target_date', 'done_date', 'ordered_date' => Projects::parseDate((string) $raw),
			'owner_id' => ((int) $raw) ?: null,
			default => ($v = trim((string) $raw)) === '' ? null : $v,
		};
		if (in_array($field, ['target_date', 'done_date', 'ordered_date'], true) && trim((string) $raw) !== '' && $value === null) {
			http_response_code(422);
			echo json_encode(['ok' => false, 'error' => 'Use a date like 10/03/2026']);
			return;
		}
		if ($field === 'name' && $value === null) {
			http_response_code(422);
			echo json_encode(['ok' => false, 'error' => 'Name cannot be blank']);
			return;
		}

		$update = [$field => $value, 'updated_at' => now_utc()];
		if ($field === 'note') {
			$update += ['note_updated_by' => Auth::id(), 'note_updated_at' => now_utc()];
		}
		Db::update('project_tasks', $taskId, $update);

		$label = $this->taskLabel($t);
		$fieldLabels = ['needed' => 'needed', 'target_date' => 'target date', 'done_date' => 'done date', 'ordered_date' => 'ordered date',
			'reference' => $t['ref_label'] ?: 'reference', 'owner_id' => 'owner', 'note' => 'note', 'name' => 'name'];
		Activity::changes('project', $id, [$field => $t[$field]], [$field => $value], [$field => $label . ': ' . $fieldLabels[$field]], [
			'needed' => static fn ($v) => $v === null ? '' : ((int) $v ? 'Yes' : 'No'),
			'target_date' => static fn ($v) => fmt_date($v), 'done_date' => static fn ($v) => fmt_date($v),
			'ordered_date' => static fn ($v) => fmt_date($v),
			'owner_id' => static fn ($v) => (string) Db::value('SELECT name FROM users WHERE id = ?', [$v]),
		]);
		Db::update('projects', $id, ['updated_at' => now_utc()]);
		if ($field === 'done_date' && ($t['action'] ?? null) === 'pay_commission' && (string) $t['done_date'] !== (string) $value) {
			\App\Commissions::onPayStep($id, $t, $value);
		}

		$rows = Tasks::forProjects([$id])[$id] ?? [];
		$status = Tasks::status($p, $rows);
		$resolved = [];
		foreach ($status['tree'] as $tasks) {
			foreach ($tasks as $task) {
				$resolved[$task['id']] = $task['resolved'];
				foreach ($task['subs'] as $s) {
					$resolved[$s['id']] = $s['resolved'];
				}
			}
		}
		$notices = CustomerNotices::sync($id);
		echo json_encode([
			'ok' => true,
			'notices' => CustomerNotices::forClient($notices),
			'overdue' => \App\Overdue::forClient(\App\Overdue::forProject($p, $status['phase'], $rows)),
			'value' => $value,
			'display' => in_array($field, ['target_date', 'done_date', 'ordered_date'], true) ? fmt_date($value) : $value,
			'note_meta' => $field === 'note' && $value !== null ? 'edited by ' . Auth::user()['name'] . ' just now' : null,
			'resolved' => $resolved,
			'phase' => $status['phase'],
			'phase_label' => Tasks::PHASE_LABELS[$status['phase']],
			'clear_to_install' => $status['clear_to_install'],
			'days' => $status['days'],
		]);
	}

	public function addTask(int $id): void
	{
		$this->find($id);
		$name = trim((string) ($_POST['name'] ?? ''));
		$parentId = (int) ($_POST['parent_id'] ?? 0) ?: null;
		$phase = $_POST['phase'] ?? '';
		if ($name === '') {
			flash('error', 'Give the task a name.');
			redirect('/projects/' . $id . '#tasks');
		}
		if ($parentId) {
			$parent = Db::one('SELECT * FROM project_tasks WHERE id = ? AND project_id = ? AND parent_id IS NULL', [$parentId, $id]);
			if (!$parent) {
				redirect('/projects/' . $id);
			}
			$phase = $parent['phase'];
			$sort = (int) Db::value('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM project_tasks WHERE parent_id = ?', [$parentId]);
			$owner = $parent['owner_id'];
			$needed = 1;
		} else {
			if (!isset(Tasks::PHASES[$phase])) {
				redirect('/projects/' . $id);
			}
			$sort = (int) Db::value('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM project_tasks WHERE project_id = ? AND parent_id IS NULL AND phase = ?', [$id, $phase]);
			$owner = Auth::id();
			$needed = 1;
		}
		$tid = Db::insert('project_tasks', [
			'project_id' => $id, 'parent_id' => $parentId, 'name' => $name, 'phase' => $phase,
			'sort_order' => $sort, 'needed' => $needed, 'owner_id' => $owner,
		]);
		Activity::event('project', $id, 'Added ' . ($parentId ? 'sub-task "' . $name . '" under ' . $parent['name'] : 'task "' . $name . '" to ' . Tasks::PHASES[$phase]));
		redirect('/projects/' . $id . '#task-' . $tid);
	}

	public function addFromTemplate(int $id): void
	{
		$this->find($id);
		$tid = Tasks::addFromTemplate($id, (int) ($_POST['template_id'] ?? 0));
		if ($tid) {
			$name = Db::value('SELECT name FROM project_tasks WHERE id = ?', [$tid]);
			Activity::event('project', $id, 'Added "' . $name . '" from the template');
			CustomerNotices::sync($id);
		}
		redirect('/projects/' . $id . ($tid ? '#task-' . $tid : ''));
	}

	public function duplicateTask(int $id, int $taskId): void
	{
		$t = Db::one('SELECT * FROM project_tasks WHERE id = ? AND project_id = ?', [$taskId, $id]);
		$new = $t ? Tasks::duplicate($taskId) : null;
		if ($new) {
			Activity::event('project', $id, 'Duplicated "' . $t['name'] . '" as "' . Db::value('SELECT name FROM project_tasks WHERE id = ?', [$new]) . '"');
			CustomerNotices::sync($id);
		}
		redirect('/projects/' . $id . ($new ? '#task-' . $new : ''));
	}

	public function deleteTask(int $id, int $taskId): void
	{
		$t = Db::one('SELECT * FROM project_tasks WHERE id = ? AND project_id = ?', [$taskId, $id]);
		if ($t) {
			Db::run('DELETE FROM project_tasks WHERE id = ?', [$taskId]);
			Activity::event('project', $id, 'Removed ' . ($t['parent_id'] ? 'sub-task' : 'task') . ' "' . $this->taskLabel($t) . '"'
				. ($t['done_date'] ? ' (done ' . fmt_date($t['done_date']) . ')' : ''));
			CustomerNotices::sync($id);
			flash('success', 'Removed "' . $t['name'] . '".');
		}
		redirect('/projects/' . $id . '#tasks');
	}

	// ------------------------------------------------------------------ comments

	public function comment(int $id): void
	{
		$this->find($id);
		$body = trim((string) ($_POST['body'] ?? ''));
		if ($body !== '') {
			$notified = !empty($_POST['customer_notified']);
			if ($notified) {
				// Telling the customer covers everything waiting in the Notify customer card, so it
				// clears like the card's own Customer notified button, the comment as its note. It is
				// cleared before the comment is saved, so the "No customer update" line is cleared,
				// not withdrawn.
				$ids = array_map(static fn (array $n) => (int) $n['id'], CustomerNotices::sync($id));
				$cleared = CustomerNotices::clear($id, $ids, 'notified', mb_substr($body, 0, 500), false);
				if ($cleared) {
					flash('success', 'Customer notified: cleared ' . $cleared . ' ' . ($cleared === 1 ? 'line' : 'lines') . ' in the Notify customer card.');
				}
			}
			Activity::comment('project', $id, $body, $notified);
			Db::update('projects', $id, ['updated_at' => now_utc()]);
			CustomerNotices::sync($id);
		}
		redirect('/projects/' . $id . '#log');
	}

	// ------------------------------------------------------------------ helpers

	private function taskLabel(array $t): string
	{
		if ($t['parent_id']) {
			$parent = Db::value('SELECT name FROM project_tasks WHERE id = ?', [$t['parent_id']]);
			return $parent . ' › ' . $t['name'];
		}
		return $t['name'];
	}

	/**
	 * Why a project can't be deleted: anything real recorded on it or linked to it.
	 * Meant for a project created by mistake (e.g. a lead entered before it was sold).
	 * @return string[]
	 */
	public static function deleteBlockers(int $id): array
	{
		$checks = [
			'a completed step or payment' => 'SELECT 1 FROM project_tasks WHERE project_id = ? AND done_date IS NOT NULL',
			'a comment' => "SELECT 1 FROM activity_log WHERE entity_type = 'project' AND entity_id = ? AND kind = 'comment' AND deleted_at IS NULL",
			'a service ticket' => 'SELECT 1 FROM service_tickets WHERE project_id = ?',
			'a commission record' => 'SELECT 1 FROM commissions WHERE project_id = ?',
			'a monitoring system' => 'SELECT 1 FROM monitor_sites WHERE project_id = ?',
			'a task' => 'SELECT 1 FROM todos WHERE project_id = ?',
			'a Pre-Sales opportunity' => 'SELECT 1 FROM presales_opportunities WHERE project_id = ?',
			'a production reference job' => 'SELECT 1 FROM production_refs WHERE project_id = ?',
		];
		$found = [];
		foreach ($checks as $label => $sql) {
			if (Db::value($sql, [$id])) {
				$found[] = $label;
			}
		}
		return $found;
	}

	public function delete(int $id): void
	{
		if (!Auth::isAdmin()) {
			View::render('errors/403', ['title' => 'Not allowed'], 'layout', 403);
			exit;
		}
		$p = $this->find($id);
		if ($blockers = self::deleteBlockers($id)) {
			flash('error', 'Project ' . $p['project_number'] . ' can\'t be deleted: it has ' . implode(', ', $blockers) . '.');
			redirect('/projects/' . $id . '/edit');
		}
		$label = $p['project_number'] . ' ' . $p['name'];
		Db::transaction(function () use ($id, $p, $label) {
			// The log goes too: SQLite can hand this id to the next new project
			Db::run("DELETE FROM activity_log WHERE entity_type = 'project' AND entity_id = ?", [$id]);
			Db::run('DELETE FROM projects WHERE id = ?', [$id]);
			if ($p['customer_id']) {
				Activity::event('organization', (int) $p['customer_id'], 'Deleted project ' . $label . ' (created ' . fmt_date(substr((string) $p['created_at'], 0, 10)) . ')');
			}
		});
		flash('success', 'Project ' . $label . ' deleted.');
		redirect('/projects');
	}

	private function find(int $id): array
	{
		$p = Projects::find($id);
		if (!$p) {
			View::render('errors/404', ['title' => 'Not found'], 'layout', 404);
			exit;
		}
		return $p;
	}
}
