<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Db;
use App\Presales;
use App\Projects;
use App\Service;
use App\Tasks;
use App\View;

/**
 * Reports, one page each so they print on their own. Sales are dated by contract signed
 * (the start-clock task); cancelled projects are left out everywhere. Project time runs
 * from contract signed to PTO.
 */
final class ReportController
{
	public const PRESETS = [
		'7d' => 'Last 7 days', '30d' => 'Last 30 days', '90d' => 'Last 90 days',
		'this_quarter' => 'This quarter', 'last_quarter' => 'Last quarter', 'ytd' => 'Year to date',
		'last_year' => 'Last year', '12m' => 'Rolling 12 months', '24m' => 'Rolling 24 months',
		'all' => 'All time', 'custom' => 'Custom dates',
	];
	/** Presets offered only on reports that look back days rather than quarters (Price changes). */
	public const SHORT_PRESETS = ['7d', '30d', '90d'];
	public const REPORTS = [
		'sales' => ['Sales', 'Projects, contract value and kW by salesperson, quarter and month.'],
		'projection' => ['Projection', 'Next 12 months at the pace of the last quarter, this year, and rolling 12 and 24 months.'],
		'time' => ['Project time', 'Days from contract signed to PTO, with an in-progress list.'],
		'service' => ['Service', 'Tickets, trips, man-hours and amounts billed by coverage and month.'],
		'warranty' => ['Warranty', 'Systems under warranty, what expires when, warranty work and its estimated cost, and what needs review.'],
		'production' => ['Production', 'Monitored production against each project\'s estimate, how accurate the estimates are, and production guarantees.'],
		'opportunities' => ['Opportunities', 'Sales pipeline by salesperson: open, sold and lost quotes, win rate, pricing, overrides, and quotes going cold.'],
		'rebates' => ['Utility rebates', 'Projects with a utility rebate: where each one stands, its step dates, notes and history.'],
		'prices' => ['Price changes', 'Catalog prices that changed in a date range: old and new price, by how much, who changed it and when, plus items added.'],
		'materials' => ['Material planning', 'Panels, inverters or another material on every active project: equipment, ordered, ETA and received dates, and notes. No dollars, made to print for a supplier.'],
	];

	/** Material status on the Material planning report. */
	public const MATERIAL_STATUS = ['received' => 'Received', 'on_order' => 'On order', 'not_ordered' => 'Not yet ordered'];

	/** The reports this user may open (everyone uses Sales now, so all of them). */
	public static function visibleReports(): array
	{
		$out = self::REPORTS;
		if (!\App\Presales::canUse()) {
			unset($out['opportunities']);
		}
		return $out;
	}

	public function index(): void
	{
		View::render('reports/index', [
			'title' => 'Reports',
			'projects' => Projects::phaseCounts(),
			'service' => Service::counts(),
			'tasks' => \App\Todos::counts(),
			'recent' => \App\Activity::recentProjects(15),
			'lists' => [
				'customers' => (int) Db::value("SELECT COUNT(*) FROM organizations WHERE type = 'customer'"),
				'municipalities' => (int) Db::value('SELECT COUNT(*) FROM municipalities'),
				'directory' => array_map('intval', array_column(Db::all("SELECT type, COUNT(*) AS n FROM organizations WHERE type <> 'customer' GROUP BY type"), 'n', 'type')),
				'users' => (int) Db::value('SELECT COUNT(*) FROM users WHERE is_active = 1'),
			],
		]);
	}

	// ------------------------------------------------------------------ sales

	public function sales(): void
	{
		$f = $this->filters('ytd');
		$signed = $this->signedProjects($f['sales']);
		$inPeriod = array_filter($signed, static fn ($p) => $p['signed'] >= $f['from'] && $p['signed'] <= $f['to']);

		$bySales = [];
		foreach ($inPeriod as $p) {
			$bySales[$p['sales_name'] ?? 'Unassigned'][] = $p;
		}
		$bySales = array_map(fn ($rows) => $this->sum($rows), $bySales);
		uasort($bySales, static fn ($a, $b) => $b['price'] <=> $a['price']);

		$byQuarter = [];
		foreach ($inPeriod as $p) {
			$byQuarter[substr($p['signed'], 0, 4) . ' Q' . (int) ceil((int) substr($p['signed'], 5, 2) / 3)][] = $p;
		}
		ksort($byQuarter);
		$byQuarter = array_map(fn ($rows) => $this->sum($rows), $byQuarter);

		$byMonth = [];
		foreach ($this->months($f['from'], $f['to'], $inPeriod ? min(array_column($inPeriod, 'signed')) : null) as $ym) {
			$byMonth[$ym] = $this->sum(array_filter($inPeriod, static fn ($p) => substr($p['signed'], 0, 7) === $ym));
		}

		$this->render('sales', $f, [
			'totals' => $this->sum($inPeriod), 'bySales' => $bySales, 'byQuarter' => $byQuarter,
			'byMonth' => array_reverse($byMonth, true), 'noDate' => $this->noDateCount($f['sales']),
		]);
	}

	// ------------------------------------------------------------------ projection

	public function projection(): void
	{
		$f = $this->filters('ytd', true);
		$signed = $this->signedProjects($f['sales']);
		$all = $this->signedProjects(0);
		$earliest = $all ? min(array_column($all, 'signed')) : null;
		$asOf = $f['to'];

		$rows = [];
		foreach ($this->windows($asOf) as $label => [$wFrom, $wTo]) {
			$in = array_filter($signed, static fn ($p) => $p['signed'] >= $wFrom && $p['signed'] <= $wTo);
			$s = $this->sum($in);
			$months = max((strtotime($wTo) - strtotime($wFrom)) / 86400 + 1, 1) / 30.4375;
			$k = 12 / $months;
			$rows[$label] = [
				'from' => $wFrom, 'to' => $wTo, 'actual' => $s,
				'next12' => ['count' => $s['count'] * $k, 'price' => $s['price'] * $k, 'kw' => $s['kw'] * $k],
				'partial' => $earliest === null || $earliest > $wFrom,
			];
		}
		$this->render('projection', $f, ['projections' => $rows, 'earliest' => $earliest]);
	}

	// ------------------------------------------------------------------ project time

	public function time(): void
	{
		$f = $this->filters('ytd');
		$f['class'] = $this->classFilter();
		$signed = $this->signedProjects($f['sales']);
		if ($f['class'] !== '') {
			$signed = array_values(array_filter($signed, static fn ($p) => \App\Presales::depositClass($p['customer_type'], (bool) $p['is_agricultural']) === $f['class']));
		}
		$completed = array_values(array_filter($signed, static fn ($p) => $p['st']['pto_date'] && $p['st']['pto_date'] >= $f['from'] && $p['st']['pto_date'] <= $f['to']));
		usort($completed, static fn ($a, $b) => $b['st']['days'] <=> $a['st']['days']);
		$inProgress = array_values(array_filter($signed, static fn ($p) => !$p['st']['pto_date'] && $p['st']['phase'] !== 'complete'));
		usort($inProgress, static fn ($a, $b) => $b['st']['days'] <=> $a['st']['days']);
		$noPto = count(array_filter($signed, static fn ($p) => $p['st']['phase'] === 'complete' && !$p['st']['pto_date']));
		$this->render('time', $f, ['completed' => $completed, 'inProgress' => $inProgress, 'completedNoPto' => $noPto]);
	}

	// ------------------------------------------------------------------ service

	public function service(): void
	{
		$f = $this->filters('ytd', false, false);
		$tickets = Db::all(
			"SELECT t.*, (SELECT COALESCE(SUM(trips), 0) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS trips,
					(SELECT COALESCE(SUM(man_hours), 0) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS man_hours,
					(SELECT COALESCE(SUM(parts_cents), 0) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS parts_cents
			 FROM service_tickets t WHERE t.opened_on BETWEEN ? AND ?",
			[$f['from'], $f['to']]
		);
		$byCoverage = [];
		foreach (array_merge(array_keys(Service::COVERAGE), ['']) as $c) {
			$rows = array_filter($tickets, static fn ($t) => (string) $t['coverage'] === $c);
			if ($rows || $c !== '') {
				$byCoverage[$c] = $this->svcSum($rows);
			}
		}
		$byMonth = [];
		foreach ($this->months($f['from'], $f['to'], $tickets ? min(array_column($tickets, 'opened_on')) : null) as $ym) {
			$byMonth[$ym] = $this->svcSum(array_filter($tickets, static fn ($t) => substr($t['opened_on'], 0, 7) === $ym));
		}
		$this->render('service', $f, [
			'totals' => $this->svcSum($tickets), 'byCoverage' => $byCoverage, 'byMonth' => array_reverse($byMonth, true),
			'tripRate' => \App\Presales::num('warranty_trip_rate'), 'hourRate' => \App\Presales::num('warranty_hour_rate'),
		]);
	}

	// ------------------------------------------------------------------ warranty

	public const WARRANTY_SHOW = [
		'active' => 'Under Trifecta warranty', 'expiring' => 'Trifecta warranty ends within 12 months', 'expired' => 'Trifecta warranty ended',
		'review' => 'Needs review', 'not_started' => 'Not installed yet', 'all' => 'All projects',
	];
	public const WARRANTY_PROGRAMS = [
		'' => 'Any program', 'trifecta' => 'Trifecta 10 year only', 'solarinsure' => 'SolarInsure', 'se_extended' => 'SolarEdge extended',
		'none' => 'None or unknown',
	];

	/** Warranty: coverage tiles, Trifecta coverage ending by year, flags, and the project list. */
	public function warranty(): void
	{
		$fleet = \App\Warranties::fleet();
		$today = date('Y-m-d');
		$yearAgo = date('Y-m-d', strtotime('-12 months'));
		$tripRate = \App\Presales::num('warranty_trip_rate');
		$hourRate = \App\Presales::num('warranty_hour_rate');

		// Warranty tickets in the last 12 months, and tickets that look miscoded
		$tickets = Db::all(
			"SELECT t.id, t.ticket_number, t.opened_on, t.coverage, t.project_id, t.description, c.name AS customer_name,
					(SELECT COALESCE(SUM(trips), 0) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS trips,
					(SELECT COALESCE(SUM(man_hours), 0) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS man_hours,
					(SELECT COALESCE(SUM(parts_cents), 0) FROM service_visits v WHERE v.ticket_id = t.id AND v.confirmed = 1) AS parts_cents
			 FROM service_tickets t LEFT JOIN organizations c ON c.id = t.customer_id
			 WHERE t.opened_on >= ? ORDER BY t.opened_on DESC",
			[$yearAgo]
		);
		$byId = array_column($fleet, null, 'id');
		$work = ['tickets' => 0, 'trips' => 0, 'hours' => 0.0, 'parts' => 0.0, 'cost' => 0.0, 'by_project' => []];
		$flags = [];
		foreach ($tickets as $t) {
			$p = $t['project_id'] ? ($byId[(int) $t['project_id']] ?? null) : null;
			if ($t['coverage'] === 'warranty') {
				$cost = (int) $t['trips'] * $tripRate + (float) $t['man_hours'] * $hourRate + (int) $t['parts_cents'] / 100;
				$work['tickets']++;
				$work['trips'] += (int) $t['trips'];
				$work['hours'] += (float) $t['man_hours'];
				$work['parts'] += (int) $t['parts_cents'] / 100;
				$work['cost'] += $cost;
				if ($p) {
					$work['by_project'][(int) $p['id']] = ($work['by_project'][(int) $p['id']] ?? 0) + $cost;
				}
				$tri = $p['trifecta'] ?? null;
				if (!$p) {
					$flags[] = ['ticket' => $t, 'project' => null, 'why' => 'Warranty ticket with no project, so its coverage can\'t be checked'];
				} elseif (!$tri) {
					$flags[] = ['ticket' => $t, 'project' => $p, 'why' => 'Warranty ticket, but the project has no Trifecta warranty (' . strtolower(\App\Warranties::PROGRAMS[$p['program']['code']]) . ')'];
				} elseif ($tri['end'] && $tri['end'] < $t['opened_on']) {
					$flags[] = ['ticket' => $t, 'project' => $p, 'why' => 'Warranty ticket opened after the Trifecta warranty ended (' . \App\Warranties::month($tri['end'], $tri['start_tag']) . '): billable?'];
				} elseif ($p['program']['code'] === 'solarinsure') {
					$flags[] = ['ticket' => $t, 'project' => $p, 'why' => 'SolarInsure job coded Trifecta warranty: confirm SolarInsure doesn\'t cover it'];
				}
			}
		}

		// Per-project review reasons
		$review = static function (array $p): array {
			$why = [];
			if ($p['program']['code'] === 'unknown') {
				$why[] = 'Program unknown';
			}
			if (!$p['installed']) {
				return $why;
			}
			if ($p['program']['assumed'] && !$p['is_legacy']) {
				$why[] = 'SolarInsure question not answered';
			}
			foreach ($p['lines'] as $l) {
				if ($l['flag']) {
					$why[] = $l['label'] . ': ' . strtolower($l['flag']);
				}
				if ($l['key'] === 'trifecta' && !$l['start']) {
					$why[] = 'No date to start the Trifecta warranty from';
				}
				if ($l['key'] === 'trifecta' && $l['start_tag'] === 'estimated') {
					$why[] = 'Trifecta start is estimated';
				}
			}
			return $why;
		};

		$tiles = ['trifecta' => [0, 0.0], 'solarinsure' => [0, 0.0], 'se_extended' => [0, 0.0], 'expiring' => [0, 0.0], 'expired' => [0, 0.0],
			'review' => 0, 'estimated' => 0];
		$runoff = [];
		$rows = [];
		$show = isset(self::WARRANTY_SHOW[$_GET['show'] ?? '']) ? $_GET['show'] : 'active';
		$prog = (string) ($_GET['program'] ?? '');
		$prog = isset(self::WARRANTY_PROGRAMS[$prog]) ? $prog : '';
		$legacy = in_array($_GET['legacy'] ?? '', ['legacy', 'tracker'], true) ? $_GET['legacy'] : '';
		$q = mb_strtolower(trim((string) ($_GET['q'] ?? '')));
		foreach ($fleet as $p) {
			$p['review'] = $review($p);
			$p['work_cost'] = $work['by_project'][(int) $p['id']] ?? 0;
			$tri = $p['trifecta'];
			$has = static fn (string $key) => (bool) array_filter($p['lines'], static fn ($l) => $l['key'] === $key && $l['status'] === 'active');
			if ($tri && $tri['status'] === 'active') {
				$tiles['trifecta'][0]++;
				$tiles['trifecta'][1] += $p['kw'];
				$year = (int) substr($tri['end'], 0, 4);
				$runoff[$year] = ($runoff[$year] ?? 0) + $p['kw'];
				if ($tri['months_left'] <= 12) {
					$tiles['expiring'][0]++;
					$tiles['expiring'][1] += $p['kw'];
				}
				if ($tri['start_tag'] === 'estimated') {
					$tiles['estimated']++;
				}
			}
			if ($tri && $tri['status'] === 'expired') {
				$tiles['expired'][0]++;
				$tiles['expired'][1] += $p['kw'];
			}
			foreach (['solarinsure', 'se_extended'] as $k) {
				if ($has($k)) {
					$tiles[$k][0]++;
					$tiles[$k][1] += $p['kw'];
				}
			}
			if ($p['review']) {
				$tiles['review']++;
			}

			// Filters for the list
			$keep = match ($show) {
				'active' => $tri && $tri['status'] === 'active',
				'expiring' => $tri && $tri['status'] === 'active' && $tri['months_left'] <= 12,
				'expired' => $tri && $tri['status'] === 'expired',
				'review' => (bool) $p['review'],
				'not_started' => !$p['installed'],
				default => true,
			};
			$keep = $keep && match ($prog) {
				'trifecta' => $p['program']['code'] === 'trifecta',
				'solarinsure' => $p['program']['code'] === 'solarinsure',
				'se_extended' => $has('se_extended'),
				'none' => in_array($p['program']['code'], ['none', 'unknown'], true),
				default => true,
			};
			$keep = $keep && ($legacy === '' || ($legacy === 'legacy') === (bool) $p['is_legacy']);
			if ($keep && $q !== '') {
				$hay = mb_strtolower($p['project_number'] . ' ' . $p['name'] . ' ' . $p['customer_name'] . ' ' . $p['site_city']);
				$keep = str_contains($hay, $q);
			}
			if ($keep) {
				$rows[] = $p;
			}
		}
		usort($rows, static fn ($a, $b) => [$a['trifecta']['end'] ?? '9999', $a['project_number']] <=> [$b['trifecta']['end'] ?? '9999', $b['project_number']]);
		if ($runoff) {
			// Every year from now to the last one, so gaps show as gaps
			for ($y = min((int) date('Y'), min(array_keys($runoff))); $y <= max(array_keys($runoff)); $y++) {
				$runoff[$y] ??= 0.0;
			}
			ksort($runoff);
		}

		View::render('reports/warranty', [
			'title' => 'Warranty report', 'report' => 'warranty',
			'tiles' => $tiles, 'runoff' => $runoff, 'rows' => $rows, 'flags' => $flags, 'work' => $work,
			'perSystemYear' => $tiles['trifecta'][0] ? $work['cost'] / max(1, $tiles['trifecta'][0]) : null,
			'tripRate' => $tripRate, 'hourRate' => $hourRate,
			'filter' => ['show' => $show, 'program' => $prog, 'legacy' => $legacy, 'q' => (string) ($_GET['q'] ?? '')],
			'total' => count($fleet), 'today' => $today,
		]);
	}

	// ------------------------------------------------------------------ utility rebates

	public const REBATE_SHOW = [
		'open' => 'Rebate: Yes, steps still open', 'yes' => 'Rebate: Yes, all', 'done' => 'Rebate: Yes, every step completed',
		'unanswered' => 'Rebate question not answered',
	];

	/**
	 * Utility rebates: every project whose "Utility rebate" closeout task is answered Yes (or not
	 * answered, as a filter), with its sub-step dates, notes, the task's log history and project
	 * comments that mention a rebate. Cancelled projects are left out.
	 */
	public function rebates(): void
	{
		$show = isset(self::REBATE_SHOW[$_GET['show'] ?? '']) ? $_GET['show'] : 'open';
		$utility = (int) ($_GET['utility'] ?? 0);
		$q = mb_strtolower(trim((string) ($_GET['q'] ?? '')));

		$projects = Db::all(
			"SELECT p.*, c.name AS customer_name, u.name AS utility_name, s.name AS sales_name
			 FROM projects p
			 JOIN project_tasks r ON r.project_id = p.id AND r.parent_id IS NULL AND r.name = 'Utility rebate'
			 LEFT JOIN organizations c ON c.id = p.customer_id
			 LEFT JOIN utilities u ON u.id = p.utility_id
			 LEFT JOIN users s ON s.id = p.salesperson_id
			 WHERE p.hold_state IS NULL OR p.hold_state <> 'cancelled'
			 GROUP BY p.id"
		);
		$tasks = Tasks::forProjects(array_column($projects, 'id'));
		$owners = array_column(Db::all('SELECT id, name, initials FROM users'), null, 'id');

		$tiles = ['yes' => 0, 'open' => 0, 'done' => 0, 'not_started' => 0, 'unanswered' => 0, 'unanswered_pto' => 0];
		$today = date('Y-m-d');
		$utilities = [];
		$rows = [];
		foreach ($projects as $p) {
			$id = (int) $p['id'];
			$all = $tasks[$id] ?? [];
			$rebate = null;
			foreach ($all as $t) {
				if ($t['parent_id'] === null && $t['name'] === 'Utility rebate') {
					$rebate = $t;
					break;
				}
			}
			if (!$rebate || (string) $rebate['needed'] === '0') {
				continue;
			}
			$status = Tasks::status($p, $all);
			$phase = $status['phase'] !== 'complete' && $p['hold_state'] === 'on_hold' ? 'on_hold' : $status['phase'];

			// Sub-steps in order; "not needed" ones are listed but don't count toward completion
			$steps = [];
			foreach ($all as $t) {
				if ((int) $t['parent_id'] === (int) $rebate['id']) {
					$steps[] = $t + ['owner' => $owners[(int) $t['owner_id']] ?? null];
				}
			}
			$active = array_values(array_filter($steps, static fn ($t) => (string) $t['needed'] !== '0'));
			$doneDates = array_filter(array_column($active, 'done_date'));
			$complete = $active ? count($doneDates) === count($active) : (bool) $rebate['done_date'];
			$next = null;
			foreach ($active as $t) {
				if (!$t['done_date']) {
					$next = $t;
					break;
				}
			}
			$state = $rebate['needed'] === null ? 'unanswered' : ($complete ? 'done' : 'open');
			// Flag: PTO is in (today or earlier) but neither Paperwork gathered nor Submitted to utility has a date
			$started = false;
			foreach ($steps as $t) {
				if (in_array($t['name'], ['Paperwork gathered', 'Submitted to utility'], true) && $t['done_date']) {
					$started = true;
				}
			}
			$notStarted = $state === 'open' && $status['pto_date'] && $status['pto_date'] <= $today && !$started;
			if ($notStarted) {
				$tiles['not_started']++;
			}

			if ($state === 'unanswered') {
				$tiles['unanswered']++;
				if ($status['pto_date']) {
					$tiles['unanswered_pto']++;
				}
			} else {
				$tiles['yes']++;
				$tiles[$state]++;
			}
			if ($p['utility_id']) {
				$utilities[(int) $p['utility_id']] = (string) $p['utility_name'];
			}

			$keep = match ($show) {
				'open' => $state === 'open',
				'done' => $state === 'done',
				'unanswered' => $state === 'unanswered',
				default => $state !== 'unanswered',
			};
			$keep = $keep && (!$utility || (int) $p['utility_id'] === $utility);
			if ($keep && $q !== '') {
				$hay = mb_strtolower($p['project_number'] . ' ' . $p['name'] . ' ' . $p['customer_name'] . ' ' . $p['site_city'] . ' ' . $p['utility_name']
					. ' ' . $rebate['note'] . ' ' . $rebate['reference'] . ' ' . implode(' ', array_column($steps, 'note')));
				$keep = str_contains($hay, $q);
			}
			if (!$keep) {
				continue;
			}
			$rows[] = [
				'p' => $p, 'phase' => $phase, 'contract' => $status['start_date'], 'pto' => $status['pto_date'],
				'rebate' => $rebate + ['owner' => $owners[(int) $rebate['owner_id']] ?? null],
				'steps' => $steps, 'next' => $next, 'state' => $state, 'not_started' => $notStarted,
				'completed_on' => $complete && $doneDates ? max($doneDates) : ($complete ? $rebate['done_date'] : null),
				'waiting' => $state === 'open' && $status['pto_date'] ? (int) floor((strtotime($today) - strtotime($status['pto_date'])) / 86400) : null,
			];
		}

		// Log history for the rebate task and its steps, and comments that mention a rebate
		$ids = array_map(static fn ($r) => (int) $r['p']['id'], $rows);
		$history = [];
		if ($ids) {
			$in = implode(',', $ids);
			$log = Db::all(
				"SELECT a.entity_id, a.kind, a.field, a.old_value, a.new_value, a.body, a.created_at, u.name AS user_name
				 FROM activity_log a LEFT JOIN users u ON u.id = a.user_id
				 WHERE a.entity_type = 'project' AND a.entity_id IN ($in) AND a.deleted_at IS NULL
				   AND ((a.kind = 'change' AND a.field LIKE 'Utility rebate%')
				     OR (a.kind IN ('comment', 'event') AND a.body LIKE '%rebate%'))
				 ORDER BY a.created_at DESC, a.id DESC"
			);
			foreach ($log as $l) {
				$history[(int) $l['entity_id']][] = $l;
			}
		}

		// Open first and not answered next, each oldest PTO first (waiting longest); completed newest first
		$order = ['open' => 0, 'unanswered' => 1, 'done' => 2];
		$key = static fn (array $r) => [$order[$r['state']], $r['state'] === 'done' ? -strtotime($r['completed_on'] ?? '1970-01-01') : 0,
			$r['pto'] ?? '9999', $r['p']['project_number']];
		usort($rows, static fn ($a, $b) => $key($a) <=> $key($b));
		asort($utilities);

		View::render('reports/rebates', [
			'title' => 'Utility rebates report', 'report' => 'rebates',
			'tiles' => $tiles, 'rows' => $rows, 'history' => $history, 'utilities' => $utilities,
			'filter' => ['show' => $show, 'utility' => $utility, 'q' => (string) ($_GET['q'] ?? '')],
			'today' => date('Y-m-d'),
		]);
	}

	// ------------------------------------------------------------------ materials

	/**
	 * Material planning: one Materials step (Panels, Inverters...) on every active project, for
	 * forecast meetings with a supplier. One list: Pre-Install, then Installation, then on hold.
	 * Closeout, completed and cancelled projects are left out (materials are long settled), and so
	 * are steps marked Not needed (or under a Materials step marked Not needed). Received = the step's completed date, On order = its ordered
	 * date, otherwise not yet ordered; the target date shows as the ETA.
	 * Panels, inverters and batteries list the project's system equipment.
	 */
	public function materials(): void
	{
		$types = self::materialTypes();
		$type = (string) ($_GET['type'] ?? '');
		if (!in_array($type, $types, true)) {
			$type = $types[0] ?? 'Panels';
		}
		$kind = self::equipmentKind($type);

		$projects = Db::all(
			"SELECT p.*, c.name AS customer_name FROM projects p LEFT JOIN organizations c ON c.id = p.customer_id
			 WHERE (p.hold_state IS NULL OR p.hold_state <> 'cancelled') AND p.archived_at IS NULL"
		);
		$tasks = Tasks::forProjects(array_column($projects, 'id'));

		$rows = [];
		$notNeeded = 0;
		foreach ($projects as $p) {
			$id = (int) $p['id'];
			$all = $tasks[$id] ?? [];
			$status = Tasks::status($p, $all);
			if (!in_array($status['phase'], ['pre_install', 'installation'], true)) {
				continue;
			}
			$step = self::materialStep($all, $type);
			if (!$step) {
				continue;
			}
			if ((string) $step['needed'] === '0') {
				$notNeeded++;
				continue;
			}
			$rows[] = [
				'p' => $p, 'step' => $step,
				'material' => $step['done_date'] ? 'received' : ($step['ordered_date'] ? 'on_order' : 'not_ordered'),
				'phase' => $p['hold_state'] === 'on_hold' ? 'on_hold' : $status['phase'],
				'equipment' => [],
			];
		}

		// System equipment for this kind of material, one query for every project shown
		$unit = ['modules' => 'kW DC', 'inverters' => 'kW AC', 'batteries' => 'kWh'][$kind] ?? null;
		if ($kind && $rows) {
			$in = implode(',', array_map(static fn ($r) => (int) $r['p']['id'], $rows));
			$col = ['modules' => 'watts', 'inverters' => 'ac_kw', 'batteries' => 'kwh'][$kind];
			$byProject = [];
			foreach (Db::all("SELECT project_id, qty, $col AS rating, description FROM project_$kind WHERE project_id IN ($in) ORDER BY sort_order, id") as $e) {
				$rating = $e['rating'] === null ? null : (float) $e['rating'];
				$desc = trim((string) $e['description']);
				$byProject[(int) $e['project_id']][] = [
					'qty' => (int) $e['qty'],
					'label' => ($desc !== '' ? $desc : 'Model not entered') . ($rating !== null ? ' (' . self::ratingLabel($kind, $rating) . ')' : ''),
					'amount' => $rating === null ? 0.0 : (int) $e['qty'] * $rating / ($kind === 'modules' ? 1000 : 1),
				];
			}
			foreach ($rows as &$r) {
				$r['equipment'] = $byProject[(int) $r['p']['id']] ?? [];
			}
			unset($r);
		}

		// Pre-Install, then Installation, then on hold; by project number within each
		$order = ['pre_install' => 0, 'installation' => 1, 'on_hold' => 2];
		usort($rows, static fn ($a, $b) => [$order[$a['phase']], $a['p']['project_number']] <=> [$order[$b['phase']], $b['p']['project_number']]);
		$counts = array_fill_keys(array_keys(self::MATERIAL_STATUS), 0);
		foreach ($rows as $r) {
			$counts[$r['material']]++;
		}

		View::render('reports/materials', [
			'title' => 'Material planning: ' . $type, 'report' => 'materials',
			'types' => $types, 'type' => $type, 'kind' => $kind, 'unit' => $unit,
			'rows' => $rows, 'counts' => $counts, 'not_needed' => $notNeeded, 'today' => date('Y-m-d'),
		]);
	}

	/** Steps of the Materials task: the template's, then any other names used on projects. */
	public static function materialTypes(): array
	{
		$names = array_column(Db::all(
			"SELECT c.name FROM task_templates c JOIN task_templates m ON m.id = c.parent_id
			 WHERE m.parent_id IS NULL AND m.name = 'Materials' ORDER BY c.sort_order, c.id"
		), 'name');
		foreach (Db::all(
			"SELECT DISTINCT c.name FROM project_tasks c JOIN project_tasks m ON m.id = c.parent_id
			 WHERE m.parent_id IS NULL AND m.name = 'Materials' ORDER BY c.name"
		) as $r) {
			if (!in_array($r['name'], $names, true)) {
				$names[] = $r['name'];
			}
		}
		return $names;
	}

	/** The project's step of that name under its Materials task, or null. */
	private static function materialStep(array $tasks, string $type): ?array
	{
		$materials = null;
		foreach ($tasks as $t) {
			if ($t['parent_id'] === null && $t['name'] === 'Materials') {
				$materials = $t;
				break;
			}
		}
		foreach ($tasks as $t) {
			if ($materials !== null && (int) $t['parent_id'] === (int) $materials['id'] && mb_strtolower($t['name']) === mb_strtolower($type)) {
				// Materials marked Not needed as a whole takes its sub-steps with it
				return (string) $materials['needed'] === '0' ? ['needed' => '0'] + $t : $t;
			}
		}
		return null;
	}

	/** Which system equipment list goes with a material, by words in its name. */
	private static function equipmentKind(string $type): ?string
	{
		$t = mb_strtolower($type);
		return match (true) {
			str_contains($t, 'panel') || str_contains($t, 'module') => 'modules',
			str_contains($t, 'inverter') => 'inverters',
			str_contains($t, 'batter') => 'batteries',
			default => null,
		};
	}

	private static function ratingLabel(string $kind, float $rating): string
	{
		$n = rtrim(rtrim(number_format($rating, 2, '.', ''), '0'), '.');
		return match ($kind) {
			'modules' => $n . ' W',
			'inverters' => $n . ' kW',
			default => $n . ' kWh',
		};
	}

	// ------------------------------------------------------------------ production

	/** Production vs estimate across monitored projects. */
	public function production(): void
	{
		$min = in_array((int) ($_GET['months'] ?? 6), [1, 6, 12], true) ? (int) ($_GET['months'] ?? 6) : 6;
		$fleet = \App\ProductionCheck::fleet();
		$rows = array_values(array_filter($fleet['rows'], static fn ($r) => $r['check']['counted'] >= $min && $r['check']['ratio'] !== null));
		usort($rows, static fn ($a, $b) => $a['check']['ratio'] <=> $b['check']['ratio']);
		$ratios = array_map(static fn ($r) => $r['check']['ratio'], $rows);
		sort($ratios);
		$n = count($ratios);
		$actual = array_sum(array_map(static fn ($r) => $r['check']['actual'], $rows));
		$estimate = array_sum(array_map(static fn ($r) => $r['check']['estimate'], $rows));
		$guarantees = [];
		foreach ($fleet['rows'] as $r) {
			foreach ($r['check']['guarantees'] as $g) {
				$guarantees[] = ['p' => $r['p'], 'check' => $r['check'], 'g' => $g];
			}
		}
		View::render('reports/production', [
			'title' => 'Production report', 'report' => 'production', 'rows' => $rows, 'min' => $min,
			'summary' => [
				'count' => $n, 'median' => $n ? ($n % 2 ? $ratios[intdiv($n, 2)] : ($ratios[$n / 2 - 1] + $ratios[$n / 2]) / 2) : null,
				'weighted' => $estimate > 0 ? $actual / $estimate : null,
				'under' => count(array_filter($ratios, static fn ($r) => round($r * 100) < 85)),
				'over' => count(array_filter($ratios, static fn ($r) => round($r * 100) > 105)),
				'fewer' => count($fleet['rows']) - $n, 'no_estimate' => $fleet['no_estimate'],
			],
			'guarantees' => $guarantees, 'today' => date('Y-m-d'),
		]);
	}

	// ------------------------------------------------------------------ opportunities

	/** Sales pipeline. Admins and office staff see everyone (or one salesperson); a salesperson sees their own. */
	public function opportunities(): void
	{
		\App\Presales::requireUse();
		$admin = \App\Presales::seesAll();
		$f = $this->filters('ytd', false, $admin);
		if (!$admin) {
			$f['sales'] = (int) \App\Auth::id();
			$f['sales_name'] = (string) (\App\Auth::user()['name'] ?? '');
		}
		$f['class'] = $this->classFilter();
		$this->render('opportunities', $f, \App\OpportunityReport::build($f['from'], $f['to'], $f['sales'], $f['class']) + ['admin' => $admin]);
	}

	// ------------------------------------------------------------------ price changes

	/** Catalog fields that carry money, by the label the catalog's change log records them under. */
	public const PRICE_FIELDS = ['Price', 'Shipping', 'Per-line adder', 'Minimum', 'Extended warranty cost', 'SolarInsure cost'];

	/**
	 * Catalog price changes, from the change log every catalog edit writes (old and new value,
	 * who and when). Newest first, with the items added in the same range.
	 */
	public function prices(): void
	{
		$f = $this->filters('30d', false, false);
		$f['short'] = true;
		$cat = (string) ($_GET['category'] ?? '');
		$f['category'] = isset(Presales::CATEGORIES[$cat]) ? $cat : '';
		// Dates are local; the log is stored in UTC
		$tz = new \DateTimeZone(date_default_timezone_get());
		$utc = static fn (string $ymd) => (new \DateTimeImmutable($ymd . ' 00:00:00', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
		$params = [$utc($f['from']), $utc(date('Y-m-d', strtotime($f['to'] . ' +1 day')))];
		$catSql = '';
		if ($f['category'] !== '') {
			$catSql = ' AND i.category = ?';
			$params[] = $f['category'];
		}
		$marks = implode(',', array_fill(0, count(self::PRICE_FIELDS), '?'));
		$log = Db::all(
			"SELECT a.id, a.kind, a.field, a.old_value, a.new_value, a.body, a.created_at, u.name AS user_name,
			        i.id AS item_id, i.name AS item_name, i.category, i.qty_rule, i.is_active, i.price, i.shipping, i.price_source
			   FROM activity_log a
			   JOIN catalog_items i ON i.id = a.entity_id
			   LEFT JOIN users u ON u.id = a.user_id
			  WHERE a.entity_type = 'catalog_item' AND a.deleted_at IS NULL
			    AND a.created_at >= ? AND a.created_at < ?" . $catSql . "
			    AND ((a.kind = 'change' AND a.field IN ($marks)) OR (a.kind = 'event' AND (a.body = 'Added' OR a.body LIKE 'Added by %')))
			  ORDER BY a.created_at DESC, a.id DESC",
			[...array_slice($params, 0, 2), ...array_slice($params, 2), ...self::PRICE_FIELDS]
		);
		$changes = [];
		$added = [];
		foreach ($log as $l) {
			if ($l['kind'] === 'event') {
				$added[] = $l;
				continue;
			}
			$old = is_numeric($l['old_value']) ? (float) $l['old_value'] : null;
			$new = is_numeric($l['new_value']) ? (float) $l['new_value'] : null;
			$l['old'] = $old;
			$l['new'] = $new;
			$l['diff'] = ($new ?? 0.0) - ($old ?? 0.0);
			$l['pct'] = $old !== null && abs($old) > 0.000001 ? $l['diff'] / $old * 100 : null;
			$changes[] = $l;
		}
		$items = array_unique(array_column($changes, 'item_id'));
		$tiles = [
			'changes' => count($changes),
			'items' => count($items),
			'up' => count(array_filter($changes, static fn ($c) => $c['diff'] > 0.000001)),
			'down' => count(array_filter($changes, static fn ($c) => $c['diff'] < -0.000001)),
			'added' => count($added),
		];
		$this->render('prices', $f, ['changes' => $changes, 'added' => $added, 'tiles' => $tiles]);
	}

	// ------------------------------------------------------------------ shared

	private function render(string $report, array $f, array $data): void
	{
		View::render('reports/' . $report, $data + [
			'title' => self::REPORTS[$report][0] . ' report', 'report' => $report, 'f' => $f,
			'users' => Projects::users(),
		]);
	}

	/**
	 * Date range from a preset (computed here) or custom From/To, plus the salesperson filter.
	 * @return array{preset:string,from:string,to:string,sales:int,sales_name:?string,asof:bool,show_sales:bool}
	 */
	private function filters(string $default, bool $asOf = false, bool $showSales = true): array
	{
		$preset = $_GET['preset'] ?? $default;
		if (!isset(self::PRESETS[$preset])) {
			$preset = $default;
		}
		$today = date('Y-m-d');
		if ($asOf) {
			$to = Projects::parseDate($_GET['to'] ?? '') ?? $today;
			$from = $to;
			$preset = 'custom';
		} else {
			[$from, $to] = $preset === 'custom'
				? [Projects::parseDate($_GET['from'] ?? '') ?? date('Y') . '-01-01', Projects::parseDate($_GET['to'] ?? '') ?? $today]
				: self::range($preset, $today);
			if ($from > $to) {
				[$from, $to] = [$to, $from];
			}
		}
		$sales = $showSales ? (int) ($_GET['sales'] ?? 0) : 0;
		return [
			'preset' => $preset, 'from' => $from, 'to' => $to, 'sales' => $sales,
			'sales_name' => $sales ? (string) Db::value('SELECT name FROM users WHERE id = ?', [$sales]) : null,
			'asof' => $asOf, 'show_sales' => $showSales,
		];
	}

	/** Jobs filter: 'residential', 'commercial' (Non-Residential) or '' for all jobs. */
	private function classFilter(): string
	{
		$class = $_GET['class'] ?? '';
		return in_array($class, ['residential', 'commercial'], true) ? $class : '';
	}

	/** @return array{0:string,1:string} */
	public static function range(string $preset, string $today): array
	{
		$y = (int) substr($today, 0, 4);
		$q = (int) ceil((int) substr($today, 5, 2) / 3);
		$qStart = static fn (int $yy, int $qq) => sprintf('%d-%02d-01', $yy, ($qq - 1) * 3 + 1);
		$qEnd = static fn (int $yy, int $qq) => date('Y-m-t', strtotime(sprintf('%d-%02d-01', $yy, $qq * 3)));
		[$ly, $lq] = $q === 1 ? [$y - 1, 4] : [$y, $q - 1];
		return match ($preset) {
			'7d', '30d', '90d' => [date('Y-m-d', strtotime($today . ' -' . ((int) $preset - 1) . ' days')), $today],
			'this_quarter' => [$qStart($y, $q), $today],
			'last_quarter' => [$qStart($ly, $lq), $qEnd($ly, $lq)],
			'last_year' => [($y - 1) . '-01-01', ($y - 1) . '-12-31'],
			'12m' => [date('Y-m-d', strtotime($today . ' -12 months +1 day')), $today],
			'24m' => [date('Y-m-d', strtotime($today . ' -24 months +1 day')), $today],
			'all' => ['2000-01-01', $today],
			default => [$y . '-01-01', $today],
		};
	}

	/** Projection windows, each ending on the as-of date except the last full quarter. */
	private function windows(string $asOf): array
	{
		$out = [];
		foreach (['last_quarter' => 'Last full quarter', 'ytd' => 'Year to date', '12m' => 'Rolling 12 months', '24m' => 'Rolling 24 months'] as $k => $label) {
			$out[$label] = self::range($k, $asOf);
		}
		return $out;
	}

	/** Non-cancelled projects with a contract signed date, with status, kW and price attached. */
	private function signedProjects(int $salesId): array
	{
		static $cache = [];
		if (!isset($cache['all'])) {
			$projects = Db::all(
				"SELECT p.*, u.name AS sales_name FROM projects p LEFT JOIN users u ON u.id = p.salesperson_id
				 WHERE COALESCE(p.hold_state, '') <> 'cancelled' ORDER BY p.project_number"
			);
			$tasks = Tasks::forProjects(array_column($projects, 'id'));
			$kw = Projects::dcKwMap();
			foreach ($projects as &$p) {
				$st = Tasks::status($p, $tasks[(int) $p['id']] ?? []);
				unset($st['tree']);
				$p['st'] = $st;
				$p['signed'] = $st['start_date'];
				$p['kw'] = $kw[(int) $p['id']] ?? 0.0;
				$p['price'] = $p['contract_price_cents'] !== null ? (int) $p['contract_price_cents'] / 100 : 0.0;
			}
			unset($p);
			$cache['all'] = $projects;
		}
		return array_values(array_filter($cache['all'], static fn ($p) => $p['signed'] !== null
			&& (!$salesId || (int) $p['salesperson_id'] === $salesId)));
	}

	private function noDateCount(int $salesId): int
	{
		return (int) Db::value(
			"SELECT COUNT(*) FROM projects p WHERE COALESCE(p.hold_state, '') <> 'cancelled'" . ($salesId ? ' AND p.salesperson_id = ?' : '') . "
			   AND NOT EXISTS (SELECT 1 FROM project_tasks t WHERE t.project_id = p.id AND t.gate = 'start_clock' AND t.done_date IS NOT NULL)",
			$salesId ? [$salesId] : []
		);
	}

	/** Months from the later of $from and the first data point, through $to. */
	private function months(string $from, string $to, ?string $firstData): array
	{
		$start = max($from, $firstData ?? $to);
		$out = [];
		for ($t = strtotime(substr($start, 0, 7) . '-01'); $t <= strtotime($to); $t = strtotime('+1 month', $t)) {
			$out[] = date('Y-m', $t);
		}
		return $out;
	}

	private function sum(array $rows): array
	{
		$both = array_filter($rows, static fn ($p) => $p['price'] > 0 && $p['kw'] > 0);
		$bk = array_sum(array_column($both, 'kw'));
		return [
			'count' => count($rows),
			'price' => array_sum(array_column($rows, 'price')),
			'kw' => array_sum(array_column($rows, 'kw')),
			'ppw' => $bk > 0 ? array_sum(array_column($both, 'price')) / ($bk * 1000) : null,
			'no_price' => count(array_filter($rows, static fn ($p) => $p['price'] <= 0)),
		];
	}

	private function svcSum(array $rows): array
	{
		$billed = array_filter($rows, static fn ($t) => $t['bill_amount_cents'] !== null);
		$w = array_filter($rows, static fn ($t) => $t['coverage'] === 'warranty');
		return [
			'w_trips' => (int) array_sum(array_column($w, 'trips')),
			'w_hours' => (float) array_sum(array_column($w, 'man_hours')),
			'w_parts' => array_sum(array_map('intval', array_column($w, 'parts_cents'))) / 100,
			'parts' => array_sum(array_map('intval', array_column($rows, 'parts_cents'))) / 100,
			'tickets' => count($rows),
			'trips' => (int) array_sum(array_column($rows, 'trips')),
			'hours' => (float) array_sum(array_column($rows, 'man_hours')),
			'amount' => array_sum(array_map(static fn ($t) => (int) $t['bill_amount_cents'], $billed)) / 100,
			'billed' => count($billed),
		];
	}
}
