<?php
use App\Csrf;
use App\GoogleDrive;
use App\ProjectDocs;

/**
 * Upload file and its review cards on the project page.
 * @var array $p        the project
 * @var array $uploads  ProjectDocs::pending: review cards (batches of files uploaded together)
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
		<p class="hint">PDFs, photos, or emails saved from Gmail (More, then Download message). Choose one or more, add a note if it helps, then Upload and read. They go into the project's Drive folder and Claude reads them together as one update; nothing else changes until you Apply below.</p>
	<?php endif; ?>

	<?php foreach ($uploads as $b): $c = $b['changes']; $bid = (int) $b['id']; $action = '/projects/' . $pid . '/upload-batches/' . $bid; ?>
		<form method="post" action="<?= $action ?>" class="upload-review" data-busy="Working..." id="upload-<?= $bid ?>">
			<?= Csrf::field() ?>
			<div class="upload-review-main">
				<div class="upload-review-head">
					<strong><?= count($b['files']) === 1 ? '1 file' : count($b['files']) . ' files, one update' ?></strong>
					<span class="muted small"><?= e((string) ($b['user_name'] ?? '')) ?> &middot; <?= e(fmt_dt($b['created_at'])) ?></span>
				</div>
				<?php if (($b['note'] ?? '') !== ''): ?><p class="small muted upload-batch-note">Note: <?= e((string) $b['note']) ?></p><?php endif; ?>
				<?php if ($b['status'] === 'staged'): ?>
					<p class="text-orange small">Not read yet (the upload may have stopped before reading).</p>
				<?php elseif ($b['error']): ?>
					<p class="text-orange small"><?= e(rtrim((string) $b['error'], '.')) ?>. Read again, or pick what each file is and Apply to file them.</p>
				<?php endif; ?>

				<?php foreach ($b['files'] as $u): $s = $u['s']; $type = $s['type'] ?? 'other'; $uid = (int) $u['id']; ?>
					<div class="upload-file-row">
						<?php if ($u['drive_file_id']): ?>
							<a href="<?= e(GoogleDrive::fileUrl((string) $u['drive_file_id'])) ?>" target="_blank" rel="noopener" class="upload-thumb" title="Open in Google Drive"><img src="/projects/<?= $pid ?>/uploads/<?= $uid ?>/thumb" alt="Preview of <?= e($u['file_name']) ?>" loading="lazy"></a>
						<?php endif; ?>
						<div class="upload-file-main">
							<div class="upload-review-head">
								<?php if ($u['drive_file_id']): ?>
									<a href="<?= e(GoogleDrive::fileUrl((string) $u['drive_file_id'])) ?>" target="_blank" rel="noopener" class="upload-file"><?= e($u['file_name']) ?> &#8599;</a>
								<?php else: ?>
									<strong><?= e($u['file_name']) ?></strong>
								<?php endif; ?>
								<?php if ($u['source'] !== 'upload'): ?><span class="chip"><?= $u['source'] === 'email' ? 'Email' : 'Attachment' ?></span><?php endif; ?>
							</div>
							<?php if ($s && $s['title'] !== ''): ?><p class="upload-title"><?= e($s['title']) ?><?= $s['document_date'] ? ' <span class="muted">(' . e(fmt_date($s['document_date'])) . ')</span>' : '' ?></p><?php endif; ?>
							<?php if ($u['dup']): $loose = ($u['dup']['where'] ?? '') === 'the project folder'; ?>
								<p class="upload-dup"><strong>This <em>exact</em> file is already in <?= e((string) $u['dup']['where']) ?></strong> as <?= e((string) $u['dup']['name']) ?>, so it was not saved again. <?= $loose ? 'Apply moves it into the folder for what it is.' : 'It stays where it is.' ?></p>
							<?php endif; ?>
							<?php if ($u['error']): ?><p class="text-orange small"><?= e(rtrim((string) $u['error'], '.')) ?>.</p><?php endif; ?>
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
							<?php if (!$u['dup'] || $loose): ?>
								<label class="upload-type">What it is
									<select name="type[<?= $uid ?>]">
										<?php foreach (ProjectDocs::TYPES as $k => [$label]): ?>
											<option value="<?= e($k) ?>"<?= $k === $type ? ' selected' : '' ?>><?= e($typeLabel($k)) ?> (to <?= e($folderLabel($k)) ?>)</option>
										<?php endforeach; ?>
									</select>
								</label>
							<?php endif; ?>
							<?php foreach ((array) ($s['supersedes'] ?? []) as $fid => $fname): ?>
								<label class="boxwrap upload-change"><input type="checkbox" name="supersede[]" value="<?= e((string) $fid) ?>" checked> Move the older <strong><?= e($fname) ?></strong> into Plan Set / Old</label>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endforeach; ?>

				<?php if ($c): ?>
					<div class="upload-changes">
					<?php foreach (['needed' => ['Needed?', 'yesno'], 'done' => ['Mark done', 'date'], 'ordered' => ['Ordered', 'date'], 'targets' => ['Target date', 'date'], 'references' => ['Set', 'text'], 'notes' => ['Note', 'note']] as $group => [$verb, $input]): ?>
						<?php foreach ((array) ($c[$group] ?? []) as $ch): $tid = (int) $ch['task_id']; $isNote = $input === 'note' && $ch['now'] !== null; $replaces = $isNote && !empty($ch['replace']); ?>
							<div class="upload-change">
								<label class="boxwrap"><input type="checkbox" name="<?= $group ?>[<?= $tid ?>][on]" value="1"<?= $ch['now'] === null || $isNote ? ' checked' : '' ?>> <?php if ($input === 'yesno'): ?><strong><?= e($ch['label']) ?></strong> needed?<?php else: ?><?= e($verb) ?>: <strong><?= e($ch['label']) ?></strong><?php endif; ?><?= $group === 'references' ? ' ' . e((string) ($refLabels[$tid] ?? '')) : '' ?></label>
								<?php if ($input === 'yesno'): ?>
									<select name="<?= $group ?>[<?= $tid ?>][value]" aria-label="<?= e($verb . ' ' . $ch['label']) ?>">
										<option value="1"<?= $ch['value'] === '1' ? ' selected' : '' ?>>Yes</option>
										<option value="0"<?= $ch['value'] === '0' ? ' selected' : '' ?>>No</option>
									</select>
								<?php elseif ($input === 'date'): ?>
									<input type="date" name="<?= $group ?>[<?= $tid ?>][value]" value="<?= e($ch['value']) ?>" aria-label="<?= e($verb . ': ' . $ch['label']) ?>">
								<?php else: ?>
									<input type="text" name="<?= $group ?>[<?= $tid ?>][value]" value="<?= e($ch['value']) ?>" maxlength="<?= $input === 'note' ? 160 : 100 ?>"<?= $input === 'note' ? ' class="upload-note-input"' : '' ?> aria-label="<?= e($verb . ': ' . $ch['label']) ?>">
								<?php endif; ?>
								<?php if ($replaces): ?><span class="chip chip-orange">Replaces: <?= e($ch['now']) ?></span>
								<?php elseif ($isNote): ?><span class="chip">Adds to: <?= e($ch['now']) ?></span>
								<?php elseif ($ch['now'] !== null): ?><span class="chip chip-orange">Replaces <?= e(match ($input) { 'date' => fmt_date($ch['now']), 'yesno' => ((string) $ch['now'] === '1' ? 'Yes' : 'No'), default => $ch['now'] }) ?></span><?php endif; ?>
								<?php if ($ch['why'] !== ''): ?><span class="muted small upload-why"><?= e($ch['why']) ?></span><?php endif; ?>
							</div>
						<?php endforeach; ?>
					<?php endforeach; ?>
					</div>
					<?php if (($c['customer_action'] ?? '') !== ''): ?><p class="upload-customer"><strong>Customer:</strong> <?= e($c['customer_action']) ?></p><?php endif; ?>
				<?php endif; ?>

				<label class="upload-comment">Comment for the project log<?= !empty($c['as_sent']) ? ' <span class="muted">(the email as sent, compressed)</span>' : '' ?>
					<textarea name="comment" rows="<?= !empty($c['as_sent']) ? 5 : 3 ?>" data-autogrow><?= e(trim(($c['comment'] ?? '') . (($c['customer_action'] ?? '') !== '' ? "\nCustomer to do: " . $c['customer_action'] : ''))) ?></textarea>
				</label>
				<div class="btn-row">
					<button class="btn btn-primary btn-small" name="action" value="apply"<?= $b['status'] === 'staged' ? ' disabled' : '' ?>>Apply</button>
					<?php if ($b['status'] === 'staged' || $b['error']): ?>
						<button class="btn btn-secondary btn-small" formaction="<?= $action ?>/read"><?= $b['status'] === 'staged' ? 'Read now' : 'Read again' ?></button>
					<?php endif; ?>
					<button class="btn btn-ghost btn-small" name="action" value="discard" data-confirm="Discard this review? Files already saved stay in the project folder, unfiled, and nothing else changes.">Discard</button>
				</div>
			</div>
		</form>
	<?php endforeach; ?>
</section>
<?php endif; ?>
