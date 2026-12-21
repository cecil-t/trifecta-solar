<?php
declare(strict_types=1);

namespace App;

use App\Controllers\MonitorController;

/**
 * Every outside service and outside software the app uses, for the About page: what it is for, how
 * it is reached and which version, whether its key or login is set, when it was last used (where the
 * app keeps a record) and what it stores on this server. Keys and logins are only reported as set or
 * not set. Add a service here when the app starts using one.
 */
final class ThirdParty
{
	/**
	 * Release dates of the pinned Python packages (from PyPI), which the installed files do not record.
	 * Add a line when the Dockerfile pins a new version. SAM's date comes from its release name.
	 */
	public const RELEASED = [
		'nlr_pysam 8.0.0' => '2026-08-14',
		'numpy 2.5.5' => '2026-11-15',
		'weasyprint 70.0' => '2026-09-08',
		'pillow_heif 1.8.1' => '2026-10-11',
		'pypdf 7.4.2' => '2026-12-19',
	];

	/** Admin pages that check and set up these services, linked from the About page: [path, label]. */
	public const ADMIN = [
		'monitor' => ['/admin/monitor-test', 'Monitor APIs'],
		'proposal' => ['/admin/proposal-apis', 'Proposal APIs'],
		'reference' => ['/admin/reference-jobs', 'Reference jobs'],
		'ai' => ['/admin/ai-website', 'Website and AI'],
		'drive' => ['/admin/google-drive', 'Google Drive'],
	];

	/** @return list<array{group:string, admin?:array{0:string,1:string}, services:list<array>}> */
	public static function all(): array
	{
		return [
			['group' => 'Inverter monitoring (Monitor page, collected every 15 minutes)', 'admin' => self::ADMIN['monitor'], 'services' => self::monitoring()],
			['group' => 'Addresses, maps and roofs', 'admin' => self::ADMIN['proposal'], 'services' => [
				[
					'name' => 'US Census Geocoder', 'url' => 'https://www.census.gov/data/developers/data-sets/Geocoding-services.html',
					'for' => 'Township or borough and county for project addresses',
					'interface' => 'Geocoder REST API: onelineaddress and coordinates, benchmark Public_AR_Current, vintage Current_Current',
					'access' => 'Free, no key', 'configured' => null,
					'last' => self::value('SELECT MAX(fetched_at) FROM geo_cache'),
					'storage' => [
						['Lookup cache', self::n(self::rows('geo_cache'), 'address', 'addresses') . ' (table geo_cache; a match is kept a year, no match 30 days)'],
						['On projects', self::n(self::rows('projects', 'geo_source IS NOT NULL'), 'project', 'projects') . ' with a point, township and county saved'],
					],
				],
				[
					'name' => 'OpenStreetMap Nominatim', 'url' => 'https://nominatim.org/',
					'for' => 'Finds the point when the Census cannot match an address (common on rural roads)',
					'interface' => 'Search API (jsonv2), one request a second at most',
					'access' => 'Free, no key (OpenStreetMap usage policy; data under ODbL)', 'configured' => null,
					'last' => null,
					'storage' => [['Lookup cache', 'Shares the Census cache above']],
				],
				[
					'name' => 'Google Maps Platform', 'url' => 'https://developers.google.com/maps',
					'for' => 'Address to point, roof faces and aerial images (Proposal APIs); address links open Google Maps',
					'interface' => 'Geocoding API, Solar API v1 (buildingInsights:findClosest), Maps Static API; Map Tiles API enabled for later',
					'access' => 'API key, called from the server only', 'configured' => GoogleMaps::configured(),
					'last' => null,
					'storage' => [['Stored here', 'Nothing; aerial images are passed through to the browser, never stored']],
				],
			]],
			['group' => 'Weather, solar resource and utility rates', 'admin' => self::ADMIN['proposal'], 'services' => [
				[
					'name' => 'Open-Meteo', 'url' => 'https://open-meteo.com/',
					'for' => 'Five-day forecast on the dashboard',
					'interface' => 'Forecast API v1',
					'access' => 'Free, no key (data CC BY 4.0)', 'configured' => null,
					'last' => self::fileTime('weather.json'),
					'storage' => [['Forecast cache', self::fileText('weather.json', 'refreshed every 30 minutes')]],
				],
				[
					'name' => 'NSRDB (National Laboratory of the Rockies)', 'url' => 'https://developer.nlr.gov/docs/solar/nsrdb/',
					'for' => 'Typical-year hourly weather for production estimates (Proposal APIs)',
					'interface' => 'GOES TMY PSM v4 download API (CSV), dataset ' . SolarResource::DATASET,
					'access' => 'API key and email', 'configured' => SolarResource::configured(),
					'last' => self::value('SELECT MAX(fetched_at) FROM solar_resource_files'),
					'storage' => [
						['Weather files', self::n(self::rows('solar_resource_files'), 'file', 'files') . ', ' . self::size((float) self::value('SELECT COALESCE(SUM(bytes), 0) FROM solar_resource_files')) . ' in data/solar/ (one per NSRDB grid cell, about 2 km; not backed up, downloaded again if lost)'],
						['Lookups', self::n(self::rows('solar_resource_lookups'), 'point', 'points') . ' remembered (table solar_resource_lookups)'],
					],
				],
				[
					'name' => 'OpenEI Utility Rate Database', 'url' => 'https://openei.org/wiki/Utility_Rate_Database',
					'for' => 'Utility rates at a point, billed through SAM (Proposal APIs)',
					'interface' => 'utility_rates API, version latest',
					'access' => 'API key from the same developer system as NSRDB (NLR_API_KEY, or its own OPENEI_API_KEY)', 'configured' => UtilityRates::configured(),
					'last' => null,
					'storage' => [['Stored here', 'Nothing; rates are looked up when needed']],
				],
			]],
			['group' => 'Website requests and AI', 'admin' => self::ADMIN['ai'], 'services' => self::websiteAndAi()],
			['group' => 'Files', 'admin' => self::ADMIN['drive'], 'services' => [
				[
					'name' => 'Google Drive', 'url' => 'https://developers.google.com/workspace/drive/api/guides/about-sdk',
					'for' => 'Service ticket folders and the photos and PDFs added from a ticket; files documents uploaded on a project into its subfolders; moves the folders of closed tickets and completed projects into their archive',
					'interface' => 'Drive API v3 on the company shared drive, signed in as a Google Cloud service account',
					'access' => 'Service account key in the server .env file, called from the server only', 'configured' => GoogleDrive::configured(),
					'last' => null,
					'storage' => [
						['Folder links', 'The Drive folder link on each ticket and project, and the folder settings on the Google Drive page'],
						['Files', 'Never stored here; each upload goes straight to Drive'],
					],
				],
			]],
			['group' => 'Software built into the server image', 'admin' => self::ADMIN['proposal'], 'services' => self::software()],
			['group' => 'Code', 'services' => [
				[
					'name' => 'GitHub', 'url' => Version::REPO_URL,
					'for' => 'The code; the server pulls updates from it',
					'interface' => 'git over HTTPS (public repository)',
					'access' => 'Public, no key to read', 'configured' => null,
					'last' => null,
					'storage' => [['Code', 'The app folder is a git clone']],
				],
			]],
		];
	}

	/** The five monitoring connections, from the collector's own descriptions and run log. */
	private static function monitoring(): array
	{
		$files = [
			'enphase' => [['enlighten-session.txt', 'Saved sign-in (cookies)']],
			'sma' => [['sma-session.json', 'Saved sign-in (tokens)']],
		];
		$out = [];
		foreach (MonitorCollector::VENDORS as $key => $label) {
			[$kind, , $detail] = MonitorCollector::SOURCES[$key] + [null, null, ''];
			$env = MonitorController::ENV[$key] ?? [];
			$set = $env !== [] && count(array_filter($env, static fn ($n) => (string) Config::get($n, '') !== '')) === count($env);
			$sites = self::rows('monitor_sites', 'vendor = ?', [$key]);
			$storage = [
				['Systems', self::n($sites, 'system', 'systems') . ' (table monitor_sites)'],
				['Production', self::count('SELECT COUNT(*) FROM monitor_daily d JOIN monitor_sites s ON s.id = d.site_id WHERE s.vendor = ?', [$key]) . ' daily and '
					. self::count('SELECT COUNT(*) FROM monitor_monthly m JOIN monitor_sites s ON s.id = m.site_id WHERE s.vendor = ?', [$key]) . ' monthly values'],
				['Run log', self::n(self::rows('monitor_runs', 'vendor = ?', [$key]), 'collector run', 'collector runs')],
			];
			foreach ($files[$key] ?? [] as [$file, $what]) {
				$storage[] = [$what, self::fileText($file)];
			}
			$out[] = [
				'name' => $label, 'url' => null,
				'for' => 'System list, status and production',
				'interface' => $detail,
				'access' => ($kind === 'API' ? 'API credentials' : 'Installer login') . ', in the server .env file',
				'configured' => $set,
				'last' => self::value('SELECT MAX(finished_at) FROM monitor_runs WHERE vendor = ? AND ok = 1', [$key]),
				'storage' => $storage,
			];
		}
		return $out;
	}

	/** The website's quote form (Gravity Forms) and Claude, which reads bills. */
	private static function websiteAndAi(): array
	{
		$poll = self::value('SELECT MAX(started_at) FROM website_polls WHERE ok = 1');
		$failed = self::value('SELECT error FROM website_polls WHERE id = (SELECT MAX(id) FROM website_polls) AND ok = 0');
		$calls = self::count('SELECT COUNT(*) FROM ai_calls');
		$cost = (float) self::value('SELECT COALESCE(SUM(cost_usd), 0) FROM ai_calls');
		$month = (float) self::value('SELECT COALESCE(SUM(cost_usd), 0) FROM ai_calls WHERE created_at >= ?', [gmdate('Y-m-d\\TH:i:s\\Z', time() - 30 * 86400)]);
		return [
			[
				'name' => 'Company website quote form (Gravity Forms)', 'url' => 'https://docs.gravityforms.com/rest-api-v2/',
				'for' => 'Quote requests from the website become Pending rows on Sales (About > Website and AI)',
				'interface' => 'Gravity Forms REST API v2 (entries, forms), polled weekdays every 15 minutes from 8 AM to 6 PM and weekends once at noon',
				'access' => 'Read-only API key, HTTP Basic, in the server .env file', 'configured' => WebsiteRequests::configured(),
				'last' => $poll,
				'storage' => array_values(array_filter([
					['Requests', self::n(self::rows('web_requests'), 'request', 'requests') . ' (table web_requests: the form answers, links to the uploaded bills, what the bill reader found)'],
					['Bills', 'Not kept here; the files stay on the website and are fetched when read or opened'],
					['Run log', self::n(self::rows('website_polls'), 'check', 'checks') . ' (table website_polls)'],
					$failed !== null ? ['Last check failed', $failed] : null,
				])),
			],
			[
				'name' => 'Claude API (Anthropic)', 'url' => 'https://platform.claude.com/docs/en/api/overview',
				'for' => 'Reads electric bills (PDFs and photos) into the opportunity\'s utility bill fields, and documents uploaded on a project (what each is, where it files, which steps it shows done)',
				'interface' => 'Messages API version ' . Claude::API_VERSION . ' with structured JSON output; model ' . (Claude::MODELS[Claude::model()][0] ?? Claude::model()),
				'access' => 'API key in the server .env file, called from the server only', 'configured' => Claude::configured(),
				'last' => self::value('SELECT MAX(created_at) FROM ai_calls WHERE ok = 1'),
				'storage' => [
					['Call log', $calls . ' call' . ($calls === '1' ? '' : 's') . ', $' . number_format($cost, 2) . ' in all, $' . number_format($month, 2) . ' in the last 30 days (table ai_calls: what each call was for, the model and its cost)'],
					['Documents', 'Never stored; each bill or project document is sent for one read and dropped (an uploaded project document itself goes to Google Drive)'],
				],
			],
		];
	}

	/** SAM and WeasyPrint: versions read from what is installed (no program is started). */
	private static function software(): array
	{
		$samRoot = dirname(Sam::python(), 2);
		$pdfRoot = dirname(Pdf::python(), 2);
		$libRelease = is_file(Sam::libFolder() . '/VERSION') ? trim((string) file_get_contents(Sam::libFolder() . '/VERSION')) : null;
		$pysam = self::package($samRoot, 'nlr_pysam');
		$numpy = self::package($samRoot, 'numpy');
		$weasy = self::package($pdfRoot, 'weasyprint');
		$heif = self::package($pdfRoot, 'pillow_heif');
		$pypdf = self::package($pdfRoot, 'pypdf');
		$py = self::pythonVersion($samRoot);
		$sam = self::samRelease($libRelease);
		return [
			[
				'name' => 'SAM, System Advisor Model (National Laboratory of the Rockies)', 'url' => 'https://github.com/NatLabRockies/SAM',
				'for' => 'Production and utility bill models for proposals (Proposal APIs)',
				'interface' => 'PySAM, the Python wrapper for SAM\'s simulation core',
				'versions' => array_values(array_filter([
					['SAM', $sam ? $sam['release'] . ' (simulation core build ' . $sam['ssc'] . '), released ' . $sam['date'] : ($libRelease ?? 'Unknown')],
					['PySAM', ($pysam ?? 'Not installed') . self::released('nlr_pysam', $pysam) . ($py ? ', on Python ' . $py : '')],
					['Detailed PV model', 'Pvsamv1' . ($sam ? ', in SAM ' . $sam['release'] : '')],
					['PVWatts', 'Version 8 (Pvwattsv8)' . ($sam ? ', in SAM ' . $sam['release'] : '')],
					['Utility bills', 'Utilityrate5' . ($sam ? ', in SAM ' . $sam['release'] : '')],
					['Tree shading', 'bin/shade.py on NumPy ' . ($numpy ?? 'not installed') . self::released('numpy', $numpy) . ', into SAM\'s hourly shading inputs'],
				])),
				'access' => 'Open source (BSD 3-Clause), runs on this server', 'configured' => null,
				'last' => null,
				'storage' => [['Program', 'In the Docker image (' . $samRoot . '), with SAM\'s CEC module and inverter libraries']],
			],
			[
				'name' => 'WeasyPrint', 'url' => 'https://weasyprint.org/',
				'for' => 'PDFs from the app\'s pages (proposals); its Python also prepares bill photos (bin/image_prep.py)',
				'interface' => 'HTML and CSS to PDF',
				'versions' => [
					['WeasyPrint', ($weasy ?? 'Not installed') . self::released('weasyprint', $weasy)],
					['pillow-heif', ($heif ?? 'Not installed') . self::released('pillow_heif', $heif) . ' (iPhone HEIC photos for the bill reader and Google Drive uploads)'],
					['pypdf', ($pypdf ?? 'Not installed') . self::released('pypdf', $pypdf) . ' (the first pages of uploaded project PDFs, for Claude)'],
				],
				'access' => 'Open source (BSD 3-Clause), runs on this server', 'configured' => null,
				'last' => null,
				'storage' => [['Program', 'In the Docker image (' . $pdfRoot . '); PDFs are made when asked for and not kept']],
			],
		];
	}

	/**
	 * SAM's release from its tag, e.g. 2026.7.3.r0.ssc.308: release 2026.7.3, dated July 3, 2026,
	 * simulation core (SSC) build 308. PVWatts v8 and the detailed model are both in that core.
	 *
	 * @return ?array{release:string, date:string, ssc:string}
	 */
	public static function samRelease(?string $tag): ?array
	{
		if ($tag === null || !preg_match('/^(\d{4})\.(\d{1,2})\.(\d{1,2})\.r\d+\.ssc\.(\d+)$/', $tag, $m)) {
			return null;
		}
		return ['release' => $m[1] . '.' . $m[2] . '.' . $m[3], 'date' => sprintf('%02d/%02d/%04d', $m[2], $m[3], $m[1]), 'ssc' => $m[4]];
	}

	/** ", released 08/14/2026" for a pinned package version, or ''. */
	private static function released(string $package, ?string $version): string
	{
		$d = $version !== null ? (self::RELEASED[$package . ' ' . $version] ?? null) : null;
		return $d ? ', released ' . date('m/d/Y', (int) strtotime($d)) : '';
	}

	/** Version of a package in a venv, from its dist-info folder name, or null. */
	private static function package(string $venv, string $name): ?string
	{
		$hits = glob($venv . '/lib/python3*/site-packages/' . $name . '-*.dist-info') ?: [];
		return $hits && preg_match('/-([^-]+)\.dist-info$/', $hits[0], $m) ? $m[1] : null;
	}

	/** Python version of the SAM venv (the WeasyPrint venv is made from the same Python), or null. */
	public static function python(): ?string
	{
		return self::pythonVersion(dirname(Sam::python(), 2));
	}

	private static function pythonVersion(string $venv): ?string
	{
		$cfg = @file_get_contents($venv . '/pyvenv.cfg');
		return $cfg && preg_match('/^version(?:_info)?\s*=\s*([\d.]+)/m', $cfg, $m) ? $m[1] : null;
	}

	/** "1 file", "3 files" from a formatted count. */
	private static function n(string $count, string $one, string $many): string
	{
		return $count . ' ' . ($count === '1' ? $one : $many);
	}

	private static function rows(string $table, string $where = '1 = 1', array $params = []): string
	{
		return self::count('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $where, $params);
	}

	private static function count(string $sql, array $params = []): string
	{
		try {
			return number_format((int) Db::value($sql, $params));
		} catch (\Throwable) {
			return '0';
		}
	}

	private static function value(string $sql, array $params = []): ?string
	{
		try {
			$v = Db::value($sql, $params);
			return $v === null || $v === false || $v === '' ? null : (string) $v;
		} catch (\Throwable) {
			return null;
		}
	}

	/** A file next to the database, as "4.1 KB, updated 10/16/2026 1:40 AM", or "None". */
	private static function fileText(string $file, string $note = ''): string
	{
		$path = dirname(Db::path()) . '/' . $file;
		if (!is_file($path)) {
			return 'None (' . $file . ')';
		}
		return self::size((float) filesize($path)) . ', updated ' . date('m/d/Y g:i A', (int) filemtime($path)) . ' (' . $file . ($note !== '' ? '; ' . $note : '') . ')';
	}

	/** When a file next to the database last changed, as UTC text like the tables keep. */
	private static function fileTime(string $file): ?string
	{
		$path = dirname(Db::path()) . '/' . $file;
		return is_file($path) ? gmdate('Y-m-d\\TH:i:s\\Z', (int) filemtime($path)) : null;
	}

	private static function size(float $n): string
	{
		foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit) {
			if ($n < 1024 || $unit === 'GB') {
				return ($i ? number_format($n, 1) : (string) (int) $n) . ' ' . $unit;
			}
			$n /= 1024;
		}
		return '';
	}
}
