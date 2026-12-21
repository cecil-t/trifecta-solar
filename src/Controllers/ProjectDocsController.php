<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Db;
use App\ProjectDocs;
use App\Projects;

/**
 * Upload file on a project page (one file a request, sent by service-files.js) and its review
 * cards: Apply files it and makes the checked changes, Discard leaves it in the project folder.
 */
final class ProjectDocsController
{
	/** JSON: one file into the project's Drive folder, read by Claude, saved for review. */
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
		echo json_encode(ProjectDocs::upload($id, $_FILES['file'], mb_substr($note, 0, 500)));
	}

	/** Apply or Discard one review card. */
	public function resolve(int $id, int $uploadId): void
	{
		if (!Db::value('SELECT 1 FROM project_uploads WHERE id = ? AND project_id = ?', [$uploadId, $id])) {
			flash('error', 'That upload is not on this project.');
			redirect('/projects/' . $id);
		}
		set_time_limit(120);
		if (($_POST['action'] ?? '') === 'discard') {
			if (ProjectDocs::discard($uploadId)) {
				flash('success', 'Discarded. The file stays in the project folder.');
			}
			redirect('/projects/' . $id . '#uploads');
		}
		$r = ProjectDocs::apply($uploadId, $_POST);
		flash($r['ok'] ? 'success' : 'error', $r['ok'] ? (string) $r['message'] : (string) $r['error']);
		redirect('/projects/' . $id . '#uploads');
	}
}
