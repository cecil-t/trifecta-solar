<?php
use App\Service;

// One-page field service sheet for the crew: who and where, the system, the problem, pictures,
// and big boxes to write in with a marker (crew, drive time, times, parts swapped, notes).
$id = (int) $t['id'];
$site = trim(implode(', ', array_filter([trim((string) $t['site_street']), trim((string) $t['site_city'])])));
$stateZip = trim(trim((string) $t['site_state']) . ' ' . trim((string) $t['site_zip']));
$phone = trim((string) ($t['customer_phone'] ?? ''));
$email = trim((string) ($t['customer_email'] ?? ''));
$desc = trim((string) $t['description']);
$vendors = ['solaredge' => 'SolarEdge', 'growatt' => 'Growatt', 'enphase' => 'Enphase', 'apsystems' => 'APsystems', 'sma' => 'SMA', 'fronius' => 'Fronius'];
?>
<div class="sheet-tools no-print">
	<a href="/service/<?= $id ?>" class="back">&larr; Back to the ticket</a>
	<div class="sheet-tools-actions">
		<button type="button" class="btn btn-primary btn-small" data-print>Print</button>
	</div>
</div>
<?php if ($pictures): ?>
	<p class="hint no-print fs-pick-hint">Untick a picture to leave it off the printout.</p>
<?php endif; ?>
<p class="no-print fs-too-long" data-fs-too-long hidden>This runs onto a second page. Untick the pictures to fit it on one.</p>

<div data-fs-sheet>
<header class="sheet-head fs-head">
	<img src="<?= asset('assets/img/logo-horizontal.png') ?>" alt="Trifecta Solar" width="143" height="42">
	<div class="sheet-title">
		<div class="sheet-kicker">Field service sheet</div>
		<h1><span class="pnum"><?= e($t['ticket_number']) ?></span> <?= e($t['customer_name'] ?? '') ?></h1>
		<div class="fs-sub">
			<?php if ($t['project_number']): ?>Project <?= e($t['project_number']) ?> &middot; <?php elseif ((string) $t['trifecta_install'] === '0'): ?>Not our install &middot; <?php endif; ?>
			<?= e(Service::COVERAGE[$t['coverage']] ?? '') ?>
			<?php if ($t['owner_name']): ?> &middot; Owner <?= e($t['owner_name']) ?><?php endif; ?>
			&middot; Printed <?= e(date('m/d/Y')) ?>
		</div>
	</div>
</header>

<div class="sheet-grid fs-top">
	<section class="sheet-sec">
		<h2>Customer and site</h2>
		<?php if ($site !== '' || $stateZip !== ''): ?>
			<p class="fs-address"><?= e($site) ?><?= $site !== '' && $stateZip !== '' ? ', ' : '' ?><?= e($stateZip) ?></p>
		<?php else: ?>
			<p class="fs-address muted">No site address on the ticket</p>
		<?php endif; ?>
		<dl class="kv">
			<?php if ($phone !== ''): ?><dt>Phone</dt><dd class="fs-phone"><?= e($phone) ?></dd><?php endif; ?>
			<?php if ($email !== ''): ?><dt>Email</dt><dd><?= e($email) ?></dd><?php endif; ?>
			<?php foreach ($contacts as $c): ?>
				<?php if (trim((string) $c['phone']) === $phone && trim((string) $c['email']) === $email) { continue; } ?>
				<dt><?= e($c['role'] ?: 'Contact') ?></dt>
				<dd><?= e($c['name']) ?><?= $c['phone'] ? ', ' . e($c['phone']) : '' ?><?= !$c['phone'] && $c['email'] ? ', ' . e($c['email']) : '' ?></dd>
			<?php endforeach; ?>
			<?php if ($visit): ?>
				<dt>Visit</dt><dd><?= e(fmt_date((string) $visit['visit_date'])) ?><?= trim((string) $visit['crew']) !== '' ? ', ' . e($visit['crew']) : '' ?></dd>
			<?php endif; ?>
		</dl>
	</section>
	<section class="sheet-sec">
		<h2>System</h2>
		<dl class="kv">
			<?php if ($system['size'] !== ''): ?><dt>Size</dt><dd><?= e($system['size']) ?><?= $system['mount'] !== '' ? ', ' . e($system['mount']) : '' ?></dd><?php endif; ?>
			<?php foreach ($system['lines'] as $label => $lines): ?>
				<dt><?= e($label) ?></dt><dd><?= implode('<br>', array_map('e', $lines)) ?></dd>
			<?php endforeach; ?>
			<?php foreach ($sites as $m): ?>
				<dt>Monitoring</dt><dd><?= e($vendors[strtolower((string) $m['vendor'])] ?? ucfirst((string) $m['vendor'])) ?>, <?= e($m['name'] ?: $m['vendor_site_id']) ?> (ID <?= e($m['vendor_site_id']) ?>)</dd>
			<?php endforeach; ?>
			<?php if ($system['size'] === '' && !$system['lines'] && !$sites): ?>
				<dt>Equipment</dt><dd class="muted">Not on file<?= (string) $t['trifecta_install'] === '0' ? ' (not our install)' : '' ?></dd>
			<?php endif; ?>
		</dl>
	</section>
</div>

<section class="sheet-sec fs-problem">
	<h2>Problem</h2>
	<div class="fs-problem-text<?= mb_strlen($desc) > 600 ? ' is-long' : '' ?>"><?= $desc !== '' ? nl2br(e($desc), false) : '<span class="muted">No description on the ticket.</span>' ?></div>
	<?php if ($visit && trim((string) $visit['plan']) !== ''): ?>
		<div class="fs-plan"><strong>Plan for the visit:</strong> <?= nl2br(e(trim((string) $visit['plan'])), false) ?></div>
	<?php endif; ?>
</section>

<?php if ($pictures): ?>
	<section class="fs-pics" data-field-sheet-pics>
		<?php foreach ($pictures as $pic): ?>
			<figure class="fs-pic<?= $pic['wide'] ? ' is-wide' : '' ?><?= $pic['checked'] ? '' : ' is-off' ?>">
				<label class="fs-pick no-print"><input type="checkbox" data-fs-pick<?= $pic['checked'] ? ' checked' : '' ?>> Print</label>
				<?php if (isset($pic['svg'])): ?>
					<div class="fs-pic-frame"><?= $pic['svg'] /* built by App\Layout::drawing from numbers and base64 tiles only */ ?></div>
				<?php else: ?>
					<div class="fs-pic-frame"><img src="<?= e($pic['src']) ?>" alt="<?= e($pic['label']) ?>"></div>
				<?php endif; ?>
				<figcaption><?= e($pic['label']) ?></figcaption>
			</figure>
		<?php endforeach; ?>
	</section>
<?php endif; ?>

<section class="fs-log">
	<h2>Crew field log</h2>
	<div class="fs-row">
		<div class="fs-box fs-box-crew"><span class="fs-label">Crew on site</span></div>
	</div>
	<div class="fs-row fs-row-3">
		<div class="fs-box"><span class="fs-label">Drive time to site (one way)</span><span class="fs-unit">min</span></div>
		<div class="fs-box"><span class="fs-label">Arrived</span></div>
		<div class="fs-box"><span class="fs-label">Left</span></div>
	</div>
	<table class="fs-parts">
		<thead><tr><th>Part replaced</th><th>Old serial number</th><th>New serial number</th></tr></thead>
		<tbody>
			<tr><td></td><td></td><td></td></tr>
			<tr><td></td><td></td><td></td></tr>
			<tr><td></td><td></td><td></td></tr>
		</tbody>
	</table>
	<div class="fs-box fs-box-notes"><span class="fs-label">What was found and what was done</span></div>
</section>
</div>

<script src="<?= asset('assets/js/field-sheet.js') ?>"></script>
