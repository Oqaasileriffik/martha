<?php

$origin = '*';
if (!empty($_SERVER['HTTP_ORIGIN'])) {
	$origin = trim($_SERVER['HTTP_ORIGIN']);
}
header('Access-Control-Allow-Origin: '.$origin);

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
	header('HTTP/1.1 200 Options');
	die();
}

$text = $_REQUEST['t'] ?? '';
$text = preg_replace('~ *[\t\n]+ *~su', "\n", $text);
$text = preg_replace('~  +~su', ' ', $text);
$text = trim($text);
$format = $_REQUEST['f'] ?? 'mp3';
$return_type = $_REQUEST['n'] ?? 0;
// The -V value given to lame - default to 1, but allow 1-9 inclusive
$quality = min(max(intval($_REQUEST['q'] ?? 1), 1), 9);

// If text is longer than 10000 Unicode code points, trim to nearest word under
if (mb_strlen($text) > 10000) {
	$text = mb_substr($text, 0, 10000);
	$text = preg_replace('~\s*\S+$~', '', $text);
}

$hash = sha1($text).'-'.strlen($text);
$folder = '/cache/'.substr($hash, 0, 2).'/'.substr($hash, 2, 2);
$basename = "$folder/$hash";
if (!file_exists("$basename.dur")) {
	chdir(__DIR__);
	if (!file_exists($folder)) {
		shell_exec("mkdir -p $folder");
	}

	// Replace abbreviations that crash the TTS
	// If the input already contains a workaround form, protect that
	$replaced = [];
	if (preg_match('~\b(?:kr |kr\.+ |kr-[ilmnpqtu]|mill\.+ |mio\.+ | mia\.+ )~i', $text)) {
		$ts = explode(' ', $text);
		foreach ($ts as $k => $v) {
			// Handle kr. and kr-[ilmnpqtu]
			if (preg_match('~^k-r(?:$|\.+$|-[ilmnpqtu])~i', $v)) {
				$replaced[] = $v;
			}
			else if (preg_match('~^kr(?:$|\.+$|-[ilmnpqtu])~i', $v)) {
				// Workaround: Add - after k
				$ts[$k] = substr($v, 0, 1) . '-' . substr($v, 1);
				$replaced[] = $v;
			}

			// Handle mill. and mio.
			if (preg_match('~^millionit$~i', $v)) {
				$replaced[] = $v;
			}
			else if (preg_match('~^(?:mill|mio)\.+$~i', $v)) {
				// Workaround: Use millionit instead
				$ts[$k] = 'millionit';
				$replaced[] = $v;
			}

			// Handle mia.
			if (preg_match('~^milliardit$~i', $v)) {
				$replaced[] = $v;
			}
			else if (preg_match('~^mia\.+$~i', $v)) {
				// Workaround: Use milliardit instead
				$ts[$k] = 'milliardit';
				$replaced[] = $v;
			}
		}
		$text = implode(' ', $ts);
	}

	$scm = '(set! utt1 (Utterance Text "'.addcslashes($text, '\\"').'")) (utt.synth utt1) (utt.save.wave utt1 "'.$basename.'.wav") (utt.save.start_times utt1 "'.$basename.'.time")';
	$cmd = 'echo '.escapeshellarg($scm)." | /usr/bin/timeout -k 15 10 ./festival_client --port 12345 >/dev/null 2>&1";
	shell_exec($cmd);
	shell_exec("soxi -D '$basename.wav' > '$basename.dur'");

	if (!empty($replaced)) {
		$ts = explode("\n", trim(file_get_contents("$basename.time")));
		foreach ($ts as $k => $t) {
			if (strpos($t, '0.0000 ') === 0) {
				unset($ts[$k]);
				continue;
			}
			if (!preg_match('~^([\d.]+) (.+)$~', $t, $m)) {
				unset($ts[$k]);
				continue;
			}
			if (preg_match('~^(?:k-r(?:\.+?$|-[ilmnpqtu]))|(?:millionit|milliardit$)~i', $m[2])) {
				$m[2] = array_shift($replaced);
				$ts[$k] = $m[1].' '.$m[2];
			}
		}
		file_put_contents("$basename.time", implode("\n", $ts));
	}
}

$mime = 'audio/wav';
$rv = "$hash.wav";

if ($format === 'mp3') {
	if (!file_exists("$folder/$hash-$quality.mp3")) {
		chdir($folder);
		shell_exec("lame -V$quality '$hash.wav' '$hash-$quality.mp3' >$hash-$quality.lame.log 2>&1");
	}
	$mime = 'audio/mpeg';
	$rv = "$hash-$quality.mp3";
}

if ($return_type === 'json') {
	$fn = "$folder/$hash-$format-$quality.json";
	if (!file_exists($fn)) {
		$json = [
			'fn' => $rv,
			'du' => floatval(trim(file_get_contents("$basename.dur"))),
			'sz' => filesize("$folder/$rv"),
			'ts' => [],
			];
		$ts = explode("\n", trim(file_get_contents("$basename.time")));
		foreach ($ts as $t) {
			if (strpos($t, '0.0000 ') === 0) {
				continue;
			}
			if (!preg_match('~^([\d.]+) (.+)$~', $t, $m)) {
				continue;
			}
			$json['ts'][] = [floatval($m[1]), $m[2]];
		}

		$json = json_encode($json, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
		file_put_contents($fn, $json);
	}

	header('Content-Type: application/json; charset=UTF-8');
	header('Content-Length: '.filesize($fn));
	readfile($fn);
}
else if ($return_type) {
	header('Content-Type: text/plain; charset=UTF-8');
	header('Content-Length: '.strlen($rv));
	echo $rv;
}
else {
	header("X-Cached-As: $rv");
	header("Content-Type: $mime");
	header('Content-Length: '.filesize("$folder/$rv"));
	header("Content-Disposition: inline; filename=$rv");
	readfile("$folder/$rv");
}
