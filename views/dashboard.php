<?php use App\Weather; $weatherAt = Weather::location(); ?>
<h1 class="visually-hidden">Dashboard</h1>
<?= help_link('dashboard', true) ?>
<?php if ($weatherAt): ?>
<div class="stat-group dash-weather"><span class="stat-group-label"><?= e($weatherAt['place']) ?></span>
	<?php if ($weather): ?>
		<div class="weather" role="group" aria-label="Weather for <?= e($weatherAt['place']) ?>">
			<?php foreach ($weather as $w): ?>
				<div class="wday">
					<?= Weather::icon($w['icon']) ?>
					<div>
						<div class="wlabel"><?= e($w['label']) ?></div>
						<div class="wtemp"><span class="hi"><?= (int) $w['hi'] ?>&deg;</span> <span class="lo"><?= (int) $w['lo'] ?>&deg;</span></div>
						<div class="wdesc"><?= e($w['desc']) ?><?= $w['pop'] !== null && $w['pop'] >= 20 ? ' &middot; ' . (int) $w['pop'] . '% precip' : '' ?></div>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
	<?php else: ?>
		<div class="weather weather-empty muted small">Weather unavailable</div>
	<?php endif; ?>
</div>
<?php endif; ?>

<div class="stat-group"><span class="stat-group-label">Projects</span>
<div class="stat-row">
	<a class="stat" href="/projects?phase=pre_install"><span class="stat-num"><?= $counts['pre_install'] ?></span><span class="stat-label">Pre-Install</span></a>
	<a class="stat" href="/projects?phase=installation"><span class="stat-num"><?= $counts['installation'] ?></span><span class="stat-label">Installation</span></a>
	<a class="stat" href="/projects?phase=closeout"><span class="stat-num"><?= $counts['closeout'] ?></span><span class="stat-label">Closeout</span></a>
	<a class="stat stat-purple" href="/projects?phase=on_hold"><span class="stat-num"><?= $counts['on_hold'] ?></span><span class="stat-label">On hold</span></a>
</div>
</div>
<div class="stat-group mt-sm"><span class="stat-group-label">Service</span>
<div class="stat-row">
	<a class="stat stat-service" href="/service"><span class="stat-num"><?= $service['open'] ?></span><span class="stat-label">Open service</span></a>
	<a class="stat stat-service <?= $service['to_invoice'] ? 'stat-orange' : '' ?>" href="/service?tab=to_invoice"><span class="stat-num"><?= $service['to_invoice'] ?></span><span class="stat-label">Ready to invoice</span></a>
</div>
</div>

<?php if ($monitor): ?>
<div class="stat-group mt-sm"><span class="stat-group-label">Monitor</span>
<div class="stat-row dash-monitor">
	<a class="stat stat-orange" href="/monitor"><span class="stat-num"><?= stat_value(fmt_energy($monitor['yesterday'])) ?></span><span class="stat-label">Yesterday<?= $monitor['yesterday_partial'] ? ' <span class="muted small">(partial)</span>' : '' ?></span></a>
	<a class="stat" href="/monitor"><span class="stat-num"><?= stat_value(fmt_energy($monitor['week'])) ?></span><span class="stat-label">Last 7 days</span></a>
</div>
</div>
<?php endif; ?>

<?php if ($flags): ?>
<section class="card mt dash-notify dash-flags notify-card" id="project-flags">
	<div class="card-head card-head-plain">
		<h2>Project flags <span class="muted small">(<?= count($flags) ?> project<?= count($flags) === 1 ? '' : 's' ?>)</span></h2>
		<span class="dash-flag-links small"><a href="/projects?phase=notify">Notify</a> <a href="/projects?phase=overdue">Overdue</a></span>
	</div>
	<?php foreach ($flags as $g): ?>
		<div class="notify-proj">
			<div class="flag-proj-head">
				<a href="/projects/<?= (int) $g['pid'] ?>"><strong><?= e($g['number']) ?></strong> <?= e($g['name']) ?></a>
				<?php if ($g['notices']): ?><a href="/projects/<?= (int) $g['pid'] ?>#customer-updates" class="chip chip-red">Notify customer (<?= count($g['notices']) ?>)</a><?php endif; ?>
				<?php if ($g['todos']): ?><a href="/projects/<?= (int) $g['pid'] ?>#overdue" class="chip chip-red">Overdue task (<?= count($g['todos']) ?>)</a><?php endif; ?>
				<?php if ($g['missed']): ?><a href="/projects/<?= (int) $g['pid'] ?>#overdue" class="chip <?= $g['late'] ? 'chip-red' : 'chip-orange' ?>">Missed target (<?= count($g['missed']) ?>)</a><?php endif; ?>
			</div>
			<ul class="notify-list">
				<?php foreach ($g['notices'] as $n): ?>
					<li class="<?= $n['mine'] ? 'is-mine' : '' ?>"><span class="overdue-item"><span class="flag-kind">Notify</span><a href="/projects/<?= (int) $g['pid'] ?>#customer-updates" class="notify-text"><?= e($n['text']) ?></a></span><?php if ($n['owner'] !== ''): ?><span class="notify-owner" title="Assigned to <?= e($n['owner_name']) ?>"><?= e($n['owner']) ?></span><?php endif; ?></li>
				<?php endforeach; ?>
				<?php foreach (['todos' => 'Task', 'missed' => 'Target'] as $kind => $label): ?>
					<?php foreach ($g[$kind] as $o): ?>
						<li class="<?= $o['mine'] ? 'is-mine' : '' ?>"><span class="overdue-item"><span class="flag-kind"><?= $label ?></span><a href="<?= e($o['href']) ?>" class="notify-text"><?= e($o['text']) ?></a><span class="overdue-when<?= $o['late'] ? ' is-late' : '' ?>"><?= e($o['when']) ?></span></span><?php if ($o['owner'] !== ''): ?><span class="notify-owner" title="Assigned to <?= e($o['owner_name']) ?>"><?= e($o['owner']) ?></span><?php endif; ?></li>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endforeach; ?>
</section>
<?php endif; ?>

<section class="card mt" id="my-tasks">
	<div class="card-head card-head-plain">
		<h2>My tasks <span class="muted small">(<?= count($myTasks) ?>)</span></h2>
		<div class="card-head-actions"><a href="/tasks" class="small">All tasks</a><a href="/tasks/new?back=/" class="btn btn-secondary btn-small">Assign a task</a></div>
	</div>
	<?php if (!$myTasks): ?>
		<p class="muted small">Nothing on your list.</p>
	<?php else: ?>
		<?= App\View::partial('tasks/_list', ['rows' => $myTasks, 'back' => '/#my-tasks', 'showAssignee' => false]) ?>
	<?php endif; ?>
</section>

<section class="card mt" id="latest-activity">
	<h2>Latest activity</h2>
	<?= App\View::partial('partials/activity', ['entries' => $recent, 'showProject' => true]) ?>
</section>
