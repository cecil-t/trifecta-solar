<?php
declare(strict_types=1);

namespace App;

/** Pre-Sales: catalog categories, rates (settings), and who may edit them. */
final class Presales
{
	/** Catalog categories in build sheet order: label, and the unit a manual quantity counts. */
	public const CATEGORIES = [
		'modules'         => ['Modules', 'ea'],
		'inverters'       => ['Inverters', 'ea'],
		'mlpe'            => ['Optimizers, micros and rapid shutdown', 'ea'],
		'batteries'       => ['Batteries', 'ea'],
		'monitoring'      => ['Monitoring and internet', 'ea'],
		'racking'         => ['Racking', 'ea'],
		'bos'             => ['Balance of System', 'ea'],
		'electrical'      => ['Electrical and service upgrades', 'ea'],
		'sitework'        => ['Trenching, old all-in items', 'ft'],
		'structural'      => ['Structural analysis', 'ea'],
		'foundation'      => ['Foundations', 'ea'],
		'equipment'       => ['Equipment rental', 'ea'],
		'permits'         => ['Permits', 'ea'],
		'interconnection' => ['Interconnection', 'ea'],
		'misc'            => ['Other', 'ea'],
		'sales'           => ['Sales and admin fees', 'ea'],
		'warranty'        => ['Warranty programs', 'ea'],
		'trench_parts'    => ['Trench builder', 'ea'],
	];

	/** Categories priced outside the build sheet's line list (warranty programs, trench builder parts). */
	public const NOT_LINES = ['warranty', 'trench_parts'];

	/** How a catalog item reaches the price. */
	public const PRICING = [
		'markup' => 'Marked up (cost, markup and commission)',
		'pass'   => 'Pass-through (added after markup, no commission, no tax)',
	];

	/** Where an opportunity came from. */
	public const LEAD_SOURCES = [
		'self_gen' => 'Self-generated',
		'referral' => 'Referral',
		'trifecta' => 'Trifecta lead',
		'repeat'   => 'Repeat customer',
	];
	public const LEAD_DETAILS = ['website' => 'Website', 'phone' => 'Phone', 'marketing' => 'Marketing', 'other' => 'Other'];

	public const TAX_CLASSES = [
		'major'    => 'Major equipment (taxed unless tax exempt)',
		'bos'      => 'BOS (always taxed)',
		'included' => 'Tax included (third party)',
		'none'     => 'No tax (fees, services)',
	];
	public const TAX_SHORT = ['major' => 'Major', 'bos' => 'BOS', 'included' => 'Tax incl.', 'none' => 'No tax'];

	public const QTY_RULES = [
		'manual'       => 'Entered on the build sheet',
		'dc_watts'     => 'Per DC watt (automatic)',
		'modules'      => 'One per module (automatic)',
		'module_pairs' => 'One per two modules (automatic)',
	];

	public const QTY_SHORT = ['manual' => 'Each', 'dc_watts' => 'Per DC watt', 'modules' => 'Per module', 'module_pairs' => 'Per 2 modules'];

	public const STATUSES = ['open' => 'Open', 'sold' => 'Sold', 'lost' => 'Lost'];

	/** A follow-up set more than this many days out parks the opportunity on the On hold tab until its date. */
	public const FOLLOW_UP_PARK_DAYS = 30;

	/** An open opportunity whose follow-up date has come: flagged on the Sales list and its page. */
	public static function followUpDue(array $o): bool
	{
		return $o['status'] === 'open' && !empty($o['follow_up_on']) && $o['follow_up_on'] <= date('Y-m-d');
	}

	/** An open opportunity parked on the On hold tab until its follow-up date. */
	public static function onHold(array $o): bool
	{
		return $o['status'] === 'open' && !empty($o['follow_up_parked']) && !empty($o['follow_up_on']) && $o['follow_up_on'] > date('Y-m-d');
	}

	/** Array mounts; the keys match Projects::INSTALL_TYPES. ("Pole" was another name for a tracker: migration 063.) */
	public const MOUNTS = ['roof' => 'Roof', 'ground' => 'Fixed ground', 'carport' => 'Carport', 'tracker' => 'Dual-axis tracker'];

	public const TRIGGERS = [
		'always'           => 'Always on',
		'ground_work'      => 'Automatic: trenching, boring, foundations or a ground mount array (fixed ground, carport or tracker)',
		'pole_tracker'     => 'Automatic: a dual-axis tracker array, or tracker install type',
		'difficult_access' => 'Automatic: an array steeper than the steep threshold; can also be checked by hand (crane work, difficult access)',
		'manual'           => 'Checked by hand on the build sheet',
	];

	/** Settings with their defaults and labels (values come from the import and the Rates page). */
	public const SETTINGS = [
		'tax_rate'               => ['0.06', 'Sales tax rate'],
		'tax_note'               => ['PA Tax', 'Tax note'],
		'markup_default'         => ['0', 'Default markup'],
		'markup_floor'           => ['0.25', 'Markup floor (lowest markup a build sheet can save)'],
		'labor_default'          => ['', 'Default labor price ($ per watt)'],
		'labor_rate'             => ['0', 'Labor rate ($ per man-hour)'],
		'lodging_rate'           => ['0', 'Lodging ($ per person per night)'],
		'per_diem_rate'          => ['0', 'Per diem ($ per person per day)'],
		'labor_guideline'        => ['', 'Labor guideline (shown beside the labor price)'],
		'site_visit'             => ['0', 'Site visit (paid to the salesperson)'],
		'commission_tiers'       => ['', 'Commission tiers'],
		'self_gen_tiers'         => ['', 'Self-generated lead bonus tiers'],
		'referral_bonus'         => ['0', 'Referral bonus'],
		'handoff_share'          => ['0', 'In-house handoff share'],
		'contingency_cap'        => ['15', 'Contingency cap (%)'],
		'contingency_floor'      => ['0', 'Contingency minimum ($)'],
		'steep_deg'              => ['30', 'Steep array threshold (degrees)'],
		'stale_days'             => ['90', 'Catalog price goes stale after (days)'],
		'round_to'               => ['100', 'Round the final price up to the next ($)'],
		'trifecta_warranty_text' => ['', 'Trifecta labor and workmanship warranty wording'],
		'solarinsure_text'       => ['', 'SolarInsure wording (residential jobs)'],
		'solarinsure_commercial_text' => ['', 'SolarInsure wording (commercial jobs)'],
		'solarinsure_adder'      => ['0', 'Trifecta coverage behind SolarInsure ($/W, internal cost)'],
		'warranty_trip_rate'     => ['225', 'Warranty work: trip charge ($ per trip)'],
		'warranty_hour_rate'     => ['95', 'Warranty work: hourly rate ($ per man-hour)'],
		'trench_vd_ac'           => ['4', 'Trench builder: AC voltage drop target (%)'],
		'trench_vd_dc'           => ['3', 'Trench builder: DC voltage drop target (%)'],
		'trench_al_from'         => ['4', 'Trench builder: AC wire goes aluminum from this copper size up'],
		'trench_allowance_ft'    => ['10', 'Trench builder: extra wire at each circuit end (ft)'],
		'trench_dc_amps'         => ['15', 'Trench builder: DC string current (A)'],
		'trench_dc_volts'        => ['400', 'Trench builder: DC string voltage (V)'],
		'trench_ac_neutral'      => ['1', 'Trench builder: AC circuits carry a neutral'],
		'trench_comms_conduit'   => ['1', 'Trench builder: comms conduit size (in)'],
		'production_model'       => ['detailed', 'Production: estimate the proposal uses'],
		'production_other_loss'  => ['14', 'Production: other system losses (%)'],
		'production_optimizer_loss' => ['1.2', 'Production: optimizer loss (%)'],
		'production_bare_branch_pct' => ['75', 'Production: direct sun a bare deciduous tree still blocks in its leaf-off months (%)'],
		'production_leaf_off_from' => ['11', 'Production: first month deciduous trees are bare (1-12)'],
		'production_leaf_off_to' => ['3', 'Production: last month deciduous trees are bare (1-12)'],
		'production_sam_adjust'  => ['0', 'Production: extra loss on SAM\'s detailed model (%)'],
		'degradation_default'    => ['0.5', 'Module degradation when the catalog has none (% a year)'],
		'savings_escalation'     => ['3', 'Savings: utility rate increase (% a year)'],
		'savings_srec_price'     => ['20', 'Savings: SREC price ($ per MWh)'],
		'savings_srec_decline'   => ['3', 'Savings: SREC price drop (% a year)'],
		'savings_srec_years'     => ['12', 'Savings: SRECs paid for (years)'],
		'savings_years'          => ['30', 'Savings: analysis period (years)'],
		'savings_discount'       => ['7', 'Savings: discount rate (% a year)'],
		'savings_dep_fed_rate'   => ['22', 'Savings: depreciation, federal tax rate (%)'],
		'savings_dep_state_rate' => ['3.07', 'Savings: depreciation, state tax rate (%)'],
		'savings_dep_method'     => ['bonus', 'Savings: depreciation, federal method'],
		'proposal_valid_days'    => ['45', 'Proposal: valid for (days)'],
		'proposal_valid_max'     => ['60', 'Proposal: longest a salesperson can set (days)'],
		'company_legal_name'     => ['', 'Company: legal name'],
		'company_address'        => ['', 'Company: address'],
		'company_phone'          => ['', 'Company: phone'],
		'company_email'          => ['', 'Company: email'],
		'company_website'        => ['', 'Company: website'],
		'company_hic'            => ['', 'Company: PA home improvement contractor registration'],
		'insurance_text'         => ['', 'Proposal: insurance sentence'],
		'insurance_expires'      => ['', 'Proposal: insurance policies end (date)'],
		'cover_letter'           => ['', 'Proposal: cover letter'],
		'next_steps'             => ['', 'Proposal: next steps'],
		'guarantee_pct'          => ['85', 'Production guarantee: percent of PVWatts'],
		'guarantee_years'        => ['10', 'Production guarantee: years'],
		'guarantee_rate'         => ['0.15', 'Production guarantee: payout ($ per kWh short)'],
		'layout_gap_in'          => ['0.5', 'Site layout: gap between panels in a row (inches)'],
		'layout_row_gap_in'      => ['0.5', 'Site layout: gap between rows (inches)'],
	];

	private static ?array $settings = null;

	public static function setting(string $key): string
	{
		if (self::$settings === null) {
			self::$settings = [];
			foreach (Db::all('SELECT key, value FROM presales_settings') as $r) {
				self::$settings[$r['key']] = (string) $r['value'];
			}
		}
		$v = self::$settings[$key] ?? null;
		return $v === null || $v === '' ? (self::SETTINGS[$key][0] ?? '') : $v;
	}

	public static function num(string $key): float
	{
		return (float) self::setting($key);
	}

	public static function forgetSettings(): void
	{
		self::$settings = null;
	}

	/**
	 * Everyone signed in uses Sales. Salespeople (Sales checkbox, not admin) see only their own
	 * opportunities until they sell; everyone else (admins, office staff) sees them all.
	 */
	public static function canUse(): bool
	{
		return Auth::user() !== null;
	}

	/** Whether the current user sees every opportunity (and assigns the salesperson): anyone but a salesperson. */
	public static function seesAll(): bool
	{
		$u = Auth::user();
		return Auth::isAdmin() || ($u !== null && empty($u['is_sales']));
	}

	public static function requireUse(): void
	{
		if (!self::canUse()) {
			View::render('errors/403', ['title' => 'Not allowed'], 'layout', 403);
			exit;
		}
	}

	/**
	 * Whether an opportunity has a site address to build on: a street and a city or ZIP. An
	 * opportunity can start without one (notes from a first call); a build sheet can't.
	 */
	public static function hasSiteAddress(array $o): bool
	{
		return trim((string) ($o['site_street'] ?? '')) !== ''
			&& (trim((string) ($o['site_city'] ?? '')) !== '' || trim((string) ($o['site_zip'] ?? '')) !== '');
	}

	/** A salesperson sees an opportunity they are the salesperson on or created; everyone else sees all. */
	public static function canSee(array $o): bool
	{
		if (self::seesAll()) {
			return true;
		}
		return Auth::user() !== null && in_array(Auth::id(), [(int) $o['salesperson_id'], (int) $o['created_by']], true);
	}

	/** SQL condition (on alias o) limiting a list to what the current user may see, with its parameters. */
	public static function visibleWhere(): array
	{
		return self::seesAll() ? ['1 = 1', []] : ['(o.salesperson_id = ? OR o.created_by = ?)', [Auth::id(), Auth::id()]];
	}

	/** Only admins change the buildsheet rates. */
	public static function canEditRates(): bool
	{
		return Auth::isAdmin();
	}

	/** Admins and salespeople edit the catalog. */
	public static function canEdit(): bool
	{
		$u = Auth::user();
		return Auth::isAdmin() || !empty($u['is_sales']);
	}

	public static function requireEdit(): void
	{
		if (!self::canEdit()) {
			View::render('errors/403', ['title' => 'Not allowed'], 'layout', 403);
			exit;
		}
	}

	public static function categoryLabel(string $cat): string
	{
		return $cat === 'extra' ? 'Extras without markup' : (self::CATEGORIES[$cat][0] ?? ucfirst($cat));
	}

	/** Active catalog items grouped by category, in category order. */
	public static function catalogByCategory(bool $activeOnly = true): array
	{
		$rows = Db::all('SELECT * FROM catalog_items' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, name');
		$out = array_fill_keys(array_keys(self::CATEGORIES), []);
		foreach ($rows as $r) {
			$out[$r['category']][] = $r;
		}
		return $out;
	}

	/** A catalog price older than the stale setting (or never dated) needs checking. */
	/** "Trifecta lead (Website)", "Referral: Pat Example", "Self-generated". */
	public static function leadLabel(array $o): string
	{
		$src = $o['lead_source'] ?? null;
		if (!$src || !isset(self::LEAD_SOURCES[$src])) {
			return '';
		}
		$label = self::LEAD_SOURCES[$src];
		if ($src === 'trifecta' && !empty($o['lead_detail'])) {
			$label .= ' (' . (self::LEAD_DETAILS[$o['lead_detail']] ?? $o['lead_detail']) . ')';
		}
		if ($src === 'referral') {
			$who = $o['referrer_org_name'] ?? null;
			if (!$who && !empty($o['referrer_org_id'])) {
				$who = Db::value('SELECT name FROM organizations WHERE id = ?', [(int) $o['referrer_org_id']]);
			}
			$who = $who ?: ($o['referrer_name'] ?? '');
			$label .= $who ? ': ' . $who : '';
		}
		return $label;
	}

	/**
	 * A customer we already did a job for: another sold opportunity, or a project from before this
	 * opportunity. The self-generated bonus is for net-new customers only.
	 */
	public static function isRepeatCustomer(array $o): bool
	{
		$cid = (int) ($o['customer_id'] ?? 0);
		if (!$cid) {
			return false;
		}
		$created = (string) (Db::value('SELECT created_at FROM presales_opportunities WHERE id = ?', [(int) ($o['id'] ?? 0)]) ?: now_utc());
		return (bool) Db::value("SELECT 1 FROM presales_opportunities WHERE customer_id = ? AND id <> ? AND status = 'sold'", [$cid, (int) ($o['id'] ?? 0)])
			|| (bool) Db::value('SELECT 1 FROM projects WHERE customer_id = ? AND id <> ? AND created_at < ?', [$cid, (int) ($o['project_id'] ?? 0), $created]);
	}

	public static function isStale(?string $date): bool
	{
		if (!$date) {
			return true;
		}
		$days = max(1, (int) self::num('stale_days'));
		return strtotime($date . ' 00:00:00') < strtotime('-' . $days . ' days');
	}

	public static function commissionRates(): array
	{
		return Db::all('SELECT * FROM presales_commission_rates ORDER BY rate DESC');
	}

	public static function paymentTemplates(): array
	{
		return Db::all('SELECT * FROM presales_payment_templates ORDER BY sort_order, id');
	}

	public static function contingencyRules(bool $activeOnly = true): array
	{
		return Db::all('SELECT * FROM presales_contingency_rules' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, id');
	}

	public static function depositTiers(): array
	{
		return Db::all('SELECT * FROM presales_deposit_tiers ORDER BY class DESC, min_kw, sort_order');
	}

	/**
	 * Residential or Non-Residential (stored as 'commercial'): commercial, agricultural, municipal and
	 * non-profit jobs are all Non-Residential. Decides deposit tiers and which BOS, structural, permit
	 * and interconnection items a build sheet offers.
	 */
	/**
	 * The SolarInsure line for warranty summaries and the proposal. SolarInsure has separate
	 * residential and commercial programs; anything not a home counts as commercial to them.
	 */
	public static function solarInsureText(bool $residential): string
	{
		if ($residential) {
			return trim(self::setting('solarinsure_text')) ?: 'SolarInsure 30-year parts and labor warranty included.';
		}
		return trim(self::setting('solarinsure_commercial_text'))
			?: 'SolarInsure commercial limited warranty included: 30 years on panels and standard racking, 20 years on inverters, optimizers and batteries, from PTO.';
	}

	public static function depositClass(?string $customerType, bool $agricultural = false): string
	{
		return ($customerType ?? 'residential') === 'residential' && !$agricultural ? 'residential' : 'commercial';
	}

	public const CLASS_LABELS = ['residential' => 'Residential', 'commercial' => 'Non-Residential'];
	public const SEGMENT_LABELS = ['' => 'All jobs', 'residential' => 'Residential only', 'commercial' => 'Non-Residential only'];
	/** Catalog "Fits" choices, by array mount (an item with none fits every mount). */
	public const MOUNT_FILTERS = ['roof' => 'Rooftop', 'ground' => 'Fixed ground mount', 'carport' => 'Carport', 'tracker' => 'Dual-axis tracker'];

	/** Deposit amounts allowed for a class and DC size; the first is the default. */
	public static function depositOptions(string $class, float $dcKw): array
	{
		$out = [];
		foreach (self::depositTiers() as $t) {
			if ($t['class'] !== $class) {
				continue;
			}
			if ($dcKw >= (float) $t['min_kw'] && ($t['max_kw'] === null || $dcKw < (float) $t['max_kw'])) {
				$out[] = (float) $t['amount'];
			}
		}
		return array_values(array_unique($out));
	}

	/** Money with cents dropped: $1,234. */
	public static function money(?float $v): string
	{
		if ($v === null) {
			return '';
		}
		return ($v < 0 ? '-$' : '$') . number_format(abs($v), 0);
	}

	/** A unit price: per-watt and small prices keep 4 decimals, others 2. */
	public static function unit(?float $v): string
	{
		if ($v === null) {
			return '';
		}
		$dec = abs($v) < 10 && round($v, 2) != round($v, 4) ? 4 : 2;
		return '$' . number_format($v, $dec);
	}

	/** A $/W figure always at 4 decimals ($0.1851). */
	public static function perWatt(?float $v): string
	{
		return $v === null ? '' : '$' . number_format($v, 4);
	}

	/** A unit price as shown: per-watt prices always to 4 decimals, others as unit(). */
	public static function price(?float $v, ?string $qtyRule): string
	{
		return $qtyRule === 'dc_watts' ? self::perWatt($v) : self::unit($v);
	}

	/** A number for an input box with a fixed number of decimals (0.2200, not 0.22). */
	public static function fixed(?float $v, int $dec): string
	{
		return $v === null ? '' : number_format($v, $dec, '.', '');
	}

	public static function pct(?float $v, int $dec = 1): string
	{
		return $v === null ? '' : number_format($v * 100, $dec) . '%';
	}

	/** A plain number for an input field: no thousands separators, trailing zeros dropped. */
	public static function field(?float $v, int $dec = 4): string
	{
		if ($v === null) {
			return '';
		}
		$s = number_format($v, $dec, '.', '');
		return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
	}
}
