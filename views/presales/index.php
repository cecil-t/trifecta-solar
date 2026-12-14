<?php
use App\Presales;
use App\Projects;

/**
 * @var array  $rows    opportunities with customer, salesperson, build sheet count and price range
 * @var string $status  open | on_hold | sold | lost | all
 * @var string $q       search text
 * @var array  $counts  per tab
 * @var int    $person  salesperson filter (admins only; 0 = everyone)
 * @var array  $people  salesperson choices (empty for non-admins)
 * @var array  $pending website quote requests not handled yet (App\WebsiteRequests::pending)
 */
$tabs = ['open' => 'Open', 'on_hold' => 'On hold', 'sold' => 'Sold', 'lost' => 'Lost', 'all' => 'All'];
$tabUrl = static fn (string $key) => '/presales?' . http_build_query(array_filter(['status' => $key, 'sales' => $person ?: null], static fn ($v) => $v !== null));
?>
<div class="page-head">
	<div>
		<h1>Sales<?= help_link('sales') ?></h1>
		<p class="muted">Build sheets for jobs being quoted. A sold build sheet carries into its project.</p>
	</div>
	<div class="head-actions">
		<a href="/presales/catalog" class="btn btn-ghost">Catalog</a>
		<a href="/presales/rates" class="btn btn-ghost">Rates</a>
		<a href="/presales/terms" class="btn btn-ghost">Proposal terms</a>
		<a href="/commissions" class="btn btn-ghost">Commissions</a>
		<a href="/presales/new" class="btn btn-primary">New opportunity</a>
	</div>
</div>

<div class="tabs">
	<?php foreach ($tabs as $key => $label): ?>
		<a href="<?= e($tabUrl($key)) ?>" class="tab <?= $status === $key ? 'active' : '' ?>"><?= e($label) ?> <span class="tab-count"><?= (int) ($counts[$key] ?? 0) ?></span></a>
	<?php endforeach; ?>
</div>

<form class="filters" method="get" action="/presales">
	<?php if ($people): ?>
		<input type="hidden" name="status" value="<?= e($status) ?>">
		<select name="sales" data-autosubmit aria-label="Salesperson">
			<option value="">Everyone</option>
			<?php foreach ($people as $u): ?>
				<option value="<?= (int) $u['id'] ?>" <?= $person === (int) $u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option>
			<?php endforeach; ?>
		</select>
	<?php endif; ?>
	<input type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, customer, address">
	<button class="btn btn-secondary btn-small">Search</button>
</form>

<div class="card card-flush card-sticky-head scroll-x-phone">
	<table class="table table-presales table-tight">
		<thead>
		<tr><th>Opportunity</th><th>Sales</th><th>Type</th><th class="center" title="Build sheets">Builds</th><th class="num">kW DC</th><th class="num">Price</th><th>Status</th><th>Created</th><th>Updated</th></tr>
		</thead>
		<tbody>
		<?php foreach ($pending as $w): $wd = $w['data']; [$wtype, $wag] = App\WebsiteRequests::type((string) ($wd['project_type'] ?? '')); ?>
			<tr data-href="/presales/requests/<?= (int) $w['id'] ?>" class="row-pending">
				<td>
					<a href="/presales/requests/<?= (int) $w['id'] ?>"><strong><?= e(($wd['name'] ?? '') !== '' ? $wd['name'] : 'Website request') ?></strong></a>
					<?php $billState = !$w['files'] ? '' : (count($w['bills']) > 1 ? ', ' . count($w['bills']) . ' bills read' : ($w['bills'] ? ', bill read' : ($w['bill_error'] ? ', bill not read' : ', bill attached'))); ?>
					<div class="muted small">Website quote request<?= e($billState) ?></div>
					<?php if (($wd['address'] ?? '') !== ''): ?><div class="muted small"><?= e($wd['address']) ?></div><?php endif; ?>
				</td>
				<td></td>
				<td><?= e(Projects::CUSTOMER_TYPES[$wtype] ?? '') ?><?= $wag ? ' <span class="chip">Ag</span>' : '' ?></td>
				<td class="num"></td>
				<td class="num"></td>
				<td class="num"></td>
				<td><span class="chip chip-orange">Pending</span></td>
				<td class="nowrap"><?= e(fmt_dt($w['submitted_at'] ?? $w['created_at'], 'm/d/Y')) ?></td>
				<td></td>
			</tr>
		<?php endforeach; ?>
		<?php if (!$rows && !$pending): ?>
			<tr><td colspan="9" class="empty"><?= $q !== '' ? 'Nothing matches that search.' : 'Nothing here yet.' ?></td></tr>
		<?php endif; ?>
		<?php foreach ($rows as $r): ?>
			<tr data-href="/presales/<?= (int) $r['id'] ?>" id="opp-<?= (int) $r['id'] ?>">
				<td>
					<a href="/presales/<?= (int) $r['id'] ?>"><strong><?= e($r['name']) ?></strong></a><?php if (Presales::followUpDue($r)): ?><a href="/presales/<?= (int) $r['id'] ?>#follow-up" class="chip chip-red notify-chip" title="<?= e('Follow-up due ' . fmt_date($r['follow_up_on']) . ($r['follow_up_note'] ? ': ' . $r['follow_up_note'] : '')) ?>">Follow up</a><?php endif; ?><?php if (!$r['customer_id'] && $r['status'] !== 'lost'): ?><a href="/presales/<?= (int) $r['id'] ?>#customer" class="chip chip-red notify-chip" title="A sale needs a customer: create one on the opportunity">No customer</a><?php endif; ?>
					<?php if ($r['customer_name'] && $r['customer_name'] !== $r['name']): ?><div class="muted small"><?= e($r['customer_name']) ?></div><?php endif; ?>
					<?php if ($r['site_city']): ?><div class="muted small"><?= e(trim($r['site_city'] . ', ' . $r['site_state'], ', ')) ?></div><?php endif; ?>
				</td>
				<td><?= e($r['salesperson_initials'] ?: $r['salesperson_name']) ?></td>
				<td><?= e(Projects::CUSTOMER_TYPES[$r['customer_type']] ?? '') ?><?= $r['is_agricultural'] ? ' <span class="chip">Ag</span>' : '' ?></td>
				<td class="center"><?= (int) $r['design_count'] ?></td>
				<td class="num nowrap">
					<?php if ($r['dc_max']): ?>
						<?= e(number_format($r['dc_min'] / 1000, 2)) ?><?= $r['dc_max'] > $r['dc_min'] ? ' to ' . e(number_format($r['dc_max'] / 1000, 2)) : '' ?>
					<?php endif; ?>
				</td>
				<td class="num nowrap">
					<?php if ($r['price_min'] !== null): ?>
						<?= e(Presales::money((float) $r['price_min'])) ?><?= $r['price_max'] > $r['price_min'] ? ' to ' . e(Presales::money((float) $r['price_max'])) : '' ?>
					<?php endif; ?>
				</td>
				<td class="cell-status">
					<?php if (Presales::onHold($r)): ?>
						<span class="chip chip-orange">On hold</span>
						<div class="muted small">Until <?= e(fmt_date($r['follow_up_on'])) ?><?= $r['follow_up_note'] ? ': ' . e($r['follow_up_note']) : '' ?></div>
					<?php else: ?>
						<span class="chip <?= $r['status'] === 'sold' ? 'chip-green' : ($r['status'] === 'lost' ? 'chip-na' : 'chip-blue') ?>"><?= e(Presales::STATUSES[$r['status']]) ?></span>
					<?php endif; ?>
					<?php if ($r['status'] === 'sold' && $r['project_number']): ?><div class="muted small">Project <?= e($r['project_number']) ?></div><?php endif; ?>
					<?php if ($r['status'] === 'lost' && $r['lost_reason']): ?><div class="muted small"><?= e($r['lost_reason']) ?></div><?php endif; ?>
				</td>
				<td class="nowrap"><?= e(fmt_dt($r['created_at'], 'm/d/Y')) ?></td>
				<td class="nowrap"><?= e(fmt_dt($r['updated_at'], 'm/d/Y')) ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</div>
