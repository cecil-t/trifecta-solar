<?php
declare(strict_types=1);

namespace App;

/**
 * SolarEdge's own figure for the API credits left this billing cycle (GET /accounts/credits, which costs
 * no credits). The last good reply is kept in solaredge-credits.json next to the database, so pages
 * never wait on a call; MonitorCollector refreshes it before deciding on a pull and takes off the calls
 * SolarEdge has not counted yet. When there is no usable reply, the collector goes by its own count alone.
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
		$credits = $r['status'] === 200 ? self::parse($r['json'], $at) : null;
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
	 * @return ?array{at:int, since:int, remaining:int, allocated:?int, start:?int, reset:?int, runs_out:?string}
	 */
	public static function current(): ?array
	{
		$d = self::read();
		if (!isset($d['at'], $d['since'], $d['remaining']) || $d['at'] < time() - self::MAX_AGE) {
			return null;
		}
		if (isset($d['reset']) && $d['reset'] <= time()) {
			return null;
		}
		return array_intersect_key($d, array_flip(['at', 'since', 'remaining', 'allocated', 'start', 'reset', 'runs_out']));
	}

	/**
	 * The figures out of a reply read at $at, or null without a remaining count (contracts billed per
	 * device give null). Never more than the calls left before the hard cap. The cycle turns over at a
	 * time of day, not midnight, so start and reset are timestamps.
	 *
	 * since = calls from here on are not in the balance yet. SolarEdge can be behind on today's calls:
	 * lastConsumptionDate (a UTC date) is the last day it has counted, so later calls are ours to take off.
	 *
	 * @return ?array{since:int, remaining:int, allocated:?int, start:?int, reset:?int, runs_out:?string}
	 */
	public static function parse(mixed $json, int $at): ?array
	{
		if (!is_array($json) || !is_numeric($json['remaining'] ?? null)) {
			return null;
		}
		$time = static fn (string $key): ?int => is_string($json[$key] ?? null) ? (strtotime($json[$key]) ?: null) : null;
		$remaining = (int) $json['remaining'];
		if (is_numeric($json['hardCap'] ?? null) && is_numeric($json['consumed'] ?? null)) {
			$remaining = min($remaining, (int) $json['hardCap'] - (int) $json['consumed']);
		}
		$start = $time('cycleStart');
		$last = is_string($json['lastConsumptionDate'] ?? null) ? strtotime(substr($json['lastConsumptionDate'], 0, 10) . ' 00:00:00 UTC') : false;
		$since = $last !== false ? min($at, $last + 86400) : $at;
		$out = $time('projectedDepletionDate');
		return [
			'since' => max($since, min($at, $start ?? 0)),
			'remaining' => max(0, $remaining),
			'allocated' => is_numeric($json['allocated'] ?? null) ? (int) $json['allocated'] : null,
			'start' => $start,
			'reset' => $time('cycleEnd'),
			'runs_out' => $out !== null ? date('Y-m-d', $out) : null,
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
