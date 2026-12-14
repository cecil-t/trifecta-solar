<?php
use App\Csrf;
use App\Presales;
use App\Projects;

/**
 * @var array $o                 opportunity with customer, salesperson and project names
 * @var array $cards             build sheets: ['d' => design row, 'calc' => Pricing result, 'flags' => price flags]
 * @var array $contacts          customer contacts
 * @var array $otherOpps         the customer's other opportunities
 * @var array $customerProjects  the customer's projects
 * @var array $activity
 */
$siteAddr = trim(implode(', ', array_filter([$o['site_street'], $o['site_city'], trim(($o['site_state'] ?? '') . ' ' . ($o['site_zip'] ?? ''))])));
$statusChip = ['open' => 'chip-blue', 'sold' => 'chip-green', 'lost' => 'chip-na'][$o['status']];
$followDue = Presales::followUpDue($o);
$onHold = Presales::onHold($o);
?>
<div class="project-head">
	<div>
		<a href="/presales?status=<?= e($onHold ? 'on_hold' : $o['status']) ?>#opp-<?= (int) $o['id'] ?>" class="back">&larr; Sales</a>
		<div class="page-kicker">Opportunity</div>
		<h1><?= e($o['name']) ?><?= help_link('sales') ?></h1>
		<div class="badges">
			<?php if ($onHold): ?>
				<a class="chip chip-orange" href="#follow-up" title="Waits on the On hold tab until its follow-up date">On hold until <?= e(fmt_date($o['follow_up_on'])) ?></a>
			<?php else: ?>
				<span class="chip <?= $statusChip ?>"><?= e(Presales::STATUSES[$o['status']]) ?></span>
			<?php endif; ?>
			<?php if ($followDue): ?><a class="chip chip-red" href="#follow-up">Follow up</a><?php endif; ?>
			<?php if (!$o['customer_id'] && $o['status'] !== 'lost'): ?><a class="chip chip-red" href="#customer">No customer</a><?php endif; ?>
			<?php if ($o['status'] === 'lost' && $o['lost_reason']): ?><span class="chip"><?= e($o['lost_reason']) ?></span><?php endif; ?>
			<?php if ($o['status'] === 'sold' && $o['project_id']): ?><a class="chip chip-green" href="/projects/<?= (int) $o['project_id'] ?>">Project <?= e($o['project_number'] . ' ' . $o['project_name']) ?></a><?php endif; ?>
			<?php if (!$customerProjects && $o['customer_id']): ?><span class="chip chip-orange" title="This customer has no projects yet">Prospect</span><?php endif; ?>
		</div>
	</div>
	<div class="head-actions">
		<?php if ($drive = safe_url($o['drive_url'])): ?>
			<a href="<?= e($drive) ?>" target="_blank" rel="noopener" class="btn btn-secondary">Google Drive folder &#8599;</a>
		<?php endif; ?>
		<a href="/presales/<?= (int) $o['id'] ?>/edit" class="btn btn-ghost" title="Customer, site and utility bill">Edit opportunity</a>
		<?php if (App\Presales::hasSiteAddress($o)): ?>
			<form method="post" action="/presales/<?= (int) $o['id'] ?>/designs">
				<?= Csrf::field() ?>
				<button class="btn btn-primary">New build sheet</button>
			</form>
		<?php else: ?>
			<button type="button" class="btn btn-primary" disabled title="Add the site address first (Edit opportunity)">New build sheet</button>
		<?php endif; ?>
	</div>
</div>

<?php if ($followDue): ?>
	<section class="card notify-card" id="follow-up">
		<div class="task-strip-head">
			<h2>Follow up</h2>
			<span class="muted small">Due <?= e(fmt_date($o['follow_up_on'])) ?><?= $o['salesperson_name'] ? ' &middot; ' . e($o['salesperson_name']) : '' ?></span>
		</div>
		<?php if ($o['follow_up_note']): ?><p><?= e($o['follow_up_note']) ?></p><?php endif; ?>
		<form method="post" action="/presales/<?= (int) $o['id'] ?>/follow-up" class="notify-actions">
			<?= Csrf::field() ?>
			<input type="hidden" name="action" value="done">
			<input type="text" name="result" maxlength="300" placeholder="What happened (optional): called, left a message" aria-label="What happened">
			<button class="btn btn-primary btn-small">Done</button>
			<a href="#follow-up-set" class="btn btn-ghost btn-small">New date</a>
		</form>
	</section>
<?php endif; ?>

<div class="presales-top">
	<section class="card band">
		<h2>Customer</h2>
		<dl class="kv" id="customer">
			<dt>Customer</dt><dd><?php if ($o['customer_id']): ?><a href="/organizations/<?= (int) $o['customer_id'] ?>"><?= e($o['customer_name']) ?></a><?php else: ?><span class="customer-missing">No customer yet</span><?= App\View::partial('presales/_customer_create', ['o' => $o, 'back' => '/presales/' . (int) $o['id']]) ?><?php endif; ?></dd>
			<?php foreach (array_slice($contacts, 0, 3) as $c): ?>
				<dt><?= e($c['role'] ?: 'Contact') ?></dt>
				<dd><?= e($c['name']) ?><?php if ($c['phone']): ?> &middot; <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $c['phone'])) ?>"><?= e($c['phone']) ?></a><?php endif; ?><?php if ($c['email']): ?><br><a href="mailto:<?= e($c['email']) ?>" class="small"><?= e($c['email']) ?></a><?php endif; ?></dd>
			<?php endforeach; ?>
			<?php if (!$contacts && ($o['customer_phone'] || $o['customer_email'])): ?>
				<dt>Contact</dt><dd><?= e($o['customer_phone']) ?><?= $o['customer_phone'] && $o['customer_email'] ? '<br>' : '' ?><?= $o['customer_email'] ? '<a href="mailto:' . e($o['customer_email']) . '" class="small">' . e($o['customer_email']) . '</a>' : '' ?></dd>
			<?php endif; ?>
			<dt>Site</dt><dd><?= $siteAddr !== '' ? maps_link($siteAddr) : '<span class="muted">Not set</span>' ?>
				<?php if ($o['municipality_name']): ?><div class="small muted"><?= e($o['municipality_name'] . ', ' . $o['county_name'] . ' Co.') ?></div><?php endif; ?>
				<div class="small muted"><?= $o['site_lat'] !== null ? 'Map point ' . e(number_format((float) $o['site_lat'], 5) . ', ' . number_format((float) $o['site_lon'], 5)) . ($o['geo_source'] ? ' (' . e(App\Address::sourceLabel((string) $o['geo_source'])) . ')' : '') : '<a href="/presales/' . (int) $o['id'] . '/edit">No map point yet</a>: production needs one' ?></div></dd>
			<dt>Type</dt><dd><?= e(Projects::CUSTOMER_TYPES[$o['customer_type']] ?? '') ?><?= $o['is_agricultural'] ? ' &middot; Agricultural' : '' ?><?php $cls = Presales::depositClass($o['customer_type'], (bool) $o['is_agricultural']); ?><?= $cls === 'commercial' ? ' <span class="muted small">(Non-Residential)</span>' : '' ?></dd>
			<dt>Salesperson</dt><dd><?= e($o['salesperson_name'] ?? '') ?><?= $o['handoff_user_id'] ? '<div class="small muted">Handed off by ' . e((string) App\Db::value('SELECT name FROM users WHERE id = ?', [(int) $o['handoff_user_id']])) . '</div>' : '' ?></dd>
			<dt>Lead source</dt><dd><?= $o['lead_source'] ? e(Presales::leadLabel($o)) : '<a href="/presales/' . (int) $o['id'] . '/edit" class="small">Set the lead source</a>' ?>
				<?php if ($o['lead_source'] === 'self_gen' && Presales::isRepeatCustomer($o)): ?><div class="small text-orange">We already did a job for this customer, so no self-generated bonus applies.</div><?php endif; ?></dd>
			<dt>Utility bill</dt><dd><?php if ($o['bill_name'] || $o['utility_id'] || $o['utility_account'] || $o['annual_usage_kwh'] || $o['bill_total'] !== null || $o['ptc_cents'] !== null || $o['retail_rate_cents'] !== null): ?>
				<?= implode(' &middot; ', array_map('e', array_filter([$o['bill_name'], $o['utility_name']]))) ?>
				<?php if ($o['annual_usage_kwh']): ?><div><?= number_format((int) $o['annual_usage_kwh']) ?> kWh, <?= $o['new_service'] ? 'expected yearly use (new service)' : 'last 12 months' ?></div><?php endif; ?>
				<?php if ($o['utility_account'] || $o['utility_meter']): ?><div class="small muted"><?= $o['utility_account'] ? 'Account ' . e($o['utility_account']) : '' ?><?= $o['utility_account'] && $o['utility_meter'] ? ' &middot; ' : '' ?><?= $o['utility_meter'] ? 'Meter ' . e($o['utility_meter']) : '' ?><?= $o['utility_tariff'] ? ' &middot; Rate ' . e($o['utility_tariff']) : '' ?></div><?php endif; ?>
				<?php if ($br = App\Savings::billRate($o)): ?><div class="small">Rate from the bill: <strong><?= e(number_format($br['rate'] * 100, 2)) ?> cents per kWh</strong> <span class="muted">($<?= e(number_format($br['total'], 2)) ?> less $<?= e(number_format($br['charge'], 2)) ?> customer charge<?= $br['months'] > 1 ? ' x ' . (int) $br['months'] . ' months' : '' ?>, over <?= e(number_format($br['kwh'])) ?> kWh)</span></div><?php elseif (is_numeric($o['bill_charge'])): ?><div class="small muted">Customer charge $<?= e(number_format((float) $o['bill_charge'], 2)) ?> a month</div><?php endif; ?>
				<?php if ($ov = App\Savings::retailOverride($o)): ?><div class="small">Retail rate override: <strong><?= e(number_format($ov['rate'] * 100, 2)) ?> cents per kWh</strong> <span class="muted">(<?= e($ov['reason']) ?>); savings use this rate</span></div><?php endif; ?>
				<?php if (is_numeric($o['ptc_cents'])): ?><div class="small">Price to Compare: <strong><?= e(rtrim(rtrim(number_format((float) $o['ptc_cents'], 3), '0'), '.')) ?> cents per kWh</strong></div><?php endif; ?>
				<?php if ($o['rate_label']): ?><div class="small muted">OpenEI rate<?= App\Savings::retailOverride($o) ? ' (history only; savings use the override)' : (App\Savings::billRate($o) ? ' (history only; savings use the bill rate)' : '') ?>: <?= e((string) $o['rate_name']) ?> <a href="https://apps.openei.org/USURDB/rate/view/<?= e((string) $o['rate_label']) ?>" target="_blank" rel="noopener">view &#8599;</a></div>
					<?php $trend = json_decode((string) $o['rate_trend'], true); ?>
					<?php if (is_array($trend)): ?><div class="small muted"><?= App\View::partial('partials/rate_trend', ['t' => $trend]) ?></div><?php endif; ?>
				<?php endif; ?>
				<?php if ($o['service_address']): ?><div class="small muted">Service address <?= e($o['service_address']) ?></div><?php endif; ?>
			<?php else: ?><a href="/presales/<?= (int) $o['id'] ?>/edit" class="small">Add from the electric bill</a><?php endif; ?></dd>
			<?php if ($customerProjects): ?>
				<dt>Projects</dt><dd><?php foreach ($customerProjects as $cp): ?><div><a href="/projects/<?= (int) $cp['id'] ?>"><?= e($cp['project_number'] . ' ' . $cp['name']) ?></a></div><?php endforeach; ?></dd>
			<?php endif; ?>
			<?php if ($otherOpps): ?>
				<dt>Other quotes</dt><dd><?php foreach ($otherOpps as $oo): ?><div><a href="/presales/<?= (int) $oo['id'] ?>"><?= e($oo['name']) ?></a> <span class="muted small"><?= e(Presales::STATUSES[$oo['status']]) ?></span></div><?php endforeach; ?></dd>
			<?php endif; ?>
		</dl>
		<?php if ($o['notes']): ?><p class="mt-sm desc-text"><?= nl2br(e($o['notes'])) ?></p><?php endif; ?>
	</section>

	<section class="card band">
		<h2><?= $o['status'] === 'open' ? 'Follow-up and status' : 'Change status' ?></h2>
		<?php if ($o['status'] === 'sold' && $o['project_id']): ?>
			<p class="small">Sold <?= e(fmt_dt((string) $o['status_at'], 'm/d/Y')) ?><?php foreach ($cards as $c): if ((int) $c['d']['id'] === (int) $o['sold_design_id']): ?> with <strong><?= e($c['d']['name']) ?></strong><?php endif; endforeach; ?>. Project <a href="/projects/<?= (int) $o['project_id'] ?>"><?= e($o['project_number'] . ' ' . $o['project_name']) ?></a>.</p>
			<p class="hint">The sold build sheet is locked. A change after the sale is a new build sheet.</p>
		<?php elseif ($o['status'] !== 'open'): ?>
			<p class="muted small">Marked <?= e(Presales::STATUSES[$o['status']]) ?> <?= e(fmt_dt((string) $o['status_at'], 'm/d/Y')) ?>.</p>
			<?php if ($o['status'] === 'sold'): ?>
				<p class="mt-xs"><a href="/presales/<?= (int) $o['id'] ?>/sold" class="btn btn-secondary btn-small">Create project</a></p>
			<?php endif; ?>
			<form method="post" action="/presales/<?= (int) $o['id'] ?>/status" class="mt-sm">
				<?= Csrf::field() ?>
				<input type="hidden" name="status" value="open">
				<button class="btn btn-ghost btn-small">Reopen</button>
			</form>
		<?php else: ?>
			<div class="follow-up-box" id="<?= $followDue ? 'follow-up-set' : 'follow-up' ?>">
				<h3>Follow-up</h3>
				<?php if ($o['follow_up_on'] && !$followDue): ?>
					<form method="post" action="/presales/<?= (int) $o['id'] ?>/follow-up" class="follow-up-now">
						<?= Csrf::field() ?>
						<input type="hidden" name="action" value="clear">
						<span class="small"><?= e(fmt_date($o['follow_up_on'])) ?><?= $onHold ? ', on hold until then' : '' ?><?= $o['follow_up_note'] ? ': ' . e($o['follow_up_note']) : '' ?></span>
						<button class="btn btn-ghost btn-small" data-confirm="Clear this follow-up?">Clear</button>
					</form>
				<?php endif; ?>
				<form method="post" action="/presales/<?= (int) $o['id'] ?>/follow-up" class="follow-up-form">
					<?= Csrf::field() ?>
					<input type="hidden" name="action" value="save">
					<label>Date
						<input type="date" name="follow_up_on" required min="<?= e(date('Y-m-d')) ?>" value="<?= e($followDue ? '' : (string) $o['follow_up_on']) ?>">
					</label>
					<label>Note
						<input type="text" name="follow_up_note" maxlength="300" value="<?= e($followDue ? '' : (string) $o['follow_up_note']) ?>" placeholder="e.g. Call after tax season, waiting on a new roof">
					</label>
					<button class="btn btn-secondary btn-small"><?= $o['follow_up_on'] && !$followDue ? 'Change follow-up' : 'Set follow-up' ?></button>
				</form>
				<p class="hint">More than <?= (int) Presales::FOLLOW_UP_PARK_DAYS ?> days out, the opportunity waits on the On hold tab until its date. On the date it comes back to Open with a Follow up flag.</p>
			</div>
			<?php if ($cards): ?>
				<form method="get" action="/presales/<?= (int) $o['id'] ?>/sold" class="stack-sm">
					<label>Sold build sheet
						<select name="design">
							<?php foreach ($cards as $c): ?><option value="<?= (int) $c['d']['id'] ?>"><?= e($c['d']['name']) ?> (<?= e(Presales::money($c['calc']['price'])) ?>)</option><?php endforeach; ?>
						</select>
					</label>
					<button class="btn btn-secondary btn-small" title="Shows what carries into the project before anything is saved">Mark sold and create project</button>
				</form>
			<?php endif; ?>
			<form method="post" action="/presales/<?= (int) $o['id'] ?>/status" class="stack-sm mt-sm">
				<?= Csrf::field() ?>
				<input type="hidden" name="status" value="lost">
				<label>Lost reason (optional)
					<input type="text" name="lost_reason" maxlength="200" placeholder="e.g. Went with another installer, decided not to proceed">
				</label>
				<button class="btn btn-ghost btn-small">Mark lost</button>
			</form>
		<?php endif; ?>
	</section>
</div>

<h2 class="section-title mt">Build sheets</h2>
<?php if (!$cards): ?>
	<p class="muted"><?= App\Presales::hasSiteAddress($o) ? 'No build sheets yet. Use New build sheet above.' : 'No build sheets yet. A build sheet needs the site address (street and city or ZIP): <a href="/presales/' . (int) $o['id'] . '/edit">add it on Edit opportunity</a>, then use New build sheet above.' ?></p>
<?php endif; ?>
<div class="design-cards">
	<?php foreach ($cards as $c): $d = $c['d']; $k = $c['calc']; $sold = (int) $o['sold_design_id'] === (int) $d['id']; ?>
		<a class="card design-card<?= $sold ? ' is-sold' : '' ?>" href="/presales/<?= (int) $o['id'] ?>/designs/<?= (int) $d['id'] ?>">
			<span class="design-card-head">
				<strong><?= e($d['name']) ?></strong>
				<?php if ($sold): ?><span class="chip chip-green"><?= $o['project_id'] ? 'Sold, locked' : 'Sold' ?></span><?php endif; ?>
			</span>
			<span class="design-card-price"><?= e(Presales::money($k['price'])) ?></span>
			<span class="design-card-meta">
				<?= e(number_format($k['dc_kw'], 2)) ?> kW DC
				<?php if ($k['price_per_watt'] !== null): ?> &middot; <?= e(Presales::perWatt($k['price_per_watt'])) ?>/W<?php endif; ?>
				<?php if ($k['gross_margin_pct'] !== null): ?> &middot; <?= e(Presales::pct($k['gross_margin_pct'])) ?> margin<?php endif; ?>
			</span>
			<?php if ($d['install_type']): ?><span class="design-card-meta"><?= e(Projects::installLabel($d['install_type'])) ?><?= $k['storage_kwh'] > 0 ? ' &middot; ' . e(number_format($k['storage_kwh'], 1)) . ' kWh storage' : '' ?></span><?php endif; ?>
			<?php if ($sold && $o['project_id']): ?>
			<?php elseif ($c['flags']['changed'] || $c['flags']['retired']): ?>
				<span class="chip chip-red">Catalog prices changed since built</span>
			<?php elseif ($c['flags']['stale']): ?>
				<span class="chip chip-orange">Check <?= (int) $c['flags']['stale'] ?> price<?= $c['flags']['stale'] > 1 ? 's' : '' ?></span>
			<?php endif; ?>
			<span class="muted small">Created <?= e(fmt_dt($d['created_at'], 'm/d/Y')) ?> &middot; Updated <?= e(fmt_dt($d['updated_at'], 'm/d/Y g:i A')) ?><?= $d['updated_by_name'] ? ' by ' . e($d['updated_by_name']) : '' ?></span>
		</a>
	<?php endforeach; ?>
</div>

<section class="card band mt" id="log">
	<div class="log-head">
		<h2>Log</h2>
		<div class="seg">
			<a href="/presales/<?= (int) $o['id'] ?>?log=all#log" class="<?= $commentsOnly ? '' : 'active' ?>">All activity</a>
			<a href="/presales/<?= (int) $o['id'] ?>?log=comments#log" class="<?= $commentsOnly ? 'active' : '' ?>">Comments only</a>
		</div>
	</div>
	<form method="post" action="/presales/<?= (int) $o['id'] ?>/comments" class="comment-form">
		<?= Csrf::field() ?>
		<textarea name="body" rows="2" placeholder="Add a note..." data-enter-submit data-autogrow></textarea>
		<button class="btn btn-secondary btn-small">Post</button>
	</form>
	<?= App\View::partial('partials/activity', ['entries' => $activity, 'back' => '/presales/' . (int) $o['id'] . '#log']) ?>
</section>
