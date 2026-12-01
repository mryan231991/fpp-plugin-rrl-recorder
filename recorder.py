#!/usr/bin/env python3
"""Rocky Ridge Lights request recorder (FPP plugin).

Runs in the background on the FPP player from boot. It watches Remote Falcon's public
viewer API and, whenever Viewer Control is on, counts (a) each request, read from
the Remote Falcon plugin's log (each request it plays) and (b) each song that starts playing. Totals are saved to stats.json in
the GitHub repo every 10 minutes at most, and 20 minutes after Viewer Control turns off.
The viewer page reads stats.json for "Hot tonight" and "Fan favorites".

Settings (token, repo, show) come from the plugin page and are re-read every poll, so a
saved change applies without a restart.

  python3 recorder.py          run the recorder (normally started by scripts/start.sh)
  python3 recorder.py --test   check Remote Falcon and the GitHub token once, then exit
"""
import base64, json, os, re, signal, sys, time, urllib.error, urllib.request
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo

MEDIA = os.environ.get('MEDIADIR', '/home/fpp/media')
CONFIG = os.path.join(MEDIA, 'config', 'rrl-recorder.json')
STATUS = os.path.join(MEDIA, 'plugindata', 'rrl-recorder-status.json')
RF_API = 'https://remotefalcon.com/remote-falcon-viewer/graphql'
RF_LOG = os.path.join(MEDIA, 'logs', 'plugin-remote-falcon.log')
CURSOR = os.path.join(MEDIA, 'plugindata', 'rrl-recorder-cursor.json')
OWNER = os.path.join(MEDIA, 'plugindata', 'rrl-owner.json')   # requests made from the owner picker (picker.php)
OWNER_WINDOW_S = 3 * 3600   # an owner request can wait in line this long before it plays
RF_LINE = re.compile(r'^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d [AP]M): (?:Playing|Queuing) requested sequence (.+?) at index \d+\s*$')
FILE = 'stats.json'
BRANCH = 'main'
POLL_ON_S = 15            # while recording
POLL_OFF_S = 60           # waiting for Viewer Control (3 PM - midnight)
POLL_SLEEP_S = 300        # waiting, overnight and mornings
SAVE_EVERY_S = 10 * 60    # GitHub Pages rebuilds on every save; keep it to ~6/hour
OFF_GRACE_S = 20 * 60     # keep counting 20 minutes after Viewer Control turns off
TZ = ZoneInfo('America/New_York')
DEFAULTS = {'enabled': True, 'token': '', 'repo': 'mryan231991/rockyridgelights', 'show': 'rockyridgelights'}

QUERY = """query G($s: String!) { getShow(showSubdomain: $s) {
  playingNow playingNowSequence { name }
  preferences { viewerControlEnabled }
  requests { position sequence { name } }
} }"""


def log(*a):
    print(datetime.now(TZ).strftime('%Y-%m-%d %H:%M:%S'), *a, flush=True)


def cfg():
    try:
        c = json.load(open(CONFIG))
    except (OSError, ValueError):
        c = {}
    return {**DEFAULTS, **{k: v for k, v in c.items() if v not in (None, '')}}


def http(method, url, body=None, headers=None):
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, method=method, headers={
        'User-Agent': 'rockyridgelights-fpp-recorder', 'Content-Type': 'application/json', **(headers or {})})
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            return r.status, json.loads(r.read() or b'null')
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read() or b'null')
        except ValueError:
            return e.code, None


def gh(c, method, path, body=None):
    return http(method, f"https://api.github.com/repos/{c['repo']}{path}", body, {
        'Authorization': f"Bearer {c['token']}", 'Accept': 'application/vnd.github+json',
        'X-GitHub-Api-Version': '2022-11-28'})


def gh_msg(code, j):
    return f"HTTP {code}" + (f" ({j.get('message')})" if isinstance(j, dict) and j.get('message') else '')


def gh_load(c):
    """Returns (stats, sha) for stats.json on GitHub."""
    code, j = gh(c, 'GET', f'/contents/{FILE}?ref={BRANCH}')
    if code == 404:
        return {'updated': None, 'seasons': {}}, None
    if code != 200:
        raise RuntimeError('GitHub read failed: ' + gh_msg(code, j))
    try:
        stats = json.loads(base64.b64decode(j['content']))
    except ValueError:
        stats = {}
    if not isinstance(stats, dict):
        stats = {}
    stats.setdefault('seasons', {})
    if 'months' in stats:          # older files grouped by month: regroup every night by season
        for m in stats.pop('months').values():
            for night, nb in (m.get('nights') or {}).items():
                _, sn = bucket(stats, night)
                for k in ('requests', 'plays'):
                    for name, c in (nb.get(k) or {}).items():
                        sn[k][name] = sn[k].get(name, 0) + c
                sn['totalRequests'] += nb.get('totalRequests', 0)
        for sb in stats['seasons'].values():   # season totals = sum of its nights
            sb.update(requests={}, plays={}, totalRequests=0)
            for nb in sb['nights'].values():
                for k in ('requests', 'plays'):
                    for name, c in nb[k].items():
                        sb[k][name] = sb[k].get(name, 0) + c
                sb['totalRequests'] += nb['totalRequests']
    return stats, j['sha']


def gh_save(c, stats, sha, msg):
    """Writes stats.json. Returns (ok, sha, error)."""
    content = base64.b64encode((json.dumps(stats, indent=1) + '\n').encode()).decode()
    err = ''
    for _ in range(3):
        body = {'message': msg, 'content': content, 'branch': BRANCH,
                'committer': {'name': 'RRL recorder (FPP)', 'email': 'actions@users.noreply.github.com'}}
        if sha:
            body['sha'] = sha
        code, j = gh(c, 'PUT', f'/contents/{FILE}', body)
        if code in (200, 201):
            return True, j['content']['sha'], ''
        err = 'GitHub save failed: ' + gh_msg(code, j)
        if code in (409, 422):  # stats.json changed on GitHub; take its new version id and write ours
            try:
                _, sha = gh_load(c)
            except Exception as e:
                err = str(e)
            continue
        time.sleep(5)
    return False, sha, err


def get_show(c):
    code, j = http('POST', RF_API, {'query': QUERY, 'variables': {'s': c['show']}})
    if code != 200 or not (isinstance(j, dict) and j.get('data') and j['data'].get('getShow')):
        raise RuntimeError(f'Remote Falcon: HTTP {code}' + ('' if code != 200 else ' (show not found?)'))
    return j['data']['getShow']


def load_cursor():
    """(time of the last log line handled, ids of owner requests already matched)."""
    try:
        j = json.load(open(CURSOR))
        return datetime.fromisoformat(j['last']), set(j.get('usedOwner') or [])
    except (OSError, ValueError, KeyError, TypeError):
        # First run: start from the beginning of tonight's show night (6 AM).
        n = datetime.now(TZ) - timedelta(hours=6)
        return n.replace(hour=6, minute=0, second=0, microsecond=0, tzinfo=None), set()


def save_cursor(ts, used):
    try:   # forget ids the picker has already dropped from its file (it keeps two days)
        live = {e.get('id') for e in json.load(open(OWNER))}
        used = used & live
    except (OSError, ValueError, TypeError, AttributeError):
        pass
    try:
        tmp = CURSOR + '.tmp'
        with open(tmp, 'w') as f:
            json.dump({'last': ts.isoformat(), 'usedOwner': sorted(used)}, f)
        os.replace(tmp, CURSOR)
    except OSError as e:
        log('cursor write failed', e)


def owner_match(name, ts, used):
    """Id of an unused owner-picker request for this song made before it played, or None."""
    try:
        entries = json.load(open(OWNER))
    except (OSError, ValueError):
        return None
    played = ts.replace(tzinfo=TZ).timestamp()
    for e in sorted(entries if isinstance(entries, list) else [], key=lambda e: e.get('at', 0)):
        if (e.get('name') == name and e.get('id') not in used
                and -60 <= played - e.get('at', 0) <= OWNER_WINDOW_S):
            return e['id']
    return None


def new_requests(cursor):
    """Requests the Remote Falcon FPP plugin handed to FPP after `cursor`, from its own log.
    It logs every request it plays ("Playing" with interrupts, "Queuing" otherwise), so this
    catches requests that come and go between polls. PSAs are skipped."""
    out = []
    try:
        lines = open(RF_LOG, errors='replace').read().splitlines()
    except OSError:
        return out
    for line in lines:
        m = RF_LINE.match(line)
        if not m:
            continue
        try:
            ts = datetime.strptime(m.group(1), '%Y-%m-%d %I:%M:%S %p')
        except ValueError:
            continue
        name = m.group(2).strip()
        if ts > cursor and 'psa' not in name.lower():
            out.append((ts, name))
    return out


def night_key():
    """Show night = Eastern date, rolling over at 6 AM so a show past midnight stays on one night."""
    return (datetime.now(TZ) - timedelta(hours=6)).strftime('%Y-%m-%d')


# Holiday seasons: the same windows the viewer page uses to switch its theme (SETTINGS.seasons in
# index.html: theme, from, to as MM-DD; a window can wrap the new year). A night outside every
# window is filed under "off-YYYY".
SEASONS = [('halloween', '09-01', '11-03'), ('christmas', '11-04', '01-10')]


def season_key(night):
    """'christmas-2026' for any show night from Nov 4, 2026 through Jan 10, 2027."""
    y, md = int(night[:4]), night[5:]
    for theme, frm, to in SEASONS:
        if (frm <= md <= to) if frm <= to else (md >= frm or md <= to):
            return f"{theme}-{y - 1 if frm > to and md <= to else y}"
    return f'off-{y}'


def load_seasons(c):
    """Read the theme windows from the page itself so the two never disagree."""
    global SEASONS
    code, j = gh(c, 'GET', f'/contents/index.html?ref={BRANCH}')
    if code != 200:
        return
    try:
        html = base64.b64decode(j['content']).decode('utf-8', 'replace')
    except ValueError:
        return
    found = re.findall(r"theme:\s*'(\w+)',\s*from:\s*'(\d\d-\d\d)',\s*to:\s*'(\d\d-\d\d)'", html)
    if found and found != SEASONS:
        SEASONS = found
        log('season windows from index.html:', found)


def bucket(stats, night):
    s = stats['seasons'].setdefault(season_key(night), {})
    for k, v in (('requests', {}), ('plays', {}), ('totalRequests', 0), ('nights', {})):
        s.setdefault(k, v)
    n = s['nights'].setdefault(night, {})
    for k, v in (('requests', {}), ('plays', {}), ('totalRequests', 0)):
        n.setdefault(k, v)
    return s, n


def bump(d, k):
    d[k] = d.get(k, 0) + 1


def utc_stamp():
    return datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')


def write_status(**st):
    st['checked'] = utc_stamp()
    try:
        os.makedirs(os.path.dirname(STATUS), exist_ok=True)
        tmp = STATUS + '.tmp'
        with open(tmp, 'w') as f:
            json.dump(st, f)
        os.chmod(tmp, 0o644)
        os.replace(tmp, STATUS)
    except OSError as e:
        log('status write failed', e)


def test():
    c = cfg()
    ok = True
    try:
        show = get_show(c)
        print('OK  Remote Falcon: show "%s" found. Viewer Control is %s, %d in the queue.' % (
            c['show'], 'ON' if (show.get('preferences') or {}).get('viewerControlEnabled') else 'off',
            len(show.get('requests') or [])))
    except Exception as e:
        print('ERR', e); ok = False
    if not c['token']:
        print('ERR GitHub: no token saved yet.'); ok = False
    else:
        try:
            stats, sha = gh_load(c)
            print('OK  GitHub: can read %s in %s.' % (FILE, c['repo']))
            # Write check: create a throwaway blob (needs Contents: write, changes nothing in the repo).
            code, j = gh(c, 'POST', '/git/blobs', {'content': 'rrl recorder write test', 'encoding': 'utf-8'})
            if code == 201:
                print('OK  GitHub: token can save changes.')
            else:
                print('ERR GitHub: token can read but not save (' + gh_msg(code, j) + '). It needs Contents: Read and write.')
                ok = False
        except Exception as e:
            print('ERR', e); ok = False
    print('TEST PASSED' if ok else 'TEST FAILED')
    return 0 if ok else 1


class Stop(Exception):
    pass


def main():
    def on_term(*_):
        raise Stop()
    signal.signal(signal.SIGTERM, on_term)
    log('recorder started, pid', os.getpid())

    session = None   # dict while recording a night
    last_err = ''
    errors = 0
    last_night = {'night': None, 'requests': 0}

    def save(why):
        nonlocal last_err
        c = session['cfg']
        session['stats']['updated'] = utc_stamp()
        ok, session['sha'], err = gh_save(c, session['stats'], session['sha'], f'Update request stats {night_key()}')
        session['last_save_try'] = time.time()
        if ok:
            session['dirty'] = False
            session['last_saved'] = utc_stamp()
            last_err = ''
            log('saved', why)
        else:
            last_err = err
            log(err)

    try:
        while True:
            c = cfg()
            if not c['enabled'] or not c['token']:
                if session and session['dirty']:
                    save('settings changed')
                session = None
                write_status(state='disabled' if not c['enabled'] else 'no_token', error='', tonight=last_night)
                time.sleep(15)
                continue
            try:
                show = get_show(c)
                errors = 0
                if last_err.startswith('Remote Falcon'):
                    last_err = ''
            except Exception as e:
                errors += 1
                last_err = str(e)
                if errors in (1, 10) or errors % 60 == 0:
                    log('poll error', e)
                write_status(state='recording' if session else 'waiting', error=last_err, tonight=last_night,
                             lastSaved=session and session.get('last_saved'))
                time.sleep(min(300, 15 * errors))
                continue

            on = bool((show.get('preferences') or {}).get('viewerControlEnabled'))
            if on and session is None:
                try:
                    load_seasons(c)
                    stats, sha = gh_load(c)
                except Exception as e:
                    last_err = str(e)
                    log(e)
                    write_status(state='waiting', viewerControl=True, error=last_err, tonight=last_night)
                    time.sleep(60)
                    continue
                session = {'cfg': c, 'stats': stats, 'sha': sha, 'prev_queue': None, 'prev_playing': None,
                           'off_since': None, 'dirty': False, 'last_save_try': time.time(), 'last_saved': None}
                last_err = ''
                log('Viewer Control is on: recording night', night_key())

            if session:
                session['cfg'] = c
                night = night_key()
                s, n = bucket(session['stats'], night)
                queue = {(q.get('sequence') or {}).get('name') for q in (show.get('requests') or [])} - {None, ''}
                # Requests: read from the Remote Falcon plugin's log, which records each one FPP plays.
                cursor, used = load_cursor()
                for ts, name in new_requests(cursor):
                    oid = owner_match(name, ts, used)
                    if oid:   # requested from the owner picker: don't count it
                        used.add(oid)
                        cursor = max(cursor, ts)
                        save_cursor(cursor, used)
                        log('owner request, not counted:', name, ts.strftime('%I:%M:%S %p'))
                        continue
                    rn = (ts - timedelta(hours=6)).strftime('%Y-%m-%d')
                    rs, rnb = bucket(session['stats'], rn)
                    bump(rs['requests'], name); bump(rnb['requests'], name)
                    rs['totalRequests'] += 1; rnb['totalRequests'] += 1
                    session['dirty'] = True
                    cursor = max(cursor, ts)
                    log('request', name, ts.strftime('%I:%M:%S %p'))
                    save_cursor(cursor, used)
                playing = (show.get('playingNowSequence') or {}).get('name') or show.get('playingNow') or ''
                if session['prev_playing'] is not None and playing and playing != session['prev_playing']:
                    bump(s['plays'], playing); bump(n['plays'], playing)
                    session['dirty'] = True
                session['prev_queue'], session['prev_playing'] = queue, playing
                last_night = {'night': night, 'requests': n['totalRequests']}

                if on:
                    session['off_since'] = None
                else:
                    session['off_since'] = session['off_since'] or time.time()
                if session['dirty'] and time.time() - session['last_save_try'] > SAVE_EVERY_S:
                    save('every 10 minutes')
                if not on and time.time() - session['off_since'] > OFF_GRACE_S:
                    if session['dirty'] and time.time() - session['last_save_try'] > 60:
                        save('show over')
                    log('Viewer Control off for 20 minutes: done recording night', night)
                    if not session['dirty']:
                        session = None

            write_status(state='recording' if session else 'waiting', viewerControl=on, error=last_err,
                         tonight=last_night, lastSaved=session and session.get('last_saved'),
                         queue=len(show.get('requests') or []))
            if session:
                time.sleep(POLL_ON_S)
            else:
                h = datetime.now(TZ).hour
                time.sleep(POLL_OFF_S if h >= 15 else POLL_SLEEP_S)
    except (Stop, KeyboardInterrupt):
        log('stopping')
        if session and session['dirty']:
            save('recorder stopping')
        write_status(state='stopped', error='', tonight=last_night)
        return 0


if __name__ == '__main__':
    sys.exit(test() if '--test' in sys.argv else main())
