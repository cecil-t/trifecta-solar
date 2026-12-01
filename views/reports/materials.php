<?php
use App\Controllers\ReportController;
use App\Tasks;

/**
 * @var string[]    $types       Materials step names for the picker
 * @var string      $type        the one shown
 * @var string|null $kind        modules, inverters, batteries, or null (no equipment list)
 * @var string|null $unit        kW DC, kW AC or kWh
 * @var array       $rows        p (project), step, material (status key), phase, equipment (qty, label, amount)
 * @var array       $counts      material status key => projects
 * @var int         $not_needed  projects with this step marked Not needed (left out)
 * @var string      $today
 */
$materialLabels = ReportController::MATERIAL_STATUS;
$chips = ['received' => 'chip-green', 'on_order' => 'chip-blue', 'not_ordered' => 'chip-orange'];
$phases = Tasks::PHASE_LABELS + ['on_hold' => 'On hold'];
$address = static fn (array $p) => implode(', ', array_filter([(string) $p['site_street'], (string) $p['site_city'],
	trim($p['site_state'] . ' ' . $p['site_zip'])]));
$summary = count($rows) . ' project' . (count($rows) === 1 ? '' : 's') . ': '
	. implode(', ', array_map(static fn ($k, $l) => $counts[$k] . ' ' . mb_strtolower($l), array_keys($materialLabels), $materialLabels))
	. ' · as of ' . fmt_date($today);
?>
<img src="<?= asset('assets/img/logo-horizontal.png') ?>" alt="Trifecta Solar" class="print-only report-logo" width="190">
<div class="page-head report-head">
	<div>
		<a href="/reports" class="back no-print">&larr; Reports</a>
		<h1>Material planning: <?= e($type) ?><?= help_link('reports') ?></h1>
		<p class="report-summary"><?= e($summary) ?></p>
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
<p class="hint no-print">From the <?= e($type) ?> step under Materials on each project in Pre-Install or Installation, then on hold projects. Ordered is the step's Ordered date, ETA its Target date and Received its Completed date. Closeout, completed and cancelled projects are left out<?= $not_needed ? ', and so are ' . (int) $not_needed . ' project' . ($not_needed === 1 ? '' : 's') . ' with this step marked Not needed' : '' ?>.</p>

<section class="card card-flush report-card-body">
	<div class="table-wrap">
		<table class="table table-materials">
			<thead><tr>
				<th class="mc-project">Project</th>
				<?php if ($kind): ?><th class="mc-equip">Equipment</th><?php endif; ?>
				<th class="mc-status">Project status</th><th class="mc-dates">Dates</th><th class="mc-status"><?= e($type) ?></th><th>Notes</th>
			</tr></thead>
			<tbody>
			<?php if (!$rows): ?><tr><td colspan="<?= $kind ? 6 : 5 ?>" class="empty">No active projects with this step.</td></tr><?php endif; ?>
			<?php foreach ($rows as $r): $p = $r['p']; $s = $r['step']; $total = array_sum(array_column($r['equipment'], 'amount')); ?>
				<tr>
					<td>
						<a href="/projects/<?= (int) $p['id'] ?>"><strong><?= e($p['project_number']) ?></strong> <?= e((string) ($p['customer_name'] ?: $p['name'])) ?></a>
						<?php if ($address($p) !== ''): ?><div class="small"><?= e($address($p)) ?></div><?php endif; ?>
					</td>
					<?php if ($kind): ?>
						<td>
							<?php if (!$r['equipment']): ?><span class="muted small">Not entered</span><?php endif; ?>
							<ul class="material-equip">
							<?php foreach ($r['equipment'] as $e): ?>
								<li><strong><?= number_format($e['qty']) ?></strong> &times; <?= e($e['label']) ?></li>
							<?php endforeach; ?>
							</ul>
							<?php if ($total > 0): ?><div class="small"><strong><?= e(number_format($total, 1) . ' ' . $unit) ?></strong></div><?php endif; ?>
						</td>
					<?php endif; ?>
					<td><?= e($phases[$r['phase']] ?? $r['phase']) ?></td>
					<td>
						<?php if ($s['ordered_date']): ?><div><span class="muted small">Ordered</span> <?= e(fmt_date($s['ordered_date'])) ?></div><?php endif; ?>
						<?php if ($s['target_date'] && !$s['done_date']): ?><div><span class="muted small">ETA</span> <?= e(fmt_date($s['target_date'])) ?></div><?php endif; ?>
						<?php if ($s['done_date']): ?><div><span class="muted small">Received</span> <?= e(fmt_date($s['done_date'])) ?></div><?php endif; ?>
					</td>
					<td><span class="chip <?= $chips[$r['material']] ?>"><?= e($materialLabels[$r['material']]) ?></span></td>
					<td class="material-note"><?= $s['reference'] ? '<strong>' . e($s['ref_label'] ?: 'Ref') . ':</strong> ' . e($s['reference']) . ' ' : '' ?><?= nl2br(e((string) $s['note'])) ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
</section>
