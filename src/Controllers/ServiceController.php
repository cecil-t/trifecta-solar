<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Activity;
use App\Auth;
use App\Db;
use App\DriveFiles;
use App\MonitorTicket;
use App\Projects;
use App\Service;
use App\View;

/** Service tickets and their visits. Anyone can add and edit. */
final class ServiceController
{
	private const TRACKED = [
		'ticket_number' => 'Service #', 'opened_on' => 'Opened', 'customer_id' => 'Customer', 'project_id' => 'Original project',
		'site_street' => 'Site street', 'site_city' => 'City', 'site_state' => 'State', 'site_zip' => 'ZIP',
		'description' => 'Description', 'source' => 'Came from', 'trifecta_install' => 'Trifecta install',
		'coverage' => 'Coverage', 'owner_id' => 'Owner', 'scheduled_on' => 'Scheduled', 'completed_on' => 'Completed',
		'drive_url' => 'Drive folder', 'monitoring_url' => 'Monitoring portal', 'monitor_site_id' => 'Monitoring system', 'billing_note' => 'Billing note', 'bill_amount_cents' => 'Amount billed',
		'invoiced' => 'Invoiced', 'invoiced_on' => 'Invoice date', 'invoice_number' => 'Invoice #',
	];

	// ------------------------------------------------------------------ list

	public function index(): void
	{
		$tab = $_GET['tab'] ?? 'active';
		$q = trim((string) ($_GET['q'] ?? ''));
		if ($q !== '') {
			$tab = 'all'; // a search always looks across every ticket
		}
		[$addrSql, $addrParams] = \App\Address::searchLike(['t.site_street', 't.site_city', 't.site_zip'], $q);
		$rows = Db::all(
			"SELECT t.*, c.name AS customer_name, p.project_number, u.initials AS owner_initials, u.name AS owner_name, " . Service::visitColumns() . "
			 FROM service_tickets t
			 LEFT JOIN organizations c ON c.id = t.customer_id
			 LEFT JOIN projects p ON p.id = t.project_id
			 LEFT JOIN users u ON u.id = t.owner_id
			 WHERE 1 = 1" . ($q !== '' ? ' AND (t.ticket_number LIKE ? OR c.name LIKE ? OR t.description LIKE ? OR ' . $addrSql . ')' : '') . "
			 ORDER BY t.ticket_number DESC",
			$q !== '' ? [...array_fill(0, 3, '%' . $q . '%'), ...$addrParams] : []
		);
		$counts = ['active' => 0, 'to_invoice' => 0, 'done' => 0, 'all' => 0];
		$searching = $q !== '';
		$out = [];
		foreach ($rows as $t) {
			$t['status'] = Service::status($t);
			// Open keeps tickets ready to invoice too, so they aren't missed; they also have their own tab
			$active = in_array($t['status'], ['open', 'scheduled', 'to_invoice'], true);
			$counts['all']++;
			if ($active) {
				$counts['active']++;
			}
			if ($t['status'] === 'to_invoice' || $t['status'] === 'done') {
				$counts[$t['status']]++;
			}
			$keep = match ($tab) {
				'all' => true,
				'active' => $active,
				default => $t['status'] === $tab,
			};
			if ($keep) {
				$out[] = $t;
			}
		}
		// Remember this list (tab, search) so a ticket's back link returns to it.
		$_SESSION['service_list'] = '/service' . (($qs = (string) ($_SERVER['QUERY_STRING'] ?? '')) !== '' ? '?' . $qs : '');

		View::render('service/index', ['title' => 'Service', 'rows' => $out, 'counts' => $counts, 'tab' => $tab, 'q' => $q, 'searching' => $searching]);
	}

	// ------------------------------------------------------------------ create / edit

	/**
	 * A new ticket starts with one question, what system it is about: a project, a monitoring
	 * system, an existing customer without a project, or a new customer. The search box posts
	 * pick=p:12 / m:5 / c:7 / new, which becomes ?project= / ?monitor= / ?customer= / ?new=1.
	 */
	public function create(): void
	{
		$pick = (string) ($_GET['pick'] ?? '');
		if (preg_match('/^([pmc]):(\d+)$/', $pick, $m)) {
			redirect('/service/new?' . ['p' => 'project', 'm' => 'monitor', 'c' => 'customer'][$m[1]] . '=' . $m[2]);
		}
		if ($pick === 'new') {
			redirect('/service/new?new=1');
		}
		$t = ['ticket_number' => Service::nextNumber(), 'opened_on' => date('Y-m-d'), 'site_state' => 'PA', 'owner_id' => Auth::id()];
		$mode = null;
		$monitor = null;
		if ($mid = (int) ($_GET['monitor'] ?? 0)) {
			if ($open = MonitorTicket::openTickets([$mid])[$mid] ?? null) {
				flash('info', 'Service ticket ' . $open['ticket_number'] . ' is already open for this system.');
				redirect('/service/' . $open['id']);
			}
			if ($monitor = MonitorTicket::prefill($mid)) {
				$t = array_merge($t, $monitor['ticket']);
				$mode = !empty($t['project_id']) ? 'project' : (!empty($t['customer_id']) ? 'customer' : 'new');
				if ($mode === 'new') {
					$t['customer_id'] = 'new';
				}
			}
		} elseif ($pid = (int) ($_GET['project'] ?? 0)) {
			if ($p = Projects::find($pid)) {
				$t += ['project_id' => $pid, 'customer_id' => $p['customer_id'], 'trifecta_install' => 1];
				$mode = 'project';
			}
		} elseif ($cid = (int) ($_GET['customer'] ?? 0)) {
			$c = Db::one("SELECT * FROM organizations WHERE id = ? AND type = 'customer'", [$cid]);
			if ($c) {
				$t['customer_id'] = $cid;
				foreach (['street', 'city', 'state', 'zip'] as $f) {
					if (trim((string) $c[$f]) !== '') {
						$t['site_' . $f] = $c[$f];
					}
				}
				$mode = 'customer';
			}
		} elseif (!empty($_GET['new'])) {
			$t['customer_id'] = 'new';
			$mode = 'new';
		}
		$this->form($t, null, $monitor, $mode);
	}

	public function edit(int $id): void
	{
		$this->form($this->find($id), $id);
	}

	/**
	 * @param ?string $mode new tickets only: null (still picking the system), project, customer or new
	 */
	private function form(array $t, ?int $id, ?array $monitor = null, ?string $mode = null): void
	{
		if ($old = $_SESSION['old_service'] ?? null) {
			$t = array_merge($t, $old);
			unset($_SESSION['old_service']);
		}
		$ctx = $id === null && !empty($t['project_id']) ? Service::projectContext((int) $t['project_id'], (int) ($t['customer_id'] ?? 0) ?: null) : null;
		if ($id === null && $ctx) {
			// A new ticket for a project: the project's address, and its one monitoring system
			foreach (['street', 'city', 'state', 'zip'] as $f) {
				$t['site_' . $f] = $ctx['project']['site_' . $f];
			}
			if (empty($t['monitor_site_id']) && count($ctx['sites']) === 1) {
				$t['monitor_site_id'] = (int) $ctx['sites'][0]['id'];
			}
		}
		[$suggest, $why] = $ctx ? [$ctx['coverage'], $ctx['coverage_why']]
			: Service::suggestCoverage(null, isset($t['trifecta_install']) && $t['trifecta_install'] !== '' && $t['trifecta_install'] !== null ? (int) $t['trifecta_install'] : null);
		if ($id === null && empty($t['coverage']) && $suggest) {
			$t['coverage'] = $suggest;
		}
		$customer = ($cid = (int) ($t['customer_id'] ?? 0)) ? Db::one('SELECT id, name, city FROM organizations WHERE id = ?', [$cid]) : null;
		View::render('service/form', [
			'title' => $id ? 'Edit ' . $t['ticket_number'] : 'New service ticket',
			't' => $t, 'id' => $id, 'mode' => $mode, 'ctx' => $ctx, 'customer' => $customer,
			'coverageWhy' => $id === null && $suggest ? $why : '',
			'users' => Projects::users(),
			'customers' => $id ? Projects::orgs('customer') : [],
			'projects' => $id ? Service::projects() : [],
			'customerProjects' => $id === null && $mode === 'customer' && $cid ? Db::all('SELECT id, project_number, name FROM projects WHERE customer_id = ? ORDER BY project_number DESC', [$cid]) : [],
			'picker' => $id === null && $mode === null ? Service::pickerChoices() : [],
			'monitorChoices' => MonitorTicket::choices($t),
			'monitor' => $monitor,
			'formUrl' => (string) ($_SERVER['REQUEST_URI'] ?? '/service/new'),
		]);
	}

	/** The monitored system a ticket came from, for the line naming it on the form. */
	private static function monitorSite(int $id): ?array
	{
		$s = Db::one('SELECT * FROM monitor_sites WHERE id = ?', [$id]);
		if ($s) {
			$s['vendor_label'] = \App\MonitorCollector::VENDORS[$s['vendor']] ?? $s['vendor'];
			$s['display_name'] = $s['name'] !== '' ? $s['name'] : $s['vendor_site_id'];
		}
		return $s;
	}

	public function store(): void
	{
		try {
			$id = Db::transaction(function () {
				$data = $this->input(null);
				$data['created_by'] = Auth::id();
				$id = Db::insert('service_tickets', $data);
				$site = $data['monitor_site_id'] ? self::monitorSite((int) $data['monitor_site_id']) : null;
				Activity::event('service', $id, 'Opened service ticket ' . $data['ticket_number']
					. ($site ? ' from a ' . $site['vendor_label'] . ' monitoring alert (' . $site['display_name'] . ')' : ''));
				MonitorTicket::linkProject($data['monitor_site_id'], $data['project_id']);
				return $id;
			});
		} catch (\InvalidArgumentException $e) {
			$_SESSION['old_service'] = $_POST;
			flash('error', $e->getMessage());
			redirect(local_path((string) ($_POST['form_url'] ?? ''), '/service/new'));
		}
		flash('success', 'Service ticket opened. Schedule or add visits below.');
		redirect('/service/' . $id);
	}

	public function update(int $id): void
	{
		$before = $this->find($id);
		try {
			Db::transaction(function () use ($id, $before) {
				$data = $this->input($id);
				Db::update('service_tickets', $id, $data + ['updated_at' => now_utc()]);
				Activity::changes('service', $id, $before, $data, self::TRACKED, $this->formatters());
				MonitorTicket::linkProject($data['monitor_site_id'], $data['project_id']);
			});
		} catch (\InvalidArgumentException $e) {
			$_SESSION['old_service'] = $_POST;
			flash('error', $e->getMessage());
			redirect('/service/' . $id . '/edit');
		}
		flash('success', 'Saved.');
		self::archiveIfClosed($id);
		redirect('/service/' . $id);
	}

	/** Quick actions from the ticket page: work complete, invoiced, billing note. */
	public function quick(int $id): void
	{
		$before = $this->find($id);
		$data = [];
		$action = (string) ($_POST['action'] ?? '');
		if ($action === 'complete') {
			$date = Projects::parseDate($_POST['completed_on'] ?? '') ?? date('Y-m-d');
			if ($error = $this->completeError($before, $date)) {
				flash('error', $error);
				redirect('/service/' . $id);
			}
			$data['completed_on'] = $date;
		}
		if ($action === 'coverage') {
			if (!array_key_exists((string) ($_POST['coverage'] ?? ''), Service::COVERAGE)) {
				flash('error', 'Choose the coverage.');
				redirect('/service/' . $id . '#billing');
			}
			$data['coverage'] = (string) $_POST['coverage'];
		}
		if ($action === 'invoiced') {
			$data['invoiced'] = 1;
			$data['invoiced_on'] = Projects::parseDate($_POST['invoiced_on'] ?? '') ?? date('Y-m-d');
			$data['invoice_number'] = trim((string) ($_POST['invoice_number'] ?? '')) ?: $before['invoice_number'];
			if (($amt = Projects::parseMoney($_POST['bill_amount'] ?? '')) !== null) {
				$data['bill_amount_cents'] = $amt;
			}
			if (($data['bill_amount_cents'] ?? $before['bill_amount_cents']) === null) {
				flash('error', 'Enter the amount billed.');
				redirect('/service/' . $id . '#billing');
			}
		}
		if ($action === 'note') {
			$note = trim((string) ($_POST['billing_note'] ?? ''));
			$data['billing_note'] = $note !== '' ? mb_substr($note, 0, 1000) : null;
		}
		if ($data) {
			Db::update('service_tickets', $id, $data + ['updated_at' => now_utc()]);
			Activity::changes('service', $id, $before, $data, self::TRACKED, $this->formatters());
			flash('success', match (true) {
				$action === 'complete' && Service::needsInvoice($data + $before) => 'Work complete. The ticket is now ready to invoice.',
				$action === 'complete' => 'Work complete. The ticket is closed.',
				$action === 'invoiced' => 'Invoiced. The ticket is closed.',
				default => 'Saved.',
			});
			self::archiveIfClosed($id);
		}
		redirect('/service/' . $id . (in_array($action, ['note', 'coverage'], true) ? '#billing' : ''));
	}

	/**
	 * Why the work can't be marked complete yet, or null: coverage must be set and no scheduled
	 * visit may be waiting.
	 */
	private function completeError(array $t, string $date): ?string
	{
		if (!$t['coverage']) {
			return 'Choose the coverage first, so the ticket is billed or closed correctly.';
		}
		$waiting = Db::value('SELECT visit_date FROM service_visits WHERE ticket_id = ? AND confirmed = 0 ORDER BY visit_date LIMIT 1', [(int) $t['id']]);
		if ($waiting) {
			return 'The visit scheduled for ' . fmt_date((string) $waiting) . ' is still waiting. Confirm it or remove it first.';
		}
		if ($date < (string) $t['opened_on']) {
			return 'Work complete can\'t be before the ticket was opened (' . fmt_date((string) $t['opened_on']) . ').';
		}
		return null;
	}

	private function input(?int $id): array
	{
		$s = static fn (string $k) => ($v = trim((string) ($_POST[$k] ?? ''))) === '' ? null : $v;
		$enum = static fn (string $k, array $allowed) => in_array($_POST[$k] ?? '', $allowed, true) ? $_POST[$k] : null;
		$int = static fn (string $k) => ($v = (int) ($_POST[$k] ?? 0)) > 0 ? $v : null;

		$data = [
			'ticket_number' => strtoupper((string) $s('ticket_number')),
			'opened_on' => Projects::parseDate($_POST['opened_on'] ?? ''),
			'customer_id' => $int('customer_id'),
			'project_id' => $int('project_id'),
			'site_street' => $s('site_street'), 'site_city' => $s('site_city'),
			'site_state' => strtoupper((string) $s('site_state')) ?: null, 'site_zip' => $s('site_zip'),
			'description' => (string) $s('description'),
			'source' => $enum('source', array_keys(Service::SOURCES)),
			'trifecta_install' => ($_POST['trifecta_install'] ?? '') === '' ? null : (int) ((string) $_POST['trifecta_install'] === '1'),
			'coverage' => $enum('coverage', array_keys(Service::COVERAGE)),
			'owner_id' => $int('owner_id'),
			'monitoring_url' => $s('monitoring_url'),
		];
		// The Drive folder is on the edit form only; billing fields only once the work is complete
		if (array_key_exists('drive_url', $_POST)) {
			$data['drive_url'] = $s('drive_url');
		}
		$dates = ['opened_on'];
		if (!empty($_POST['billing_fields'])) {
			$data += [
				'completed_on' => Projects::parseDate($_POST['completed_on'] ?? ''),
				'billing_note' => $s('billing_note'),
				'bill_amount_cents' => Projects::parseMoney($_POST['bill_amount'] ?? ''),
				'invoiced' => empty($_POST['invoiced']) ? 0 : 1,
				'invoiced_on' => Projects::parseDate($_POST['invoiced_on'] ?? ''),
				'invoice_number' => $s('invoice_number'),
			];
			$dates = ['opened_on', 'completed_on', 'invoiced_on'];
			if ($data['invoiced_on'] || $data['invoice_number']) {
				$data['invoiced'] = 1;
			}
		}
		foreach ($dates as $k) {
			if (trim((string) ($_POST[$k] ?? '')) !== '' && $data[$k] === null) {
				throw new \InvalidArgumentException('Use a date like ' . date('m/d/Y') . ' for ' . strtolower(self::TRACKED[$k]) . '.');
			}
		}
		if (!preg_match('/^S\d{5,}$/', $data['ticket_number'])) {
			throw new \InvalidArgumentException('Service # should look like ' . Service::nextNumber() . '.');
		}
		if (Db::value('SELECT id FROM service_tickets WHERE ticket_number = ? AND id <> ?', [$data['ticket_number'], $id ?? 0])) {
			throw new \InvalidArgumentException('Service # ' . $data['ticket_number'] . ' is already used.');
		}
		if ($data['opened_on'] === null) {
			throw new \InvalidArgumentException('Enter the date the request came in.');
		}
		if ($data['description'] === '') {
			throw new \InvalidArgumentException('Describe the problem or request.');
		}
		if ($data['coverage'] === null) {
			throw new \InvalidArgumentException('Choose the coverage: Billable, Warranty, SolarInsure or Closeout. It decides whether the ticket gets invoiced.');
		}
		foreach (['drive_url' => 'The Drive folder link', 'monitoring_url' => 'The monitoring portal link'] as $k => $label) {
			if (isset($data[$k]) && ($error = link_error($label, $data[$k]))) {
				throw new \InvalidArgumentException($error);
			}
		}
		// The monitored system the ticket is about: picked on the form, or set by Open ticket on the Monitor page.
		$mid = $int('monitor_site_id');
		$site = $mid ? Db::one('SELECT id, vendor, vendor_site_id FROM monitor_sites WHERE id = ?', [$mid]) : null;
		if ($mid && !$site) {
			throw new \InvalidArgumentException('That monitoring system is no longer in the tracker. Pick another, or None.');
		}
		$data['monitor_site_id'] = $site ? (int) $site['id'] : null;
		if ($site && $data['monitoring_url'] === null) {
			$data['monitoring_url'] = MonitorTicket::portalUrl((string) $site['vendor'], (string) $site['vendor_site_id']);
		}

		// No customer chosen but a project is: the project's customer
		if (!$data['customer_id'] && ($_POST['customer_id'] ?? '') !== 'new' && $data['project_id']) {
			$data['customer_id'] = (int) Db::value('SELECT customer_id FROM projects WHERE id = ?', [$data['project_id']]) ?: null;
		}
		// A project is our install, and the site is the project's address
		if ($data['project_id']) {
			$p = Projects::find($data['project_id']);
			if (!$p) {
				throw new \InvalidArgumentException('That project is no longer in the tracker.');
			}
			$data['trifecta_install'] = 1;
			foreach (['street', 'city', 'state', 'zip'] as $f) {
				$data['site_' . $f] = $p['site_' . $f];
			}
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
				'street' => $data['site_street'], 'city' => $data['site_city'], 'state' => $data['site_state'], 'zip' => $data['site_zip'],
				'created_by' => Auth::id(),
			]);
			if (!$dupe) {
				Activity::event('organization', (int) $data['customer_id'], 'Customer added from a service ticket');
			}
		}
		if (!$data['customer_id']) {
			throw new \InvalidArgumentException('Choose the customer, or add a new one.');
		}
		return $data;
	}

	private function formatters(): array
	{
		$date = static fn ($v) => fmt_date($v);
		return [
			'customer_id' => static fn ($v) => (string) Db::value('SELECT name FROM organizations WHERE id = ?', [$v]),
			'project_id' => static fn ($v) => (string) Db::value("SELECT project_number || ' ' || name FROM projects WHERE id = ?", [$v]),
			'monitor_site_id' => static fn ($v) => MonitorTicket::label((int) $v),
			'owner_id' => static fn ($v) => (string) Db::value('SELECT name FROM users WHERE id = ?', [$v]),
			'source' => static fn ($v) => Service::SOURCES[$v] ?? $v,
			'coverage' => static fn ($v) => Service::COVERAGE[$v] ?? $v,
			'trifecta_install' => static fn ($v) => (int) $v ? 'Yes' : 'No',
			'invoiced' => static fn ($v) => (int) $v ? 'Yes' : 'No',
			'bill_amount_cents' => static fn ($v) => Projects::money((int) $v),
			'opened_on' => $date, 'completed_on' => $date, 'invoiced_on' => $date,
		];
	}

	// ------------------------------------------------------------------ detail

	public function show(int $id): void
	{
		$t = $this->find($id);
		$commentsOnly = Activity::commentsOnlyView('service', $id);
		$contacts = Db::all("SELECT * FROM contacts WHERE owner_type = 'organization' AND owner_id = ? AND is_active = 1 ORDER BY is_primary DESC, name", [$t['customer_id'] ?? 0]);
		$history = $t['customer_id'] ? Db::all(
			'SELECT id, ticket_number, opened_on, description FROM service_tickets WHERE customer_id = ? AND id <> ? ORDER BY opened_on DESC LIMIT 10',
			[$t['customer_id'], $id]
		) : [];
		View::render('service/show', [
			'title' => $t['ticket_number'] . ' ' . ($t['customer_name'] ?? ''),
			'listUrl' => ($_SESSION['service_list'] ?? '/service') . '#ticket-' . $id,
			't' => $t, 'visits' => Service::visits($id), 'scheduled' => Service::scheduledVisits($id), 'todos' => \App\Todos::forService($id), 'contacts' => $contacts, 'history' => $history,
			'activity' => Activity::feed('service', $id, $commentsOnly), 'commentsOnly' => $commentsOnly,
		]);
	}

	/** The printable one-page field service sheet the crew takes to the site. */
	public function sheet(int $id): void
	{
		$t = $this->find($id);
		View::render('service/sheet', [
			'title' => $t['ticket_number'] . ' field service sheet',
			't' => $t,
		] + \App\FieldSheet::data($t), 'print_layout');
	}

	public function comment(int $id): void
	{
		$this->find($id);
		$body = trim((string) ($_POST['body'] ?? ''));
		if ($body !== '') {
			Activity::comment('service', $id, $body);
			Db::update('service_tickets', $id, ['updated_at' => now_utc()]);
		}
		redirect('/service/' . $id . '#log');
	}

	// ------------------------------------------------------------------ visits

	/**
	 * One visit is one trip. A visit dated after today is scheduled: it waits above the Visits list
	 * until someone confirms it after the trip. Today or earlier goes straight into Visits.
	 * "This finished the job" on a confirmed visit marks the work complete on the visit's date.
	 */
	public function addVisit(int $id): void
	{
		$t = $this->find($id);
		try {
			$v = $this->visitInput('add');
		} catch (\InvalidArgumentException $e) {
			flash('error', $e->getMessage());
			redirect('/service/' . $id . '#visits');
		}
		Db::insert('service_visits', $v + ['ticket_id' => $id, 'trips' => 1, 'created_by' => Auth::id()]);
		Db::update('service_tickets', $id, ['updated_at' => now_utc()]);
		Activity::event('service', $id, ($v['confirmed'] ? 'Added visit: ' : 'Scheduled visit: ') . $this->visitSummary($v));
		$this->finishFromVisit($t, $v);
		redirect('/service/' . $id . '#visits');
	}

	/**
	 * Saves a visit row. action confirm: a scheduled visit happened (date today or earlier);
	 * schedule: change a scheduled visit's date, crew or plan; anything else edits a confirmed visit.
	 */
	public function updateVisit(int $id, int $visitId): void
	{
		$t = $this->find($id);
		$before = $this->visit($id, $visitId);
		$action = (string) ($_POST['action'] ?? '');
		$action = (int) $before['confirmed'] ? 'edit' : (in_array($action, ['confirm', 'schedule'], true) ? $action : 'schedule');
		try {
			$v = $this->visitInput($action);
		} catch (\InvalidArgumentException $e) {
			flash('error', $e->getMessage());
			redirect('/service/' . $id . '#visits');
		}
		Db::update('service_visits', $visitId, $v + ['updated_at' => now_utc()]);
		$after = $v + $before;
		if ($action === 'confirm') {
			Activity::event('service', $id, 'Confirmed visit: ' . $this->visitSummary($after));
			$this->finishFromVisit($t, $after);
		} elseif ($this->visitSummary($before) !== $this->visitSummary($after)) {
			Activity::event('service', $id, 'Changed ' . ($action === 'schedule' ? 'scheduled ' : '') . 'visit from "' . $this->visitSummary($before) . '" to "' . $this->visitSummary($after) . '"');
		}
		redirect('/service/' . $id . '#visits');
	}

	public function deleteVisit(int $id, int $visitId): void
	{
		$before = $this->visit($id, $visitId);
		Db::run('DELETE FROM service_visits WHERE id = ?', [$visitId]);
		Activity::event('service', $id, 'Removed ' . ((int) $before['confirmed'] ? '' : 'scheduled ') . 'visit: ' . $this->visitSummary($before));
		redirect('/service/' . $id . '#visits');
	}

	/** "This finished the job" was checked on a confirmed visit: work complete on its date. */
	private function finishFromVisit(array $t, array $v): void
	{
		if (empty($_POST['finished']) || !(int) $v['confirmed'] || $t['completed_on']) {
			return;
		}
		$t = $this->find((int) $t['id']);
		if ($error = $this->completeError($t, (string) $v['visit_date'])) {
			flash('error', 'The visit is saved, but the work is not marked complete. ' . $error);
			return;
		}
		$data = ['completed_on' => (string) $v['visit_date'], 'updated_at' => now_utc()];
		Db::update('service_tickets', (int) $t['id'], $data);
		Activity::changes('service', (int) $t['id'], $t, $data, self::TRACKED, $this->formatters());
		flash('success', Service::needsInvoice($t) ? 'Work complete. The ticket is now ready to invoice.' : 'Work complete. The ticket is closed.');
		self::archiveIfClosed((int) $t['id']);
	}

	/** A ticket that just closed: its Drive folder moves to the archive when auto archive is on. */
	private static function archiveIfClosed(int $id): void
	{
		if ($warning = DriveFiles::afterTicketSave($id)) {
			flash('error', $warning);
		}
	}

	/** @param string $action add, confirm, schedule or edit */
	private function visitInput(string $action): array
	{
		$raw = trim((string) ($_POST['visit_date'] ?? ''));
		$date = Projects::parseDate($raw);
		if ($raw === '') {
			throw new \InvalidArgumentException('Enter the visit date.');
		}
		if (!$date) {
			throw new \InvalidArgumentException('Use a date like ' . date('m/d/Y') . ' for the visit.');
		}
		$future = $date > date('Y-m-d');
		$text = static fn (string $k, int $max = 1000) => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $max) ?: null;
		$hours = Projects::parseNumber($_POST['man_hours'] ?? '');
		$parts = Projects::parseMoney($_POST['parts'] ?? '');

		if ($action === 'add') {
			$action = $future ? 'add_scheduled' : 'add_done';
		}
		if (in_array($action, ['add_scheduled', 'schedule'], true)) {
			if ($action === 'add_scheduled' && ($hours !== null || $parts !== null)) {
				throw new \InvalidArgumentException('That date is in the future, so this is a scheduled visit, and it has no man-hours or parts yet. Leave those blank, or use the date the visit happened.');
			}
			return [
				'visit_date' => $date, 'confirmed' => 0, 'crew' => $text('crew', 200),
				'plan' => $action === 'add_scheduled' ? $text('note') : $text('plan'),
			];
		}
		if ($future) {
			throw new \InvalidArgumentException($action === 'confirm'
				? 'That date hasn\'t come yet. Change it to the day of the visit, or save it as scheduled.'
				: 'A visit that already happened can\'t be dated in the future.');
		}
		if ($hours !== null && ($hours < 0 || $hours > 500)) {
			throw new \InvalidArgumentException('Man-hours should be between 0 and 500.');
		}
		if ($parts !== null && ($parts < 0 || $parts > 10000000)) {
			throw new \InvalidArgumentException('Parts cost should be between $0 and $100,000.');
		}
		$v = [
			'visit_date' => $date,
			'crew' => $text('crew', 200),
			'man_hours' => $hours,
			'parts_cents' => $parts,
			'parts_note' => $text('parts_note', 200),
			'note' => $text('note'),
		];
		if ($action !== 'edit') {
			$v['confirmed'] = 1;
		}
		return $v;
	}

	private function visitSummary(array $v): string
	{
		$parts = [$v['visit_date'] ? fmt_date($v['visit_date']) : 'no date'];
		if (!(int) ($v['confirmed'] ?? 1)) {
			if (!empty($v['crew'])) {
				$parts[] = $v['crew'];
			}
			if (!empty($v['plan'])) {
				$parts[] = $v['plan'];
			}
			return implode(', ', $parts);
		}
		if (($v['man_hours'] ?? null) !== null) {
			$parts[] = Service::hours((float) $v['man_hours']) . ' man-hours';
		}
		if ((int) ($v['trips'] ?? 1) !== 1) {
			$parts[] = (int) $v['trips'] . ' trips';
		}
		if (($v['parts_cents'] ?? null) !== null) {
			$parts[] = Projects::money((int) $v['parts_cents']) . ' parts' . (!empty($v['parts_note']) ? ' (' . $v['parts_note'] . ')' : '');
		}
		if (!empty($v['crew'])) {
			$parts[] = $v['crew'];
		}
		return implode(', ', $parts);
	}

	private function visit(int $id, int $visitId): array
	{
		$v = Db::one('SELECT * FROM service_visits WHERE id = ? AND ticket_id = ?', [$visitId, $id]);
		if (!$v) {
			redirect('/service/' . $id);
		}
		return $v;
	}

	/**
	 * Delete a ticket that turned out to be nothing, with its visits and log. Admins only. A note
	 * stays on the linked project's log (or the customer's) so there's a record it existed.
	 */
	public function delete(int $id): void
	{
		if (!Auth::isAdmin()) {
			View::render('errors/403', ['title' => 'Not allowed'], 'layout', 403);
			exit;
		}
		$t = $this->find($id);
		$desc = trim(preg_replace('/\s+/', ' ', (string) $t['description']));
		$note = 'Deleted service ticket ' . $t['ticket_number'] . ' (opened ' . fmt_date((string) $t['opened_on']) . ')'
			. ($desc !== '' ? ': ' . mb_strimwidth($desc, 0, 160, '...') : '');
		Db::transaction(function () use ($id, $t, $note) {
			// The log goes too: SQLite can hand this id to the next new ticket
			Db::run("DELETE FROM activity_log WHERE entity_type = 'service' AND entity_id = ?", [$id]);
			Db::run('DELETE FROM service_visits WHERE ticket_id = ?', [$id]);
			Db::run('UPDATE todos SET service_id = NULL WHERE service_id = ?', [$id]);
			Db::run('DELETE FROM service_tickets WHERE id = ?', [$id]);
			if ($t['project_id']) {
				Activity::event('project', (int) $t['project_id'], $note);
			} elseif ($t['customer_id']) {
				Activity::event('organization', (int) $t['customer_id'], $note);
			}
		});
		flash('success', 'Service ticket ' . $t['ticket_number'] . ' deleted.');
		redirect('/service');
	}

	private function find(int $id): array
	{
		$t = Service::find($id);
		if (!$t) {
			View::render('errors/404', ['title' => 'Not found'], 'layout', 404);
			exit;
		}
		return $t;
	}
}
