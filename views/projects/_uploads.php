<?php
use App\Csrf;
use App\GoogleDrive;
use App\ProjectDocs;

/**
 * Upload file and its review cards on the project page.
 * @var array $p        the project
 * @var array $uploads  ProjectDocs::pending
 */
$pid = (int) $p['id'];
$ready = ProjectDocs::ready();
$hasFolder = GoogleDrive::folderId((string) $p['drive_url']) !== null;
$folderLabel = static function (string $type): string {
	$key = ProjectDocs::TYPES[$type][1];
	return match ($key) {
		'root' => 'project folder',
		'photos' => 'Pictures, WIP Photos or Completion Photos',
		default => ProjectDocs::FOLDERS[$key],
	};
};
$typeLabel = static fn (string $type): string => explode(':', ProjectDocs::TYPES[$type][0])[0];
$refLabels = $uploads ? array_column(ProjectDocs::steps($pid), 'ref_label', 'id') : [];
?>
<?php if ($ready || $uploads || App\Auth::isAdmin()): ?>
<section class="card uploads-card" id="uploads"<?= $ready && $hasFolder ? ' data-files-upload data-url="/projects/' . $pid . '/uploads" data-csrf="' . e(Csrf::token()) . '" data-reload="#uploads"' : '' ?>>
	<div class="task-strip-head">
		<h2>Upload file</h2>
		<?php if ($uploads): ?><span class="chip chip-orange"><?= count($uploads) ?> to review</span><?php endif; ?>
	</div>
	<?php if (!$ready): ?>
		<p class="muted small">Uploading here needs Google Drive and Claude connected (<a href="/admin/google-drive">About &gt; Google Drive</a>, <a href="/admin/ai-website">Website and AI</a>). Only admins see this note.</p>
	<?php elseif (!$hasFolder): ?>
		<p class="muted small">Add this project's Google Drive folder link on the <a href="/projects/<?= $pid ?>/edit">Edit</a> page to upload files here.</p>
	<?php else: ?>
		<label class="btn btn-secondary files-pick">Choose files
			<input type="file" class="visually-hidden" multiple accept="application/pdf,.pdf,image/*,.heic,.heif,.eml,message/rfc822" data-files-input>
		</label>
		<ul class="plain small files-staged" data-files-staged hidden></ul>
		<div class="upload-row" data-files-stage-row hidden>
			<label class="upload-note"><span>Note for Claude <span class="muted">(optional)</span></span>
				<input type="text" maxlength="500" data-files-note placeholder="e.g. Revised planset, or the customer's signed copy">
			</label>
			<button type="button" class="btn btn-primary" data-files-send>Upload and read</button>
		</div>
		<ul class="plain small files-list" data-files-list aria-live="polite"></ul>
		<p class="hint">PDFs, photos, or emails saved from Gmail (More, then Download message). Choose one or more, add a note if it helps, then Upload and read. Each goes into the project's Drive folder and Claude reads it; nothing else changes until you Apply below.</p>
	<?php endif; ?>

	<?php foreach ($uploads as $u): $s = $u['s']; $type = $s['type'] ?? 'other'; ?>
		<form method="post" action="/projects/<?= $pid ?>/uploads/<?= (int) $u['id'] ?>" class="upload-review" data-busy="Applying..." id="upload-<?= (int) $u['id'] ?>">
			<?= Csrf::field() ?>
			<?php if ($u['drive_file_id']): ?>
				<a href="<?= e(GoogleDrive::fileUrl((string) $u['drive_file_id'])) ?>" target="_blank" rel="noopener" class="upload-thumb" title="Open in Google Drive"><img src="/projects/<?= $pid ?>/uploads/<?= (int) $u['id'] ?>/thumb" alt="Preview of <?= e($u['file_name']) ?>" loading="lazy"></a>
			<?php endif; ?>
			<div class="upload-review-main">
			<div class="upload-review-head">
				<?php if ($u['drive_file_id']): ?>
					<a href="<?= e(GoogleDrive::fileUrl((string) $u['drive_file_id'])) ?>" target="_blank" rel="noopener" class="upload-file"><?= e($u['file_name']) ?> &#8599;</a>
				<?php else: ?>
					<strong><?= e($u['file_name']) ?></strong>
				<?php endif; ?>
				<?php if ($u['source'] !== 'upload'): ?><span class="chip"><?= $u['source'] === 'email' ? 'Email' : 'Attachment' ?></span><?php endif; ?>
				<span class="muted small"><?= e((string) ($u['user_name'] ?? '')) ?> &middot; <?= e(fmt_dt($u['created_at'])) ?></span>
			</div>
			<?php if ($u['dup']): ?>
				<p class="upload-dup"><strong>This <em>exact</em> file is already in <?= e((string) $u['dup']['where']) ?></strong> as <?= e((string) $u['dup']['name']) ?>, so it was not saved again. Apply makes the changes below and leaves that file where it is.</p>
			<?php endif; ?>
			<?php if ($u['error']): ?><p class="text-orange small"><?= e(rtrim((string) $u['error'], '.')) ?>. Pick what it is and Apply to file it.</p><?php endif; ?>
			<?php if ($s && $s['title'] !== ''): ?><p class="upload-title"><?= e($s['title']) ?><?= $s['document_date'] ? ' <span class="muted">(' . e(fmt_date($s['document_date'])) . ')</span>' : '' ?></p><?php endif; ?>
			<?php if ($s && $s['about'] !== 'yes'): ?>
				<div class="upload-warn">
					<p><strong><?= $s['about'] === 'no' ? 'This may not be this project.' : 'Check this is the right project.' ?></strong> <?= e($s['mismatch']) ?></p>
					<?php if (($s['names_seen'] ?? '') !== '' || ($s['address_seen'] ?? '') !== ''): ?>
						<p class="small">The document shows: <?= e(implode('; ', array_filter([$s['names_seen'] ?? '', $s['address_seen'] ?? '']))) ?></p>
					<?php endif; ?>
					<?php foreach ((array) ($s['others'] ?? []) as $o): ?>
						<p class="small">This looks like <a href="/projects/<?= (int) $o['id'] ?>"><?= e(trim($o['number'] . ' ' . $o['name'] . ($o['street'] !== '' ? ' - ' . $o['street'] : ''))) ?></a> (<?= e($o['why']) ?>).</p>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<label class="upload-type">What it is
				<select name="type">
					<?php foreach (ProjectDocs::TYPES as $k => [$label]): ?>
						<option value="<?= e($k) ?>"<?= $k === $type ? ' selected' : '' ?>><?= e($typeLabel($k)) ?> (to <?= e($folderLabel($k)) ?>)</option>
					<?php endforeach; ?>
				</select>
			</label>

			<?php if ($s): ?>
				<?php foreach ($s['supersedes'] as $fid => $fname): ?>
					<label class="boxwrap upload-change"><input type="checkbox" name="supersede[]" value="<?= e((string) $fid) ?>" checked> Move the older <strong><?= e($fname) ?></strong> into Plan Set / Old</label>
				<?php endforeach; ?>
				<?php foreach (['needed' => ['Needed?', 'yesno'], 'done' => ['Mark done', 'date'], 'ordered' => ['Ordered', 'date'], 'targets' => ['Target date', 'date'], 'references' => ['Set', 'text'], 'notes' => ['Note', 'note']] as $group => [$verb, $input]): ?>
					<?php foreach ((array) ($s[$group] ?? []) as $c): $tid = (int) $c['task_id']; $adds = $input === 'note' && $c['now'] !== null; ?>
						<div class="upload-change">
							<label class="boxwrap"><input type="checkbox" name="<?= $group ?>[<?= $tid ?>][on]" value="1"<?= $c['now'] === null || $adds ? ' checked' : '' ?>> <?php if ($input === 'yesno'): ?><strong><?= e($c['label']) ?></strong> needed?<?php else: ?><?= e($verb) ?>: <strong><?= e($c['label']) ?></strong><?php endif; ?><?= $group === 'references' ? ' ' . e((string) ($refLabels[$tid] ?? '')) : '' ?></label>
							<?php if ($input === 'yesno'): ?>
								<select name="<?= $group ?>[<?= $tid ?>][value]" aria-label="<?= e($verb . ' ' . $c['label']) ?>">
									<option value="1"<?= $c['value'] === '1' ? ' selected' : '' ?>>Yes</option>
									<option value="0"<?= $c['value'] === '0' ? ' selected' : '' ?>>No</option>
								</select>
							<?php elseif ($input === 'date'): ?>
								<input type="date" name="<?= $group ?>[<?= $tid ?>][value]" value="<?= e($c['value']) ?>" aria-label="<?= e($verb . ': ' . $c['label']) ?>">
							<?php else: ?>
								<input type="text" name="<?= $group ?>[<?= $tid ?>][value]" value="<?= e($c['value']) ?>" maxlength="<?= $input === 'note' ? 160 : 100 ?>"<?= $input === 'note' ? ' class="upload-note-input"' : '' ?> aria-label="<?= e($verb . ': ' . $c['label']) ?>">
							<?php endif; ?>
							<?php if ($adds): ?><span class="chip">Adds to: <?= e($c['now']) ?></span>
							<?php elseif ($c['now'] !== null): ?><span class="chip chip-orange">Replaces <?= e(match ($input) { 'date' => fmt_date($c['now']), 'yesno' => ((string) $c['now'] === '1' ? 'Yes' : 'No'), default => $c['now'] }) ?></span><?php endif; ?>
							<?php if ($c['why'] !== ''): ?><span class="muted small upload-why"><?= e($c['why']) ?></span><?php endif; ?>
						</div>
					<?php endforeach; ?>
				<?php endforeach; ?>
				<?php if ($s['customer_action'] !== ''): ?><p class="upload-customer"><strong>Customer:</strong> <?= e($s['customer_action']) ?></p><?php endif; ?>
			<?php endif; ?>

			<label class="upload-comment">Comment for the project log<?= !empty($s['as_sent']) ? ' <span class="muted">(the email as sent, compressed)</span>' : '' ?>
				<textarea name="comment" rows="<?= !empty($s['as_sent']) ? 5 : 3 ?>" data-autogrow><?= e(trim(($s['comment'] ?? '') . (($s['customer_action'] ?? '') !== '' ? "\nCustomer to do: " . $s['customer_action'] : ''))) ?></textarea>
			</label>
			<div class="btn-row">
				<button class="btn btn-primary btn-small" name="action" value="apply">Apply</button>
				<button class="btn btn-ghost btn-small" name="action" value="discard" data-confirm="Discard this review? The file stays in the project folder, unfiled, and nothing else changes.">Discard</button>
			</div>
			</div>
		</form>
	<?php endforeach; ?>
</section>
<?php endif; ?>
