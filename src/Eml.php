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
