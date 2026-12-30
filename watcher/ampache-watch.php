<?php
// Ampache watcher: keeps an Ampache catalog in step with a music folder.
// Cross-platform: Linux, macOS, FreeBSD, Windows (see README).
// Usage: php ampache-watch.php /path/to/watch.ini           run the watcher
//        php ampache-watch.php /path/to/watch.ini --stop    stop it and its watchexec (for service files)
//
// Change detection (watch.ini [watch] mode):
//   events - native notifications through watchexec (inotify on Linux, FSEvents on macOS).
//            For the machine that holds the real files.
//   marker - check one small file (written last by `sync-music`) every poll_interval seconds.
//            For machines that only mount the S3 bucket: a mount never hears about changes
//            made on another computer, and walking it repeatedly costs S3 requests.
//   poll   - full scan every poll_interval seconds (last resort).
// Live progress is written to [paths] run/s/<key>, one file per value, for the status page.
declare(strict_types=1);

$iniFile = $argv[1] ?? __DIR__ . '/watch.ini';
$ini = @parse_ini_file($iniFile, true, INI_SCANNER_TYPED);
if (!$ini) { fwrite(STDERR, "cannot read config $iniFile\n"); exit(2); }
$opt = fn(string $sec, string $key, $def = null) => $ini[$sec][$key] ?? $def;

$C = [
    'music'     => rtrim((string) $opt('music', 'path'), '/'),
    'exts'      => (string) $opt('music', 'extensions', 'mp3|mpc|m4p|m4a|aac|ogg|oga|wav|aif|aiff|rm|wma|asf|flac|opus|spx|ra|ape|shn|wv'),
    'ampache'   => (string) $opt('ampache', 'dir'),
    'php'       => (string) $opt('ampache', 'php', PHP_BINARY),
    'run_as'    => trim((string) $opt('ampache', 'run_as', '')),
    'catalog'   => (string) $opt('ampache', 'catalog', 'Music'),
    'db_ini'    => (string) $opt('ampache', 'db_ini'),
    'mode'      => (string) $opt('watch', 'mode', 'events'),
    'quiet'     => (int) $opt('watch', 'quiet', 30),
    'interval'  => (int) $opt('watch', 'poll_interval', 60),
    'marker'    => (string) $opt('watch', 'marker', '.ampache-sync'),
    'watchexec' => (string) $opt('watch', 'watchexec', 'watchexec'),
    'startup'   => (bool) $opt('watch', 'startup_scan', true),
    'fixperm'   => (bool) $opt('watch', 'fix_permissions', false),
    // rclone mount's control socket (or rc URL): refresh its directory cache before reading
    'rclone_rc' => trim((string) $opt('watch', 'rclone_rc', '')),
    'rclone'    => (string) $opt('watch', 'rclone', 'rclone'),
    'run'       => rtrim((string) $opt('paths', 'run'), '/'),
    'lib'       => rtrim((string) $opt('paths', 'lib'), '/'),
];
foreach (['music', 'ampache', 'db_ini', 'run', 'lib'] as $k)
    if ($C[$k] === '') { fwrite(STDERR, "watch.ini: missing setting for '$k'\n"); exit(2); }
if (!in_array($C['mode'], ['events', 'marker', 'poll'], true)) { fwrite(STDERR, "watch.ini: mode must be events, marker or poll\n"); exit(2); }

// Use the system timezone (Alpine's PHP has UTC built in); [watch] timezone overrides it
$tz = (string) $opt('watch', 'timezone', '');
if ($tz === '') {
    $tz = getenv('TZ') ?: '';
    if ($tz === '' && is_link('/etc/localtime') && preg_match('#zoneinfo/(.+)$#', (string) readlink('/etc/localtime'), $m)) $tz = $m[1];
    if ($tz === '' && is_file('/etc/timezone')) $tz = trim((string) file_get_contents('/etc/timezone'));
    if ($tz === '' && is_file('/var/db/zoneinfo')) $tz = trim((string) file_get_contents('/var/db/zoneinfo'));   // FreeBSD
    // Windows: nothing to read; set [watch] timezone in watch.ini
}
if ($tz !== '') @date_default_timezone_set($tz);

umask(022);
@mkdir($C['run'] . '/s', 0755, true);
@mkdir($C['lib'], 0755, true);
$HIST = $C['lib'] . '/history.tsv';
$ERRS = $C['lib'] . '/errors.log';
$STAMP = $C['lib'] . '/last-scan';
$SNAP = $C['lib'] . '/files.json';   // path => [size, mtime] as of the last successful scan
if (!is_file($HIST)) file_put_contents($HIST, "start\tend\ttrigger\tevents\tadded\tremoved\treread\terrors\n");
touch($ERRS);

// ---------------------------------------------------------------- helpers
const IS_WIN = PHP_OS_FAMILY === 'Windows';
const NULL_DEV = IS_WIN ? 'NUL' : '/dev/null';
// Key for comparing a path on disk with one stored by Ampache: Windows mixes \ and / and ignores case
function pkey(string $p): string { return IS_WIN ? strtolower(str_replace('\\', '/', $p)) : $p; }

// Is $pid a running process whose command line contains $name? (ps on Unix-likes, tasklist on Windows)
function proc_is(int $pid, string $name): bool {
    if ($pid <= 0) return false;
    if (IS_WIN) $out = (string) shell_exec("tasklist /FI \"PID eq $pid\" /NH 2>NUL");
    elseif (is_dir('/proc/self')) $out = str_replace("\0", ' ', (string) @file_get_contents("/proc/$pid/cmdline"));   // Linux (busybox ps has no -p)
    else $out = (string) shell_exec("ps -p $pid -o command= 2>/dev/null");                        // macOS, FreeBSD
    return stripos($out, $name) !== false;
}
function kill_pid(int $pid): void {
    if ($pid <= 0) return;
    if (IS_WIN) shell_exec("taskkill /F /PID $pid >NUL 2>&1");
    elseif (function_exists('posix_kill')) posix_kill($pid, 15);
    else shell_exec("kill $pid 2>/dev/null");
}
// watchexec doesn't notice when the watcher dies (this PHP has no signal handling, and
// --stdin-quit doesn't apply with --only-emit-events), so its PID is recorded and cleaned up.
function kill_old_watchexec(): void {
    global $C;
    $f = $C['run'] . '/watchexec.pid';
    $pid = (int) @file_get_contents($f);
    if (proc_is($pid, 'watchexec')) { kill_pid($pid); logln("stopped leftover watchexec ($pid)"); }
    @unlink($f);
}
function logln(string $s): void { echo $s, "\n"; }
function stamp(): string { return date('Y-m-d H:i:s'); }

function st(array $kv): void {   // publish status values, atomically per key
    global $C;
    foreach ($kv as $k => $v) {
        $f = "{$C['run']}/s/$k";
        file_put_contents("$f.tmp", (string) $v);
        // Windows can refuse to replace a file the status page has open at that instant
        if (!@rename("$f.tmp", $f)) { @file_put_contents($f, (string) $v); @unlink("$f.tmp"); }
    }
}

$lastBeat = 0;
function heartbeat(bool $force = false): void {
    global $lastBeat;
    if ($force || time() - $lastBeat >= 5) { st(['heartbeat' => time()]); $lastBeat = time(); }
}

function db(): mysqli {
    global $C;
    static $m = null;
    if ($m && @$m->ping()) return $m;
    $d = parse_ini_file($C['db_ini']);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $m = new mysqli($d['host'] ?? 'localhost', $d['user'], $d['password'], $d['database'],
                    (int) ($d['port'] ?? 3306), $d['socket'] ?? null);
    $m->set_charset('utf8mb4');
    return $m;
}
function one(string $sql) { $r = db()->query($sql)->fetch_row(); return $r[0] ?? null; }

function catalog_id(): int {
    global $C;
    $s = db()->prepare('select id from catalog where name = ?');
    $s->bind_param('s', $C['catalog']);
    $s->execute();
    $id = $s->get_result()->fetch_row()[0] ?? null;
    if ($id === null) throw new RuntimeException("no Ampache catalog named '{$C['catalog']}'");
    return (int) $id;
}

// Run a command without blocking the heartbeat. Returns [exit code, output].
// Output goes to a temp file rather than a pipe: stream_select() can't wait on pipes on Windows.
function run_cmd(array $cmd, ?string $cwd = null): array {
    $tmp = tempnam(sys_get_temp_dir(), 'aw');
    $p = proc_open($cmd, [0 => ['file', NULL_DEV, 'r'], 1 => ['file', $tmp, 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
    if (!is_resource($p)) { @unlink($tmp); return [-1, "Error: could not start " . implode(' ', $cmd)]; }
    while (($s = proc_get_status($p))['running']) { heartbeat(); usleep(250000); }
    proc_close($p);
    $out = (string) file_get_contents($tmp);
    @unlink($tmp);
    return [$s['exitcode'], $out];
}

// Run Ampache's CLI (as run_as). Returns its output, colours stripped.
function ampache(array $args): string {
    global $C;
    $cmd = array_merge($C['run_as'] === '' ? [] : preg_split('/\s+/', $C['run_as']),
                       [$C['php'], 'bin/cli'], $args);
    return preg_replace('/\e\[[0-9;]*m/', '', run_cmd($cmd, $C['ampache'])[1]);
}

// An rclone mount caches directory listings (--dir-cache-time) and S3 never reports changes,
// so new files and a new marker stay invisible until the cache expires. Ask rclone to re-read:
// just the top folder (one small listing) before a marker check, everything before a scan.
function rclone_refresh(bool $recursive): bool {
    global $C;
    if ($C['rclone_rc'] === '') return true;
    $rc = $C['rclone_rc'];
    $cmd = [$C['rclone'], 'rc', ...(preg_match('#^https?://#', $rc) ? ['--url', $rc] : ['--unix-socket', $rc]), 'vfs/refresh'];
    if ($recursive) $cmd[] = 'recursive=true';
    [$code, $out] = run_cmd($cmd);
    if ($code !== 0) record_error('rclone', trim($out));
    return $code === 0;
}

// Media files under the music folder: path => [size, mtime]
function walk(): array {
    global $C;
    $out = [];
    $re = '/\.(' . $C['exts'] . ')$/i';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($C['music'], FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && preg_match($re, $f->getFilename())) $out[pkey($f->getPathname())] = [$f->getSize(), $f->getMTime()];
        heartbeat();
    }
    return $out;
}

// Ampache runs as the web server user; files only their owner can read are skipped silently
function fix_permissions(): void {
    global $C;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($C['music'], FilesystemIterator::SKIP_DOTS),
                                        RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $mode = $f->getPerms() & 07777;
        $need = $f->isDir() ? 05 : 04;
        if (($mode & $need) !== $need && @chmod($f->getPathname(), $mode | $need))
            logln('made readable: ' . $f->getPathname());
    }
}

function record_error(string $what, string $msg): void {
    global $ERRS;
    file_put_contents($ERRS, stamp() . "\t$what\t" . str_replace(["\t", "\n"], ' ', $msg) . "\n", FILE_APPEND);
}

// ---------------------------------------------------------------- one scan
function scan(string $trigger, int $events): bool {   // false = failed, worth retrying
    global $C, $HIST, $STAMP, $SNAP;
    $t0 = time();
    $ok = false;
    @rename($C['run'] . '/pending.log', $C['run'] . '/last-trigger.log');
    st(['state' => 'scanning', 'phase' => 'permissions', 'pending' => 0, 'scan_started' => $t0, 'trigger' => $trigger,
        'scan_events' => $events, 'current' => '', 'queue_total' => 0, 'queue_done' => 0,
        'add_expected' => 0, 'remove_expected' => 0, 'settle_deadline' => 0]);
    logln(stamp() . " scanning catalog ($trigger)");
    $errors = 0;
    try {
        if ($C['fixperm']) fix_permissions();
        if ($C['rclone_rc'] !== '') {
            st(['phase' => 'refreshing']);
            if (!rclone_refresh(true)) throw new RuntimeException("couldn't refresh the rclone mount through {$C['rclone_rc']}");
        }

        // work out what the catalog pass will do, so progress can be shown against a total
        st(['phase' => 'comparing']);
        $cat = catalog_id();
        // a missing mount looks like an empty folder, and the catalog clean (-c) would then
        // delete every song from Ampache
        if ($C['mode'] === 'marker' && !is_file($C['music'] . '/' . $C['marker']))
            throw new RuntimeException("no {$C['marker']} in {$C['music']}; is the bucket mounted?");
        $disk = walk();
        $known = [];
        $files = [];   // key => the path exactly as Ampache stores it (passed back to the CLI)
        foreach (db()->query("select file, size from song where catalog = $cat") as $r) {
            $known[pkey($r['file'])] = (int) $r['size'];
            $files[pkey($r['file'])] = $r['file'];
        }
        if (!$disk && $known)
            throw new RuntimeException("no music files found in {$C['music']} (not mounted?); not touching the catalog");
        $prev = is_file($SNAP) ? json_decode((string) file_get_contents($SNAP), true) : null;
        $addExp = count(array_diff_key($disk, $known));
        $rmExp = count(array_diff_key($known, $disk));
        $base = (int) one('select coalesce(max(id), 0) from song');
        $baseN = (int) one('select count(*) from song');
        // the status page counts songs with id > add_baseline to show the add progress live
        st(['phase' => 'catalog', 'catalog_started' => time(), 'add_expected' => $addExp,
            'remove_expected' => $rmExp, 'add_baseline' => $base]);

        $since = is_file($STAMP) ? filemtime($STAMP) : null;
        touch("$STAMP.new");
        // -c removes deleted songs, -a adds new ones, -g fetches art for them
        $out = ampache(['run:updateCatalog', '-c', '-a', '-g', $C['catalog']]);
        foreach (preg_split('/\R/', $out) as $l) {
            if (preg_match('/Total|Removed|found|rror/', $l)) logln($l);
            if (str_contains($l, 'rror')) { $errors++; record_error('catalog', $l); }
        }
        $added = (int) one("select count(*) from song where id > $base");
        $removed = $baseN + $added - (int) one('select count(*) from song');

        // -a only adds new files. Re-read songs that changed: size or date differs from the last
        // scan's listing (catches edits that reach a mount after its last scan, with an older
        // date), modified since the last scan, or edited with their date kept (their stored
        // size no longer matches the file).
        st(['phase' => 'checking']);
        $queue = [];
        foreach ($disk as $path => [$size, $mtime]) {
            if (!isset($known[$path])) continue;               // new: the catalog pass just added it
            if ((is_array($prev) && ($prev[$path] ?? null) !== [$size, $mtime])
                || ($since !== null && $mtime > $since) || $known[$path] !== $size) $queue[] = $files[$path];
        }
        sort($queue);
        file_put_contents($C['run'] . '/queue.txt', $queue ? implode("\n", $queue) . "\n" : '');
        st(['phase' => 'rereading', 'queue_total' => count($queue), 'queue_done' => 0, 'reread_started' => time()]);
        foreach ($queue as $i => $f) {
            st(['current' => $f]);
            logln("re-reading: $f");
            $o = ampache(['run:updateCatalogFile', '-e', '-g', $C['catalog'], $f]);
            if (preg_match('/^.*rror.*$/m', $o, $m)) { logln($m[0]); $errors++; record_error($f, $m[0]); }
            st(['queue_done' => $i + 1]);
        }
        rename("$STAMP.new", $STAMP);
        file_put_contents("$SNAP.tmp", json_encode($disk, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        rename("$SNAP.tmp", $SNAP);
        $ok = true;
    } catch (Throwable $e) {
        logln('scan failed: ' . $e->getMessage());
        record_error('scan', $e->getMessage());
        $errors++;
        $added = $removed = 0; $queue = [];
    }
    $t1 = time();
    file_put_contents($HIST, implode("\t", [$t0, $t1, $trigger, $events, $added, $removed, count($queue), $errors]) . "\n", FILE_APPEND);
    st(['state' => 'idle', 'phase' => '', 'current' => '', 'last_scan_end' => $t1, 'last_scan_secs' => $t1 - $t0,
        'last_added' => $added, 'last_removed' => $removed, 'last_reread' => count($queue), 'last_errors' => $errors]);
    return $ok;
}

// ---------------------------------------------------------------- change detection
$pendingCount = 0;
$pendingPaths = [];
$deadline = 0;
function pending(string $event, string $path): void {   // a change seen, not scanned yet
    global $C, $pendingCount, $pendingPaths, $deadline;
    $deadline = time() + $C['quiet'];
    // a single copy fires several events for the same file; list each file once per batch
    if (isset($pendingPaths["$event|$path"])) { st(['settle_deadline' => $deadline]); return; }
    $pendingPaths["$event|$path"] = true;
    file_put_contents($C['run'] . '/pending.log', time() . "\t$event|$path\n", FILE_APPEND);
    $pendingCount++;
    st(['state' => 'settling', 'pending' => $pendingCount, 'settle_deadline' => $deadline]);
}

// watchexec writes one JSON line per change to a file that the main loop reads as it grows
// (a file, not a pipe, for the same Windows reason as above).
$evFile = $C['run'] . '/events.jsonl';
$evPos = 0;
function start_watchexec() {
    global $C, $evFile, $evPos;
    @unlink($evFile);
    touch($evFile);
    $evPos = 0;
    // --no-meta = only create/remove/rename/modify: chmod and Ampache reading files must not trigger scans
    $cmd = [$C['watchexec'], '--only-emit-events', '--no-meta',
            '--no-vcs-ignore', '--no-project-ignore', '--no-global-ignore', '--no-default-ignore',
            '--debounce', '500ms', '-w', $C['music']];
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $evFile, 'a'], 2 => STDERR], $pipes);
    if (!is_resource($p)) { logln('could not start watchexec; is it installed?'); exit(1); }
    file_put_contents($C['run'] . '/watchexec.pid', (string) proc_get_status($p)['pid']);
    return [$p, $pipes];
}

function stop_watchexec(array $wx): void {
    [$p, $pipes] = $wx;
    proc_terminate($p);
    for ($i = 0; $i < 20 && proc_get_status($p)['running']; $i++) usleep(250000);
    fclose($pipes[0]);
    proc_close($p);
}

function new_events(): array {   // complete lines added to the events file since the last call
    global $evFile, $evPos;
    clearstatcache(true, $evFile);
    if (@filesize($evFile) <= $evPos) return [];
    $fh = fopen($evFile, 'r');
    fseek($fh, $evPos);
    $data = (string) stream_get_contents($fh);
    fclose($fh);
    $end = strrpos($data, "\n");
    if ($end === false) return [];
    $evPos += $end + 1;                     // a half-written last line is read next time
    return explode("\n", substr($data, 0, $end));
}

function marker_sig(): string {
    global $C;
    $f = $C['music'] . '/' . $C['marker'];
    clearstatcache(true, $f);
    return is_file($f) ? md5((string) @file_get_contents($f)) : '';
}

if (in_array('--stop', $argv, true)) {
    $pid = (int) @file_get_contents($C['run'] . '/watcher.pid');
    if (proc_is($pid, IS_WIN ? 'php' : 'ampache-watch'))   // tasklist only shows php.exe
        { kill_pid($pid); logln("stopped watcher ($pid)"); }
    kill_old_watchexec();
    st(['state' => 'stopped']);
    exit(0);
}

// fresh start
kill_old_watchexec();
array_map('unlink', glob($C['run'] . '/s/*') ?: []);
@unlink($C['run'] . '/pending.log');
@unlink($C['run'] . '/queue.txt');
file_put_contents($C['run'] . '/watcher.pid', (string) getmypid());

st(['pid' => getmypid(), 'started' => time(), 'quiet' => $C['quiet'], 'music' => $C['music'],
    'mode' => $C['mode'], 'poll_interval' => $C['interval'], 'state' => 'starting']);
heartbeat(true);
logln(stamp() . " ampache-watch starting: mode {$C['mode']}, music {$C['music']}");

$wx = null;
if ($C['mode'] === 'events') $wx = start_watchexec();    // start first, so changes during the startup scan are kept
$markerFile = $C['lib'] . '/marker-seen';
$seen = is_file($markerFile) ? trim(file_get_contents($markerFile)) : '';

// A failed scan is retried after 1, 2, 4, 8, 16, then every 30 minutes (the steps grow from
// poll_interval if that's longer than a minute), and back to normal after a scan works.
// Without this a lasting problem (database down, mount gone, rclone socket broken) would add
// a failed scan to the history and the error log at every check.
$fails = 0;
$retryAt = 0;
function forget_marker(): void { global $seen, $markerFile; $seen = ''; @unlink($markerFile); }
function after_scan(bool $ok, string $sig): void {
    global $C, $fails, $retryAt, $seen, $markerFile, $nextPoll;
    if ($ok) {
        if ($fails) logln(stamp() . " scan worked again after $fails failed attempt" . ($fails == 1 ? '' : 's'));
        $fails = 0; $retryAt = 0;
        if ($C['mode'] === 'marker' && $sig !== '') { $seen = $sig; file_put_contents($markerFile, $sig); }
    } else {
        $fails++;
        $delay = min(1800, max(60, $C['interval']) * 2 ** min($fails - 1, 10));
        $retryAt = time() + $delay;
        if ($C['mode'] === 'marker') forget_marker();   // so a restart retries too
        logln(stamp() . " scan failed ($fails in a row); retrying in " . round($delay / 60) . ' min');
    }
    st(['fail_streak' => $fails, 'retry_at' => $retryAt]);
    $nextPoll = time() + $C['interval'];
}

$nextPoll = time() + $C['interval'];
if ($C['startup']) {
    rclone_refresh(false);
    $sig = marker_sig();
    after_scan(scan('startup', 0), $sig);
} else st(['state' => 'idle']);
$rcFailing = false;
$retrying = false;

while (true) {
    heartbeat();
    usleep(500000);
    if ($wx) {
        if (!proc_get_status($wx[0])['running']) { logln('watchexec exited'); exit(1); }
        foreach (new_events() as $line) {
            $ev = json_decode($line, true);
            if (!$ev) continue;
            $kind = ''; $paths = [];
            foreach ($ev['tags'] ?? [] as $t) {
                if (($t['kind'] ?? '') === 'fs') $kind = $t['simple'] ?? '';
                if (($t['kind'] ?? '') === 'path') $paths[] = $t['absolute'];
            }
            if ($kind !== '' && $paths) pending(strtoupper($kind), end($paths));
        }
    } elseif ($retryAt === 0 && time() >= $nextPoll && $deadline === 0) {   // no checks while waiting to retry
        $nextPoll = time() + $C['interval'];
        if ($C['mode'] === 'poll') { pending('POLL', $C['music']); $deadline = time(); }
        else {
            // log only when the refresh starts or stops failing, not once a minute
            $rcOk = rclone_refresh(false);
            if ($rcOk === $rcFailing) { $rcFailing = !$rcOk; logln(stamp() . ($rcOk ? ' rclone refresh works again' : ' rclone refresh failed; the marker may be stale')); }
            $sig = marker_sig();
            if ($sig !== '' && $sig !== $seen) {
                $seen = $sig; file_put_contents($markerFile, $sig);
                pending('SYNC', $C['music'] . '/' . $C['marker']);
            }
        }
    }
    if ($retryAt && time() >= $retryAt && $deadline === 0) {
        $retryAt = 0; $retrying = true;
        if ($C['mode'] === 'marker') rclone_refresh(false);
        pending('RETRY', $C['music']);
        $deadline = time();
    }
    if ($deadline && time() >= $deadline) {
        $n = $pendingCount; $pendingCount = 0; $pendingPaths = []; $deadline = 0;
        // keep the events file small: start a fresh watchexec right before the scan, which
        // covers anything that changed during the swap anyway
        if ($wx && @filesize($evFile) > 4 * 1024 * 1024) { stop_watchexec($wx); $wx = start_watchexec(); }
        $sig = $C['mode'] === 'marker' ? marker_sig() : '';
        $trigger = $retrying ? 'retry' : ($C['mode'] === 'events' ? 'change' : ($C['mode'] === 'marker' ? 'sync' : 'poll'));
        $retrying = false;
        after_scan(scan($trigger, $n), $sig);
    }
}
