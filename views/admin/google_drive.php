<?php
use App\Csrf;

/**
 * @var bool    $configured GOOGLE_DRIVE_KEY is in .env and reads as a service account key
 * @var ?string $keyProblem
 * @var string  $email      the service account's address
 * @var array   $folders    setting key => [label, id, url]
 * @var bool    $auto       auto archive is on
 * @var ?array  $result     the last check or archive run
 * @var array   $activity
 */
$chip = static fn (bool $ok, string $yes = 'Connected', string $no = 'Not connected'): string => '<span class="chip ' . ($ok ? 'chip-green' : 'chip-orange') . '">' . e($ok ? $yes : $no) . '</span>';
?>
<div class="page-head">
	<div>
		<a href="/about#services" class="back">&larr; About</a>
		<h1>Google Drive<?= help_link('google-drive') ?></h1>
		<p class="muted">Google Drive is where the files live. The app makes service ticket folders, adds photos and PDFs from a ticket, and moves the folders of closed tickets and completed projects into their archive.</p>
	</div>
</div>

<?php if ($result): ?>
	<section class="card mb">
		<?php if ($result['kind'] === 'check'): ?>
			<h2>Connection check</h2>
			<?php if (!empty($result['error'])): ?>
				<p class="text-orange"><?= e($result['error']) ?></p>
			<?php else: ?>
				<ul class="plain">
					<?php foreach ($result['folders'] as $f): ?>
						<li><?= $f['ok'] ? '<span class="chip chip-green">OK</span>' : '<span class="chip chip-orange">Problem</span>' ?> <?= e($f['label']) ?>: <?= $f['ok'] ? '<strong>' . e($f['name']) . '</strong>' : e((string) $f['error']) ?></li>
					<?php endforeach; ?>
				</ul>
				<?php if (!$result['one_drive']): ?><p class="text-orange">These folders are in different shared drives. Folders are only moved within one shared drive.</p><?php endif; ?>
			<?php endif; ?>
		<?php else: ?>
			<h2><?= $result['dry'] ? 'Archive preview (nothing moved)' : 'Archive run' ?></h2>
			<ul class="plain small">
				<?php foreach ($result['lines'] as $l): ?><li><?= e($l) ?></li><?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</section>
<?php endif; ?>

<div class="grid-2">
	<section class="card">
		<h2>Connection <?= $chip($configured) ?></h2>
		<?php if ($keyProblem): ?><p class="text-orange"><?= e($keyProblem) ?></p><?php endif; ?>
		<dl class="kv">
			<dt>Signs in as</dt><dd><?= $email !== '' ? e($email) : '<span class="muted">Not set</span>' ?></dd>
			<dt>Connection</dt><dd>Drive API v3, from the server only, on shared drives</dd>
			<dt>Files</dt><dd>Never kept on this server; each upload goes straight to Drive</dd>
		</dl>
		<p class="hint mt-xs">The app signs in as a Google Cloud service account. Its key goes in the server's .env file as GOOGLE_DRIVE_KEY (the JSON key file, base64 encoded on one line). Add the address above to the shared drive as a Content manager.</p>
		<form method="post" action="/admin/google-drive/check" data-busy="Checking..." class="drive-check">
			<?= Csrf::field() ?>
			<button class="btn btn-secondary btn-small" <?= $configured ? '' : 'disabled' ?>>Check the connection</button>
		</form>
		<p class="hint">Signs in and opens each folder below. Changes nothing.</p>
	</section>

	<section class="card">
		<h2>Folders</h2>
		<form method="post" action="/admin/google-drive" class="drive-form">
			<?= Csrf::field() ?>
			<?php foreach ($folders as $k => $f): ?>
				<label><?= e($f['label']) ?>
					<input type="text" inputmode="url" name="<?= e($k) ?>" value="<?= e($f['url']) ?>" placeholder="https://drive.google.com/drive/folders/...">
				</label>
			<?php endforeach; ?>
			<label class="check"><input type="checkbox" name="auto_archive" value="1" <?= $auto ? 'checked' : '' ?>> Auto archive</label>
			<p class="hint">When a ticket closes, its folder moves into the service archive under a folder for the year in its number (S26031 goes in 2026). Completed projects move into the project archive the same way, when the scheduled archive runs. Folders that are already there stay put.</p>
			<button class="btn btn-primary btn-small">Save</button>
		</form>
	</section>
</div>

<section class="card mt">
	<h2>Archive now</h2>
	<p>Moves every closed ticket's and completed project's folder that isn't in its archive yet. Legacy records are left alone. Preview first: it lists what would move and moves nothing.</p>
	<div class="btn-row">
		<form method="post" action="/admin/google-drive/archive" data-busy="Checking...">
			<?= Csrf::field() ?>
			<input type="hidden" name="mode" value="preview">
			<button class="btn btn-secondary btn-small" <?= $configured ? '' : 'disabled' ?>>Preview</button>
		</form>
		<form method="post" action="/admin/google-drive/archive" data-busy="Moving..." data-confirm="Move these folders in Google Drive now?">
			<?= Csrf::field() ?>
			<input type="hidden" name="mode" value="run">
			<button class="btn btn-secondary btn-small" <?= $configured ? '' : 'disabled' ?>>Move them</button>
		</form>
	</div>
</section>

<?php if ($activity): ?>
	<section class="card mt">
		<h2>Log</h2>
		<ul class="log-list small">
			<?php foreach ($activity as $a): ?>
				<li><span class="muted"><?= e(fmt_dt($a['created_at'])) ?></span> <?= e((string) ($a['user_name'] ?? 'System')) ?>: <?= e((string) $a['body']) ?></li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>
