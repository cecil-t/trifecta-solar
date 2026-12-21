<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\DriveFiles;
use App\Service;

/**
 * A ticket's Google Drive folder: make it on request, and photos and PDFs added from the ticket
 * page (one file a request, sent by service-files.js, so a slow phone connection or a big batch
 * doesn't hit the size limit). Files go straight to Drive.
 */
final class ServiceFilesController
{
	/** The Make Drive folder button. */
	public function folder(int $id): void
	{
		$this->ticket($id);
		$r = DriveFiles::ticketFolder($id, true);
		if (!$r['ok']) {
			flash('error', $r['error']);
		} else {
			flash('success', $r['created'] === false && isset($r['name']) ? 'Linked the Drive folder ' . $r['name'] . '.' : 'Made the Drive folder ' . ($r['name'] ?? '') . '.');
		}
		redirect('/service/' . $id . '#files');
	}

	/** JSON: one photo or PDF into the ticket's folder. */
	public function upload(int $id): void
	{
		header('Content-Type: application/json');
		if (!Service::find($id)) {
			http_response_code(404);
			echo json_encode(['ok' => false, 'error' => 'No such ticket.']);
			return;
		}
		if (!DriveFiles::uploadsReady()) {
			echo json_encode(['ok' => false, 'error' => 'Google Drive is not connected yet.']);
			return;
		}
		if (empty($_FILES['file'])) {
			// PHP drops the whole request body when it is over post_max_size
			echo json_encode(['ok' => false, 'error' => 'The file did not arrive (the most this server takes is 20 MB a file).']);
			return;
		}
		set_time_limit(240);
		$who = (string) (Auth::user()['name'] ?? '');
		echo json_encode(DriveFiles::upload($id, $_FILES['file'], $who, date('Y-m-d')));
	}

	/** JSON: a batch finished; one line in the ticket log. */
	public function done(int $id): void
	{
		header('Content-Type: application/json');
		$this->ticket($id);
		$photos = max(0, min(500, (int) ($_POST['photos'] ?? 0)));
		$files = max(0, min(500, (int) ($_POST['files'] ?? 0)));
		DriveFiles::logBatch($id, $photos, $files);
		echo json_encode(['ok' => true]);
	}

	private function ticket(int $id): array
	{
		$t = Service::find($id);
		if (!$t) {
			http_response_code(404);
			redirect('/service');
		}
		return $t;
	}
}
