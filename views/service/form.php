<?php
use App\Csrf;
use App\Service;

/**
 * New ticket: first "What system is this about?" ($mode null), then the ticket for a project,
 * an existing customer without a project, or a new customer. Edit: the whole ticket.
 *
 * @var array   $t
 * @var ?int    $id
 * @var ?string $mode            project, customer, new, or null while picking (new tickets only)
 * @var ?array  $ctx             Service::projectContext for the ticket's project
 * @var ?array  $customer
 * @var array   $picker          Service::pickerChoices while picking
 * @var array   $customerProjects
 */
$v = static fn (string $k, $d = '') => $t[$k] ?? $d;
$sel = static fn ($a, $b) => (string) $a === (string) $b && (string) $a !== '' ? 'selected' : '';
$amount = $t['bill_amount'] ?? (isset($t['bill_amount_cents']) && $t['bill_amount_cents'] !== null ? number_format($t['bill_amount_cents'] / 100, 2, '.', '') : '');
$isNew = $id === null;
$back = $isNew ? '/service' : '/service/' . (int) $id;
$siteLine = Service::siteLine($t);

// The monitoring system: fixed when a new ticket's project has it (or it came from the Monitor page),
// a choice among the project's systems when it has several, else every system plus a portal link.
$fixedSite = null;
if ($isNew && $v('monitor_site_id')) {
	foreach ($ctx['sites'] ?? [] as $s) {
		if ((int) $s['id'] === (int) $v('monitor_site_id')) {
			$fixedSite = $s;
		}
	}
	if (!$fixedSite && !empty($monitor['site'])) {
		$fixedSite = ['id' => (int) $monitor['site']['id'], 'label' => App\MonitorTicket::label((int) $monitor['site']['id'])];
	}
}
$projectSites = $isNew && !$fixedSite && count($ctx['sites'] ?? []) > 1 ? $ctx['sites'] : [];

$coverageField = static function () use ($v, $sel, $coverageWhy): string {
	ob_start(); ?>
	<label>Coverage
		<select name="coverage" required>
			<option value="">Choose</option>
			<?php foreach (Service::COVERAGE as $k => $l): ?><option value="<?= $k ?>" <?= $sel($v('coverage'), $k) ?>><?= e($l) ?></option><?php endforeach; ?>
		</select>
		<?php if ($coverageWhy !== ''): ?><small class="hint hint-suggest">Suggested: <?= e($coverageWhy) ?>.</small><?php endif; ?>
		<small class="hint">Billable and SolarInsure get invoiced when the work is complete. Closeout: finishing our install after inspection, not billed.</small>
	</label>
	<?php return (string) ob_get_clean();
};

$installField = static function () use ($v, $sel): string {
	ob_start(); ?>
	<label>Our install?
		<select name="trifecta_install">
			<option value="">Unknown</option>
			<option value="1" <?= $sel($v('trifecta_install'), 1) ?>>Yes</option>
			<option value="0" <?= $sel($v('trifecta_install'), 0) ?>>No (another installer)</option>
		</select>
	</label>
	<?php return (string) ob_get_clean();
};

$addressFields = static function () use ($v): string {
	ob_start(); ?>
	<?= App\View::partial('partials/address_full', ['value' => '']) ?>
	<label class="span-2">Site street <input type="text" name="site_street" value="<?= e($v('site_street')) ?>" data-addr="street"></label>
	<label>City <input type="text" name="site_city" value="<?= e($v('site_city')) ?>" data-addr="city"></label>
	<div class="grid-pair">
		<label>State <input type="text" name="site_state" value="<?= e($v('site_state', 'PA')) ?>" maxlength="2" data-addr="state"></label>
		<label>ZIP <input type="text" name="site_zip" value="<?= e($v('site_zip')) ?>" data-addr="zip"></label>
	</div>
	<?php return (string) ob_get_clean();
};

$monitorFields = static function () use ($v, $sel, $monitorChoices): string {
	ob_start(); ?>
	<?php if ($monitorChoices['suggested'] || $monitorChoices['by_vendor']): ?>
		<label class="span-2">Monitoring system
			<select name="monitor_site_id" data-searchable="Type a system name or ID">
				<option value="">None</option>
				<?php if ($monitorChoices['suggested']): ?>
					<optgroup label="Matches this ticket">
						<?php foreach ($monitorChoices['suggested'] as $ms): ?><option value="<?= (int) $ms['id'] ?>"><?= e($ms['vendor_label'] . ' ' . $ms['label'] . ', ' . $ms['why']) ?></option><?php endforeach; ?>
					</optgroup>
				<?php endif; ?>
				<?php foreach ($monitorChoices['by_vendor'] as $vendor => $list): ?>
					<optgroup label="<?= e($vendor) ?>">
						<?php foreach ($list as $ms): ?><option value="<?= (int) $ms['id'] ?>" <?= $sel($v('monitor_site_id'), $ms['id']) ?>><?= e($ms['label']) ?></option><?php endforeach; ?>
					</optgroup>
				<?php endforeach; ?>
			</select>
			<small class="hint">The system on the Monitor page this ticket is about. Its Issues row then shows this ticket while it is open.</small>
		</label>
	<?php endif; ?>
	<label class="span-2">Monitoring portal link
		<input type="url" name="monitoring_url" value="<?= e($v('monitoring_url')) ?>" placeholder="https://monitoring.solaredge.com/...">
		<small class="hint">Fills in from the monitoring system when it has a direct link. Paste one for APsystems or a portal the tracker doesn't read.</small>
	</label>
	<?php return (string) ob_get_clean();
};
?>
<div class="page-head">
	<div>
		<a href="<?= $back ?>" class="back">&larr; <?= $isNew ? 'Service' : e($t['ticket_number']) ?></a>
		<h1><?= $isNew ? 'New service ticket' : 'Edit service ticket' ?><?= help_link('service') ?></h1>
	</div>
</div>

<?php if ($isNew && $mode === null): ?>
	<form method="get" action="/service/new" class="card picker-card">
		<h2>What system is this about?</h2>
		<select name="pick" aria-label="What system is this about?" data-searchable="Project, customer, monitoring ID or address" data-autosubmit>
			<option value="">Choose</option>
			<option value="new" data-always>+ New customer (not in the tracker)</option>
			<?php foreach ($picker as $group => $list): ?>
				<optgroup label="<?= e($group) ?>">
					<?php foreach ($list as $val => $o): ?><option value="<?= e($val) ?>"<?= $o['fallback'] ? ' data-fallback' : '' ?>><?= e($o['label']) ?></option><?php endforeach; ?>
				</optgroup>
			<?php endforeach; ?>
		</select>
		<p class="hint">Start typing a project number, a name, a street or a monitoring system ID. Projects come first: a customer or monitoring system that belongs to a project only shows when no project matches.</p>
		<p class="picker-alt"><a href="/service/new?new=1">New customer</a> for a system that isn't in the tracker yet.</p>
		<noscript><button class="btn btn-primary">Next</button></noscript>
	</form>
<?php else: ?>

<form method="post" action="<?= $isNew ? '/service' : '/service/' . (int) $id ?>" class="project-form">
	<?= Csrf::field() ?>
	<?php if ($isNew): ?>
		<input type="hidden" name="form_url" value="<?= e($formUrl) ?>">
		<details class="ticket-ids">
			<summary><strong><?= e($v('ticket_number')) ?></strong>, opened <?= e(fmt_date((string) $v('opened_on'))) ?> <span class="link-like">Change</span></summary>
			<div class="grid-form">
				<label>Service # <input type="text" name="ticket_number" value="<?= e($v('ticket_number')) ?>" required></label>
				<label>Opened <input type="date" name="opened_on" value="<?= e($v('opened_on')) ?>" required></label>
			</div>
		</details>
	<?php endif; ?>

	<?php if (!empty($monitor['site'])): $ms = $monitor['site']; ?>
		<div class="flash flash-info monitor-from">
			<p><strong>From monitoring:</strong> <?= e($ms['vendor_label']) ?> system <?= e($ms['display_name']) ?> (ID <?= e($ms['vendor_site_id']) ?>), filled in below.</p>
			<?php if (!empty($monitor['notes'])): ?>
				<ul>
					<?php foreach ($monitor['notes'] as $note): ?><li><?= e($note) ?></li><?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<section class="card">
		<h2>Customer and site</h2>

		<?php if ($isNew && $mode === 'project' && $ctx): $p = $ctx['project']; ?>
			<input type="hidden" name="project_id" value="<?= (int) $p['id'] ?>">
			<input type="hidden" name="customer_id" value="<?= (int) $p['customer_id'] ?>">
			<div class="sys-card">
				<div class="sys-head">
					<a href="/projects/<?= (int) $p['id'] ?>" class="sys-name"><?= e($p['project_number'] . ' ' . $p['name']) ?></a>
					<a href="/service/new" class="sys-change">Change</a>
				</div>
				<p class="sys-line">
					<?php if ($p['customer_name'] && stripos((string) $p['name'], (string) $p['customer_name']) === false): ?><?= e($p['customer_name']) ?> &middot; <?php endif; ?>
					<?= $siteLine !== '' ? maps_link($siteLine) : '<span class="muted">No site address on the project</span>' ?>
					<?php if ($ctx['kw'] > 0): ?> &middot; <?= e(number_format($ctx['kw'], 2)) ?> kW DC<?php endif; ?>
				</p>
				<ul class="sys-facts">
					<li>Our install</li>
					<?php foreach ($ctx['warranty'] ?? [] as $w): ?><li><?= e($w) ?></li><?php endforeach; ?>
					<?php if ($fixedSite): ?><li>Monitoring: <?= e($fixedSite['label']) ?></li><?php endif; ?>
					<?php if ($drive = safe_url($p['drive_url'] ?? null)): ?><li><a href="<?= e($drive) ?>" target="_blank" rel="noopener">Project Drive folder &#8599;</a></li><?php endif; ?>
				</ul>
				<?php if ($ctx['tickets']): ?>
					<p class="sys-sub">Earlier service</p>
					<ul class="plain small">
						<?php foreach ($ctx['tickets'] as $h): ?><li><a href="/service/<?= (int) $h['id'] ?>"><?= e($h['ticket_number']) ?></a> <?= e(fmt_date($h['opened_on'])) ?> &middot; <?= e(mb_strimwidth((string) $h['description'], 0, 70, '...')) ?></li><?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
			<?php if ($fixedSite): ?>
				<input type="hidden" name="monitor_site_id" value="<?= (int) $fixedSite['id'] ?>">
			<?php else: ?>
			<div class="grid-form mt-sm">
				<?php if ($projectSites): ?>
					<label class="span-2">Monitoring system
						<select name="monitor_site_id">
							<option value="">None</option>
							<?php foreach ($projectSites as $s): ?><option value="<?= (int) $s['id'] ?>" <?= $sel($v('monitor_site_id'), $s['id']) ?>><?= e($s['label']) ?></option><?php endforeach; ?>
						</select>
						<small class="hint">This project has more than one monitored system.</small>
					</label>
				<?php else: ?>
					<?= $monitorFields() ?>
				<?php endif; ?>
			</div>
			<?php endif; ?>

		<?php elseif ($isNew && $mode === 'customer'): ?>
			<input type="hidden" name="customer_id" value="<?= (int) $v('customer_id') ?>">
			<div class="sys-card">
				<div class="sys-head">
					<a href="/organizations/<?= (int) $v('customer_id') ?>" class="sys-name"><?= e($customer['name'] ?? '') ?></a>
					<a href="/service/new" class="sys-change">Change</a>
				</div>
				<p class="sys-line muted">Existing customer, no project picked.</p>
				<?php if ($customerProjects): ?>
					<p class="sys-line">This customer has <?= count($customerProjects) === 1 ? 'a project' : 'projects' ?> in the tracker:
						<?php foreach ($customerProjects as $i => $cp): ?><?= $i ? ', ' : '' ?><a href="/service/new?project=<?= (int) $cp['id'] ?>"><?= e($cp['project_number'] . ' ' . $cp['name']) ?></a><?php endforeach; ?>.
						Use the project when the ticket is about that system.</p>
				<?php endif; ?>
			</div>
			<div class="grid-form mt-sm">
				<?= $installField() ?>
				<?= $addressFields() ?>
				<?= $monitorFields() ?>
			</div>

		<?php elseif ($isNew): ?>
			<input type="hidden" name="customer_id" value="new">
			<p class="sys-line"><a href="/service/new" class="sys-change">Change</a> New customer, added when the ticket is opened.</p>
			<div class="grid-form">
				<label class="span-2">Customer name <input type="text" name="new_customer_name" value="<?= e($v('new_customer_name')) ?>" placeholder="e.g. Allen Residence" required></label>
				<label>Phone <input type="tel" name="new_customer_phone" value="<?= e($v('new_customer_phone')) ?>"></label>
				<label>Email <input type="email" name="new_customer_email" value="<?= e($v('new_customer_email')) ?>"></label>
				<?= $installField() ?>
				<?= $addressFields() ?>
				<?= $monitorFields() ?>
			</div>

		<?php else: ?>
			<div class="grid-form">
				<label class="span-2">Project (if we installed it)
					<select name="project_id" id="service-project" data-sets-customer="customer_id" data-searchable="Type a project number or name">
						<option value="">None / not in the tracker</option>
						<?php foreach ($projects as $p): ?><option value="<?= (int) $p['id'] ?>" data-customer="<?= (int) $p['customer_id'] ?>" <?= $sel($v('project_id'), $p['id']) ?>><?= e($p['project_number'] . ' ' . $p['name']) ?></option><?php endforeach; ?>
					</select>
				</label>
				<label class="span-2">Customer
					<select name="customer_id" data-reveal="new" data-target="#new-customer" data-searchable="Type a customer name">
						<option value="">Choose</option>
						<option value="new" data-always <?= $sel($v('customer_id'), 'new') ?>>+ New customer</option>
						<?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $sel($v('customer_id'), $c['id']) ?>><?= e($c['name']) ?></option><?php endforeach; ?>
					</select>
				</label>
			</div>
			<div id="new-customer" class="grid-form reveal mt-sm" hidden>
				<label class="span-2">New customer name <input type="text" name="new_customer_name" value="<?= e($v('new_customer_name')) ?>" placeholder="e.g. Allen Residence"></label>
				<label>Phone <input type="tel" name="new_customer_phone" value="<?= e($v('new_customer_phone')) ?>"></label>
				<label>Email <input type="email" name="new_customer_email" value="<?= e($v('new_customer_email')) ?>"></label>
			</div>
			<p class="hint mt-sm" id="site-from-project" <?= $v('project_id') ? '' : 'hidden' ?>>The site address<?= $siteLine !== '' ? ' (' . e($siteLine) . ')' : '' ?> comes from the project, and a project means it's our install. Fix the address on the project.</p>
			<div class="grid-form mt-sm" id="site-fields" <?= $v('project_id') ? 'hidden' : '' ?>>
				<?= $installField() ?>
				<?= $addressFields() ?>
			</div>
			<div class="grid-form mt-sm">
				<?= $monitorFields() ?>
				<label class="span-2">Google Drive service folder
					<input type="url" name="drive_url" value="<?= e($v('drive_url')) ?>" placeholder="https://drive.google.com/...">
				</label>
			</div>
		<?php endif; ?>
	</section>

	<section class="card">
		<h2>Request</h2>
		<div class="grid-form">
			<label class="span-all">Problem / request
				<textarea name="description" rows="<?= substr_count((string) $v('description'), "\n") >= 2 ? 4 : 3 ?>" required placeholder="e.g. Inverter offline in the monitoring portal"><?= e($v('description')) ?></textarea>
			</label>
			<label>Came from
				<select name="source">
					<option value="">Choose</option>
					<?php foreach (Service::SOURCES as $k => $l): ?><option value="<?= $k ?>" <?= $sel($v('source'), $k) ?>><?= e($l) ?></option><?php endforeach; ?>
				</select>
			</label>
			<label>Owner
				<select name="owner_id">
					<option value="">Choose</option>
					<?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= $sel($v('owner_id'), $u['id']) ?>><?= e($u['name']) ?></option><?php endforeach; ?>
				</select>
			</label>
			<div class="span-2"><?= $coverageField() ?></div>
			<?php if (!$isNew): ?>
				<label>Service # <input type="text" name="ticket_number" value="<?= e($v('ticket_number')) ?>" required></label>
				<label>Opened <input type="date" name="opened_on" value="<?= e($v('opened_on')) ?>" required></label>
			<?php endif; ?>
		</div>
	</section>

	<?php if (!$isNew && ($v('completed_on') || (int) $v('invoiced', 0))): ?>
		<section class="card">
			<h2>Work complete and billing</h2>
			<input type="hidden" name="billing_fields" value="1">
			<div class="grid-form">
				<label>Work completed
					<input type="date" name="completed_on" value="<?= e($v('completed_on')) ?>">
					<small class="hint">Clear it to reopen the ticket.</small>
				</label>
				<label>Amount billed
					<input type="text" name="bill_amount" value="<?= e($amount) ?>" inputmode="decimal" placeholder="0.00">
					<small class="hint">The total invoiced, parts and labor.</small>
				</label>
				<label class="span-2">Billing note
					<input type="text" name="billing_note" value="<?= e($v('billing_note')) ?>" placeholder="e.g. Quoted $4,700 for the upgrade, trip free">
				</label>
				<div class="checkfield">
					<span class="field-label">Invoiced</span>
					<label class="boxwrap"><input type="checkbox" name="invoiced" value="1" <?= (int) $v('invoiced', 0) ? 'checked' : '' ?>> In QuickBooks</label>
				</div>
				<label>Invoice date
					<input type="date" name="invoiced_on" value="<?= e($v('invoiced_on')) ?>">
				</label>
				<label>Invoice #
					<input type="text" name="invoice_number" value="<?= e($v('invoice_number')) ?>">
				</label>
			</div>
		</section>
	<?php endif; ?>

	<div class="form-actions">
		<button class="btn btn-primary"><?= $isNew ? 'Open ticket' : 'Save changes' ?></button>
		<a href="<?= $back ?>" class="btn btn-ghost">Cancel</a>
	</div>
</form>
<?php if (!$isNew && \App\Auth::isAdmin()): ?>
	<form method="post" action="/service/<?= (int) $id ?>/delete" class="mt" data-confirm="Delete service ticket <?= e($t['ticket_number']) ?> with its visits, comments and log? This can't be undone.">
		<?= Csrf::field() ?>
		<button class="btn btn-ghost btn-small">Delete ticket</button>
		<span class="hint">For a ticket that turned out to be nothing. Admins only. The Google Drive folder, if any, stays.</span>
	</form>
<?php endif; ?>
<?php endif; ?>

<script src="<?= asset('assets/js/combobox.js') ?>"></script>
<script src="<?= asset('assets/js/forms.js') ?>"></script>
<script src="<?= asset('assets/js/address.js') ?>"></script>
<script src="<?= asset('assets/js/service.js') ?>"></script>
