<?php
declare(strict_types=1);

namespace App;

/**
 * SolarEdge's own figure for the API credits left this billing cycle (GET /accounts/credits, which costs
 * no credits). The last good reply is kept in solaredge-credits.json next to the database, so pages
 * never wait on a call; MonitorCollector refreshes it before deciding on a pull and takes off the calls
 * it has made since. When there is no usable reply, the collector goes by its own count alone.
 */
final class SolarEdgeCredits
{
	/** How long a balance is trusted without a newer one: long enough for a holiday weekend. */
	private const MAX_AGE = 5 * 86400;
	/** The least time between calls the collector makes on its own, whether or not the last one worked. */
	private const EVERY = 55 * 60;

	/**
	 * One balance call. A usable reply is saved.
	 *
	 * @return array the Http::request result plus url
	 */
	public static function fetch(): array
	{
		$at = time();
		$r = SolarEdge::get('/accounts/credits');
		$credits = $r['status'] === 200 ? self::parse($r['json']) : null;
		$data = $credits !== null ? ['at' => $at] + $credits : (self::read() ?? []);
		self::write(['tried_at' => $at] + $data);
		return $r;
	}

	/** Ask again unless that was done within the hour. */
	public static function refresh(): void
	{
		if ((int) (self::read()['tried_at'] ?? 0) <= time() - self::EVERY) {
			self::fetch();
		}
	}

	/**
	 * The last balance while it can still be used: not too old, and its cycle not over.
	 *
	 * @return ?array{at:int, remaining:int, allocated:?int, start:?string, reset:?string, runs_out:?string}
	 */
	public static function current(): ?array
	{
		$d = self::read();
		if (!isset($d['at'], $d['remaining']) || (int) $d['at'] < time() - self::MAX_AGE) {
			return null;
		}
		if (!empty($d['reset']) && strtotime((string) $d['reset']) <= time() && (int) $d['at'] < strtotime((string) $d['reset'])) {
			return null;
		}
		return [
			'at' => (int) $d['at'],
			'remaining' => (int) $d['remaining'],
			'allocated' => isset($d['allocated']) ? (int) $d['allocated'] : null,
			'start' => $d['start'] ?? null,
			'reset' => $d['reset'] ?? null,
			'runs_out' => $d['runs_out'] ?? null,
		];
	}

	/**
	 * The figures out of a reply, wherever it nests them, or null without a remaining count (contracts
	 * billed per device give null). Dates are kept as Y-m-d; reset is the first day of the next cycle.
	 * Never more than the calls left before the hard cap.
	 *
	 * @return ?array{remaining:int, allocated:?int, start:?string, reset:?string, runs_out:?string}
	 */
	public static function parse(mixed $json): ?array
	{
		if (!is_array($json)) {
			return null;
		}
		$flat = [];
		$walk = static function (array $a, string $prefix) use (&$walk, &$flat): void {
			foreach ($a as $k => $v) {
				is_array($v) ? $walk($v, $prefix . $k . '.') : $flat[strtolower($prefix . $k)] = $v;
			}
		};
		$walk($json, '');
		$number = static function (string $name) use ($flat): ?int {
			foreach ($flat as $k => $v) {
				if (preg_match('/(^|\.)' . $name . '$/', $k) && is_numeric($v)) {
					return (int) $v;
				}
			}
			return null;
		};
		$date = static function (string $pattern) use ($flat): ?string {
			foreach ($flat as $k => $v) {
				if (preg_match($pattern, $k) && is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
					return $m[0];
				}
			}
			return null;
		};
		$remaining = $number('remaining');
		if ($remaining === null) {
			return null;
		}
		$cap = $number('hardcap');
		$used = $number('consumed');
		if ($cap !== null && $used !== null) {
			$remaining = min($remaining, $cap - $used);
		}
		$start = $date('/(cycle|period).*(start|from)|(start|from).*(cycle|period)|(^|\.)start(date)?$/');
		$end = $date('/(cycle|period).*(end|to$)|end.*(cycle|period)|(^|\.)end(date)?$/');
		// An end given as the cycle's last day (the 9th for a cycle from the 10th) resets the day after
		if ($start !== null && $end !== null && substr($start, 8) !== substr($end, 8)) {
			$next = date('Y-m-d', (int) strtotime($end . ' +1 day'));
			$end = substr($next, 8) === substr($start, 8) ? $next : $end;
		}
		return [
			'remaining' => max(0, $remaining),
			'allocated' => $number('allocated'),
			'start' => $start,
			'reset' => $end,
			'runs_out' => $date('/projecteddepletiondate$/'),
		];
	}

	private static function file(): string
	{
		return dirname(Db::path()) . '/solaredge-credits.json';
	}

	private static function read(): ?array
	{
		$d = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
		return is_array($d) ? $d : null;
	}

	private static function write(array $data): void
	{
		@file_put_contents(self::file(), (string) json_encode($data), LOCK_EX);
		@chmod(self::file(), 0660);
	}
}
