<?php
declare(strict_types=1);

namespace App;

/**
 * The app's filing in Google Drive (the company's file store): service ticket folders made on
 * demand, photos and files uploaded from a ticket, and moving the folders of closed tickets and
 * completed projects into their archive, under a folder for the year in the ticket or project
 * number. The folder IDs are settings on About > Google Drive; Google Drive does the storing.
 */
final class DriveFiles
{
	/** Settings (presales_settings): key => label. Folder settings hold a Drive folder ID. */
	public const SETTINGS = [
		'drive_service_folder' => 'Service folder (new ticket folders go here)',
		'drive_service_archive' => 'Service archive (closed tickets move here)',
		'drive_project_archive' => 'Project archive (completed projects move here)',
	];
	public const AUTO_ARCHIVE = 'drive_auto_archive';

	/** Largest upload, in bytes (the server takes 20 MB a request). */
	public const MAX_BYTES = 20 * 1024 * 1024;

	/** Accepted uploads: sniffed type => [mime, extension, photo?]. */
	private const TYPES = [
		'jpeg' => ['image/jpeg', 'jpg', true],
		'png' => ['image/png', 'png', true],
		'webp' => ['image/webp', 'webp', true],
		'gif' => ['image/gif', 'gif', true],
		'heic' => ['image/jpeg', 'jpg', true], // converted to JPEG on the way
		'pdf' => ['application/pdf', 'pdf', false],
	];

	public static function setting(string $key): string
	{
		return trim(Presales::setting($key));
	}

	public static function autoArchive(): bool
	{
		return self::setting(self::AUTO_ARCHIVE) === '1';
	}

	/** Ready for uploads: connected, with the service folder set. */
	public static function uploadsReady(): bool
	{
		return GoogleDrive::configured() && self::setting('drive_service_folder') !== '';
	}

	/** "S26031 Customer Name - Town": the ticket number, the customer, the town when known. */
	public static function serviceFolderName(array $t): string
	{
		$name = trim((string) $t['ticket_number']);
		$customer = trim((string) ($t['customer_name'] ?? ''));
		if ($customer !== '') {
			$name .= ' ' . $customer;
		}
		$town = trim((string) ($t['site_city'] ?? ''));
		if ($town !== '') {
			$name .= ' - ' . $town;
		}
		return GoogleDrive::cleanName($name);
	}

	/** "Photos 2026-12-20 Pat Example": one folder per day per person who uploads. */
	public static function photoFolderName(string $date, string $who): string
	{
		return GoogleDrive::cleanName('Photos ' . $date . ($who !== '' ? ' ' . $who : ''));
	}

	/**
	 * The ticket's Drive folder. A linked folder is checked; with $create and no link, a folder is
	 * made in the service folder (or one already there with the same name is used), linked on the
	 * ticket and logged.
	 * @return array{ok:bool, id?:?string, url?:string, name?:string, created?:bool, error?:string}
	 */
	public static function ticketFolder(int $ticketId, bool $create): array
	{
		$t = Service::find($ticketId);
		if (!$t) {
			return ['ok' => false, 'error' => 'No such ticket.'];
		}
		if ($t['drive_url']) {
			$id = GoogleDrive::folderId((string) $t['drive_url']);
			if ($id === null) {
				return ['ok' => false, 'error' => 'The ticket\'s Drive link is not a folder link. Fix it on the Edit page, or clear it so a folder can be made.'];
			}
			$got = GoogleDrive::get($id);
			if (!$got['ok']) {
				return ['ok' => false, 'error' => $got['error']];
			}
			if (($got['file']['mimeType'] ?? '') !== GoogleDrive::FOLDER || !empty($got['file']['trashed'])) {
				return ['ok' => false, 'error' => 'The ticket\'s Drive link is not an open folder (it may be a file, or in the trash).'];
			}
			return ['ok' => true, 'id' => $id, 'url' => (string) $t['drive_url'], 'name' => (string) $got['file']['name'], 'created' => false];
		}
		if (!$create) {
			return ['ok' => true, 'id' => null];
		}
		$root = self::setting('drive_service_folder');
		if ($root === '') {
			return ['ok' => false, 'error' => 'The service folder is not set yet (About > Google Drive).'];
		}
		$name = self::serviceFolderName($t);
		$made = GoogleDrive::folder($root, $name);
		if (!$made['ok']) {
			return ['ok' => false, 'error' => $made['error']];
		}
		$id = (string) $made['file']['id'];
		$url = GoogleDrive::folderUrl($id);
		Db::update('service_tickets', $ticketId, ['drive_url' => $url, 'updated_at' => now_utc()]);
		Activity::event('service', $ticketId, ($made['created'] ? 'Created the Google Drive service folder ' : 'Linked the existing Google Drive service folder ') . $name);
		return ['ok' => true, 'id' => $id, 'url' => $url, 'name' => $name, 'created' => (bool) $made['created']];
	}

	/**
	 * One uploaded file ($_FILES entry) into the ticket's folder: photos into the uploader's
	 * Photos folder for the day, PDFs into the ticket folder itself. HEIC photos become JPEG.
	 * Nothing is kept here.
	 * @return array{ok:bool, name?:string, photo?:bool, folder_url?:string, ticket_folder_url?:string, error?:string}
	 */
	public static function upload(int $ticketId, array $file, string $who, string $date): array
	{
		$err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
		if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
			return ['ok' => false, 'error' => 'Too big: the most this server takes is 20 MB a file.'];
		}
		if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
			return ['ok' => false, 'error' => 'The file did not arrive. Try again.'];
		}
		if ((int) $file['size'] > self::MAX_BYTES) {
			return ['ok' => false, 'error' => 'Too big: the most this server takes is 20 MB a file.'];
		}
		$bytes = (string) file_get_contents((string) $file['tmp_name']);
		@unlink((string) $file['tmp_name']);
		$kind = self::sniff($bytes);
		if ($kind === null) {
			return ['ok' => false, 'error' => 'Only photos and PDFs can be added here.'];
		}
		[$mime, $ext, $photo] = self::TYPES[$kind];
		if ($kind === 'heic') {
			$bytes = self::heicToJpeg($bytes);
			if (!str_starts_with($bytes, "\xFF\xD8")) {
				return ['ok' => false, 'error' => $bytes];
			}
		}
		$folder = self::ticketFolder($ticketId, true);
		if (!$folder['ok']) {
			return ['ok' => false, 'error' => $folder['error']];
		}
		$parent = (string) $folder['id'];
		if ($photo) {
			$sub = GoogleDrive::folder($parent, self::photoFolderName($date, $who));
			if (!$sub['ok']) {
				return ['ok' => false, 'error' => $sub['error']];
			}
			$parent = (string) $sub['file']['id'];
		}
		$base = pathinfo((string) ($file['name'] ?? ''), PATHINFO_FILENAME);
		$name = ($base !== '' ? $base : ($photo ? 'Photo ' . date('Y-m-d His') : 'File ' . date('Y-m-d His'))) . '.' . $ext;
		$up = GoogleDrive::upload($parent, $name, $mime, $bytes);
		if (!$up['ok']) {
			return ['ok' => false, 'error' => $up['error']];
		}
		return ['ok' => true, 'name' => (string) $up['file']['name'], 'photo' => $photo, 'folder_url' => GoogleDrive::folderUrl($parent),
			'ticket_folder_url' => (string) $folder['url']];
	}

	/** The ticket log line for a finished batch from the Add photos button. */
	public static function logBatch(int $ticketId, int $photos, int $files): void
	{
		$parts = [];
		if ($photos > 0) {
			$parts[] = $photos . ' photo' . ($photos === 1 ? '' : 's');
		}
		if ($files > 0) {
			$parts[] = $files . ' PDF' . ($files === 1 ? '' : 's');
		}
		if ($parts) {
			Activity::event('service', $ticketId, 'Added ' . implode(' and ', $parts) . ' to the Google Drive service folder');
		}
	}

	private static function sniff(string $bytes): ?string
	{
		return match (true) {
			str_starts_with($bytes, '%PDF-') => 'pdf',
			str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpeg',
			str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'png',
			str_starts_with($bytes, 'GIF8') => 'gif',
			str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'webp',
			substr($bytes, 4, 4) === 'ftyp' && in_array(substr($bytes, 8, 4), ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1'], true) => 'heic',
			default => null,
		};
	}

	/** A full-size JPEG of a HEIC photo, or an error message. */
	public static function heicToJpeg(string $bytes): string
	{
		$py = Pdf::python();
		if (!is_executable($py)) {
			return 'iPhone (HEIC) photos can\'t be converted on this server. Rebuild the Docker image.';
		}
		$r = Process::run([$py, '-I', APP_ROOT . '/bin/image_prep.py', '--full'], $bytes, 60,
			['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8', 'HOME' => sys_get_temp_dir()]);
		if ($r['timed_out'] || $r['code'] !== 0 || !str_starts_with($r['out'], "\xFF\xD8")) {
			return 'This iPhone photo could not be converted to JPEG.';
		}
		return $r['out'];
	}

	/** Archive year from the number (S26031 and 26031 are 2026), else the given date's year. */
	public static function yearFromNumber(string $number, ?string $fallbackDate): ?int
	{
		if (preg_match('/^S?(\d{2})\d{3}/', trim($number), $m)) {
			return 2000 + (int) $m[1];
		}
		return $fallbackDate && preg_match('/^(\d{4})-/', $fallbackDate, $m) ? (int) $m[1] : null;
	}

	/**
	 * Right after a ticket save: a closed ticket's folder goes to the archive when auto archive is
	 * on. Returns a warning for the person when the move failed, else null. Never throws.
	 */
	public static function afterTicketSave(int $ticketId): ?string
	{
		if (!self::autoArchive() || !GoogleDrive::configured()) {
			return null;
		}
		try {
			$t = Service::find($ticketId);
			if (!$t || Service::status($t) !== 'done' || !$t['drive_url']) {
				return null;
			}
			$r = self::archiveTicket($t, false);
			return $r['ok'] ? null : 'The ticket is closed, but its Drive folder was not moved to the archive: ' . $r['error'];
		} catch (\Throwable $e) {
			return 'The ticket is closed, but its Drive folder was not moved to the archive.';
		}
	}

	/** @return array{ok:bool, line?:?string, error?:string} line is null when nothing needed doing */
	public static function archiveTicket(array $t, bool $dry): array
	{
		$year = self::yearFromNumber((string) $t['ticket_number'], (string) $t['opened_on']);
		$r = self::archiveFolder('service', (int) $t['id'], (string) $t['drive_url'], 'drive_service_archive', $year, $dry);
		return self::label($r, (string) $t['ticket_number']);
	}

	/** @return array{ok:bool, line?:?string, error?:string} */
	public static function archiveProject(array $p, ?string $startDate, bool $dry): array
	{
		$year = self::yearFromNumber((string) $p['project_number'], $startDate);
		$r = self::archiveFolder('project', (int) $p['id'], (string) $p['drive_url'], 'drive_project_archive', $year, $dry);
		return self::label($r, (string) $p['project_number'] . ' ' . $p['name']);
	}

	private static function label(array $r, string $who): array
	{
		if (!$r['ok']) {
			return ['ok' => false, 'error' => $who . ': ' . $r['error']];
		}
		return ['ok' => true, 'line' => $r['line'] === null ? null : $who . ': ' . $r['line']];
	}

	/**
	 * Move one folder under archive / year, making the year folder when needed. Skips (with a
	 * reason) a link that isn't a folder, a folder in another shared drive, or the archive or
	 * service folder itself.
	 * @return array{ok:bool, line?:?string, error?:string}
	 */
	private static function archiveFolder(string $type, int $id, string $url, string $archiveKey, ?int $year, bool $dry): array
	{
		$archive = self::setting($archiveKey);
		if ($archive === '') {
			return ['ok' => false, 'error' => 'the archive folder is not set (About > Google Drive).'];
		}
		if ($year === null) {
			return ['ok' => false, 'error' => 'no year in its number or dates, so it was left in place.'];
		}
		$folderId = GoogleDrive::folderId($url);
		if ($folderId === null) {
			return ['ok' => false, 'error' => 'its Drive link is not a folder link, so it was left in place.'];
		}
		if (in_array($folderId, array_map([self::class, 'setting'], array_keys(self::SETTINGS)), true)) {
			return ['ok' => false, 'error' => 'its Drive link is one of the main folders on About > Google Drive, so it was left in place.'];
		}
		$got = GoogleDrive::get($folderId);
		if (!$got['ok']) {
			return ['ok' => false, 'error' => $got['error']];
		}
		$f = $got['file'];
		if (($f['mimeType'] ?? '') !== GoogleDrive::FOLDER || !empty($f['trashed'])) {
			return ['ok' => false, 'error' => 'its Drive link is not an open folder, so it was left in place.'];
		}
		$arch = GoogleDrive::get($archive);
		if (!$arch['ok']) {
			return ['ok' => false, 'error' => 'the archive folder: ' . $arch['error']];
		}
		if ((string) ($f['driveId'] ?? '') !== (string) ($arch['file']['driveId'] ?? '')) {
			return ['ok' => false, 'error' => 'its folder is not in the same shared drive as the archive, so it was left in place.'];
		}
		$parents = (array) ($f['parents'] ?? []);
		$yearFolder = GoogleDrive::findFolder($archive, (string) $year);
		if (!$yearFolder['ok']) {
			return ['ok' => false, 'error' => $yearFolder['error']];
		}
		$where = (string) ($arch['file']['name'] ?? 'archive') . ' / ' . $year;
		if ($yearFolder['file'] && in_array((string) $yearFolder['file']['id'], $parents, true)) {
			return ['ok' => true, 'line' => null]; // already there
		}
		if ($dry) {
			return ['ok' => true, 'line' => 'would move "' . $f['name'] . '" to ' . $where . ($yearFolder['file'] ? '' : ' (the ' . $year . ' folder would be made)')];
		}
		$target = $yearFolder['file'] ?: (GoogleDrive::createFolder($archive, (string) $year)['file'] ?? null);
		if (!$target) {
			return ['ok' => false, 'error' => 'the ' . $year . ' folder could not be made in the archive.'];
		}
		$moved = GoogleDrive::move($folderId, (string) $target['id'], $parents);
		if (!$moved['ok']) {
			return ['ok' => false, 'error' => $moved['error']];
		}
		Activity::event($type, $id, 'Moved the Google Drive folder to ' . $where);
		return ['ok' => true, 'line' => 'moved "' . $f['name'] . '" to ' . $where];
	}

	/**
	 * Every closed ticket and completed project whose folder isn't in its archive yet (the
	 * drive:archive console command). Legacy records are left alone.
	 * @return list<string>
	 */
	public static function sweep(bool $dry): array
	{
		$out = [];
		$moved = $skipped = 0;
		$tickets = Db::all("SELECT t.*, c.name AS customer_name, " . Service::visitColumns() . " FROM service_tickets t LEFT JOIN organizations c ON c.id = t.customer_id WHERE t.drive_url IS NOT NULL AND t.drive_url <> ''");
		foreach ($tickets as $t) {
			if (Service::status($t) !== 'done') {
				continue;
			}
			$r = self::archiveTicket($t, $dry);
			self::tally($r, $out, $moved, $skipped);
		}
		$projects = Db::all("SELECT * FROM projects WHERE drive_url IS NOT NULL AND drive_url <> '' AND is_legacy = 0");
		$tasks = Tasks::forProjects(array_column($projects, 'id'));
		foreach ($projects as $p) {
			$status = Tasks::status($p, $tasks[(int) $p['id']] ?? []);
			if ($status['phase'] !== 'complete') {
				continue;
			}
			$r = self::archiveProject($p, $status['start_date'] ?? null, $dry);
			self::tally($r, $out, $moved, $skipped);
		}
		$out[] = ($dry ? 'DRY RUN: ' . $moved . ' folder(s) would be moved' : $moved . ' folder(s) moved') . ', ' . $skipped . ' left in place.';
		return $out;
	}

	private static function tally(array $r, array &$out, int &$moved, int &$skipped): void
	{
		if (!$r['ok']) {
			$out[] = 'Left in place: ' . $r['error'];
			$skipped++;
		} elseif ($r['line'] !== null) {
			$out[] = $r['line'];
			$moved++;
		}
	}
}
