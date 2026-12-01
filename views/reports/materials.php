<?php
use App\Controllers\ReportController;

/**
 * @var string[]    $types       Materials step names for the picker
 * @var string      $type        the one shown
 * @var string|null $kind        modules, inverters, batteries, or null (no equipment list)
 * @var string|null $unit        kW DC, kW AC or kWh
 * @var array       $sections    section key => rows (p, step, material, section, contract, install, install_started, equipment)
 * @var array       $models      model key => label, cells (section key => qty, amount)
 * @var array       $missing     section key => projects with no equipment entered
 * @var int         $not_needed  projects with this step marked Not needed (left out)
 * @var string      $today
 */
$labels = ReportController::MATERIAL_SECTIONS;
$active = ['received', 'on_order', 'not_ordered'];
$amt = static fn (float $n) => number_format($n, 1);
$count = static fn (int $n) => $n . ' project' . ($n === 1 ? '' : 's');
$noun = match ($kind) { 'modules' => 'panels', 'inverters' => 'inverters', 'batteries' => 'batteries', default => '' };
$cell = static function (?array $c) use ($amt, $unit): string {
	if (!$c || !$c['qty']) {
		return '';
	}
	return '<strong>' . number_format($c['qty']) . '</strong>' . ($c['amount'] > 0 ? '<div class="muted small">' . $amt($c['amount']) . ' ' . e((string) $unit) . '</div>' : '');
};
$sum = static function (array $cells, array $keys): array {
	$out = ['qty' => 0, 'amount' => 0.0];
	foreach ($keys as $k) {
		$out['qty'] += $cells[$k]['qty'] ?? 0;
		$out['amount'] += $cells[$k]['amount'] ?? 0.0;
	}
	return $out;
};
$address = static fn (array $p) => implode(', ', array_filter([(string) $p['site_street'], (string) $p['site_city'],
	trim($p['site_state'] . ' ' . $p['site_zip'])]));
// Every model together, per section, for the totals footer
$all = [];
foreach ($models as $m) {
	foreach ($m['cells'] as $k => $c) {
		$all[$k] = $sum([$all[$k] ?? ['qty' => 0, 'amount' => 0.0], $c], [0, 1]);
	}
}
$activeCount = count($sections['received']) + count($sections['on_order']) + count($sections['not_ordered']);
?>
<img src="<?= asset('assets/img/logo-horizontal.png') ?>" alt="Trifecta Solar" class="print-only report-logo" width="190">
<div class="page-head report-head">
	<div>
		<a href="/reports" class="back no-print">&larr; Reports</a>
		<h1>Material planning: <?= e($type) ?><?= help_link('reports') ?></h1>
		<p class="report-summary"><?= $activeCount ?> active project<?= $activeCount === 1 ? '' : 's' ?><?= $sections['on_hold'] ? ', ' . count($sections['on_hold']) . ' on hold' : '' ?> · as of <?= e(fmt_date($today)) ?></p>
	</div>
	<button type="button" class="btn btn-secondary no-print" data-print>Print</button>
</div>

<form class="filters report-filters no-print" method="get" action="/reports/materials">
	<label class="rf-wide">Material
		<select name="type" data-autosubmit>
			<?php foreach ($types as $t): ?><option value="<?= e($t) ?>" <?= $t === $type ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
		</select>
	</label>
	<button class="btn btn-primary btn-small">Show</button>
</form>
<p class="hint no-print">From the <?= e($type) ?> step under Materials on each active project. A Completed date means received, a Target date without one means on order (expected that day), neither means not yet ordered. On hold projects are listed last. Completed and cancelled projects are left out<?= $not_needed ? ', and so are ' . e($count($not_needed)) . ' with this step marked Not needed' : '' ?>.</p>

<?php if ($kind): ?>
	<section class="card card-flush report-card-body">
		<div class="phase-title"><h2>Totals by model</h2><span class="muted small">Quantity of <?= e($noun) ?><?= $unit ? ' and ' . e($unit) : '' ?>, from each project's system equipment</span></div>
		<div class="table-wrap">
			<table class="table table-material-totals">
				<thead><tr><th>Model</th><?php foreach ($active as $k): ?><th class="num"><?= e($labels[$k]) ?></th><?php endforeach; ?><th class="num">Active total</th><th class="num"><?= e($labels['on_hold']) ?></th></tr></thead>
				<tbody>
				<?php if (!$models): ?><tr><td colspan="6" class="empty">No equipment entered on these projects.</td></tr><?php endif; ?>
				<?php foreach ($models as $m): ?>
					<tr>
						<td><?= e($m['label']) ?></td>
						<?php foreach ($active as $k): ?><td class="num"><?= $cell($m['cells'][$k] ?? null) ?></td><?php endforeach; ?>
						<td class="num"><?= $cell($sum($m['cells'], $active)) ?></td>
						<td class="num"><?= $cell($m['cells']['on_hold'] ?? null) ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<?php if (count($models) > 1): ?>
					<tfoot>
						<tr>
							<td>All models</td>
							<?php foreach ($active as $k): ?><td class="num"><?= $cell($all[$k] ?? null) ?></td><?php endforeach; ?>
							<td class="num"><?= $cell($sum($all, $active)) ?></td>
							<td class="num"><?= $cell($all['on_hold'] ?? null) ?></td>
						</tr>
					</tfoot>
				<?php endif; ?>
			</table>
		</div>
		<?php $gaps = array_filter($missing); if ($gaps): ?>
			<p class="hint report-hint">No <?= e($noun) ?> entered in the system equipment on <?= e(implode(', ', array_map(static fn ($k, $n) => $n . ' ' . mb_strtolower($labels[$k]), array_keys($gaps), $gaps))) ?> (not in the totals).</p>
		<?php endif; ?>
	</section>
<?php endif; ?>

<?php foreach ($labels as $key => $label): $list = $sections[$key]; ?>
	<section class="card card-flush report-card-body material-section">
		<div class="phase-title"><h2><?= e($label) ?></h2><span class="muted small"><?= e($count(count($list))) ?></span></div>
		<?php if (!$list): ?>
			<p class="empty">None.</p>
		<?php else: ?>
			<div class="table-wrap">
				<table class="table table-materials<?= $kind ? '' : ' no-equip' ?>">
					<thead><tr>
						<th>Project</th><th>Contract signed</th><th>Install</th>
						<th><?= e($type) ?></th>
						<?php if ($kind): ?><th>Equipment</th><?php endif; ?>
						<th>Notes</th>
					</tr></thead>
					<tbody>
					<?php foreach ($list as $r): $p = $r['p']; $s = $r['step']; ?>
						<tr>
							<td>
								<a href="/projects/<?= (int) $p['id'] ?>"><strong><?= e($p['project_number']) ?></strong> <?= e((string) ($p['customer_name'] ?: $p['name'])) ?></a>
								<?php if ($address($p) !== ''): ?><div class="small"><?= e($address($p)) ?></div><?php endif; ?>
							</td>
							<td><?= e(fmt_date($r['contract'])) ?></td>
							<td><?php if ($r['install']): ?><?= e(fmt_date($r['install'])) ?><div class="muted small"><?= $r['install_started'] ? 'Started' : 'Target' ?></div><?php endif; ?></td>
							<td>
									<?php if ($r['material'] === 'received'): ?><?= e(fmt_date($s['done_date'])) ?><div class="muted small">Received</div>
									<?php elseif ($r['material'] === 'on_order'): ?><?= e(fmt_date($s['target_date'])) ?><div class="muted small">Expected</div>
									<?php else: ?><span class="muted small">Not yet ordered</span><?php endif; ?>
								</td>
							<?php if ($kind): ?>
								<td>
									<?php if (!$r['equipment']): ?><span class="muted small">Not entered</span><?php endif; ?>
									<ul class="material-equip">
									<?php foreach ($r['equipment'] as $e): ?>
										<li><strong><?= number_format($e['qty']) ?></strong> &times; <?= e($e['label']) ?><?php if ($e['amount'] > 0): ?> <span class="muted small nowrap"><?= e($amt($e['amount']) . ' ' . $unit) ?></span><?php endif; ?></li>
									<?php endforeach; ?>
									</ul>
								</td>
							<?php endif; ?>
							<td class="material-note"><?= $s['reference'] ? '<strong>' . e($s['ref_label'] ?: 'Ref') . ':</strong> ' . e($s['reference']) . ' ' : '' ?><?= nl2br(e((string) $s['note'])) ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</section>
<?php endforeach; ?>
