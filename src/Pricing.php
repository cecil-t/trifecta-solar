<?php
declare(strict_types=1);

namespace App;

/**
 * The build sheet math, in one place. Pure: takes a design row, its lines, arrays and the
 * contingency rules, returns every figure the page shows. Nothing is rounded except the final
 * price (up to the next $100) and the payment milestones; displays round for reading only.
 *
 * Order of operations (same as the old Master Buildsheet, with its known slips fixed):
 *   unit             = catalog cost (price + shipping), or a price override that has a reason,
 *                      plus the extended warranty and SolarInsure add-ons when they apply
 *   line cost        = max(unit x qty + setup, minimum) + tax (6% on BOS always, on major
 *                      equipment unless the job is tax exempt; "tax included" and fees untaxed)
 *   base cost        = lines + warranty program (+ Trifecta coverage behind SolarInsure) + labor
 *                      + overnight + per diem + site visit
 *   contingency      = base cost x rule % (capped), at least the minimum, or an override with a reason
 *   marked up        = (base cost + contingency) x (1 + markup)
 *   commission       = with a commission plan (tiers): the commissionable price P that covers its own
 *                      commission, P = marked up + tiered commission on P (solved exactly per bracket).
 *                      Build sheets from before plans: marked up rounded up to $100, x the adjusted
 *                      commission %, + step-down amount, as the old sheet did.
 *   pass-through     = catalog lines priced "pass-through": added after markup, no commission, no tax
 *   final price      = commissionable price + pass-through + extras without markup, rounded up to $100
 *   commission paid  = tiered on the final price less pass-through and extras (no markup, no commission)
 *   bonuses          = self-generated lead bonus (tiered) or referral bonus (flat): out of margin
 *   gross margin     = final price - extras - pass-through paid to the salesperson - all cost
 *                      (incl. contingency) - commission - bonuses
 */
final class Pricing
{
	public const EQUIPMENT_CATS = ['modules', 'inverters', 'mlpe', 'batteries', 'racking'];
	private const MOUNT_SHORT = ['roof' => 'Roof', 'ground' => 'Fixed ground', 'carport' => 'Carport', 'tracker' => 'Tracker'];

	public static function ceilTo(float $v, float $step): float
	{
		if ($step <= 0) {
			return $v;
		}
		// tolerate float noise just above a round number (24700.0000001 stays 24700)
		return ceil(round($v / $step, 6)) * $step;
	}

	/**
	 * [mount => [panels, DC watts]] from the arrays, or [] with none. An array's watts come from its
	 * panel (module_key, or the site layout's for a drawn array not saved since), else the sheet average.
	 *
	 * @return array<string, array{0:int, 1:float}>
	 */
	public static function panelsByMount(array $d, array $lines, array $arrays, int $panels, float $dcWatts): array
	{
		if (!$arrays) {
			return [];
		}
		$watts = [];
		foreach ($lines as $l) {
			if ($l['category'] === 'modules' && (float) ($l['watts'] ?? 0) > 0) {
				$watts[Layout::moduleKey($l)] = (float) $l['watts'];
			}
		}
		$layoutMods = [];
		foreach ((json_decode((string) ($d['layout_json'] ?? ''), true)['arrays'] ?? []) as $la) {
			if (is_array($la) && isset($la['key'])) {
				$layoutMods[(string) $la['key']] = (string) ($la['mod'] ?? '');
			}
		}
		$avg = $panels > 0 ? $dcWatts / $panels : 0.0;
		$out = [];
		foreach ($arrays as $a) {
			$mount = (string) ($a['mount'] ?? 'roof') === 'pole' ? 'tracker' : (string) ($a['mount'] ?? 'roof');
			$n = max(0, (int) ($a['panels'] ?? 0));
			$key = (string) ($a['module_key'] ?? '') ?: ($layoutMods[(string) ($a['layout_key'] ?? '')] ?? '');
			$w = count($watts) === 1 ? reset($watts) : ($watts[$key] ?? $avg);
			$out[$mount][0] = ($out[$mount][0] ?? 0) + $n;
			$out[$mount][1] = ($out[$mount][1] ?? 0.0) + $n * $w;
		}
		return $out;
	}

	/**
	 * @param array $d       presales_designs row (or the same keys from a form)
	 * @param array $lines   presales_design_lines rows (category 'extra' = without markup)
	 * @param array $arrays  presales_design_arrays rows
	 * @param array $rules   presales_contingency_rules rows (active)
	 */
	public static function calculate(array $d, array $lines, array $arrays, array $rules, float $roundTo = 100): array
	{
		$exempt = !empty($d['tax_exempt']);
		$taxRate = (float) ($d['tax_rate'] ?? 0);
		$solarInsure = !empty($d['warranty_is_solarinsure']);

		// System size from the module lines
		$dcWatts = 0.0;
		$panels = 0;
		foreach ($lines as $l) {
			if ($l['category'] === 'modules') {
				$q = max(0, (int) round((float) ($l['qty'] ?? 0)));
				$panels += $q;
				$dcWatts += $q * (float) ($l['watts'] ?? 0);
			}
		}

		// Panels and DC watts on each mount, for the automatic quantity of an item that fits only some
		// mounts (catalog "Fits"): roof rapid shutdown on a tracker plus roof job counts the roof panels
		$onMount = self::panelsByMount($d, $lines, $arrays, $panels, $dcWatts);

		$out = [];
		$extras = [];
		$acKw = 0.0;
		$kwh = 0.0;
		$batteryKw = 0.0;
		$equipCost = 0.0;
		$taxTotal = 0.0;
		$hasSitework = false;
		$overrideCount = 0;
		$passTotal = 0.0;    // pass-through lines: after markup, no commission
		$passPayout = 0.0;   // ...of which paid to the salesperson
		$costPayout = 0.0;   // marked-up lines paid to the salesperson (inside cost)
		foreach ($lines as $i => $l) {
			$cat = $l['category'];
			if ($cat === 'extra') {
				$amt = (float) ($l['price'] ?? 0) * (float) (($l['qty'] ?? null) === null || $l['qty'] === '' ? 1 : $l['qty']);
				$extras[] = $l + ['amount' => $amt];
				continue;
			}
			$rule = $l['qty_rule'] ?? 'manual';
			$fits = $rule !== 'manual' ? Projects::installTypes($l['mounts'] ?? null) : [];
			$scope = null;   // the mounts counted, when the item fits only some of the sheet's arrays
			[$linePanels, $lineWatts] = [$panels, $dcWatts];
			if ($fits && $onMount && array_diff(array_keys($onMount), $fits)) {
				$linePanels = 0;
				$lineWatts = 0.0;
				foreach (array_intersect_key($onMount, array_flip($fits)) as [$n, $w]) {
					$linePanels += $n;
					$lineWatts += $w;
				}
				$scope = array_values(array_intersect($fits, array_keys($onMount)));
			}
			$qtyAuto = match ($rule) {
				'dc_watts'     => $lineWatts,
				'modules'      => (float) $linePanels,
				'module_pairs' => (float) (int) ceil($linePanels / 2),
				default        => null,
			};
			// A worked-out quantity can be typed over, with a reason (e.g. rapid shutdown on the roof
			// panels only); without a reason the typed number waits and the line keeps its count
			$qo = $l['qty_override'] ?? null;
			$qtyOverridden = $qtyAuto !== null && $qo !== null && $qo !== '' && trim((string) ($l['qty_reason'] ?? '')) !== '';
			$qty = $qtyAuto === null ? max(0.0, (float) ($l['qty'] ?? 0)) : ($qtyOverridden ? max(0.0, (float) $qo) : $qtyAuto);
			$catalogUnit = (float) ($l['price'] ?? 0) + (float) ($l['shipping'] ?? 0);
			$ovr = $l['price_override'] ?? null;
			$lineOverridden = $ovr !== null && $ovr !== '' && trim((string) ($l['override_reason'] ?? '')) !== '';
			$addOns = (!empty($l['ext_warranty']) ? (float) ($l['ext_warranty_cost'] ?? 0) : 0)
				+ ($solarInsure ? (float) ($l['siw_cost'] ?? 0) : 0);
			$unit = ($lineOverridden ? (float) $ovr : $catalogUnit) + $addOns;
			if ($lineOverridden) {
				$overrideCount++;
			}
			$subtotal = 0.0;
			$minApplied = false;
			if ($qty > 0) {
				$subtotal = $unit * $qty + (float) ($l['setup_cost'] ?? 0);
				$min = $l['min_total'] ?? null;
				if ($min !== null && $min !== '' && $subtotal < (float) $min) {
					$subtotal = (float) $min;
					$minApplied = true;
				}
			}
			$pass = ($l['pricing'] ?? 'markup') === 'pass';
			$paysSales = !empty($l['pays_sales']);
			$class = $l['tax_class'] ?? 'bos';
			$taxable = !$pass && ($class === 'bos' || ($class === 'major' && !$exempt));
			$tax = $taxable ? $subtotal * $taxRate : 0.0;
			$cost = $subtotal + $tax;
			if ($pass) {
				$passTotal += $cost;
				$passPayout += $paysSales ? $cost : 0.0;
			} else {
				$equipCost += $cost;
				$costPayout += $paysSales ? $cost : 0.0;
			}
			$taxTotal += $tax;
			if (in_array($cat, ['inverters', 'mlpe'], true)) {
				$acKw += $qty * (float) ($l['ac_kw'] ?? 0);
			}
			if ($cat === 'batteries') {
				$kwh += $qty * (float) ($l['kwh'] ?? 0);
				$batteryKw += $qty * (float) ($l['kw'] ?? 0);
			}
			if ($subtotal > 0 && in_array($cat, ['sitework', 'foundation', 'trench_parts'], true)) {
				$hasSitework = true;
			}
			$out[$i] = $l + [
				'qty_resolved' => $qty, 'qty_auto' => $qtyAuto, 'qty_overridden' => $qtyOverridden,
				// Short, for the note under the quantity: "Roof only", "Tracker only"
				'qty_scope' => $scope === null ? null : ($scope ? implode(' + ', array_map(static fn ($m) => self::MOUNT_SHORT[$m] ?? $m, $scope)) . ' only' : 'Fits no array'),
				'qty_override_pending' => $qtyAuto !== null && !$qtyOverridden && $qo !== null && $qo !== '',
				'unit_total' => $unit, 'subtotal' => $subtotal, 'min_applied' => $minApplied,
				'overridden' => $lineOverridden, 'catalog_unit' => $catalogUnit + $addOns,
				'override_pending' => !$lineOverridden && $ovr !== null && $ovr !== '',
				'taxable' => $taxable, 'tax' => $tax, 'cost' => $cost, 'pass' => $pass, 'pays_sales' => $paysSales,
			];
		}

		// Warranty program (per DC watt, no tax), plus Trifecta's own coverage behind SolarInsure
		$warrantyCost = (float) ($d['warranty_price'] ?? 0) * $dcWatts;
		$warrantyAdder = !empty($d['warranty_is_solarinsure']) ? (float) ($d['warranty_adder'] ?? 0) * $dcWatts : 0.0;

		// Labor
		$laborValue = (float) ($d['labor_value'] ?? 0);
		$labor = ($d['labor_mode'] ?? 'per_watt') === 'total' ? $laborValue : $laborValue * $dcWatts;
		$laborRate = (float) ($d['labor_rate'] ?? 0);
		$manHours = $laborRate > 0 ? $labor / $laborRate : null;
		$overnight = (float) ($d['overnight'] ?? 0);
		$perDiem = (float) ($d['per_diem'] ?? 0);
		$siteVisit = (float) ($d['site_visit'] ?? 0);

		$baseCost = $equipCost + $warrantyCost + $warrantyAdder + $labor + $overnight + $perDiem + $siteVisit;

		// Contingency
		// The arrays' mounts are the install type once there are arrays (a saved value may be older)
		$installTypes = $arrays ? [] : Projects::installTypes($d['install_type'] ?? null);
		$steep = (float) ($d['steep_deg'] ?? 30);
		$mounts = array_column($arrays, 'mount');
		$steepArrays = [];
		foreach ($arrays as $k => $a) {
			if (($a['mount'] ?? '') !== 'tracker' && $a['tilt'] !== null && $a['tilt'] !== '' && (float) $a['tilt'] > $steep) {
				$steepArrays[] = $k;
			}
		}
		$manual = array_map('intval', is_array($d['contingency_manual'] ?? null) ? $d['contingency_manual'] : (json_decode((string) ($d['contingency_manual'] ?? ''), true) ?: []));
		// Carports, trackers and fixed ground mounts are all ground mounts
		$groundMount = (bool) array_intersect([...$installTypes, ...$mounts], Projects::GROUND_FAMILY);
		$poleTracker = in_array('tracker', [...$installTypes, ...$mounts], true);
		$ruleRows = [];
		$rulePct = 0.0;
		foreach ($rules as $r) {
			$why = null;
			switch ($r['trigger']) {
				case 'always':
					$why = 'Always on';
					break;
				case 'ground_work':
					$why = $hasSitework ? 'Trenching, boring or foundation lines' : ($groundMount ? 'Ground mount (fixed, carport or tracker)' : null);
					break;
				case 'pole_tracker':
					$why = $poleTracker ? 'Dual-axis tracker' : null;
					break;
				case 'difficult_access':
					// Only a steep roof turns this on. Equipment rental (telehandler, lift, excavator) is
					// routine staging and already priced as its own line; crane jobs are checked by hand.
					$why = $steepArrays ? 'Array steeper than ' . rtrim(rtrim(number_format($steep, 1), '0'), '.') . '°' : null;
					break;
			}
			$auto = $why !== null;
			$on = $auto || in_array((int) $r['id'], $manual, true);
			if ($on) {
				$rulePct += (float) $r['pct'];
			}
			$ruleRows[] = $r + ['on' => $on, 'auto' => $auto, 'why' => $why, 'manual_ok' => in_array($r['trigger'], ['manual', 'difficult_access'], true)];
		}
		$cap = (float) ($d['contingency_cap'] ?? 0);
		$appliedPct = $cap > 0 ? min($rulePct, $cap) : $rulePct;
		$ruleAmount = $baseCost * $appliedPct / 100;
		$floor = (float) ($d['contingency_floor'] ?? 0);
		$floorApplied = $baseCost > 0 && $ruleAmount < $floor;
		$contingency = $baseCost > 0 ? max($ruleAmount, $floor) : 0.0;
		$override = $d['contingency_override'] ?? null;
		$overridden = $override !== null && $override !== '' && trim((string) ($d['contingency_reason'] ?? '')) !== '';
		if ($overridden) {
			$contingency = $baseCost * (float) $override / 100;
		}
		$costTotal = $baseCost + $contingency;

		// Markup, commission, price
		$discount = max(0.0, (float) ($d['discount_amount'] ?? 0));
		$markup = (float) ($d['markup'] ?? 0);
		$markedUp = $costTotal * (1 + $markup);
		$extrasTotal = array_sum(array_column($extras, 'amount'));
		$plan = is_array($d['commission_plan'] ?? null) ? $d['commission_plan'] : Commission::plan($d['commission_plan'] ?? null);
		$leadSource = $d['lead_source'] ?? null;
		$selfGenAllowed = !isset($d['self_gen_allowed']) || $d['self_gen_allowed'];
		if ($plan !== null) {
			// Commission is a share of the commissionable price (price less pass-through and extras)
			$commissionable = $markedUp > 0 ? Commission::grossUp($plan['commission'], $markedUp) : 0.0;
			$commissionBase = $commissionable;
			$preRound = $commissionable + $passTotal + $extrasTotal;
			$price = $preRound > 0 ? self::ceilTo($preRound, $roundTo) : 0.0;
			// The company's own discount comes off the rounded price; commission is paid on what is left
			$listPrice = $price;
			$price = max(0.0, $price - $discount);
			$commissionable = max(0.0, $price - $passTotal - $extrasTotal);
			$bonus = Commission::amounts($plan, $commissionable, $leadSource, $selfGenAllowed);
			$commission = $bonus['commission'];
			$selfGen = $bonus['self_gen'];
			$referralBonus = $bonus['referral_bonus'];
			$handoffShare = !empty($d['handoff_user_id']) ? $plan['handoff_share'] : 0.0;
		} else {
			// Build sheets from before commission plans: the old sheet's single rate
			$commissionBase = self::ceilTo($markedUp, $roundTo);
			$commission = (float) ($d['commission_rate'] ?? 0) > 0
				? $commissionBase * (float) ($d['commission_adjusted'] ?? 0) + (float) ($d['commission_step_down'] ?? 0)
				: 0.0;
			$preRound = $markedUp + $commission + $passTotal + $extrasTotal;
			$price = $preRound > 0 ? self::ceilTo($preRound, $roundTo) : 0.0;
			$listPrice = $price;
			$price = max(0.0, $price - $discount);
			$commissionable = max(0.0, $price - $passTotal - $extrasTotal);
			$selfGen = 0.0;
			$referralBonus = 0.0;
			$handoffShare = 0.0;
		}
		// Revenue the margin is measured on: the price less money that only passes through us
		// (extras, and pass-through items paid to the salesperson). Pass-through items nobody is
		// paid for (a processing fee) stay in, so they count as margin.
		$netRevenue = $price - $extrasTotal - $passPayout;
		$grossMargin = $netRevenue - $costTotal - $commission - $selfGen - $referralBonus;
		$toSalesperson = $commission + $selfGen + $costPayout + $passPayout + $siteVisit;

		// Retail share per line: every marked-up line carries its share of contingency, markup,
		// commission and rounding, so those lines add up to the price less pass-through and extras;
		// a pass-through line's retail is its own amount.
		$markupRevenue = $price - $extrasTotal - $passTotal;
		$factor = $costTotal > 0 ? $markupRevenue / $costTotal : 0.0;
		foreach ($out as $i => $l) {
			$retail = $l['pass'] ? $l['cost'] : $l['cost'] * $factor;
			$out[$i]['retail'] = $retail;
			$out[$i]['retail_per_watt'] = $dcWatts > 0 ? $retail / $dcWatts : null;
			$out[$i]['cost_per_watt'] = $dcWatts > 0 ? $l['cost'] / $dcWatts : null;
		}

		// Payments: fixed deposit, then milestones as % of the balance; each rounds up to $100
		// except the last, which takes what is left so the total is exact.
		$depOverridden = ($d['deposit_override'] ?? null) !== null && $d['deposit_override'] !== '' && trim((string) ($d['deposit_reason'] ?? '')) !== '';
		$deposit = $depOverridden ? (float) $d['deposit_override'] : (float) ($d['deposit'] ?? 0);
		$milestones = is_array($d['payment_milestones'] ?? null) ? $d['payment_milestones'] : (json_decode((string) ($d['payment_milestones'] ?? ''), true) ?: []);
		$payments = [];
		if ($price > 0) {
			$payments[] = ['label' => 'Deposit', 'amount' => $deposit, 'pct_balance' => null, 'pct_total' => $price > 0 ? $deposit / $price : null];
			$balance = $price - $deposit;
			$left = $balance;
			$n = count($milestones);
			foreach (array_values($milestones) as $k => $m) {
				$amt = $k === $n - 1 ? $left : min($left, self::ceilTo($balance * (float) $m['pct'] / 100, $roundTo));
				$left -= $amt;
				$payments[] = ['label' => (string) $m['label'], 'amount' => $amt, 'pct_balance' => (float) $m['pct'] / 100, 'pct_total' => $amt / $price];
			}
		}
		$milestonePct = array_sum(array_map(static fn ($m) => (float) $m['pct'], $milestones));

		$arraysPanels = array_sum(array_map(static fn ($a) => (int) ($a['panels'] ?? 0), $arrays));

		// Subtotals per category (cost, tax, retail)
		$cats = [];
		foreach ($out as $l) {
			$c = &$cats[$l['category']];
			$c ??= ['subtotal' => 0.0, 'tax' => 0.0, 'cost' => 0.0, 'retail' => 0.0];
			$c['subtotal'] += $l['subtotal'];
			$c['tax'] += $l['tax'];
			$c['cost'] += $l['cost'];
			$c['retail'] += $l['retail'];
			unset($c);
		}

		// Domestic content and FEOC, over the major equipment on the build sheet. Domestic content is
		// cost-weighted across the lines that have a percentage; lines without one are counted.
		$dcCost = 0.0;
		$dcUs = 0.0;
		$dcUnknown = [];
		$feocNo = [];
		$feocUnknown = [];
		foreach ($out as $l) {
			if (!in_array($l['category'], self::EQUIPMENT_CATS, true) || $l['subtotal'] <= 0) {
				continue;
			}
			if ($l['domestic_content_pct'] ?? null) {
				$dcCost += $l['subtotal'];
				$dcUs += $l['subtotal'] * (float) $l['domestic_content_pct'] / 100;
			} elseif (($l['domestic_content_pct'] ?? null) === null || $l['domestic_content_pct'] === '') {
				$dcUnknown[] = $l['name'];
			} else {
				$dcCost += $l['subtotal'];
			}
			$feoc = $l['feoc_ok'] ?? null;
			if ($feoc === null || $feoc === '') {
				$feocUnknown[] = $l['name'];
			} elseif (!(int) $feoc) {
				$feocNo[] = $l['name'];
			}
		}

		return [
			'lines' => $out,
			'extras' => $extras,
			'dc_watts' => $dcWatts,
			'dc_kw' => $dcWatts / 1000,
			'ac_kw' => $acKw,
			'ratio' => $acKw > 0 ? ($dcWatts / 1000) / $acKw : null,
			'panels' => $panels,
			'storage_kwh' => $kwh,
			'storage_kw' => $batteryKw,
			'equipment_cost' => $equipCost,
			'tax_total' => $taxTotal,
			'warranty_cost' => $warrantyCost,
			'warranty_adder_cost' => $warrantyAdder,
			'labor' => $labor,
			'man_hours' => $manHours,
			'overnight' => $overnight,
			'per_diem' => $perDiem,
			'site_visit' => $siteVisit,
			'base_cost' => $baseCost,
			'contingency' => $contingency,
			'contingency_pct' => $baseCost > 0 ? $contingency / $baseCost : null,
			'contingency_rules' => $ruleRows,
			'contingency_rule_pct' => $rulePct,
			'contingency_applied_pct' => $appliedPct,
			'contingency_capped' => $cap > 0 && $rulePct > $cap,
			'contingency_floor_applied' => $floorApplied && !$overridden,
			'contingency_rule_amount' => max($ruleAmount, $baseCost > 0 ? $floor : 0),
			'contingency_overridden' => $overridden,
			'price_overrides' => $overrideCount,
			'cost_total' => $costTotal,
			'marked_up' => $markedUp,
			'markup_amount' => $markedUp - $costTotal,
			'commission_base' => $commissionBase,
			'commission' => $commission,
			'commissionable' => $commissionable,
			'plan' => $plan,
			'self_gen' => $selfGen,
			'lead_source' => $leadSource,
			'self_gen_allowed' => $selfGenAllowed,
			'referral_bonus' => $referralBonus,
			'handoff_share' => $handoffShare,
			'handoff_amount' => $toSalesperson * $handoffShare,
			'pass_total' => $passTotal,
			'pass_payout' => $passPayout,
			'cost_payout' => $costPayout,
			'to_salesperson' => $toSalesperson,
			'extras_total' => $extrasTotal,
			'pre_round' => $preRound,
			'rounding' => $listPrice - $preRound,
			'list_price' => $listPrice,
			'discount' => $listPrice - $price,
			'discount_label' => trim((string) ($d['discount_label'] ?? '')) ?: 'Discount',
			'price' => $price,
			'net_revenue' => $netRevenue,
			'gross_margin' => $grossMargin,
			'gross_margin_pct' => $netRevenue > 0 ? $grossMargin / $netRevenue : null,
			'margin_if_unused_pct' => $netRevenue > 0 ? ($grossMargin + $contingency) / $netRevenue : null,
			'effective_markup' => $costTotal > 0 ? ($markupRevenue - $commission) / $costTotal - 1 : null,
			'price_per_watt' => $dcWatts > 0 ? $price / $dcWatts : null,
			'cost_per_watt' => $dcWatts > 0 ? $costTotal / $dcWatts : null,
			'payments' => $payments,
			'deposit_overridden' => $depOverridden,
			'milestone_pct' => $milestonePct,
			'steep_arrays' => $steepArrays,
			'arrays_panels' => $arraysPanels,
			'panels_mismatch' => $arraysPanels > 0 && $panels > 0 && $arraysPanels !== $panels,
			'categories' => $cats,
			'domestic_content_pct' => $dcCost > 0 ? $dcUs / $dcCost : null,
			'domestic_unknown' => $dcUnknown,
			'feoc_no' => $feocNo,
			'feoc_unknown' => $feocUnknown,
		];
	}

	/** Plain-text warranty summary for pasting into OpenSolar. */
	public static function warrantySummary(array $d, array $calcLines, string $trifectaText, string $solarInsureText): string
	{
		$label = ['modules' => 'Modules', 'inverters' => 'Inverter', 'mlpe' => 'Optimizers / microinverters', 'batteries' => 'Battery', 'racking' => 'Racking'];
		$out = ['WARRANTY SUMMARY', '', 'Manufacturer warranties:'];
		$any = false;
		foreach ($calcLines as $l) {
			if (!isset($label[$l['category']]) || ($l['qty_resolved'] ?? 0) <= 0) {
				continue;
			}
			$text = trim((string) ($l['warranty_text'] ?? ''));
			if ($text === '' && $l['category'] === 'racking') {
				continue;
			}
			$line = '- ' . $label[$l['category']] . ' (' . $l['name'] . '): ' . ($text !== '' ? $text : 'standard manufacturer warranty');
			if (!empty($l['ext_warranty']) && !empty($l['ext_warranty_years'])) {
				$line .= '. Extended manufacturer warranty to ' . (int) $l['ext_warranty_years'] . ' years included.';
			}
			$out[] = $line;
			$any = true;
		}
		if (!$any) {
			$out[] = '- None listed yet.';
		}
		$out[] = '';
		$out[] = $trifectaText !== '' ? $trifectaText : 'Trifecta Solar Labor and Workmanship: 10 years.';
		$out[] = '';
		$out[] = !empty($d['warranty_is_solarinsure'])
			? ($solarInsureText !== '' ? $solarInsureText : 'SolarInsure 30 Year Warranty: included.')
			: 'SolarInsure 30 Year Warranty: not included.';
		return implode("\n", $out);
	}
}
