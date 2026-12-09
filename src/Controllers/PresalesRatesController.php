<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Activity;
use App\Db;
use App\Presales;
use App\Trench;
use App\View;

/**
 * Pre-Sales > Rates: tax, labor, contingency rules and cap, the commission plan, deposit tiers and
 * payment schedules. New build sheets copy these in; saved build sheets keep their own copies.
 */
final class PresalesRatesController
{
	/** Settings typed as percents (6 = 6%) and stored as fractions. */
	private const PERCENT = ['tax_rate' => true, 'markup_default' => true, 'markup_floor' => true, 'handoff_share' => true];

	public function show(): void
	{
		$old = $_SESSION['old_rates'] ?? null;
		unset($_SESSION['old_rates']);
		$settings = [];
		foreach (array_keys(Presales::SETTINGS) as $k) {
			$settings[$k] = $old['settings'][$k] ?? Presales::setting($k);
			// Percent fields are stored as fractions and shown x 100; typed values come back as percents
			$typed = $old['settings'][$k] ?? null;
			if (isset(self::PERCENT[$k]) && $typed !== null && is_numeric(trim(str_replace([',', '%'], '', (string) $typed)))) {
				$settings[$k] = (string) ((float) trim(str_replace([',', '%'], '', (string) $typed)) / 100);
			}
		}
		View::render('presales/rates', [
			'title' => 'Sales rates',
			'settings' => $settings,
			'commissionTiers' => $old['commission_tiers'] ?? self::tierRows(Presales::setting('commission_tiers')),
			'selfGenTiers' => $old['self_gen_tiers'] ?? self::tierRows(Presales::setting('self_gen_tiers')),
			'templateDefault' => $old['template_default'] ?? (string) array_search(1, array_map('intval', array_column(Presales::paymentTemplates(), 'is_default')), true),
			'deposits' => $old['deposits'] ?? Presales::depositTiers(),
			'templates' => $old['templates'] ?? array_map(static function ($t) {
				$t['lines'] = implode("\n", array_map(static fn ($m) => $m['label'] . ' = ' . rtrim(rtrim(number_format((float) $m['pct'], 2, '.', ''), '0'), '.'), json_decode($t['milestones'], true) ?: []));
				return $t;
			}, Presales::paymentTemplates()),
			'rules' => $old['rules'] ?? Presales::contingencyRules(false),
			'canEdit' => Presales::canEditRates(),
			'utilities' => Db::all('SELECT id, name, price_to_compare, price_to_compare_at FROM utilities WHERE is_active = 1 ORDER BY sort_order, name'),
			'ptcOld' => $old['ptc'] ?? null,
			'activity' => Activity::feed('presales_rates', 1),
		]);
	}

	public function save(): void
	{
		if (!Presales::canEditRates()) {
			View::render('errors/403', ['title' => 'Not allowed'], 'layout', 403);
			return;
		}
		try {
			$changes = Db::transaction(fn () => $this->apply());
		} catch (\InvalidArgumentException $e) {
			$_SESSION['old_rates'] = $_POST;
			flash('error', $e->getMessage() . ' Nothing was saved.');
			redirect('/presales/rates');
		}
		Presales::forgetSettings();
		if ($changes) {
			Activity::event('presales_rates', 1, 'Rates saved: ' . implode('; ', $changes));
		}
		flash('success', $changes ? 'Rates saved. New build sheets use them; saved build sheets keep their own.' : 'No changes.');
		redirect('/presales/rates');
	}

	private function apply(): array
	{
		$changes = [];
		$num = static function ($v, string $label, bool $blankNull = false): ?float {
			$v = trim(str_replace([',', '$', '%'], '', (string) $v));
			if ($v === '') {
				return $blankNull ? null : 0.0;
			}
			if (!is_numeric($v) || (float) $v < 0) {
				throw new \InvalidArgumentException($label . ' must be a number (0 or more).');
			}
			return (float) $v;
		};

		// Single values. Percent fields are typed as percents (6 = 6%).
		$percent = self::PERCENT;
		$numeric = ['tax_rate', 'markup_default', 'markup_floor', 'labor_default', 'labor_rate', 'lodging_rate', 'per_diem_rate', 'site_visit', 'contingency_cap', 'contingency_floor', 'steep_deg', 'stale_days', 'round_to',
			'trench_vd_ac', 'trench_vd_dc', 'trench_allowance_ft', 'trench_dc_amps', 'trench_dc_volts', 'referral_bonus', 'handoff_share',
			'production_other_loss', 'production_optimizer_loss', 'production_sam_adjust', 'production_bare_branch_pct', 'production_leaf_off_from', 'production_leaf_off_to', 'degradation_default',
			'savings_escalation', 'savings_srec_price', 'savings_srec_decline', 'savings_srec_years', 'savings_years', 'savings_discount', 'savings_dep_fed_rate', 'savings_dep_state_rate',
			'proposal_valid_days', 'proposal_valid_max', 'guarantee_pct', 'guarantee_years', 'guarantee_rate', 'layout_gap_in', 'layout_row_gap_in',
			'solarinsure_adder', 'warranty_trip_rate', 'warranty_hour_rate'];
		$skip = ['commission_tiers' => true, 'self_gen_tiers' => true, 'site_visit' => true];
		// Trench builder choices come from fixed lists
		$post = (array) ($_POST['settings'] ?? []);
		if (!in_array((string) ($post['trench_al_from'] ?? ''), [...Trench::SIZES, 'never'], true)) {
			throw new \InvalidArgumentException('Pick when AC wire goes aluminum from the list.');
		}
		if (!isset(Trench::CONDUITS[(string) ($post['trench_comms_conduit'] ?? '')])) {
			throw new \InvalidArgumentException('Pick the comms conduit size from the list.');
		}
		$_POST['settings']['trench_ac_neutral'] = !empty($post['trench_ac_neutral']) ? '1' : '0';
		foreach (['trench_vd_ac' => 'AC voltage drop target', 'trench_vd_dc' => 'DC voltage drop target'] as $k => $label) {
			$v = (float) ($post[$k] ?? 0);
			if ($v <= 0 || $v > 10) {
				throw new \InvalidArgumentException($label . ' must be between 0 and 10%.');
			}
		}
		foreach (['trench_dc_amps' => 'DC string current', 'trench_dc_volts' => 'DC string voltage'] as $k => $label) {
			if ((float) ($post[$k] ?? 0) <= 0) {
				throw new \InvalidArgumentException($label . ' must be more than zero.');
			}
		}
		if (!isset(\App\Production::MODELS[(string) ($post['production_model'] ?? '')])) {
			throw new \InvalidArgumentException('Pick which production estimate the proposal uses.');
		}
		foreach (['production_other_loss' => [40, 'Other system losses'], 'production_optimizer_loss' => [40, 'Optimizer loss'],
			'production_sam_adjust' => [40, 'Extra loss on SAM\'s detailed model'], 'degradation_default' => [5, 'Module degradation']] as $k => [$max, $label]) {
			$v = trim((string) ($post[$k] ?? ''));
			if ($v === '' || !is_numeric($v) || (float) $v < 0 || (float) $v > $max) {
				throw new \InvalidArgumentException($label . ' must be a percent from 0 to ' . $max . '.');
			}
		}
		$bare = trim((string) ($post['production_bare_branch_pct'] ?? ''));
		if ($bare === '' || !is_numeric($bare) || (float) $bare < 0 || (float) $bare > 100) {
			throw new \InvalidArgumentException('Bare-branch shade must be a percent from 0 to 100.');
		}
		foreach (['production_leaf_off_from', 'production_leaf_off_to'] as $k) {
			if (!preg_match('/^(?:[1-9]|1[0-2])$/', trim((string) ($post[$k] ?? '')))) {
				throw new \InvalidArgumentException('Pick the leaf-off months from the lists.');
			}
		}
		if (!isset(\App\Savings::DEP_METHODS[(string) ($post['savings_dep_method'] ?? '')])) {
			throw new \InvalidArgumentException('Pick how federal depreciation is taken.');
		}
		// Savings assumptions (App\Savings::ASSUMPTIONS) and the proposal's limits
		foreach (\App\Savings::ASSUMPTIONS as [$k, $label, $unit, $low, $high]) {
			$v = trim((string) ($post[$k] ?? ''));
			if ($v === '' || !is_numeric($v) || (float) $v < $low || (float) $v > $high) {
				throw new \InvalidArgumentException($label . ' must be ' . $low . ' to ' . $high . ' (' . $unit . ').');
			}
		}
		// Unit slips: a percent typed as a fraction, cents typed into a dollars field (App\UnitGuard)
		$guard = ['tax_rate' => ['tax_rate', 'Sales tax'], 'markup_default' => ['markup', 'Default markup'], 'markup_floor' => ['markup', 'Markup floor'],
			'handoff_share' => ['handoff_share', 'In-house handoff share'], 'contingency_cap' => ['contingency', 'Contingency cap'],
			'labor_default' => ['labor_per_watt', 'Default labor price'], 'trench_vd_ac' => ['voltage_drop', 'AC voltage drop target'],
			'trench_vd_dc' => ['voltage_drop', 'DC voltage drop target'], 'production_other_loss' => ['other_loss', 'Other system losses'],
			'production_optimizer_loss' => ['optimizer_loss', 'Optimizer loss'], 'degradation_default' => ['degradation', 'Module degradation'],
			'production_bare_branch_pct' => ['bare_branch', 'Bare-branch shade'],
			'solarinsure_adder' => ['adder_per_watt', 'Trifecta coverage behind SolarInsure']];
		foreach (\App\Savings::ASSUMPTIONS as $k => [$setting, $label]) {
			$guard[$setting] = [$k, $label];
		}
		foreach ($guard as $setting => [$key, $label]) {
			\App\UnitGuard::check($key, $num((string) ($post[$setting] ?? ''), $label, true), $label);
		}
		$days = (int) ($post['proposal_valid_days'] ?? 0);
		$max = (int) ($post['proposal_valid_max'] ?? 0);
		if ($days < 1 || $max < $days || $max > 365) {
			throw new \InvalidArgumentException('Proposal days: valid for at least 1 day, and the longest a salesperson can set from that up to 365.');
		}
		foreach (['guarantee_pct' => [1, 100, 'Production guarantee percent'], 'guarantee_years' => [1, 30, 'Production guarantee years'],
			'guarantee_rate' => [0, 5, 'Production guarantee payout'], 'layout_gap_in' => [0, 12, 'Site layout gap between panels (inches)'],
			'layout_row_gap_in' => [0, 120, 'Site layout gap between rows (inches)'], 'solarinsure_adder' => [0, 1, 'Trifecta coverage behind SolarInsure ($/W)'],
			'warranty_trip_rate' => [0, 5000, 'Warranty trip charge ($)'], 'warranty_hour_rate' => [0, 1000, 'Warranty hourly rate ($ per man-hour)']] as $k => [$low, $high, $label]) {
			$v = trim((string) ($post[$k] ?? ''));
			if ($v === '' || !is_numeric($v) || (float) $v < $low || (float) $v > $high) {
				throw new \InvalidArgumentException($label . ' must be ' . $low . ' to ' . $high . '.');
			}
		}
		$ins = trim((string) ($post['insurance_expires'] ?? ''));
		if ($ins !== '') {
			$t = \DateTime::createFromFormat('!m/d/Y', $ins) ?: \DateTime::createFromFormat('!Y-m-d', $ins);
			if (!$t) {
				throw new \InvalidArgumentException('Insurance end date: type it as 01/28/2027.');
			}
			$_POST['settings']['insurance_expires'] = $t->format('Y-m-d');
		}
		$floorIn = $num((string) ($_POST['settings']['markup_floor'] ?? ''), 'Markup floor');
		$defaultIn = $num((string) ($_POST['settings']['markup_default'] ?? ''), 'Default markup');
		if ($floorIn !== null && $defaultIn !== null && $defaultIn < $floorIn) {
			throw new \InvalidArgumentException('The default markup can\'t be below the markup floor.');
		}
		foreach (Presales::SETTINGS as $k => [$default, $label]) {
			if (isset($skip[$k])) {
				continue;
			}
			$raw = (string) ($_POST['settings'][$k] ?? '');
			if ($k === 'labor_default' && ($num($raw, $label) ?? 0) <= 0) {
				throw new \InvalidArgumentException('The default labor price can\'t be zero.');
			}
			if (in_array($k, $numeric, true)) {
				$v = $num($raw, $label);
				$value = isset($percent[$k]) ? (string) round($v / 100, 6) : (string) $v;
			} else {
				$value = trim($raw);
			}
			$have = Presales::setting($k);
			if ((string) $have !== $value && !(is_numeric($have) && is_numeric($value) && abs((float) $have - (float) $value) < 0.0000001)) {
				Db::run('INSERT OR REPLACE INTO presales_settings (key, value, updated_at) VALUES (?, ?, ?)', [$k, $value, now_utc()]);
				$changes[] = $label;
			}
		}

		// Each utility's Price to Compare, for the true-up when OpenEI gives no generation part
		foreach (Db::all('SELECT id, name, price_to_compare FROM utilities WHERE is_active = 1') as $u) {
			$raw = trim((string) ($_POST['ptc'][$u['id']] ?? ''));
			$v = $num($raw, $u['name'] . ' Price to Compare', true);
			if ($v !== null && $v > 60) {
				throw new \InvalidArgumentException($u['name'] . ' Price to Compare is in cents per kWh, e.g. 10.5.');
			}
			\App\UnitGuard::check('ptc_cents', $v, $u['name'] . ' Price to Compare');
			$have = $u['price_to_compare'] === null ? null : (float) $u['price_to_compare'];
			if (($v === null) !== ($have === null) || ($v !== null && abs($v - $have) > 0.00001)) {
				Db::update('utilities', (int) $u['id'], ['price_to_compare' => $v, 'price_to_compare_at' => $v === null ? null : date('Y-m-d')]);
				$changes[] = $u['name'] . ' Price to Compare';
			}
		}

		// Commission plan: tax-bracket tiers for commission and the self-generated lead bonus
		foreach (['commission_tiers' => 'Commission tiers', 'self_gen_tiers' => 'Self-generated lead bonus tiers'] as $k => $label) {
			$value = json_encode(self::readTiers((array) ($_POST[$k] ?? []), $label, $num));
			if ($value !== Presales::setting($k) && !($value === '[]' && Presales::setting($k) === '')) {
				Db::run('INSERT OR REPLACE INTO presales_settings (key, value, updated_at) VALUES (?, ?, ?)', [$k, $value, now_utc()]);
				$changes[] = $label;
			}
		}

		// Deposit tiers
		$rows = [];
		foreach ((array) ($_POST['deposits'] ?? []) as $r) {
			$amount = $num($r['amount'] ?? '', 'Deposit', true);
			if ($amount === null) {
				continue;
			}
			$class = ($r['class'] ?? '') === 'commercial' ? 'commercial' : 'residential';
			$min = $num($r['min_kw'] ?? '', 'Deposit kW from');
			$max = $num($r['max_kw'] ?? '', 'Deposit kW to', true);
			if ($max !== null && $max <= $min) {
				throw new \InvalidArgumentException('A deposit tier\'s "up to" kW must be more than its "from" kW.');
			}
			$rows[] = ['class' => $class, 'min_kw' => $min, 'max_kw' => $max, 'amount' => $amount, 'sort_order' => count($rows) + 1];
		}
		$changes = array_merge($changes, $this->replace('presales_deposit_tiers', $rows, ['class', 'min_kw', 'max_kw', 'amount', 'sort_order'], 'deposit tiers'));

		// Payment schedules: one milestone per line, "Label = percent"
		$rows = [];
		$tdefault = (string) ($_POST['template_default'] ?? '');
		foreach ((array) ($_POST['templates'] ?? []) as $i => $t) {
			$name = trim((string) ($t['name'] ?? ''));
			$text = trim((string) ($t['lines'] ?? ''));
			if ($name === '' && $text === '') {
				continue;
			}
			if ($name === '') {
				throw new \InvalidArgumentException('Each payment schedule needs a name.');
			}
			$ms = [];
			foreach (preg_split('/\R/', $text) as $line) {
				if (trim($line) === '') {
					continue;
				}
				if (!preg_match('/^(.+?)\s*=\s*([\d.]+)\s*%?$/', trim($line), $m)) {
					throw new \InvalidArgumentException('Payment schedule "' . $name . '": write each payment as "Label = percent", e.g. "Final payment = 25".');
				}
				$ms[] = ['label' => trim($m[1]), 'pct' => (float) $m[2]];
			}
			$total = array_sum(array_column($ms, 'pct'));
			if (!$ms || abs($total - 100) > 0.001) {
				throw new \InvalidArgumentException('Payment schedule "' . $name . '" adds up to ' . $total . '% of the balance after the deposit; it must be 100%.');
			}
			$rows[] = ['name' => $name, 'milestones' => json_encode($ms), 'is_default' => (string) $i === $tdefault ? 1 : 0, 'sort_order' => count($rows) + 1];
		}
		if (count(array_unique(array_column($rows, 'name'))) !== count($rows)) {
			throw new \InvalidArgumentException('Payment schedule names must be different.');
		}
		if ($rows && !array_filter(array_column($rows, 'is_default'))) {
			$rows[0]['is_default'] = 1;
		}
		$changes = array_merge($changes, $this->replace('presales_payment_templates', $rows, ['name', 'milestones', 'is_default', 'sort_order'], 'payment schedules'));

		// Contingency rules (rule ids are kept, because build sheets remember checked manual rules by id)
		$keep = [];
		$ruleChanged = false;
		foreach ((array) ($_POST['rules'] ?? []) as $r) {
			$name = trim((string) ($r['name'] ?? ''));
			if ($name === '') {
				continue;
			}
			$trigger = array_key_exists((string) ($r['trigger'] ?? ''), Presales::TRIGGERS) ? $r['trigger'] : 'manual';
			$row = ['name' => $name, 'pct' => $num($r['pct'] ?? '', 'Contingency %'), 'reason' => trim((string) ($r['reason'] ?? '')) ?: null,
				'trigger' => $trigger, 'is_active' => empty($r['is_active']) ? 0 : 1, 'sort_order' => count($keep) + 1];
			$rid = (int) ($r['id'] ?? 0);
			$have = $rid ? Db::one('SELECT * FROM presales_contingency_rules WHERE id = ?', [$rid]) : null;
			if ($have) {
				foreach ($row as $k => $v) {
					if ((string) $have[$k] !== (string) $v && !(is_numeric($have[$k]) && is_numeric($v) && abs((float) $have[$k] - (float) $v) < 0.0000001)) {
						$ruleChanged = true;
					}
				}
				Db::update('presales_contingency_rules', $rid, $row);
				$keep[] = $rid;
			} else {
				if (Db::value('SELECT 1 FROM presales_contingency_rules WHERE name = ?', [$name])) {
					throw new \InvalidArgumentException('There is already a contingency rule named "' . $name . '".');
				}
				$keep[] = Db::insert('presales_contingency_rules', $row);
				$ruleChanged = true;
			}
		}
		$ph = $keep ? implode(',', array_fill(0, count($keep), '?')) : '0';
		if (Db::value("SELECT COUNT(*) FROM presales_contingency_rules WHERE id NOT IN ($ph)", $keep)) {
			Db::run("DELETE FROM presales_contingency_rules WHERE id NOT IN ($ph)", $keep);
			$ruleChanged = true;
		}
		if ($ruleChanged) {
			$changes[] = 'contingency rules';
		}
		return $changes;
	}

	/** Replace a small table's rows when they differ; returns the change note. */
	private function replace(string $table, array $rows, array $cols, string $label): array
	{
		$have = Db::all('SELECT ' . implode(', ', $cols) . " FROM $table ORDER BY id");
		$norm = static fn (array $rs) => json_encode(array_map(static fn ($r) => array_map(static fn ($v) => is_numeric($v) ? round((float) $v, 6) : $v, array_values(array_intersect_key($r, array_flip($cols)))), $rs));
		if ($norm($have) === $norm($rows)) {
			return [];
		}
		Db::run("DELETE FROM $table");
		foreach ($rows as $r) {
			Db::insert($table, array_intersect_key($r, array_flip($cols)));
		}
		return [$label];
	}

	/** Stored tiers (JSON, rates as fractions) as form rows (percents). */
	private static function tierRows(string $json): array
	{
		return array_map(static fn ($t) => [
			'upto' => $t['upto'] === null ? '' : Presales::field((float) $t['upto'], 2),
			'rate' => Presales::field($t['rate'] * 100, 4),
		], \App\Commission::tiers(json_decode($json, true) ?: []));
	}

	/** Tier rows from the form: "up to" blank means no limit (only the last tier). */
	private static function readTiers(array $rows, string $label, callable $num): array
	{
		$out = [];
		$open = 0;
		foreach ($rows as $r) {
			$rate = $num($r['rate'] ?? '', $label . ' rate', true);
			if ($rate === null) {
				continue;
			}
			if ($rate > 100) {
				throw new \InvalidArgumentException($label . ': a rate can\'t be over 100%.');
			}
			\App\UnitGuard::check('tier_rate', $rate, $label . ' rate');
			$upto = $num($r['upto'] ?? '', $label . ' limit', true);
			if ($upto === null) {
				$open++;
			}
			$out[] = ['upto' => $upto, 'rate' => round($rate / 100, 6)];
		}
		if ($open > 1) {
			throw new \InvalidArgumentException($label . ': only the last tier can have no "up to" limit.');
		}
		$limits = array_filter(array_column($out, 'upto'), static fn ($v) => $v !== null);
		if (count(array_unique(array_map('strval', $limits))) !== count($limits)) {
			throw new \InvalidArgumentException($label . ': each "up to" limit can only be listed once.');
		}
		return \App\Commission::tiers($out);
	}
}
