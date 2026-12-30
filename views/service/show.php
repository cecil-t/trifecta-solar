<?php
use App\Csrf;
use App\Projects;
use App\Service;

$status = Service::status($t);
$site = Service::siteLine($t);
$back = '/service/' . (int) $t['id'];
$muted = static fn (string $s) => '<span class="muted">' . e($s) . '</span>';
$needsInvoice = Service::needsInvoice($t);
$today = date('Y-m-d');

// Where the ticket is: Opened, Visits, Work complete, Invoiced (billed coverage only), Closed
$steps = [['Opened', true], ['Visits', (int) $t['visit_count'] > 0], ['Work complete', (bool) $t['completed_on']]];
if ($needsInvoice) {
	$steps[] = ['Invoiced', (bool) (int) $t['invoiced']];
}
$steps[] = ['Closed', $status === 'done'];
$current = null;
foreach ($steps as $i => [, $done]) {
	if (!$done && $current === null) {
		$current = $i;
	}
}
?>
<div class="topbar-pin" id="topbar-pin" hidden>
	<button type="button" class="topbar-pin-inner" title="Back to the top">
		<span class="pnum"><?= e($t['ticket_number']) ?></span>
		<strong class="topbar-pin-name"><?= e($t['customer_name'] ?? '') ?></strong>
		<?= Service::chip($t) ?>
		<?php if (trim((string) $t['site_city']) !== ''): ?><span class="topbar-pin-addr"><?= e(trim((string) $t['site_city'])) ?></span><?php endif; ?>
	</button>
</div>
<div class="project-head">
	<div>
		<a href="<?= e($listUrl) ?>" class="back">&larr; <?= str_starts_with($listUrl, '/search') ? 'Search results' : 'Service' ?></a>
		<h1><span class="pnum"><?= e($t['ticket_number']) ?></span> <?= e($t['customer_name'] ?? '') ?><?= help_link('service') ?></h1>
		<div class="badges">
			<?= Service::chip($t) ?>
			<?php if ($t['coverage']): ?><span class="chip<?= $t['coverage'] === 'billable' ? ' chip-billable' : '' ?>"><?= e(Service::COVERAGE[$t['coverage']]) ?></span><?php endif; ?>
			<?php if ((string) $t['trifecta_install'] === '0'): ?><span class="chip chip-purple">Not our install</span><?php endif; ?>
		</div>
	</div>
	<div class="head-actions">
		<?php if ($drive = safe_url($t['drive_url'])): ?>
			<a href="<?= e($drive) ?>" target="_blank" rel="noopener" class="btn btn-secondary" data-drive-link>Google Drive service folder &#8599;</a>
		<?php elseif (\App\DriveFiles::uploadsReady()): ?>
			<a href="#files" target="_blank" rel="noopener" class="btn btn-secondary" data-drive-link hidden>Google Drive service folder &#8599;</a>
		<?php endif; ?>
		<?php if ($monitoring = safe_url($t['monitoring_url'])): ?>
			<a href="<?= e($monitoring) ?>" target="_blank" rel="noopener" class="btn btn-secondary">Monitoring portal &#8599;</a>
		<?php elseif ($portal = \App\MonitorTicket::portalFor($t['monitor_site_id'] ? (int) $t['monitor_site_id'] : null)): ?>
			<?php // From the linked monitoring system: straight to it where the vendor allows, else the portal's home ?>
			<a href="<?= e($portal['url']) ?>" target="_blank" rel="noopener" class="btn btn-secondary"<?= $portal['deep'] ? '' : ' title="Opens the portal; look for ' . e($portal['name']) . '"' ?>>Monitoring portal &#8599;</a>
		<?php endif; ?>
		<a href="<?= $back ?>/sheet" class="btn btn-secondary">Print field sheet</a>
		<a href="<?= $back ?>/edit" class="btn btn-primary">Edit</a>
	</div>
</div>

<ol class="ticket-steps" aria-label="Ticket progress">
	<?php foreach ($steps as $i => [$label, $done]): ?>
		<li class="<?= $done ? 'is-done' : ($i === $current ? 'is-current' : 'is-later') ?>"<?= $i === $current ? ' aria-current="step"' : '' ?>><span><?= e($label) ?></span></li>
	<?php endforeach; ?>
</ol>

<div class="summary-grid summary-3">
	<section class="card card-request">
		<h2>Request</h2>
		<p class="desc-text"><?= nl2br(e($t['description']), false) ?></p>
		<dl class="kv">
			<dt>Opened</dt><dd><?= e(fmt_date($t['opened_on'])) ?></dd>
			<dt>Came from</dt><dd><?= $t['source'] ? e(Service::SOURCES[$t['source']]) : $muted('Not set') ?></dd>
			<dt>Owner</dt><dd><?= $t['owner_name'] ? e($t['owner_name']) : $muted('Not set') ?></dd>
			<?php if ($t['scheduled_on'] && !$t['completed_on']): ?><dt>Next visit</dt><dd><?= e(fmt_date($t['scheduled_on'])) ?></dd><?php endif; ?>
			<dt>Work complete</dt><dd><?= $t['completed_on'] ? e(fmt_date($t['completed_on'])) : $muted('Not yet') ?></dd>
		</dl>
	</section>

	<section class="card">
		<h2>Customer and site</h2>
		<dl class="kv">
			<dt>Customer</dt><dd><?= $t['customer_id'] ? '<a href="/organizations/' . (int) $t['customer_id'] . '">' . e($t['customer_name']) . '</a>' : $muted('Not set') ?></dd>
			<?php if (!empty($t['customer_phone'])): ?><dt>Phone</dt><dd><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $t['customer_phone'])) ?>"><?= e($t['customer_phone']) ?></a></dd><?php endif; ?>
			<?php if (!empty($t['customer_email'])): ?><dt>Email</dt><dd><a href="mailto:<?= e($t['customer_email']) ?>"><?= e($t['customer_email']) ?></a></dd><?php endif; ?>
			<?php foreach (array_slice($contacts, 0, 2) as $c): ?>
				<dt><?= e($c['role'] ?: 'Contact') ?></dt>
				<dd><?= e($c['name']) ?><?php if ($c['phone']): ?> &middot; <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $c['phone'])) ?>"><?= e($c['phone']) ?></a><?php endif; ?><?php if (!empty($c['email'])): ?> &middot; <a href="mailto:<?= e($c['email']) ?>"><?= e($c['email']) ?></a><?php endif; ?></dd>
			<?php endforeach; ?>
			<dt>Site</dt><dd><?= $site !== '' ? maps_link($site) : $muted('Not set') ?></dd>
			<dt>Installed by</dt><dd><?= match ((string) $t['trifecta_install']) { '1' => 'Trifecta', '0' => 'Another installer', default => $muted('Unknown') } ?></dd>
			<?php if ($t['monitor_site_id'] && ($ml = \App\MonitorTicket::label((int) $t['monitor_site_id'])) !== ''): ?><dt>Monitoring</dt><dd><?= e($ml) ?></dd><?php endif; ?>
			<?php if ($t['project_id']): ?><dt>Project</dt><dd><a href="/projects/<?= (int) $t['project_id'] ?>"><?= e($t['project_number'] . ' ' . $t['project_name']) ?></a></dd><?php endif; ?>
		</dl>
		<?php if ($history): ?>
			<h3 class="sub">Other service for this customer</h3>
			<ul class="plain small">
				<?php foreach ($history as $h): ?><li><a href="/service/<?= (int) $h['id'] ?>"><?= e($h['ticket_number']) ?></a> <?= e(fmt_date($h['opened_on'])) ?> &middot; <?= e(mb_strimwidth($h['description'], 0, 60, '...')) ?></li><?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</section>

	<section class="card card-billing<?= $status === 'to_invoice' ? ' card-attn' : '' ?>" id="billing">
		<h2><?= $status === 'to_invoice' ? 'Ready to invoice' : 'Billing' ?></h2>
		<div class="metrics">
			<div><span class="m-num"><?= (int) $t['trips'] ?></span><span class="m-label">Trips</span></div>
			<div><span class="m-num"><?= e(Service::hours((float) $t['man_hours'])) ?: '0' ?></span><span class="m-label">Man-hours</span></div>
			<div><span class="m-num"><?= e(Projects::money((int) $t['parts_cents'])) ?></span><span class="m-label">Parts</span></div>
		</div>
		<dl class="kv">
			<dt>Coverage</dt>
			<dd>
				<?php if ($t['coverage']): ?>
					<?= e(Service::COVERAGE[$t['coverage']]) ?>
				<?php else: ?>
					<form method="post" action="<?= $back ?>/quick" class="note-row">
						<?= Csrf::field() ?>
						<input type="hidden" name="action" value="coverage">
						<select name="coverage" aria-label="Coverage" required>
							<option value="">Not set</option>
							<?php foreach (Service::COVERAGE as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?>
						</select>
						<button class="btn btn-ghost btn-small">Save</button>
					</form>
				<?php endif; ?>
			</dd>
			<?php if ($status === 'done'): ?>
				<dt>Amount</dt><dd><?= $t['bill_amount_cents'] !== null ? '<strong class="amount">' . e(Projects::money((int) $t['bill_amount_cents'])) . '</strong>' : $muted($needsInvoice ? 'Not set' : 'None') ?></dd>
				<?php if ($t['billing_note']): ?><dt>Note</dt><dd><?= e($t['billing_note']) ?></dd><?php endif; ?>
				<dt>Invoiced</dt><dd><?= (int) $t['invoiced'] ? 'Yes' . ($t['invoiced_on'] ? ' ' . e(fmt_date($t['invoiced_on'])) : '') . ($t['invoice_number'] ? ' &middot; #' . e($t['invoice_number']) : '') : $muted($needsInvoice ? 'No' : 'Not needed') ?></dd>
			<?php endif; ?>
		</dl>

		<?php if ($status !== 'done'): ?>
			<form method="post" action="<?= $back ?>/quick" class="note-form">
				<?= Csrf::field() ?>
				<input type="hidden" name="action" value="note">
				<label for="billing-note" class="field-label">Billing note</label>
				<div class="note-row">
					<input type="text" id="billing-note" name="billing_note" value="<?= e($t['billing_note'] ?? '') ?>" maxlength="1000" placeholder="e.g. Quoted $4,700 for the upgrade, trip free">
					<button class="btn btn-ghost btn-small">Save</button>
				</div>
			</form>
		<?php endif; ?>

		<?php if (!$t['completed_on']): ?>
			<?php if ($t['scheduled_on']): ?>
				<p class="quick-form muted small">Confirm or remove the scheduled visit before marking the work complete.</p>
			<?php elseif (!$t['coverage']): ?>
				<p class="quick-form muted small">Set the coverage above, then mark the work complete here.</p>
			<?php else: ?>
				<form method="post" action="<?= $back ?>/quick" class="quick-form">
					<?= Csrf::field() ?>
					<input type="hidden" name="action" value="complete">
					<input type="date" name="completed_on" value="<?= $today ?>" aria-label="Work completed date">
					<button class="btn btn-secondary btn-small">Mark work complete</button>
				</form>
				<p class="hint"><?= $needsInvoice ? 'It then waits under Ready to invoice.' : 'The ticket then closes. ' . e(Service::COVERAGE[$t['coverage']]) . ' work is not invoiced.' ?></p>
			<?php endif; ?>
		<?php elseif ($status === 'to_invoice'): ?>
			<?php if ($visits): ?>
				<ul class="plain small invoice-visits">
					<?php foreach ($visits as $vi): ?><li><?= e(fmt_date((string) $vi['visit_date'])) ?><?= $vi['crew'] ? ', ' . e($vi['crew']) : '' ?><?= $vi['man_hours'] !== null ? ', ' . e(Service::hours((float) $vi['man_hours'])) . ' man-hrs' : '' ?><?= $vi['parts_cents'] !== null ? ', ' . e(Projects::money((int) $vi['parts_cents'])) . ' parts' . ($vi['parts_note'] ? ' (' . e($vi['parts_note']) . ')' : '') : '' ?></li><?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<form method="post" action="<?= $back ?>/quick" class="quick-form quick-invoice">
				<?= Csrf::field() ?>
				<input type="hidden" name="action" value="invoiced">
				<input type="text" name="bill_amount" value="<?= $t['bill_amount_cents'] !== null ? e(number_format($t['bill_amount_cents'] / 100, 2, '.', '')) : '' ?>" placeholder="Amount" inputmode="decimal" aria-label="Amount billed" required>
				<input type="text" name="invoice_number" placeholder="Invoice #" aria-label="Invoice number">
				<input type="date" name="invoiced_on" value="<?= $today ?>" aria-label="Invoice date">
				<button class="btn btn-primary btn-small">Mark invoiced</button>
			</form>
			<p class="hint">Marking it invoiced closes the ticket.</p>
		<?php endif; ?>
	</section>
</div>

<?php if (\App\DriveFiles::uploadsReady()): ?>
	<section class="card files-card" id="files" data-files-upload data-url="<?= $back ?>/files" data-done-url="<?= $back ?>/files/done" data-csrf="<?= e(Csrf::token()) ?>">
		<div class="task-strip-head">
			<h2>Photos and files</h2>
			<?php if ($drive = safe_url($t['drive_url'])): ?>
				<a href="<?= e($drive) ?>" target="_blank" rel="noopener" class="btn btn-ghost btn-small" data-drive-link>Open the Drive folder &#8599;</a>
			<?php else: ?>
				<a href="#files" target="_blank" rel="noopener" class="btn btn-ghost btn-small" data-drive-link hidden>Open the Drive folder &#8599;</a>
				<form method="post" action="<?= $back ?>/drive-folder" data-busy="Making..." data-drive-make>
					<?= Csrf::field() ?>
					<button class="btn btn-ghost btn-small">Make the Drive folder</button>
				</form>
			<?php endif; ?>
		</div>
		<label class="btn btn-primary files-pick">Add photos or PDFs
			<input type="file" class="visually-hidden" multiple accept="image/*,.heic,.heif,application/pdf" data-files-input>
		</label>
		<ul class="plain small files-list" data-files-list aria-live="polite"></ul>
		<p class="hint">Take photos or pick them from the phone. Photos go into a folder with today's date and your name; PDFs go in the ticket's folder. <?= $t['drive_url'] ? '' : '<span data-drive-made-note>The ticket\'s folder is made with the first upload. </span>' ?>Nothing is kept on this server.</p>
	</section>
<?php elseif (App\Auth::isAdmin()): ?>
	<section class="card files-card" id="files">
		<h2>Photos and files</h2>
		<p class="muted small">Adding photos to Google Drive from here needs Google Drive connected and the service folder set (<a href="/admin/google-drive">About &gt; Google Drive</a>). Only admins see this note.</p>
	</section>
<?php endif; ?>

<section class="card task-strip" id="todos">
	<div class="task-strip-head">
		<h2>Tasks <span class="muted small">(<?= count($todos) ?> open)</span></h2>
		<a href="/tasks/new?service=<?= (int) $t['id'] ?>&amp;back=<?= e(rawurlencode('/service/' . (int) $t['id'] . '#todos')) ?>" class="btn btn-ghost btn-small">+ Assign a task</a>
	</div>
	<?php if ($todos): ?><?= App\View::partial('tasks/_list', ['rows' => $todos, 'back' => '/service/' . (int) $t['id'] . '#todos', 'showLink' => false]) ?><?php endif; ?>
</section>

<section class="card card-flush" id="visits">
	<div class="phase-title title-band">
		<h2>Visits</h2>
		<span class="muted small">One visit is one trip. Man-hours are on-site time for everyone who went (2 people for 3 hours = 6). Parts are what we paid; a part the manufacturer sent under warranty is $0. A visit dated after today is scheduled until it's confirmed.</span>
	</div>

	<?php if ($scheduled): ?>
		<h3 class="sched-title">Scheduled</h3>
		<table class="table table-visits table-sched">
			<thead><tr><th>Date</th><th>Who's going</th><th>Plan</th><th></th></tr></thead>
			<tbody>
			<?php foreach ($scheduled as $vi): $due = (string) $vi['visit_date'] <= $today; ?>
				<tr class="<?= $due ? 'visit-due' : '' ?>">
					<td class="nowrap"><?= e(fmt_date((string) $vi['visit_date'])) ?><?php if ($due): ?><br><span class="chip chip-orange">Needs confirming</span><?php endif; ?></td>
					<td><?= e($vi['crew'] ?? '') ?></td>
					<td class="small"><?= nl2br(e($vi['plan'] ?? ''), false) ?></td>
					<td class="nowrap"><button type="button" class="btn <?= $due ? 'btn-primary' : 'btn-ghost' ?> btn-small" data-toggle-next-row><?= $due ? 'Confirm' : 'Change' ?></button></td>
				</tr>
				<tr class="visit-edit-row" hidden>
					<td colspan="4">
						<form method="post" action="<?= $back ?>/visits/<?= (int) $vi['id'] ?>" class="visit-add visit-edit-form">
							<?= Csrf::field() ?>
							<label>Date <input type="date" name="visit_date" value="<?= e($vi['visit_date']) ?>" required></label>
							<label class="grow">Who <input type="text" name="crew" value="<?= e($vi['crew']) ?>" maxlength="200"></label>
							<label class="grow-2">Plan <input type="text" name="plan" value="<?= e($vi['plan']) ?>"></label>
							<span class="visit-break"></span>
							<label class="short">Man-hours <input type="text" name="man_hours" inputmode="decimal"></label>
							<label class="short">Parts ($) <input type="text" name="parts" inputmode="decimal"></label>
							<label class="grow">Parts used <input type="text" name="parts_note" maxlength="200"></label>
							<label class="visit-note">What was done <textarea name="note" rows="2" data-autogrow></textarea></label>
							<?php if (!$t['completed_on']): ?><label class="boxwrap visit-finished"><input type="checkbox" name="finished" value="1"> This finished the job</label><?php endif; ?>
							<button class="btn btn-primary btn-small" name="action" value="confirm">Confirm visit</button>
							<button class="btn btn-secondary btn-small" name="action" value="schedule">Save as scheduled</button>
							<button class="btn btn-ghost btn-small text-red" formaction="<?= $back ?>/visits/<?= (int) $vi['id'] ?>/delete" data-confirm="Remove this scheduled visit?">Remove</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="hint sched-hint">After the trip, Confirm it with who went, man-hours and parts, and it moves into the list below. Save as scheduled changes only the date, who and plan.</p>
	<?php endif; ?>

	<table class="table table-visits">
		<thead><tr><th>Date</th><th>Who went</th><th class="num">Man-hrs</th><th class="num">Parts</th><th>What was done</th><th></th></tr></thead>
		<tbody>
		<?php if (!$visits): ?><tr><td colspan="6" class="empty">No visits yet.</td></tr><?php endif; ?>
		<?php foreach ($visits as $vi): ?>
			<tr>
				<td class="nowrap"><?= $vi['visit_date'] ? e(fmt_date($vi['visit_date'])) : $muted('No date') ?><?php if ((int) $vi['trips'] !== 1): ?><br><span class="muted small"><?= (int) $vi['trips'] ?> trips</span><?php endif; ?></td>
				<td><?= e($vi['crew'] ?? '') ?></td>
				<td class="num"><?= $vi['man_hours'] !== null ? e(Service::hours((float) $vi['man_hours'])) : '' ?></td>
				<td class="num"><?= $vi['parts_cents'] !== null ? e(Projects::money((int) $vi['parts_cents'])) : '' ?><?php if ($vi['parts_note']): ?><br><span class="muted small"><?= e($vi['parts_note']) ?></span><?php endif; ?></td>
				<td class="small"><?= nl2br(e($vi['note'] ?? ''), false) ?><?php if ($vi['plan']): ?><br><span class="muted">Plan: <?= e($vi['plan']) ?></span><?php endif; ?></td>
				<td class="nowrap"><button type="button" class="btn btn-ghost btn-small" data-toggle-next-row>Edit</button></td>
			</tr>
			<tr class="visit-edit-row" hidden>
				<td colspan="6">
					<form method="post" action="<?= $back ?>/visits/<?= (int) $vi['id'] ?>" class="visit-add visit-edit-form">
						<?= Csrf::field() ?>
						<label>Date <input type="date" name="visit_date" value="<?= e($vi['visit_date']) ?>" max="<?= $today ?>" required></label>
						<label class="grow">Who went <input type="text" name="crew" value="<?= e($vi['crew']) ?>" maxlength="200"></label>
						<label class="short">Man-hours <input type="text" name="man_hours" value="<?= e($vi['man_hours'] !== null ? Service::hours((float) $vi['man_hours']) : '') ?>" inputmode="decimal"></label>
						<label class="short">Parts ($) <input type="text" name="parts" value="<?= $vi['parts_cents'] !== null ? e(number_format($vi['parts_cents'] / 100, 2, '.', '')) : '' ?>" inputmode="decimal"></label>
						<label class="grow">Parts used <input type="text" name="parts_note" value="<?= e($vi['parts_note']) ?>" maxlength="200"></label>
						<label class="visit-note">What was done <textarea name="note" rows="2" data-autogrow><?= e($vi['note']) ?></textarea></label>
						<button class="btn btn-primary btn-small">Save</button>
						<button class="btn btn-ghost btn-small text-red" formaction="<?= $back ?>/visits/<?= (int) $vi['id'] ?>/delete" data-confirm="Remove this visit?">Remove</button>
					</form>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
		<?php if (count($visits) > 1): ?>
			<tfoot><tr><td><strong>Total</strong></td><td><?= (int) $t['trips'] ?> trips</td><td class="num"><strong><?= e(Service::hours((float) $t['man_hours'])) ?></strong></td><td class="num"><strong><?= e(Projects::money((int) $t['parts_cents'])) ?></strong></td><td colspan="2"></td></tr></tfoot>
		<?php endif; ?>
	</table>
	<form method="post" action="<?= $back ?>/visits" class="visit-add" data-visit-add>
		<?= Csrf::field() ?>
		<label>Date <input type="date" name="visit_date" value="<?= $today ?>" required></label>
		<label class="grow">Who <input type="text" name="crew" maxlength="200" placeholder="e.g. Chris, Pat"></label>
		<label class="short" data-done-only>Man-hours <input type="text" name="man_hours" inputmode="decimal" placeholder="2"></label>
		<label class="short" data-done-only>Parts ($) <input type="text" name="parts" inputmode="decimal" placeholder="0"></label>
		<label class="grow" data-done-only>Parts used <input type="text" name="parts_note" maxlength="200" placeholder="e.g. 2 MC4 connectors"></label>
		<label class="visit-note"><span data-note-label="What's planned">What was done</span> <textarea name="note" rows="2" data-autogrow placeholder="e.g. Replaced bad MC4 on string 3" data-future-placeholder="e.g. Swap inverter, bring the RMA unit"></textarea></label>
		<?php if (!$t['completed_on']): ?><label class="boxwrap visit-finished" data-done-only><input type="checkbox" name="finished" value="1"> This finished the job</label><?php endif; ?>
		<button class="btn btn-secondary btn-small" data-label-future="Schedule visit">Add visit</button>
	</form>
	<p class="hint visit-add-hint">Pick a date after today to schedule a visit instead.</p>
</section>

<section class="card mt" id="log">
	<div class="log-head">
		<h2>Log</h2>
		<div class="seg">
			<a href="<?= $back ?>?log=all#log" class="<?= $commentsOnly ? '' : 'active' ?>">All activity</a>
			<a href="<?= $back ?>?log=comments#log" class="<?= $commentsOnly ? 'active' : '' ?>">Comments only</a>
		</div>
	</div>
	<form method="post" action="<?= $back ?>/comments" class="comment-form">
		<?= Csrf::field() ?>
		<textarea name="body" rows="2" placeholder="Add a comment... (you can edit or delete it for 7 days)" required data-enter-submit data-autogrow></textarea>
		<button class="btn btn-primary btn-small">Post</button>
	</form>
	<?= App\View::partial('partials/activity', ['entries' => $activity, 'back' => $back . '#log']) ?>
</section>

<script src="<?= asset('assets/js/service.js') ?>"></script>
<script src="<?= asset('assets/js/drive-upload.js') ?>"></script>
