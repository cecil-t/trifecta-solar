<?php
declare(strict_types=1);

namespace App;

/**
 * A saved email (.eml, such as Gmail's Download message): its headers, its text and its
 * attachments. Plain MIME parsing with no extension needed: multipart parts, base64 and
 * quoted-printable, character sets, and encoded header words and file names.
 */
final class Eml
{
	/** Whether the bytes look like a saved email (headers, a blank line, then a body). */
	public static function looks(string $bytes): bool
	{
		$head = substr($bytes, 0, 8192);
		return (bool) preg_match('/^(?:[\w-]+:[^\r\n]*\r?\n(?:[ \t][^\r\n]*\r?\n)*)+\r?\n/', $head)
			&& preg_match('/^(From|Date|Subject|Message-ID|MIME-Version|Received|Return-Path|Delivered-To):/mi', $head)
			&& preg_match('/^From:/mi', $head);
	}

	/**
	 * @return array{from:string, to:string, cc:string, date:string, subject:string, text:string,
	 *   attachments:list<array{name:string, mime:string, bytes:string}>}
	 */
	public static function parse(string $bytes): array
	{
		[$headers, $body] = self::split($bytes);
		$out = [
			'from' => self::header($headers, 'from'), 'to' => self::header($headers, 'to'), 'cc' => self::header($headers, 'cc'),
			'date' => self::header($headers, 'date'), 'subject' => self::header($headers, 'subject'),
			'text' => '', 'html' => '', 'attachments' => [],
		];
		self::walk($headers, $body, $out, 0);
		if (trim($out['text']) === '' && $out['html'] !== '') {
			$out['text'] = self::htmlToText($out['html']);
		}
		unset($out['html']);
		$out['text'] = trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", $out['text'])));
		return $out;
	}

	/**
	 * An email's text compressed for a log comment, with nothing reworded or dropped: each
	 * paragraph on one line, a short greeting joined to the first paragraph, and the sign-off
	 * (from "Thank you" or the like to the end) joined onto the last paragraph. Quoted earlier
	 * messages ("On ... wrote:", lines starting with >) and a "-- " signature block are left out.
	 */
	public static function compress(string $text): string
	{
		$lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
		$kept = [];
		foreach ($lines as $line) {
			if (preg_match('/^On .{6,200} wrote:\s*$/', trim($line)) || preg_match('/^-{2,}\s*(Original|Forwarded) Message/i', trim($line)) || rtrim($line) === '--') {
				break;
			}
			if (str_starts_with(ltrim($line), '>')) {
				continue;
			}
			$kept[] = rtrim($line);
		}
		$paras = [];
		foreach (preg_split('/\n\s*\n/', trim(implode("\n", $kept))) ?: [] as $para) {
			$one = trim((string) preg_replace('/\s*\n\s*/', ' ', $para));
			if ($one !== '') {
				$paras[] = $one;
			}
		}
		if (count($paras) > 1 && mb_strlen($paras[0]) <= 60 && preg_match('/^(hi|hello|hey|dear|good (morning|afternoon|evening)|greetings)\b|,$/i', $paras[0])) {
			$paras[1] = $paras[0] . ' ' . $paras[1];
			array_shift($paras);
		}
		$close = '/^(thank you|thanks|many thanks|best|best regards|regards|kind regards|warm regards|sincerely|cheers|respectfully|talk soon)\b[^.!?]{0,40}[,.!]?$/i';
		foreach ($paras as $i => $para) {
			if ($i > 0 && preg_match($close, $para)) {
				$tail = implode(' ', array_slice($paras, $i));
				$paras = array_slice($paras, 0, $i);
				$paras[$i - 1] .= ' ' . $tail;
				break;
			}
		}
		return implode("\n", $paras);
	}

	/** The email as a printable HTML page (for a PDF copy): headers, the text, the attachment names. */
	public static function toHtml(array $m): string
	{
		$rows = '';
		foreach (['From' => 'from', 'To' => 'to', 'Cc' => 'cc', 'Date' => 'date', 'Subject' => 'subject'] as $label => $k) {
			if (trim((string) $m[$k]) !== '') {
				$rows .= '<tr><th>' . $label . '</th><td>' . e((string) $m[$k]) . '</td></tr>';
			}
		}
		$names = array_map(static fn ($a) => e($a['name']), $m['attachments']);
		if ($names) {
			$rows .= '<tr><th>Attachments</th><td>' . implode(', ', $names) . ' <span class="muted">(filed separately)</span></td></tr>';
		}
		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . e((string) $m['subject']) . '</title><style>'
			. '@page { size: letter; margin: 0.75in; @bottom-right { content: "Page " counter(page) " of " counter(pages); font: 8pt sans-serif; color: #777; } }'
			. 'body { font: 10.5pt/1.45 "DejaVu Sans", "Liberation Sans", sans-serif; color: #222; }'
			. 'h1 { font-size: 14pt; margin: 0 0 10pt; } table { border-collapse: collapse; width: 100%; margin-bottom: 14pt; }'
			. 'th { text-align: left; vertical-align: top; width: 1in; color: #555; font-weight: 600; padding: 2pt 8pt 2pt 0; } td { padding: 2pt 0; }'
			. 'table { border-bottom: 1px solid #ccc; } .body { white-space: pre-wrap; overflow-wrap: anywhere; } .muted { color: #777; }'
			. '</style></head><body><h1>' . e((string) ($m['subject'] !== '' ? $m['subject'] : 'Email')) . '</h1><table>' . $rows . '</table>'
			. '<div class="body">' . e((string) $m['text']) . '</div></body></html>';
	}

	/** One part: text bodies are collected, other parts with a file name (or a non-text type) are attachments. */
	private static function walk(array $headers, string $body, array &$out, int $depth): void
	{
		$type = strtolower(self::header($headers, 'content-type') ?: 'text/plain');
		$mime = trim(explode(';', $type)[0]);
		if (str_starts_with($mime, 'multipart/') && $depth < 8 && ($boundary = self::param(self::header($headers, 'content-type', false), 'boundary')) !== '') {
			$parts = preg_split('/\r?\n--' . preg_quote($boundary, '/') . '(?:--)?[ \t]*(?=\r?\n|$)/', "\n" . $body) ?: [];
			array_shift($parts); // the preamble before the first boundary
			foreach ($parts as $part) {
				if (trim($part) === '') {
					continue;
				}
				[$h, $b] = self::split(ltrim($part, "\r\n"));
				self::walk($h, $b, $out, $depth + 1);
			}
			return;
		}
		if ($mime === 'message/rfc822' && $depth < 8) {
			[$h, $b] = self::split(self::decode($body, self::header($headers, 'content-transfer-encoding')));
			self::walk($h, $b, $out, $depth + 1);
			return;
		}
		$disposition = self::header($headers, 'content-disposition', false);
		$name = self::param($disposition, 'filename') ?: self::param(self::header($headers, 'content-type', false), 'name');
		$data = self::decode($body, self::header($headers, 'content-transfer-encoding'));
		$isAttachment = $name !== '' || str_starts_with(strtolower($disposition), 'attachment') || !str_starts_with($mime, 'text/');
		if (!$isAttachment) {
			$charset = self::param(self::header($headers, 'content-type', false), 'charset') ?: 'UTF-8';
			$data = self::utf8($data, $charset);
			if ($mime === 'text/html') {
				$out['html'] .= $data . "\n";
			} else {
				$out['text'] .= $data . "\n";
			}
			return;
		}
		if ($data === '') {
			return;
		}
		$out['attachments'][] = ['name' => $name !== '' ? $name : 'attachment', 'mime' => $mime, 'bytes' => $data];
	}

	/** @return array{0:array<string,string>, 1:string} lower-case header names (raw values, unfolded) and the body */
	private static function split(string $raw): array
	{
		$pos = strpos($raw, "\r\n\r\n");
		$len = 4;
		$lf = strpos($raw, "\n\n");
		if ($pos === false || ($lf !== false && $lf < $pos)) {
			$pos = $lf;
			$len = 2;
		}
		if ($pos === false) {
			return [[], $raw];
		}
		$head = (string) preg_replace('/\r?\n[ \t]+/', ' ', substr($raw, 0, $pos));
		$headers = [];
		foreach (preg_split('/\r?\n/', $head) ?: [] as $line) {
			if (preg_match('/^([\w-]+):\s*(.*)$/', $line, $m)) {
				$k = strtolower($m[1]);
				$headers[$k] = isset($headers[$k]) && in_array($k, ['to', 'cc'], true) ? $headers[$k] . ', ' . $m[2] : ($headers[$k] ?? $m[2]);
			}
		}
		return [$headers, substr($raw, $pos + $len)];
	}

	private static function header(array $headers, string $name, bool $decoded = true): string
	{
		$v = trim((string) ($headers[$name] ?? ''));
		return $decoded ? self::words($v) : $v;
	}

	/** "=?UTF-8?B?...?=" words in a header. */
	private static function words(string $v): string
	{
		if (!str_contains($v, '=?')) {
			return $v;
		}
		$v = (string) preg_replace('/\?=\s+=\?/', '?==?', $v);
		$d = @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
		return $d !== false ? $d : $v;
	}

	/** A parameter such as boundary, charset, name or filename (RFC 2231 and encoded words included). */
	private static function param(string $header, string $name): string
	{
		if ($header === '') {
			return '';
		}
		// RFC 2231: filename*=UTF-8''my%20file.pdf, possibly split as filename*0*=...; filename*1*=...
		if (preg_match_all('/;\s*' . preg_quote($name, '/') . '\*(\d+)?\*?=\s*("?)([^";]*)\2/i', $header, $mm, PREG_SET_ORDER)) {
			usort($mm, static fn ($a, $b) => (int) ($a[1] ?? 0) <=> (int) ($b[1] ?? 0));
			$joined = implode('', array_column($mm, 3));
			$charset = 'UTF-8';
			if (preg_match("/^([\w-]*)'[\w-]*'(.*)$/", $joined, $cm)) {
				$charset = $cm[1] !== '' ? $cm[1] : 'UTF-8';
				$joined = $cm[2];
			}
			return self::utf8(rawurldecode($joined), $charset);
		}
		if (preg_match('/;\s*' . preg_quote($name, '/') . '\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;\s]+))/i', $header, $m)) {
			return self::words(stripslashes(($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '')));
		}
		return '';
	}

	private static function decode(string $body, string $encoding): string
	{
		return match (strtolower(trim($encoding))) {
			'base64' => (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
			'quoted-printable' => quoted_printable_decode($body),
			default => $body,
		};
	}

	private static function utf8(string $s, string $charset): string
	{
		$charset = strtoupper(trim($charset, "\"' "));
		if ($charset === '' || $charset === 'UTF-8' || $charset === 'US-ASCII') {
			return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
		}
		$c = @mb_convert_encoding($s, 'UTF-8', $charset);
		return is_string($c) ? $c : $s;
	}

	private static function htmlToText(string $html): string
	{
		$html = (string) preg_replace('#<(script|style|head)\b.*?</\1>#is', '', $html);
		$html = (string) preg_replace('#<(br|/p|/div|/tr|/li|/h\d)\b[^>]*>#i', "\n", $html);
		return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}
