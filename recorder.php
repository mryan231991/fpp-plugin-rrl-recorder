<?php
// Rocky Ridge Lights Request Recorder: settings and status page.
// Also answers JSON actions when loaded with &nopage=1&action=status|save|test|restart.
$rrlMedia  = isset($settings['mediaDirectory']) ? $settings['mediaDirectory'] : '/home/fpp/media';
$rrlCfg    = $rrlMedia . '/config/rrl-recorder.json';
$rrlStatus = $rrlMedia . '/plugindata/rrl-recorder-status.json';
$rrlPid    = $rrlMedia . '/plugindata/rrl-recorder.pid';
$rrlLog    = $rrlMedia . '/logs/rrl-recorder.log';
$rrlDir    = __DIR__;
$rrlDefaults = array('enabled' => true, 'token' => '', 'repo' => 'mryan231991/rockyridgelights', 'show' => 'rockyridgelights');

function rrl_cfg($f, $d) {
	$c = @json_decode(@file_get_contents($f), true);
	return is_array($c) ? array_merge($d, $c) : $d;
}
function rrl_running($pidFile) {
	$p = trim((string)@file_get_contents($pidFile));
	if ($p === '' || !ctype_digit($p)) return false;
	$cmd = @file_get_contents("/proc/$p/cmdline");
	return $cmd !== false && strpos($cmd, 'recorder.py') !== false;
}

$rrlAction = isset($_GET['action']) ? $_GET['action'] : '';
if ($rrlAction !== '') {
	header('Content-Type: application/json');
	$c = rrl_cfg($rrlCfg, $rrlDefaults);
	if ($rrlAction === 'status') {
		$st = @json_decode(@file_get_contents($rrlStatus), true);
		$tail = @shell_exec('tail -n 15 ' . escapeshellarg($rrlLog) . ' 2>/dev/null');
		echo json_encode(array(
			'running' => rrl_running($rrlPid), 'status' => $st,
			'enabled' => (bool)$c['enabled'], 'repo' => $c['repo'], 'show' => $c['show'],
			'hasToken' => $c['token'] !== '', 'tokenEnd' => $c['token'] !== '' ? substr($c['token'], -4) : '',
			'log' => (string)$tail));
	} elseif ($rrlAction === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
		$in = json_decode(file_get_contents('php://input'), true);
		if (!is_array($in)) $in = array();
		if (isset($in['token']) && trim($in['token']) !== '') $c['token'] = trim($in['token']);
		if (!empty($in['clearToken'])) $c['token'] = '';
		foreach (array('repo', 'show') as $k)
			if (isset($in[$k]) && trim($in[$k]) !== '') $c[$k] = trim($in[$k]);
		if (isset($in['enabled'])) $c['enabled'] = (bool)$in['enabled'];
		$ok = @file_put_contents($rrlCfg . '.tmp', json_encode($c, JSON_PRETTY_PRINT)) !== false
			&& @chmod($rrlCfg . '.tmp', 0600) && @rename($rrlCfg . '.tmp', $rrlCfg);
		echo json_encode(array('ok' => $ok));
	} elseif ($rrlAction === 'test') {
		$out = shell_exec('MEDIADIR=' . escapeshellarg($rrlMedia) . ' timeout 60 python3 ' . escapeshellarg($rrlDir . '/recorder.py') . ' --test 2>&1');
		echo json_encode(array('output' => (string)$out));
	} elseif ($rrlAction === 'restart' && $_SERVER['REQUEST_METHOD'] === 'POST') {
		$out = shell_exec('MEDIADIR=' . escapeshellarg($rrlMedia) . ' ' . escapeshellarg($rrlDir . '/scripts/start.sh') . ' restart 2>&1');
		echo json_encode(array('ok' => true, 'output' => (string)$out));
	} else {
		echo json_encode(array('error' => 'unknown action'));
	}
	return;
}
?>
<style>
#rrl { max-width: 760px; }
#rrl .rrl-card { border: 1px solid #ccc; border-radius: 8px; padding: 14px 18px; margin-bottom: 14px; }
#rrl .rrl-big { font-size: 1.25em; font-weight: 600; }
#rrl .rrl-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 6px; background: #999; }
#rrl .rrl-dot.ok { background: #2a9d48; } #rrl .rrl-dot.wait { background: #d9a400; } #rrl .rrl-dot.bad { background: #c0392b; }
#rrl label { display: block; font-weight: 600; margin-top: 10px; }
#rrl input[type=text], #rrl input[type=password] { width: 100%; max-width: 460px; padding: 5px; }
#rrl .rrl-hint { color: #666; font-size: .9em; }
#rrl pre { background: #f4f4f4; padding: 8px; max-height: 260px; overflow: auto; white-space: pre-wrap; font-size: .85em; }
#rrl .rrl-err { color: #c0392b; }
</style>

<div id="rrl">
	<h2>Request Recorder</h2>
	<p class="rrl-hint">Counts Remote Falcon song requests while Viewer Control is on and saves them to
		<code>stats.json</code> in your GitHub repo, for the viewer page's "Hot tonight" and "Fan favorites".</p>
	<p>📱 <a href="plugin.php?plugin=<?php echo rawurlencode(basename(__DIR__)); ?>&page=picker.php&nopage=1"><b>Owner song picker</b></a>
		<span class="rrl-hint">— request songs without them counting in the stats. Bookmark it on your phone (home Wi-Fi).</span></p>

	<div class="rrl-card">
		<div class="rrl-big"><span id="rrlDot" class="rrl-dot"></span><span id="rrlState">Loading…</span></div>
		<div id="rrlDetail" class="rrl-hint"></div>
		<div id="rrlError" class="rrl-err"></div>
	</div>

	<div class="rrl-card">
		<label><input type="checkbox" id="rrlEnabled"> Recorder enabled</label>
		<label for="rrlToken">GitHub token</label>
		<input type="password" id="rrlToken" autocomplete="off" placeholder="Paste a token to save it">
		<div id="rrlTokenNote" class="rrl-hint"></div>
		<label for="rrlRepo">GitHub repo</label>
		<input type="text" id="rrlRepo">
		<label for="rrlShow">Remote Falcon show name</label>
		<input type="text" id="rrlShow">
		<div style="margin-top:14px">
			<input type="button" class="buttons btn-success" value="Save" onclick="rrlSave()">
			<input type="button" class="buttons" value="Test" onclick="rrlTest()">
			<input type="button" class="buttons" value="Restart recorder" onclick="rrlRestart()">
			<input type="button" class="buttons" value="Remove token" onclick="rrlClear()">
		</div>
		<pre id="rrlOut" style="display:none"></pre>
		<p class="rrl-hint">Token: a fine-grained GitHub token for this repo only, with <b>Contents: Read and write</b>.
			It's stored on this FPP only and never shown again after saving.</p>
	</div>

	<div class="rrl-card">
		<b>Recent log</b>
		<pre id="rrlLog"></pre>
	</div>
</div>

<script>
var rrlUrl = 'plugin.php?plugin=<?php echo rawurlencode(basename(__DIR__)); ?>&page=recorder.php&nopage=1&action=';
var rrlFormLoaded = false;
function rrlAgo(iso) {
	if (!iso) return '';
	var s = Math.round((Date.now() - Date.parse(iso)) / 1000);
	if (s < 90) return s + 's ago';
	if (s < 5400) return Math.round(s / 60) + ' min ago';
	return new Date(iso).toLocaleString();
}
function rrlRefresh() {
	fetch(rrlUrl + 'status', {cache: 'no-store'}).then(function (r) { return r.json(); }).then(function (d) {
		var st = d.status || {}, dot = 'bad', text = 'Not running', det = [];
		if (!d.running) { text = 'Recorder is not running'; }
		else if (!d.enabled || st.state === 'disabled') { text = 'Turned off'; dot = ''; }
		else if (!d.hasToken || st.state === 'no_token') { text = 'Needs a GitHub token'; dot = 'bad'; }
		else if (st.state === 'recording') { text = 'Recording'; dot = 'ok'; }
		else if (st.state === 'waiting') { text = 'Waiting for Viewer Control'; dot = 'wait'; }
		if (st.tonight && st.tonight.night) det.push(st.tonight.requests + ' requests on ' + st.tonight.night);
		if (st.lastSaved) det.push('saved to GitHub ' + rrlAgo(st.lastSaved));
		if (st.checked) det.push('checked Remote Falcon ' + rrlAgo(st.checked));
		document.getElementById('rrlDot').className = 'rrl-dot ' + dot;
		document.getElementById('rrlState').textContent = text;
		document.getElementById('rrlDetail').textContent = det.join(' · ');
		document.getElementById('rrlError').textContent = st.error || '';
		document.getElementById('rrlTokenNote').textContent = d.hasToken ? 'A token ending in …' + d.tokenEnd + ' is saved.' : 'No token saved yet.';
		document.getElementById('rrlLog').textContent = d.log || '(empty)';
		if (!rrlFormLoaded) {
			document.getElementById('rrlEnabled').checked = d.enabled;
			document.getElementById('rrlRepo').value = d.repo;
			document.getElementById('rrlShow').value = d.show;
			rrlFormLoaded = true;
		}
	}).catch(function (e) { document.getElementById('rrlState').textContent = 'Could not load status'; });
}
function rrlShowOut(t) { var o = document.getElementById('rrlOut'); o.style.display = 'block'; o.textContent = t; }
function rrlPost(action, body) {
	return fetch(rrlUrl + action, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body || {})})
		.then(function (r) { return r.json(); });
}
function rrlSave() {
	var body = {enabled: document.getElementById('rrlEnabled').checked, token: document.getElementById('rrlToken').value,
		repo: document.getElementById('rrlRepo').value, show: document.getElementById('rrlShow').value};
	rrlPost('save', body).then(function (d) {
		document.getElementById('rrlToken').value = '';
		rrlShowOut(d.ok ? 'Saved. Click Test to check it.' : 'Could not save the settings file.');
		rrlRefresh();
	});
}
function rrlClear() {
	if (!confirm('Remove the saved GitHub token? The recorder stops saving until you add one again.')) return;
	rrlPost('save', {clearToken: true}).then(function () { rrlShowOut('Token removed.'); rrlRefresh(); });
}
function rrlTest() {
	rrlShowOut('Testing…');
	fetch(rrlUrl + 'test', {cache: 'no-store'}).then(function (r) { return r.json(); })
		.then(function (d) { rrlShowOut(d.output || '(no output)'); });
}
function rrlRestart() {
	rrlShowOut('Restarting…');
	rrlPost('restart').then(function () { setTimeout(function () { rrlShowOut('Restarted.'); rrlRefresh(); }, 2000); });
}
rrlRefresh();
setInterval(rrlRefresh, 5000);
</script>
