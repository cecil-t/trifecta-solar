<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Db;
use App\ProjectDocs;
use App\Projects;

/**
 * Upload file on a project page: drive-upload.js sends each file on its own under one batch key,
 * then asks for the batch to be read. Each batch is one review card: Apply files every file and
 * makes the checked changes, Discard leaves the files in the project folder.
 */
final class ProjectDocsController
{
	/** JSON: one file of a batch into the project's Drive folder, saved unread. */
	public function upload(int $id): void
	{
		header('Content-Type: application/json');
		if (!Projects::find($id)) {
			http_response_code(404);
			echo json_encode(['ok' => false, 'error' => 'No such project.']);
			return;
		}
		if (!ProjectDocs::ready()) {
			echo json_encode(['ok' => false, 'error' => 'Google Drive or Claude is not connected yet.']);
			return;
		}
		if (empty($_FILES['file'])) {
			echo json_encode(['ok' => false, 'error' => 'The file did not arrive (the most this server takes is 20 MB a file).']);
			return;
		}
		set_time_limit(300);
		$note = trim((string) ($_POST['note'] ?? ''));
		echo json_encode(ProjectDocs::stage($id, $_FILES['file'], mb_substr($note, 0, 500), (string) ($_POST['batch'] ?? '')));
	}

	/** Read a batch: JSON for the page's script, or a redirect for the card's Read button. */
	public function read(int $id, int $batchId): void
	{
		$ok = (bool) Db::value('SELECT 1 FROM project_upload_batches WHERE id = ? AND project_id = ?', [$batchId, $id]);
		$r = $ok ? ProjectDocs::readBatch($batchId) : ['ok' => false, 'error' => 'That upload is not on this project.'];
		if (($_POST['json'] ?? '') === '1') {
			header('Content-Type: application/json');
			echo json_encode($r);
			return;
		}
		flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Read.' : (string) $r['error']);
		redirect('/projects/' . $id . '#uploads');
	}

	/**
	 * A review card's preview image, from Google Drive through the server (nothing kept here). A
	 * plain placeholder while Drive has none yet.
	 */
	public function thumb(int $id, int $uploadId): void
	{
		$fileId = (string) Db::value('SELECT drive_file_id FROM project_uploads WHERE id = ? AND project_id = ?', [$uploadId, $id]);
		$r = $fileId !== '' && \App\GoogleDrive::configured() ? \App\GoogleDrive::thumbnail($fileId) : ['ok' => false];
		header('X-Content-Type-Options: nosniff');
		if ($r['ok'] && in_array($r['type'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
			header('Content-Type: ' . $r['type']);
			header('Cache-Control: private, max-age=600');
			echo $r['bytes'];
			return;
		}
		header('Content-Type: image/svg+xml');
		header('Cache-Control: no-store');
		echo '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="150" viewBox="0 0 120 150"><rect x="1" y="1" width="118" height="148" rx="8" fill="#f4f6f4" stroke="#d4dbd6"/><path d="M38 30h32l14 14v66H38z" fill="#fff" stroke="#9fb0a7" stroke-width="3"/><path d="M70 30v14h14" fill="none" stroke="#9fb0a7" stroke-width="3"/><text x="60" y="134" font-family="sans-serif" font-size="11" fill="#6b7a72" text-anchor="middle">No preview yet</text></svg>';
	}

	/** Apply or Discard one review card (a batch). */
	public function resolve(int $id, int $batchId): void
	{
		if (!Db::value('SELECT 1 FROM project_upload_batches WHERE id = ? AND project_id = ?', [$batchId, $id])) {
			flash('error', 'That upload is not on this project.');
			redirect('/projects/' . $id);
		}
		set_time_limit(180);
		if (($_POST['action'] ?? '') === 'discard') {
			if (ProjectDocs::discard($batchId)) {
				flash('success', 'Discarded.');
			}
			redirect('/projects/' . $id . '#uploads');
		}
		$r = ProjectDocs::apply($batchId, $_POST);
		flash($r['ok'] ? 'success' : 'error', $r['ok'] ? (string) $r['message'] : (string) $r['error']);
		redirect('/projects/' . $id . '#uploads');
	}
}
