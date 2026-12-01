<?php
// Owner song picker: request songs through Remote Falcon from the FPP without them counting in
// the viewer page's stats. Phone-friendly, standalone page (bookmark it on home Wi-Fi):
//   http://<fpp>/plugin.php?plugin=fpp-plugin-rrl-recorder&page=picker.php&nopage=1
// Each request made here is noted in plugindata/rrl-owner.json; when the Remote Falcon plugin
// plays it, the recorder skips it instead of counting it.
$rrlMedia = isset($settings['mediaDirectory']) ? $settings['mediaDirectory'] : '/home/fpp/media';
$rrlCfgF  = $rrlMedia . '/config/rrl-recorder.json';
$rrlOwner = $rrlMedia . '/plugindata/rrl-owner.json';
$rrlApi   = 'https://remotefalcon.com/remote-falcon-viewer/graphql';
// The house (same spot the viewer page uses), sent with requests in case Remote Falcon checks location.
$rrlLat = 39.1157; $rrlLon = -77.5636;

$c = @json_decode(@file_get_contents($rrlCfgF), true);
$rrlShow = (is_array($c) && !empty($c['show'])) ? $c['show'] : 'rockyridgelights';

function rrl_gql($api, $query, $vars) {
	$body = json_encode(array('query' => $query, 'variables' => $vars));
	if (function_exists('curl_init')) {
		$ch = curl_init($api);
		curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'User-Agent: rrl-owner-picker')));
		$out = curl_exec($ch);
		curl_close($ch);
	} else {
		$out = @file_get_contents($api, false, stream_context_create(array('http' => array('method' => 'POST',
			'header' => "Content-Type: application/json\r\nUser-Agent: rrl-owner-picker\r\n", 'content' => $body, 'timeout' => 20))));
	}
	return $out === false ? null : json_decode($out, true);
}

$action = isset($_GET['action']) ? $_GET['action'] : '';
if ($action !== '') {
	header('Content-Type: application/json');
	if ($action === 'show') {
		$j = rrl_gql($rrlApi, 'query G($s: String!) { getShow(showSubdomain: $s) {
			playingNow playingNowSequence { name displayName }
			preferences { viewerControlEnabled viewerControlMode }
			sequences { name displayName artist visible visibilityCount category }
			psaSequences { name }
			requests { position sequence { name displayName } } } }', array('s' => $rrlShow));
		$sh = isset($j['data']['getShow']) ? $j['data']['getShow'] : null;
		if (!$sh) { echo json_encode(array('error' => 'Could not reach Remote Falcon.')); return; }
		$psa = array();
		foreach (($sh['psaSequences'] ?: array()) as $p) $psa[$p['name']] = true;
		$songs = array();
		foreach (($sh['sequences'] ?: array()) as $s)
			if ($s['visible'] && !isset($psa[$s['name']]) && stripos($s['name'], 'psa') === false)
				$songs[] = array('name' => $s['name'], 'title' => $s['displayName'] ?: $s['name'], 'artist' => (string)$s['artist'],
					'cooldown' => ($s['visibilityCount'] ?: 0) > 0);
		usort($songs, function ($a, $b) { return strcasecmp($a['title'], $b['title']); });
		$q = $sh['requests'] ?: array();
		usort($q, function ($a, $b) { return $a['position'] - $b['position']; });
		$queue = array();
		foreach ($q as $r) $queue[] = array('name' => $r['sequence']['name'], 'title' => $r['sequence']['displayName'] ?: $r['sequence']['name']);
		$np = $sh['playingNowSequence'];
		echo json_encode(array('on' => !empty($sh['preferences']['viewerControlEnabled']),
			'mode' => $sh['preferences']['viewerControlMode'],
			'now' => $np ? ($np['displayName'] ?: $np['name']) : (string)$sh['playingNow'],
			'queue' => $queue, 'songs' => $songs));
	} elseif ($action === 'request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
		$in = json_decode(file_get_contents('php://input'), true);
		$name = is_array($in) && isset($in['name']) ? (string)$in['name'] : '';
		if ($name === '') { echo json_encode(array('error' => 'No song picked.')); return; }
		$j = rrl_gql($rrlApi, 'mutation A($showSubdomain: String!, $name: String!, $latitude: Float, $longitude: Float) {
			addSequenceToQueue(showSubdomain: $showSubdomain, name: $name, latitude: $latitude, longitude: $longitude) }',
			array('showSubdomain' => $rrlShow, 'name' => $name, 'latitude' => $rrlLat, 'longitude' => $rrlLon));
		if ($j === null) { echo json_encode(array('error' => 'Could not reach Remote Falcon.')); return; }
		if (!empty($j['errors'])) {
			$msgs = array('SEQUENCE_REQUESTED' => 'That song is already in line or playing.',
				'QUEUE_FULL' => 'The queue is full right now.', 'INVALID_LOCATION' => 'Remote Falcon says the location is wrong.',
				'VIEWER_CONTROL_DISABLED' => 'Viewer Control is off.', 'NAUGHTY' => 'Remote Falcon blocked the request.');
			$e = $j['errors'][0]['message'];
			echo json_encode(array('error' => isset($msgs[$e]) ? $msgs[$e] : ('Remote Falcon said: ' . $e)));
			return;
		}
		// Note it so the recorder skips it. Keep two days of entries; the recorder tracks which it has used.
		$fh = @fopen($rrlOwner, 'c+');
		if ($fh) {
			flock($fh, LOCK_EX);
			$list = json_decode(stream_get_contents($fh), true);
			if (!is_array($list)) $list = array();
			$list = array_values(array_filter($list, function ($e) { return isset($e['at']) && time() - $e['at'] < 2 * 86400; }));
			$list[] = array('id' => uniqid('', true), 'name' => $name, 'at' => time());
			ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($list));
			fflush($fh); flock($fh, LOCK_UN); fclose($fh);
			@chmod($rrlOwner, 0666);
		}
		echo json_encode(array('ok' => true));
	} else {
		echo json_encode(array('error' => 'unknown action'));
	}
	return;
}
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Owner song picker</title>
<style>
body { margin: 0; font: 16px/1.35 -apple-system, system-ui, sans-serif; background: #0b1220; color: #eef2f8; }
header { position: sticky; top: 0; background: #0b1220; padding: 14px 16px 10px; border-bottom: 1px solid #23304a; }
h1 { margin: 0 0 4px; font-size: 20px; }
.hint { color: #93a1b8; font-size: 13px; }
#search { width: 100%; box-sizing: border-box; margin-top: 10px; padding: 10px 12px; border-radius: 10px; border: 1px solid #33425f; background: #131d31; color: inherit; font-size: 16px; }
main { padding: 8px 16px 40px; }
.box { background: #131d31; border-radius: 12px; padding: 10px 14px; margin: 10px 0; }
.box b { display: block; font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: #93a1b8; margin-bottom: 4px; }
.song { display: flex; width: 100%; text-align: left; justify-content: space-between; align-items: center; gap: 10px;
  padding: 12px 14px; margin: 6px 0; border: 1px solid #23304a; border-radius: 12px; background: #131d31; color: inherit; font: inherit; }
.song small { display: block; color: #93a1b8; }
.song .tag { color: #f4c542; font-size: 13px; white-space: nowrap; }
.song[disabled] { opacity: .45; }
#toast { position: fixed; left: 16px; right: 16px; bottom: 18px; padding: 12px 14px; border-radius: 12px; background: #1f6f43; display: none; }
#toast.err { background: #8e2a2a; }
</style></head>
<body>
<header>
	<h1>🎄 Owner song picker</h1>
	<div class="hint">Requests go into the normal Remote Falcon line but don't count toward Hot tonight or Fan favorites.</div>
	<input id="search" type="search" placeholder="Search songs" autocomplete="off">
</header>
<main>
	<div class="box" id="status">Loading…</div>
	<div id="list"></div>
</main>
<div id="toast"></div>
<script>
var base = location.pathname + '?plugin=' + encodeURIComponent(new URLSearchParams(location.search).get('plugin') || 'fpp-plugin-rrl-recorder') + '&page=picker.php&nopage=1&action=';
var data = null, busy = false;
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function toast(t, err) { var e = document.getElementById('toast'); e.textContent = t; e.className = err ? 'err' : ''; e.style.display = 'block'; clearTimeout(toast.t); toast.t = setTimeout(function () { e.style.display = 'none'; }, 3500); }
function render() {
	if (!data) return;
	var st = document.getElementById('status');
	if (data.error) { st.textContent = data.error; return; }
	var q = data.queue.map(function (r, i) { return (i + 1) + '. ' + esc(r.title); }).join('<br>');
	st.innerHTML = (data.on ? '' : '<div style="color:#f4c542">Viewer Control is off — requests won\'t go through.</div>') +
		'<b>Now playing</b>' + esc(data.now || '—') + '<b style="margin-top:8px">In line</b>' + (q || 'Nothing in line');
	var term = document.getElementById('search').value.trim().toLowerCase();
	var inLine = {}; data.queue.forEach(function (r) { inLine[r.name] = true; });
	document.getElementById('list').innerHTML = data.songs.filter(function (s) {
		return !term || (s.title + ' ' + s.artist).toLowerCase().indexOf(term) >= 0;
	}).map(function (s) {
		var tag = inLine[s.name] ? 'In line' : s.cooldown ? 'Played recently' : '';
		return '<button class="song" data-name="' + esc(s.name) + '"' + (inLine[s.name] ? ' disabled' : '') + '><span>' + esc(s.title) +
			(s.artist ? '<small>' + esc(s.artist) + '</small>' : '') + '</span><span class="tag">' + tag + '</span></button>';
	}).join('');
}
function load() {
	fetch(base + 'show', {cache: 'no-store'}).then(function (r) { return r.json(); })
		.then(function (d) { data = d; render(); })
		.catch(function () { document.getElementById('status').textContent = 'Could not load the show.'; });
}
document.getElementById('search').addEventListener('input', render);
document.getElementById('list').addEventListener('click', function (e) {
	var b = e.target.closest('.song'); if (!b || b.disabled || busy) return;
	var name = b.getAttribute('data-name');
	if (!confirm('Request "' + b.querySelector('span').firstChild.textContent + '"?')) return;
	busy = true;
	fetch(base + 'request', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({name: name})})
		.then(function (r) { return r.json(); })
		.then(function (d) { d.ok ? toast('Added to the line — not counted in stats ✓') : toast(d.error || 'Something went wrong.', true); load(); })
		.catch(function () { toast('Could not reach the FPP.', true); })
		.then(function () { busy = false; });
});
load(); setInterval(load, 15000);
</script>
</body></html>
