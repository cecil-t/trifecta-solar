<?php
declare(strict_types=1);

namespace App;

/**
 * Google Drive, called from the server as a Google Cloud service account (a non-person Google
 * identity added to the company's shared drive as Content manager). The key is the service
 * account's JSON key file, base64 encoded on one line, as GOOGLE_DRIVE_KEY in .env. Every call
 * works on shared drives (supportsAllDrives). Files go straight from the request to Drive; nothing
 * is kept on this server except the short-lived access token, cached in the temp folder.
 */
final class GoogleDrive
{
	/** Endpoints (properties, so a test can point them at a stand-in server). */
	public static string $api = 'https://www.googleapis.com/drive/v3';
	public static string $upload = 'https://www.googleapis.com/upload/drive/v3/files';
	public const SCOPE = 'https://www.googleapis.com/auth/drive';
	public const FOLDER = 'application/vnd.google-apps.folder';
	public const FIELDS = 'id,name,mimeType,parents,driveId,trashed,webViewLink,md5Checksum';

	private static ?array $key = null;
	private static ?string $token = null;

	public static function configured(): bool
	{
		return self::key() !== null;
	}

	/** The service account's email, to add to the shared drive. */
	public static function accountEmail(): string
	{
		return (string) (self::key()['client_email'] ?? '');
	}

	/** Why the key can't be used, or null when it can (or isn't set at all). */
	public static function keyProblem(): ?string
	{
		$raw = trim((string) Config::get('GOOGLE_DRIVE_KEY', ''));
		if ($raw === '') {
			return null;
		}
		return self::key() === null ? 'GOOGLE_DRIVE_KEY in .env is not a base64-encoded service account JSON key.' : null;
	}

	/** @return ?array{client_email:string, private_key:string, token_uri:string} */
	private static function key(): ?array
	{
		if (self::$key !== null) {
			return self::$key ?: null;
		}
		self::$key = [];
		$raw = trim((string) Config::get('GOOGLE_DRIVE_KEY', ''));
		$json = $raw !== '' ? json_decode((string) base64_decode($raw, true), true) : null;
		if (is_array($json) && ($json['type'] ?? '') === 'service_account' && !empty($json['client_email']) && !empty($json['private_key'])) {
			self::$key = [
				'client_email' => (string) $json['client_email'],
				'private_key' => (string) $json['private_key'],
				'token_uri' => (string) ($json['token_uri'] ?? 'https://oauth2.googleapis.com/token'),
			];
		}
		return self::$key ?: null;
	}

	/** The folder ID in a Drive folder link (or a bare ID), or null. */
	public static function folderId(?string $url): ?string
	{
		$url = trim((string) $url);
		if ($url === '') {
			return null;
		}
		if (preg_match('#/folders/([A-Za-z0-9_-]{10,})#', $url, $m) || preg_match('#[?&]id=([A-Za-z0-9_-]{10,})#', $url, $m)) {
			return $m[1];
		}
		return preg_match('/^[A-Za-z0-9_-]{10,}$/', $url) ? $url : null;
	}

	public static function folderUrl(string $id): string
	{
		return 'https://drive.google.com/drive/folders/' . rawurlencode($id);
	}

	/** One file or folder by ID. @return array{ok:bool, file?:array, error?:string, status?:int} */
	public static function get(string $id): array
	{
		$r = self::call('GET', '/files/' . rawurlencode($id), ['fields' => self::FIELDS]);
		return $r['ok'] ? ['ok' => true, 'file' => $r['json']] : $r;
	}

	/** The subfolder of $parent with exactly this name, or null. @return array{ok:bool, file?:?array, error?:string} */
	public static function findFolder(string $parent, string $name): array
	{
		$q = "'" . self::quote($parent) . "' in parents and name = '" . self::quote($name) . "' and mimeType = '" . self::FOLDER . "' and trashed = false";
		$r = self::call('GET', '/files', [
			'q' => $q, 'fields' => 'files(' . self::FIELDS . ')', 'pageSize' => '10',
			'corpora' => 'allDrives', 'includeItemsFromAllDrives' => 'true',
		]);
		if (!$r['ok']) {
			return $r;
		}
		return ['ok' => true, 'file' => $r['json']['files'][0] ?? null];
	}

	/** Everything directly in a folder (not in the trash), up to 200. @return array{ok:bool, files?:list<array>, error?:string} */
	public static function children(string $parent): array
	{
		$r = self::call('GET', '/files', [
			'q' => "'" . self::quote($parent) . "' in parents and trashed = false", 'fields' => 'files(' . self::FIELDS . ',modifiedTime)',
			'pageSize' => '200', 'orderBy' => 'name', 'corpora' => 'allDrives', 'includeItemsFromAllDrives' => 'true',
		]);
		return $r['ok'] ? ['ok' => true, 'files' => (array) ($r['json']['files'] ?? [])] : $r;
	}

	/**
	 * A small preview image of a file that Drive has made one for (PDFs and photos), fetched with
	 * the service account's sign-in. Drive takes a little while after an upload to make it.
	 * @return array{ok:bool, bytes?:string, type?:string, error?:string}
	 */
	public static function thumbnail(string $id, int $size = 400): array
	{
		$r = self::call('GET', '/files/' . rawurlencode($id), ['fields' => 'thumbnailLink,hasThumbnail']);
		$link = (string) ($r['json']['thumbnailLink'] ?? '');
		if (!$r['ok'] || $link === '') {
			return ['ok' => false, 'error' => $r['error'] ?? 'No preview yet.'];
		}
		$link = (string) preg_replace('/=s\d+$/', '=s' . $size, $link);
		$token = self::token();
		if (!$token['ok']) {
			return ['ok' => false, 'error' => $token['error']];
		}
		$img = Http::request('GET', $link, ['Authorization: Bearer ' . $token['token'], 'Accept: image/*'], '', 20);
		// The link may redirect: the last response's status and type are the ones that count
		$type = '';
		$status = 0;
		foreach ($img['headers'] as $h) {
			if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
				$status = (int) $m[1];
				$type = '';
			} elseif (preg_match('/^Content-Type:\s*(image\/[\w.+-]+)/i', $h, $m)) {
				$type = strtolower($m[1]);
			}
		}
		if ($status !== 200 || $type === '' || $img['body'] === '') {
			return ['ok' => false, 'error' => 'No preview yet.'];
		}
		return ['ok' => true, 'bytes' => $img['body'], 'type' => $type];
	}

	/** A file's contents, for reading it again (nothing is kept). @return array{ok:bool, bytes?:string, error?:string} */
	public static function download(string $id): array
	{
		$token = self::token();
		if (!$token['ok']) {
			return ['ok' => false, 'error' => $token['error']];
		}
		$r = Http::request('GET', self::$api . '/files/' . rawurlencode($id) . '?' . http_build_query(['alt' => 'media', 'supportsAllDrives' => 'true']),
			['Authorization: Bearer ' . $token['token'], 'Accept: */*'], '', 120);
		$status = 0;
		foreach ($r['headers'] as $h) {
			if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
				$status = (int) $m[1];
			}
		}
		if ($status !== 200 || $r['body'] === '') {
			return ['ok' => false, 'error' => 'Could not open the file in Google Drive (' . ($status ?: 'no answer') . ').'];
		}
		return ['ok' => true, 'bytes' => $r['body']];
	}

	public static function fileUrl(string $id): string
	{
		return 'https://drive.google.com/file/d/' . rawurlencode($id) . '/view';
	}

	/** @return array{ok:bool, file?:array, error?:string} */
	public static function createFolder(string $parent, string $name): array
	{
		$r = self::call('POST', '/files', ['fields' => self::FIELDS], [
			'name' => self::cleanName($name), 'mimeType' => self::FOLDER, 'parents' => [$parent],
		]);
		return $r['ok'] ? ['ok' => true, 'file' => $r['json']] : $r;
	}

	/** The named subfolder, made when it isn't there yet. @return array{ok:bool, file?:array, created?:bool, error?:string} */
	public static function folder(string $parent, string $name): array
	{
		$name = self::cleanName($name);
		$found = self::findFolder($parent, $name);
		if (!$found['ok']) {
			return $found;
		}
		if ($found['file']) {
			return ['ok' => true, 'file' => $found['file'], 'created' => false];
		}
		return self::createFolder($parent, $name) + ['created' => true];
	}

	/** Move a file or folder so $parent is its only parent. @return array{ok:bool, file?:array, error?:string} */
	public static function move(string $id, string $parent, array $fromParents): array
	{
		$r = self::call('PATCH', '/files/' . rawurlencode($id), [
			'addParents' => $parent, 'removeParents' => implode(',', $fromParents), 'fields' => self::FIELDS,
		], []);
		return $r['ok'] ? ['ok' => true, 'file' => $r['json']] : $r;
	}

	/** Upload bytes as a new file in $parent. @return array{ok:bool, file?:array, error?:string} */
	public static function upload(string $parent, string $name, string $mime, string $bytes): array
	{
		$boundary = 'trifecta' . bin2hex(random_bytes(12));
		$meta = json_encode(['name' => self::cleanName($name), 'parents' => [$parent]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$body = '--' . $boundary . "\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" . $meta . "\r\n"
			. '--' . $boundary . "\r\nContent-Type: " . $mime . "\r\n\r\n" . $bytes . "\r\n"
			. '--' . $boundary . "--\r\n";
		$r = self::call('POST', self::$upload, ['uploadType' => 'multipart', 'fields' => self::FIELDS], $body, 'multipart/related; boundary=' . $boundary, 180);
		return $r['ok'] ? ['ok' => true, 'file' => $r['json']] : $r;
	}

	/** Drive names: one line, no slashes (they read as paths elsewhere), at most 200 characters. */
	public static function cleanName(string $name): string
	{
		$name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $name));
		$name = (string) preg_replace('/\s{2,}/u', ' ', $name);
		return mb_substr($name !== '' ? $name : 'Untitled', 0, 200);
	}

	private static function quote(string $s): string
	{
		return str_replace(["\\", "'"], ["\\\\", "\\'"], $s);
	}

	/**
	 * One API call. $body is an array (sent as JSON), a string (sent as is with $type) or null.
	 * @return array{ok:bool, json?:array, error?:string, status:int}
	 */
	private static function call(string $method, string $path, array $query, array|string|null $body = null, ?string $type = null, int $timeout = 30): array
	{
		$token = self::token();
		if (!$token['ok']) {
			return ['ok' => false, 'error' => $token['error'], 'status' => 0];
		}
		$url = (str_contains($path, '://') ? $path : self::$api . $path) . '?' . http_build_query($query + ['supportsAllDrives' => 'true']);
		$headers = ['Authorization: Bearer ' . $token['token']];
		$payload = '';
		if (is_array($body)) {
			$payload = $body === [] ? '{}' : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			$headers[] = 'Content-Type: application/json; charset=UTF-8';
		} elseif (is_string($body)) {
			$payload = $body;
			$headers[] = 'Content-Type: ' . ($type ?? 'application/octet-stream');
		}
		$r = Http::request($method, $url, $headers, $payload, $timeout);
		if ($r['status'] >= 200 && $r['status'] < 300) {
			return ['ok' => true, 'json' => is_array($r['json']) ? $r['json'] : [], 'status' => $r['status']];
		}
		$msg = (string) ($r['json']['error']['message'] ?? '');
		$error = match (true) {
			$r['status'] === 0 => 'Could not reach Google Drive: ' . (string) $r['error'],
			$r['status'] === 401 => 'Google Drive refused the service account\'s sign-in (401).',
			$r['status'] === 403 => 'Google Drive refused access (403)' . ($msg !== '' ? ': ' . $msg : '') . ' Check that the service account is a Content manager on the shared drive and the Drive API is turned on.',
			$r['status'] === 404 => 'Google Drive can\'t find that file or folder (404). It may have been deleted, or the service account may not have access to it.',
			default => 'Google Drive answered ' . $r['status'] . ($msg !== '' ? ': ' . $msg : '.'),
		};
		return ['ok' => false, 'error' => $error, 'status' => $r['status']];
	}

	/**
	 * An access token for the service account: a signed JWT exchanged at Google's token endpoint.
	 * Cached in the temp folder until five minutes before it expires.
	 * @return array{ok:bool, token?:string, error?:string}
	 */
	private static function token(): array
	{
		if (self::$token !== null) {
			return ['ok' => true, 'token' => self::$token];
		}
		$key = self::key();
		if ($key === null) {
			return ['ok' => false, 'error' => self::keyProblem() ?? 'Google Drive is not connected (GOOGLE_DRIVE_KEY is not in the server .env file).'];
		}
		$cache = rtrim(sys_get_temp_dir(), '/') . '/trifecta-drive-' . substr(hash('sha256', $key['client_email'] . $key['private_key']), 0, 16) . '.json';
		$c = is_file($cache) ? json_decode((string) @file_get_contents($cache), true) : null;
		if (is_array($c) && (int) ($c['expires'] ?? 0) > time() + 300 && !empty($c['token'])) {
			return ['ok' => true, 'token' => self::$token = (string) $c['token']];
		}
		$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
		$now = time();
		$jwt = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.'
			. $b64((string) json_encode(['iss' => $key['client_email'], 'scope' => self::SCOPE, 'aud' => $key['token_uri'], 'iat' => $now, 'exp' => $now + 3600], JSON_UNESCAPED_SLASHES));
		$pkey = openssl_pkey_get_private($key['private_key']);
		if ($pkey === false || !openssl_sign($jwt, $sig, $pkey, OPENSSL_ALGO_SHA256)) {
			return ['ok' => false, 'error' => 'The service account\'s private key could not be used to sign in.'];
		}
		$jwt .= '.' . $b64($sig);
		$r = Http::request('POST', $key['token_uri'], ['Content-Type: application/x-www-form-urlencoded'],
			http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]));
		$token = (string) ($r['json']['access_token'] ?? '');
		if ($r['status'] !== 200 || $token === '') {
			$why = (string) ($r['json']['error_description'] ?? $r['json']['error'] ?? $r['error'] ?? '');
			return ['ok' => false, 'error' => 'Google sign-in for the service account failed' . ($r['status'] ? ' (' . $r['status'] . ')' : '') . ($why !== '' ? ': ' . $why : '.')];
		}
		$expires = $now + (int) ($r['json']['expires_in'] ?? 3600);
		$old = umask(0077);
		@file_put_contents($cache, (string) json_encode(['token' => $token, 'expires' => $expires]), LOCK_EX);
		umask($old);
		return ['ok' => true, 'token' => self::$token = $token];
	}
}
