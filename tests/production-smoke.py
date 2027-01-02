"""Run against an already built production image. Uses disposable Docker volumes."""
import concurrent.futures
import http.client
import json
import re
import secrets
import subprocess
import sys
import time
from contextlib import ExitStack

image = sys.argv[1] if len(sys.argv) > 1 else 'imap-cleaner:local'


def docker(*args):
    return subprocess.check_output(['docker', *args], text=True).strip()


def request(path, body=None, cookie='', csrf='', extra=None):
    client = http.client.HTTPConnection('127.0.0.1', port, timeout=12)
    headers = {'Cookie': cookie, **(extra or {})}
    if csrf:
        headers.update({'X-CSRF-Token': csrf, 'Content-Type': 'application/json'})
        body = json.dumps(body)
    elif body:
        headers['Content-Type'] = 'application/x-www-form-urlencoded'
    try:
        client.request('GET' if body is None else 'POST', path, body, headers)
        result = client.getresponse()
        return result.status, result.read().decode(), result.getheader('Set-Cookie', '')
    finally:
        client.close()


def wait_ready():
    for _ in range(60):
        try:
            if request('/health.php')[:2] == (200, 'ok'):
                return
        except OSError:
            pass
        time.sleep(.25)
    raise RuntimeError(docker('logs', container))


with ExitStack() as cleanup:
    volume = docker('volume', 'create')
    cleanup.callback(docker, 'volume', 'rm', volume)
    password = secrets.token_hex(24)
    env = ['-e', 'IMAP_CLEANER_WEB_PASSWORD=' + password,
           '-e', 'IMAP_CLEANER_ENCRYPTION_PASSWORD=' + secrets.token_hex(24)]
    mount = ['-v', volume + ':/data']

    def start():
        global container, port
        container = docker('run', '-d', '-p', '127.0.0.1::8080', *mount, *env, image)
        cleanup.callback(docker, 'rm', '-fv', container)
        port = int(docker('port', container, '8080/tcp').split(':')[-1])
        wait_ready()

    def php(code):
        return docker('exec', container, 'php', '-r', code)

    start()
    assert docker('exec', container, 'id', '-u') == '10001'
    assert php('echo (int)(is_dir("tests") || is_file("/usr/local/bin/composer") || is_writable("src"));') == '0'
    assert php("""foreach (glob('/proc/[0-9]*/status') as $path) {
        if (preg_match('/^Uid:\\s+(\\d+)/m', file_get_contents($path), $m) && $m[1] !== '10001') exit(1);
    }""") == ''
    assert request('/adminlte/css/adminlte.min.css')[0] == 200
    assert request('/backend/accounts/')[0] == 401
    assert request('/')[0] == 401
    status, _, cookie = request('/', 'password=' + password)
    assert status == 303 and all(flag in cookie.lower() for flag in ['secure', 'httponly', 'samesite=strict'])
    cookie = cookie.split(';')[0]
    html = request('/', cookie=cookie)[1]
    csrf = re.search('name="csrf-token" content="([a-f0-9]+)"', html)[1]
    account = dict(name='Fixture', server='localhost', port=18993, email='test@example.test',
                   password='fixture', mailbox='INBOX', review='Review', spam='Spam', gray='Graylist',
                   interval_seconds=20)
    api = '/backend/accounts/'
    assert request(api, dict(account, action='save'), cookie, 'invalid')[0] == 403
    # Hold a real TLS handshake open while requesting the dashboard with the same session.
    docker('exec', '-d', container, 'php', '-r',
           '$s=stream_socket_server("tcp://127.0.0.1:18993"); $c=stream_socket_accept($s,10); touch("/tmp/accepted"); sleep(4);')
    time.sleep(.3)
    with concurrent.futures.ThreadPoolExecutor() as pool:
        slow = pool.submit(request, api, dict(account, action='test'), cookie, csrf)
        for _ in range(15):
            if php('echo (int)is_file("/tmp/accepted");') == '1':
                break
            time.sleep(.1)
        else:
            raise RuntimeError('IMAP fixture was not contacted')
        assert request('/', cookie=cookie)[0] == 200
        assert request('/health.php')[:2] == (200, 'ok')
        assert not slow.done()
        assert slow.result()[0] == 422

    assert request(api, dict(account, action='save'), cookie, csrf)[0] == 200
    row = json.loads(request(api, cookie=cookie)[1])['items'][0]
    settings = '/backend/mcp/'
    assert request('/mcp/')[0] == 404
    assert request(settings)[0] == 401
    assert request(settings, dict(action='toggle', enabled=True), cookie, 'bad')[0] == 403
    assert request(settings, dict(action='toggle', enabled=True), cookie, csrf)[0] == 200
    assert request('/mcp/', cookie=cookie)[0] == 401
    token = json.loads(request(settings, dict(action='create', name='Smoke', accounts=[row['id']]), cookie, csrf)[1])['secret']
    auth = {'Authorization': 'Bearer ' + token}
    assert request('/mcp/', extra=auth)[0] == 405
    assert request('/mcp/', extra=dict(auth, Origin='https://invalid.test'))[0] == 403
    rpc = dict(jsonrpc='2.0', id=1, method='tools/list')
    result = request('/mcp/', rpc, csrf='unused', extra=auth)
    # Newly created accounts are paused.
    assert result[0] == 200 and [t['name'] for t in json.loads(result[1])['result']['tools']] == ['list_accounts']
    listing = request(settings, cookie=cookie)[1]
    assert token not in listing and 'digest' not in listing
    info = json.loads(listing)['keys'][0]
    assert info['last_used']
    assert request(settings, dict(action='revoke', id=info['id']), cookie, csrf)[0] == 200
    assert request('/mcp/', extra=auth)[0] == 401
    assert token not in docker('logs', container)
    assert request(api, dict(row, action='mode', mode='dry'), cookie, csrf)[0] == 200
    for _ in range(25):
        workers = json.loads(request(api, cookie=cookie)[1])['workers']
        if workers and workers[0]['error']:
            break
        time.sleep(.4)
    else:
        raise RuntimeError('Expected an isolated IMAP connection error')
    assert request('/health.php')[0] == 200
    php("""$db=new PDO('sqlite:/data/cleaner.sqlite');
        $db->exec("INSERT INTO rules(account_id,verdict,scope,value) VALUES(1,'black','domain','example.test');
        INSERT INTO statistics VALUES(1,'2026-01-01','mails_processed','worker',12);
        INSERT INTO messages(account_id,folder,uid_validity,uid,received_at) VALUES(1,'Review',1,5,CURRENT_TIMESTAMP);
        INSERT INTO reviews(message_id) VALUES(1);
        INSERT INTO actions(review_id) VALUES(1)");""")
    docker('exec', container, 'php', 'imap-cleaner.php', 'storage:backup', '/data/snapshot.sqlite')
    verify = """$db=new PDO('sqlite:/data/cleaner.sqlite'); echo $db->query("SELECT count(*) FROM
        account_settings, rules, statistics, actions WHERE mode='dry' AND secret IS NOT NULL AND
        amount=12 AND value='example.test' AND state='pending'")->fetchColumn();"""
    # Check Docker's built-in probe with an unavailable IMAP upstream.
    for _ in range(22):
        if docker('inspect', '-f', '{{.State.Health.Status}}', container) == 'healthy':
            break
        time.sleep(1)
    else:
        raise RuntimeError('Docker health check did not pass')
    docker('restart', container)
    port = int(docker("port", container, "8080/tcp").split(":")[-1])
    wait_ready()
    assert php(verify) == '1'
    docker('stop', container)
    restored = docker('volume', 'create')
    cleanup.callback(docker, 'volume', 'rm', restored)
    mount = ['-v', restored + ':/data']
    docker('run', '--rm', *mount, '-v', volume + ':/backup:ro', image,
           'storage:restore', '/backup/snapshot.sqlite')
    # Recreate the previous schema on the restored copy to exercise startup migration.
    docker('run', '--rm', *mount, '--entrypoint', 'php', image, '-r', '''
        $db=new PDO("sqlite:/data/cleaner.sqlite");
        $db->exec("DROP TABLE move_journal; ALTER TABLE reviews DROP COLUMN sender_issue; DROP VIEW current_triage; DROP TRIGGER release_mcp; DROP TRIGGER detach_mcp_rule; DROP TABLE mcp_decisions; ALTER TABLE rules DROP COLUMN comment; DROP TABLE review_triage; DROP TABLE mcp_runs; DROP TRIGGER remove_mcp_access; DROP TABLE mcp_grants; DROP TABLE mcp_keys; DROP TABLE mcp_settings; DROP TRIGGER close_triage; DROP TRIGGER clear_dry_reviews; DROP TABLE dry_reviews; DROP TABLE scan_cache");
        foreach (["start_uid","start_validity","scan_days","scan_date","scope"] as $column) {
            $db->exec("ALTER TABLE account_settings DROP COLUMN $column");
        }
        $db->exec("PRAGMA user_version=6");
    ''')
    start()
    assert php("echo (new PDO('sqlite:/data/cleaner.sqlite'))->query('SELECT scope FROM account_settings')->fetchColumn();") == 'all'
    assert php(verify) == '1'
    assert php('echo (int)json_decode(file_get_contents("/data/status.json"))->locked;') == '0'
    print('Production smoke test passed')
