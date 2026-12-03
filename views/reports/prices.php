<?php
use App\Presales;

/**
 * @var array $f        filters (preset, from, to, category)
 * @var array $changes  change log rows with old, new, diff, pct, plus the item's name, category and quantity rule
 * @var array $added    "Added" log rows for items created in the range
 * @var array $tiles    changes, items, up, down, added
 * @var string $report
 * @var array $users
 */
require __DIR__ . '/_helpers.php';
$tile = static fn (string $num, string $label) => '<div><span class="m-num">' . $num . '</span><span class="m-label">' . e($label) . '</span></div>';
// Price and shipping follow the item's quantity rule ($/W or each); the adders are dollars
$fmt = static fn (?float $v, array $r) => $v === null ? '' : (in_array($r['field'], ['Price', 'Shipping'], true) ? Presales::price($v, $r['qty_rule']) . ($r['qty_rule'] === 'dc_watts' ? '/W' : '') : Presales::unit($v));
$cat = static fn (string $c) => Presales::CATEGORIES[$c][0] ?? $c;
?>
<?= App\View::partial('reports/_filters', ['report' => $report, 'f' => $f, 'users' => $users]) ?>

<section class="card card-flush report-card-body">
	<div class="metrics report-metrics">
		<?= $tile((string) $tiles['changes'], 'Price changes') ?>
		<?= $tile((string) $tiles['items'], 'Items changed') ?>
		<?= $tile((string) $tiles['up'], 'Went up') ?>
		<?= $tile((string) $tiles['down'], 'Went down') ?>
		<?= $tile((string) $tiles['added'], 'Items added') ?>
	</div>
	<p class="hint report-hint">From the catalog's change log: every save of a catalog item that changes its price, shipping, per-line adder, minimum, extended warranty cost or SolarInsure cost. Confirming a price without changing it isn't listed. Build sheets keep the price each line was picked at until they are repriced.</p>
</section>

<section class="card card-flush report-card-body">
	<div class="phase-title"><h2><?= count($changes) ?> price change<?= count($changes) === 1 ? '' : 's' ?></h2><span class="muted small">Newest first</span></div>
	<div class="table-wrap"><table class="table table-prices">
		<thead><tr><th>Date</th><th>Item</th><th>What</th><th class="num">Old</th><th class="num">New</th><th class="num">Change</th><th>By</th></tr></thead>
		<tbody>
		<?php if (!$changes): ?><tr><td colspan="7" class="empty">No price changes in this range.</td></tr><?php endif; ?>
		<?php foreach ($changes as $r): $up = $r['diff'] > 0.000001; $down = $r['diff'] < -0.000001; ?>
			<tr>
				<td class="nowrap"><?= e(fmt_dt($r['created_at'], 'm/d/Y')) ?></td>
				<td><a href="/presales/catalog/<?= (int) $r['item_id'] ?>"><?= e($r['item_name']) ?></a>
					<div class="muted small"><?= e(implode(' · ', array_filter([$cat((string) $r['category']), (int) $r['is_active'] ? '' : 'Retired', (string) $r['price_source']]))) ?></div></td>
				<td class="nowrap"><?= e($r['field']) ?></td>
				<td class="num nowrap muted"><?= $r['old'] === null ? '<span class="small">(none)</span>' : e($fmt($r['old'], $r)) ?></td>
				<td class="num nowrap"><?= $r['new'] === null ? '<span class="small muted">(cleared)</span>' : e($fmt($r['new'], $r)) ?></td>
				<td class="num nowrap<?= $up ? ' text-red' : ($down ? ' text-green' : '') ?>"><?= $up ? '+' : ($down ? '-' : '') ?><?= e($fmt(abs($r['diff']), $r)) ?><?= $r['pct'] !== null ? '<div class="small">' . ($up ? '+' : ($down ? '-' : '')) . e(number_format(abs($r['pct']), 1)) . '%</div>' : '' ?></td>
				<td class="nowrap"><?= e((string) ($r['user_name'] ?? 'System')) ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
</section>

<section class="card card-flush report-card-body">
	<div class="phase-title"><h2><?= count($added) ?> item<?= count($added) === 1 ? '' : 's' ?> added</h2><span class="muted small">New to the catalog in this range, at today's price</span></div>
	<div class="table-wrap"><table class="table table-prices">
		<thead><tr><th>Date</th><th>Item</th><th class="num">Price</th><th>By</th></tr></thead>
		<tbody>
		<?php if (!$added): ?><tr><td colspan="4" class="empty">No items added in this range.</td></tr><?php endif; ?>
		<?php foreach ($added as $r): ?>
			<tr>
				<td class="nowrap"><?= e(fmt_dt($r['created_at'], 'm/d/Y')) ?></td>
				<td><a href="/presales/catalog/<?= (int) $r['item_id'] ?>"><?= e($r['item_name']) ?></a>
					<div class="muted small"><?= e(implode(' · ', array_filter([$cat((string) $r['category']), (int) $r['is_active'] ? '' : 'Retired', (string) $r['price_source']]))) ?></div></td>
				<td class="num nowrap"><?php $w = $r['qty_rule'] === 'dc_watts' ? '/W' : ''; ?><?= e(Presales::price((float) $r['price'], $r['qty_rule']) . $w) ?><?= (float) $r['shipping'] > 0 ? '<div class="muted small">+ ' . e(Presales::price((float) $r['shipping'], $r['qty_rule']) . $w) . ' shipping</div>' : '' ?></td>
				<td class="nowrap"><?= e((string) ($r['user_name'] ?? 'System')) ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
</section>
