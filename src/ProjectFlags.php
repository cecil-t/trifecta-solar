<?php
declare(strict_types=1);

namespace App;

/**
 * The project page's flags gathered across projects for the dashboard: customer updates waiting
 * (CustomerNotices), overdue tasks and missed targets (Overdue). Same rules as the project page:
 * notices on any project that isn't cancelled, overdue flags on active projects only.
 */
final class ProjectFlags
{
	/**
	 * Flagged projects, the longest-standing flag first.
	 *
	 * @return list<array{pid:int,number:string,name:string,notices:list<array>,todos:list<array>,missed:list<array>,late:bool,oldest:string}>
	 */
	public static function all(): array
	{
		$projects = Db::all("SELECT * FROM projects WHERE COALESCE(hold_state, '') <> 'cancelled'");
		$ids = array_map('intval', array_column($projects, 'id'));
		$tasks = Tasks::forProjects($ids);
		$todos = Overdue::todos($ids);
		$notices = [];
		foreach (CustomerNotices::allPending() as $n) {
			$notices[(int) $n['project_id']][] = $n;
		}
		$me = (int) Auth::id();
		$out = [];
		foreach ($projects as $p) {
			$pid = (int) $p['id'];
			$rows = $tasks[$pid] ?? [];
			$status = Tasks::status($p, $rows);
			$active = Overdue::applies($p, $status['phase']);
			$flags = ['missed' => $active ? Overdue::missed($rows) : [], 'todos' => $active ? ($todos[$pid] ?? []) : []];
			if (!$flags['missed'] && !$flags['todos'] && empty($notices[$pid])) {
				continue;
			}
			$client = Overdue::forClient($flags);
			$dates = array_merge(array_column($flags['missed'], 'target'), array_column($flags['todos'], 'due'));
			$noticeLines = [];
			foreach ($notices[$pid] ?? [] as $n) {
				$dates[] = (string) ($n['event_date'] ?: substr((string) $n['created_at'], 0, 10));
				$noticeLines[] = [
					'text' => CustomerNotices::line($n),
					'owner' => (string) ($n['owner_initials'] ?: mb_substr((string) $n['owner_name'], 0, 1)),
					'owner_name' => (string) $n['owner_name'],
					'mine' => $n['owner_id'] !== null && (int) $n['owner_id'] === $me,
				];
			}
			// Missed targets link to the task on the project page
			$missed = array_map(static fn ($m) => ['href' => '/projects/' . $pid . $m['href']] + $m, $client['missed']);
			$out[] = [
				'pid' => $pid,
				'number' => (string) $p['project_number'],
				'name' => (string) $p['name'],
				'notices' => $noticeLines,
				'todos' => $client['todos'],
				'missed' => $missed,
				'late' => $client['late'],
				'oldest' => $dates ? min($dates) : '',
			];
		}
		usort($out, static fn ($a, $b) => [$a['oldest'], $a['number']] <=> [$b['oldest'], $b['number']]);
		return $out;
	}
}
