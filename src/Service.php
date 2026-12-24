<?php
declare(strict_types=1);

namespace App;

/** Service tickets: numbering, lookups, derived status and visit totals. */
final class Service
{
	/** closeout: a truck roll that finishes one of our installs after inspection; never invoiced. */
	public const COVERAGE = ['billable' => 'Billable', 'warranty' => 'Warranty', 'solarinsure' => 'SolarInsure', 'closeout' => 'Closeout'];
	public const SOURCES = [
		'customer' => 'Customer request', 'monitoring' => 'Monitoring portal',
		'trifecta' => 'Found by Trifecta', 'other' => 'Other',
	];
	/** done is the closed state: work complete and, when it needs one, invoiced. */
	public const STATUS_LABELS = [
		'open' => 'Open', 'scheduled' => 'Scheduled', 'to_invoice' => 'Ready to invoice', 'done' => 'Closed',
	];

	/**
	 * Visit columns for a ticket query whose service_tickets alias is t: confirmed visit totals,
	 * scheduled_on (the earliest scheduled visit not yet confirmed) and confirm_due (scheduled
	 * visits whose day has come and still need confirming).
	 */
	public static function visitColumns(): string
	{
		$today = date('Y-m-d');
		return "(SELECT COALESCE(SUM(trips), 0) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS trips,
			(SELECT COALESCE(SUM(man_hours), 0) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS man_hours,
			(SELECT COALESCE(SUM(parts_cents), 0) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS parts_cents,
			(SELECT COUNT(*) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS visit_count,
			(SELECT MIN(visit_date) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 0) AS scheduled_on,
			(SELECT COUNT(*) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 0 AND v.visit_date <= '" . $today . "') AS confirm_due,
			COALESCE((SELECT MAX(COALESCE(a.edited_at, a.created_at)) FROM activity_log a
				WHERE a.entity_type = 'service' AND a.entity_id = t.id AND a.deleted_at IS NULL), t.updated_at, t.created_at) AS last_activity";
	}

	/** Next S + YY + NNN number for the current year. */
	public static function nextNumber(): string
	{
		$yy = date('y');
		$max = Db::value(
			"SELECT MAX(CAST(SUBSTR(ticket_number, 4) AS INTEGER)) FROM service_tickets WHERE ticket_number GLOB ?",
			['S' . $yy . '[0-9][0-9][0-9]*']
		);
		return 'S' . $yy . str_pad((string) ((int) $max + 1), 3, '0', STR_PAD_LEFT);
	}

	/**
	 * Ticket counts the way the Service tabs count them (open includes scheduled).
	 * @return array{all:int,open:int,to_invoice:int,done:int}
	 */
	public static function counts(): array
	{
		$counts = ['all' => 0, 'open' => 0, 'to_invoice' => 0, 'done' => 0];
		foreach (Db::all('SELECT t.coverage, t.completed_on, t.invoiced, ' . self::visitColumns() . ' FROM service_tickets t') as $t) {
			$st = self::status($t);
			$counts['all']++;
			$counts[$st === 'scheduled' ? 'open' : $st]++;
		}
		return $counts;
	}

	/** Days without a comment or change before a ticket that isn't closed counts as stale. */
	public const STALE_DAYS = 14;

	/**
	 * Stale: not closed, and nothing on its log (comment, field change, visit) for STALE_DAYS.
	 * A ticket waiting on a visit scheduled for today or later isn't stale.
	 */
	public static function isStale(array $t): bool
	{
		if (self::status($t) === 'done' || empty($t['last_activity'])) {
			return false;
		}
		if (!empty($t['scheduled_on']) && $t['scheduled_on'] >= date('Y-m-d')) {
			return false;
		}
		return strtotime((string) $t['last_activity']) < time() - self::STALE_DAYS * 86400;
	}

	/** Billable and SolarInsure work gets invoiced; Warranty and Closeout work does not. */
	public static function needsInvoice(array $t): bool
	{
		return in_array($t['coverage'], ['billable', 'solarinsure'], true);
	}

	/**
	 * open: still being worked; scheduled: has a scheduled visit not yet confirmed;
	 * to_invoice: work complete, needs an invoice, not invoiced yet; done: closed (work complete,
	 * and invoiced when it needs an invoice).
	 */
	public static function status(array $t): string
	{
		if (empty($t['completed_on'])) {
			return !empty($t['scheduled_on']) ? 'scheduled' : 'open';
		}
		return self::needsInvoice($t) && !(int) $t['invoiced'] ? 'to_invoice' : 'done';
	}

	/** The status chip for lists and the ticket page: a scheduled visit shows its date, or asks to be confirmed once its day comes. */
	public static function chip(array $t): string
	{
		return match (self::status($t)) {
			'open' => '<span class="chip chip-blue">Open</span>',
			'scheduled' => (int) ($t['confirm_due'] ?? 0) > 0
				? '<span class="chip chip-orange">Visit to confirm</span>'
				: '<span class="chip chip-blue">Scheduled ' . e(fmt_date((string) $t['scheduled_on'])) . '</span>',
			'to_invoice' => '<span class="chip chip-orange">Ready to invoice</span>',
			default => '<span class="chip chip-green">Closed</span>',
		};
	}

	public static function find(int $id): ?array
	{
		return Db::one(
			"SELECT t.*, c.name AS customer_name, c.phone AS customer_phone, c.email AS customer_email, p.project_number, p.name AS project_name,
					u.name AS owner_name, u.initials AS owner_initials, " . self::visitColumns() . "
			 FROM service_tickets t
			 LEFT JOIN organizations c ON c.id = t.customer_id
			 LEFT JOIN projects p ON p.id = t.project_id
			 LEFT JOIN users u ON u.id = t.owner_id
			 WHERE t.id = ?",
			[$id]
		);
	}

	public static function visits(int $ticketId): array
	{
		return Db::all('SELECT * FROM service_visits WHERE ticket_id = ? AND confirmed = 1 ORDER BY visit_date IS NULL, visit_date, id', [$ticketId]);
	}

	/** Scheduled visits not yet confirmed, soonest first. */
	public static function scheduledVisits(int $ticketId): array
	{
		return Db::all('SELECT * FROM service_visits WHERE ticket_id = ? AND confirmed = 0 ORDER BY visit_date, id', [$ticketId]);
	}

	public static function siteLine(array $t): string
	{
		return trim(implode(', ', array_filter([
			trim((string) ($t['site_street'] ?? '')), trim((string) ($t['site_city'] ?? '')),
			trim(($t['site_state'] ?? '') . ' ' . ($t['site_zip'] ?? '')),
		])));
	}

	public static function hours(?float $h): string
	{
		if ($h === null) {
			return '';
		}
		return rtrim(rtrim(number_format($h, 2), '0'), '.');
	}

	public static function projects(): array
	{
		return Db::all('SELECT p.id, p.project_number, p.name, p.customer_id, p.site_street, p.site_city FROM projects p ORDER BY p.project_number DESC');
	}

	/**
	 * Everything the new ticket's "What system is this about?" search can pick, as grouped options.
	 * Labels carry the address and vendor ID so any of them finds the record. A monitoring system
	 * linked to a project and a customer who has a project are fallbacks: the search lists them only
	 * when no project matches, so the project is what gets picked.
	 *
	 * @return array<string,array<string,array{label:string,fallback:bool}>> group label => [value => option]
	 */
	public static function pickerChoices(): array
	{
		$place = static fn (array $r) => trim(implode(', ', array_filter([trim((string) ($r['street'] ?? '')), trim((string) ($r['city'] ?? ''))])));
		$out = ['Projects' => [], 'Monitoring systems' => [], 'Customers' => []];
		foreach (Db::all('SELECT p.id, p.project_number, p.name, p.site_street AS street, p.site_city AS city, c.name AS customer
				FROM projects p LEFT JOIN organizations c ON c.id = p.customer_id ORDER BY p.project_number DESC') as $p) {
			$name = (string) $p['name'];
			$extra = array_filter([$p['customer'] && stripos($name, (string) $p['customer']) === false ? $p['customer'] : null, $place($p)]);
			$out['Projects']['p:' . $p['id']] = ['label' => $p['project_number'] . ' ' . $name . ($extra ? ' - ' . implode(', ', $extra) : ''), 'fallback' => false];
		}
		foreach (Db::all('SELECT id, vendor, vendor_site_id, name, site_street AS street, site_city AS city, project_id FROM monitor_sites ORDER BY name COLLATE NOCASE, vendor_site_id') as $m) {
			$vendor = MonitorCollector::VENDORS[$m['vendor']] ?? $m['vendor'];
			$where = $place($m);
			$out['Monitoring systems']['m:' . $m['id']] = [
				'label' => ($m['name'] !== '' ? $m['name'] . ' - ' : '') . $vendor . ' ID ' . $m['vendor_site_id'] . ($where !== '' ? ', ' . $where : ''),
				'fallback' => (int) $m['project_id'] > 0,
			];
		}
		foreach (Db::all("SELECT o.id, o.name, o.street, o.city, EXISTS (SELECT 1 FROM projects p WHERE p.customer_id = o.id) AS has_project
				FROM organizations o WHERE o.type = 'customer' ORDER BY o.name COLLATE NOCASE") as $c) {
			$where = $place($c);
			$out['Customers']['c:' . $c['id']] = ['label' => $c['name'] . ($where !== '' ? ' - ' . $where : ''), 'fallback' => (bool) $c['has_project']];
		}
		return $out;
	}

	/**
	 * What a new ticket shows about the project it is for: size, warranty, monitoring systems,
	 * Drive folder and earlier tickets, plus the suggested coverage.
	 */
	public static function projectContext(int $projectId, ?int $customerId = null): ?array
	{
		$p = Projects::find($projectId);
		if (!$p) {
			return null;
		}
		$id = (int) $p['id'];
		$kw = (float) Db::value('SELECT COALESCE(SUM(qty * watts), 0) / 1000.0 FROM project_modules WHERE project_id = ?', [$id]);
		$sites = Db::all('SELECT id, vendor, vendor_site_id, name FROM monitor_sites WHERE project_id = ? ORDER BY vendor, name', [$id]);
		foreach ($sites as &$s) {
			$s['vendor_label'] = MonitorCollector::VENDORS[$s['vendor']] ?? $s['vendor'];
			$s['label'] = $s['vendor_label'] . ' ' . ($s['name'] !== '' ? $s['name'] . ' (ID ' . $s['vendor_site_id'] . ')' : 'ID ' . $s['vendor_site_id']);
		}
		unset($s);
		$warranty = null;
		foreach (Warranties::forProject($p) as $line) {
			if (in_array($line['key'], ['trifecta', 'solarinsure'], true) && $line['end']) {
				$warranty[] = ($line['key'] === 'trifecta' ? 'Trifecta warranty' : 'SolarInsure') . ($line['status'] === 'expired' ? ' ended ' : ' to ') . date('m/Y', strtotime((string) $line['end']));
			}
		}
		$customerId = $customerId ?: (int) $p['customer_id'];
		$tickets = Db::all(
			'SELECT id, ticket_number, opened_on, description FROM service_tickets WHERE project_id = ? OR customer_id = ? ORDER BY opened_on DESC, id DESC LIMIT 5',
			[$id, $customerId]
		);
		[$coverage, $why] = self::suggestCoverage($p, 1);
		return [
			'project' => $p, 'kw' => $kw, 'sites' => $sites, 'warranty' => $warranty, 'tickets' => $tickets,
			'coverage' => $coverage, 'coverage_why' => $why,
		];
	}

	/**
	 * The coverage a new ticket most likely has, and why: Closeout while our install is still being
	 * finished, Warranty inside Trifecta's warranty, Billable once it has ended or when it isn't our
	 * install. Null when there's nothing to go on.
	 *
	 * @return array{0:?string,1:string}
	 */
	public static function suggestCoverage(?array $p, ?int $trifectaInstall): array
	{
		if (!$p) {
			return $trifectaInstall === 0 ? ['billable', 'Not our install'] : [null, ''];
		}
		$id = (int) $p['id'];
		$phase = Tasks::status($p, Tasks::forProjects([$id])[$id] ?? [])['phase'];
		if (in_array($phase, ['installation', 'closeout'], true)) {
			return ['closeout', 'The install is still being finished'];
		}
		$program = Warranties::program($p, Warranties::datesFor([$id])[$id])['code'];
		if ($program === 'none') {
			return ['billable', 'Not our install'];
		}
		foreach (Warranties::forProject($p) as $line) {
			if ($line['key'] !== 'trifecta' || !$line['end']) {
				continue;
			}
			$end = date('m/Y', strtotime((string) $line['end']));
			if ($line['status'] === 'expired') {
				return ['billable', 'Trifecta warranty ended ' . $end];
			}
			return ['warranty', 'Inside Trifecta warranty to ' . $end . ($program === 'solarinsure' ? '. SolarInsure if they will pay for it' : '')];
		}
		return [null, ''];
	}
}
