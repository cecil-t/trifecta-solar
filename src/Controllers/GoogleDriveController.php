<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Activity;
use App\Db;
use App\DriveFiles;
use App\GoogleDrive;
use App\Presales;
use App\View;

/**
 * About > Google Drive (admins): the service account connection, the three folders the app files
 * into, and auto archive. Check makes read-only calls; Preview archive moves nothing.
 */
final class GoogleDriveController
{
	public function show(): void
	{
		$result = $_SESSION['drive_result'] ?? null;
		unset($_SESSION['drive_result']);
		$folders = [];
		foreach (DriveFiles::SETTINGS as $k => $label) {
			$id = DriveFiles::setting($k);
			$folders[$k] = ['label' => $label, 'id' => $id, 'url' => $id !== '' ? GoogleDrive::folderUrl($id) : ''];
		}
		View::render('admin/google_drive', [
			'title' => 'Google Drive',
			'configured' => GoogleDrive::configured(),
			'keyProblem' => GoogleDrive::keyProblem(),
			'email' => GoogleDrive::accountEmail(),
			'folders' => $folders,
			'auto' => DriveFiles::autoArchive(),
			'result' => $result,
			'activity' => Activity::feed('drive_settings', 1),
		]);
	}

	public function save(): void
	{
		$changes = [];
		$values = [];
		foreach (DriveFiles::SETTINGS as $k => $label) {
			$raw = trim((string) ($_POST[$k] ?? ''));
			$id = $raw === '' ? '' : GoogleDrive::folderId($raw);
			if ($id === null) {
				flash('error', 'Paste a Google Drive folder link for ' . lcfirst(strtok($label, '(')) . '.');
				redirect('/admin/google-drive');
			}
			$values[$k] = $id;
		}
		$values[DriveFiles::AUTO_ARCHIVE] = !empty($_POST['auto_archive']) ? '1' : '0';
		if ($values[DriveFiles::AUTO_ARCHIVE] === '1' && in_array('', [$values['drive_service_archive'], $values['drive_project_archive']], true)) {
			flash('error', 'Set both archive folders before turning on auto archive.');
			redirect('/admin/google-drive');
		}
		foreach ($values as $k => $v) {
			$before = DriveFiles::setting($k);
			if ($before === $v) {
				continue;
			}
			Db::run('INSERT OR REPLACE INTO presales_settings (key, value, updated_at) VALUES (?, ?, ?)', [$k, $v, now_utc()]);
			$changes[] = $k === DriveFiles::AUTO_ARCHIVE
				? 'Auto archive ' . ($v === '1' ? 'on' : 'off')
				: trim((string) strtok(DriveFiles::SETTINGS[$k], '(')) . ($v === '' ? ' cleared' : ' set');
		}
		Presales::forgetSettings();
		if ($changes) {
			Activity::event('drive_settings', 1, implode('; ', $changes));
		}
		flash('success', 'Saved.');
		redirect('/admin/google-drive');
	}

	/** Read-only: sign in, then open each folder that is set. */
	public function check(): void
	{
		$out = ['kind' => 'check', 'folders' => []];
		foreach (DriveFiles::SETTINGS as $k => $label) {
			$id = DriveFiles::setting($k);
			if ($id === '') {
				continue;
			}
			$r = GoogleDrive::get($id);
			$out['folders'][] = [
				'label' => trim((string) strtok($label, '(')),
				'ok' => $r['ok'] && ($r['file']['mimeType'] ?? '') === GoogleDrive::FOLDER && empty($r['file']['trashed']),
				'name' => (string) ($r['file']['name'] ?? ''),
				'drive' => (string) ($r['file']['driveId'] ?? ''),
				'error' => $r['ok'] ? ((($r['file']['mimeType'] ?? '') === GoogleDrive::FOLDER) ? null : 'This is not a folder.') : $r['error'],
			];
		}
		$drives = array_unique(array_filter(array_column($out['folders'], 'drive')));
		$out['one_drive'] = count($drives) <= 1;
		if (!$out['folders']) {
			$out['error'] = GoogleDrive::configured() ? 'Set the folders below first.' : 'GOOGLE_DRIVE_KEY is not in the server .env file.';
		}
		$_SESSION['drive_result'] = $out;
		redirect('/admin/google-drive');
	}

	/** Preview (dry run) or run the archive sweep: closed tickets and completed projects. */
	public function archive(): void
	{
		set_time_limit(600);
		$dry = ($_POST['mode'] ?? '') !== 'run';
		$lines = GoogleDrive::configured() ? DriveFiles::sweep($dry) : ['GOOGLE_DRIVE_KEY is not in the server .env file.'];
		$_SESSION['drive_result'] = ['kind' => 'archive', 'dry' => $dry, 'lines' => $lines];
		redirect('/admin/google-drive');
	}
}
