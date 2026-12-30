<?php
// JSON backend for the Ampache watcher status page.
//   api.php?part=live     - cheap, polled every second: watcher state and progress
//   api.php?part=library  - heavier, polled every ~15 s: library stats, sync check, history, log
// Every path can be overridden with an environment variable (see the service file).
declare(strict_types=1);

$cfg = [
    'run'    => getenv('AW_RUN')    ?: '/run/ampache-watch',       // live status dir written by the watcher
    'lib'    => getenv('AW_LIB')    ?: '/var/lib/ampache-watch',   // history.tsv, errors.log
    'log'    => getenv('AW_LOG')    ?: '/var/log/ampache-watch.log',
    'music'  => getenv('AW_MUSIC')  ?: '/home/you/Music',
    'db_ini' => getenv('AW_DB_INI') ?: '/etc/ampache-status/db.ini',
    // How often to walk the Music folder for the "left to sync" check:
    //   0 = on every refresh (fine for local disks), N = reuse the result for N seconds
    //   (a finished scan also refreshes it), off = never walk; use for network/S3 mounts.
    'disk_scan' => getenv('AW_DISK_SCAN') !== false ? getenv('AW_DISK_SCAN') : '0',
    'exts'   => 'mp3|mpc|m4p|m4a|aac|ogg|oga|wav|aif|aiff|rm|wma|asf|flac|opus|spx|ra|ape|shn|wv',
];

header('Content-Type: application/json');
header('Cache-Control: no-store');

// Key for comparing a path on disk with one stored by Ampache: Windows mixes \ and / and ignores case
function pkey(string $p): string { return PHP_OS_FAMILY === 'Windows' ? strtolower(str_replace('\\', '/', $p)) : $p; }

function status_values(string $dir): array {
    $out = [];
    foreach (glob("$dir/s/*") ?: [] as $f) {
        if (str_ends_with($f, '.tmp')) continue;
        $out[basename($f)] = (string) @file_get_contents($f);
    }
    return $out;
}

function db(array $cfg): ?mysqli {
    static $db = false;
    if ($db !== false) return $db;
    $ini = @parse_ini_file($cfg['db_ini']);
    if (!$ini) return $db = null;
    mysqli_report(MYSQLI_REPORT_OFF);
    $m = @new mysqli($ini['host'] ?? 'localhost', $ini['user'], $ini['password'], $ini['database'],
                     (int) ($ini['port'] ?? 3306), $ini['socket'] ?? null);
    if ($m->connect_errno) return $db = null;
    $m->set_charset('utf8mb4');
    return $db = $m;
}

function q(array $cfg, string $sql): array {
    $db = db($cfg);
    if (!$db) return [];
    $r = $db->query($sql);
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}

function tail_lines(string $file, int $n): array {
    $fh = @fopen($file, 'r');
    if (!$fh) return [];
    fseek($fh, 0, SEEK_END);
    $size = ftell($fh);
    $chunk = min($size, 64 * 1024);
    if ($chunk <= 0) { fclose($fh); return []; }
    fseek($fh, $size - $chunk);
    $data = fread($fh, $chunk);
    fclose($fh);
    $lines = preg_split('/\r?\n/', rtrim((string) $data));
    if ($chunk < $size) array_shift($lines);   // first line is probably partial
    return array_slice($lines, -$n);
}

function pid_alive(int $pid): bool {
    if ($pid <= 0) return false;
    if (is_dir('/proc/self')) return file_exists("/proc/$pid");          // Linux
    if (!function_exists('posix_kill')) return true;                       // can't tell; assume yes
    return @posix_kill($pid, 0) || posix_get_last_error() === 1;           // EPERM = exists, other owner
}

function live(array $cfg): array {
    $s = status_values($cfg['run']);
    $pid = (int) ($s['pid'] ?? 0);
    // a fresh heartbeat means alive; fall back to the PID where it's visible
    $hb = (int) ($s['heartbeat'] ?? 0);
    $alive = $hb ? (time() - $hb) < 20 : pid_alive($pid);
    $now = time();
    $out = ['now' => $now, 'alive' => $alive, 'status' => $s, 'db' => db($cfg) !== null];

    $state = $alive ? ($s['state'] ?? 'unknown') : 'stopped';
    $out['state'] = $state;

    // changes seen but not scanned yet
    $pending = tail_lines($cfg['run'] . '/pending.log', 40);
    $out['pending'] = array_values(array_filter(array_map(function ($l) {
        $p = explode("\t", $l, 2);
        if (count($p) < 2) return null;
        [$ev, $path] = array_pad(explode('|', $p[1], 2), 2, '');
        return ['t' => (int) $p[0], 'event' => $ev, 'path' => $path];
    }, $pending)));

    if ($state === 'scanning' && ($s['phase'] ?? '') === 'catalog') {
        // the watcher can't see inside Ampache's catalog pass, so count new rows ourselves
        $base = (int) ($s['add_baseline'] ?? 0);
        $r = q($cfg, "select count(*) n from song where id > $base");
        $out['catalog_added'] = (int) ($r[0]['n'] ?? 0);
        $r = q($cfg, "select file from song where id > $base order by id desc limit 1");
        $out['catalog_current'] = $r[0]['file'] ?? '';
    }
    if ($state === 'scanning' && ($s['phase'] ?? '') === 'rereading') {
        $queue = @file($cfg['run'] . '/queue.txt', FILE_IGNORE_NEW_LINES) ?: [];
        $done = (int) ($s['queue_done'] ?? 0);
        $out['queue_next'] = array_slice($queue, $done + 1, 8);
    }
    return $out;
}

// Lists the music files (path => size) under the Music folder, honouring the disk_scan setting.
function disk_walk(array $cfg): array {
    $mode = strtolower(trim((string) $cfg['disk_scan']));
    if ($mode === 'off' || !is_dir($cfg['music'])) return ['mode' => 'off'];
    $ttl = max(0, (int) $mode);
    $cache = sys_get_temp_dir() . '/ampache-status-disk-' . md5($cfg['music']) . '.json';
    if ($ttl > 0 && is_file($cache)) {
        $c = json_decode((string) @file_get_contents($cache), true);
        $lastScan = (int) @file_get_contents($cfg['run'] . '/s/last_scan_end');
        if ($c && time() - $c['at'] < $ttl && $c['at'] >= $lastScan) return $c + ['mode' => 'cached'];
    }
    $files = []; $formats = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cfg['music'], FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $ext = strtolower($f->getExtension());
        if (!preg_match('/^(' . $cfg['exts'] . ')$/', $ext)) continue;
        $files[pkey($f->getPathname())] = $f->getSize();
        $formats[$ext] = ($formats[$ext] ?? 0) + 1;
    }
    arsort($formats);
    $r = ['at' => time(), 'files' => $files, 'formats' => $formats];
    if ($ttl > 0) @file_put_contents($cache, json_encode($r, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    return $r + ['mode' => $ttl > 0 ? 'cached' : 'live'];
}

function library(array $cfg): array {
    $out = ['db' => db($cfg) !== null];

    $t = q($cfg, "select count(*) songs, coalesce(sum(size),0) bytes, coalesce(sum(time),0) secs,
                         count(distinct album) albums, count(distinct artist) artists,
                         sum(addition_time > unix_timestamp() - 7*86400) week,
                         sum(addition_time > unix_timestamp() - 30*86400) month
                  from song");
    $out['totals'] = $t[0] ?? null;
    $c = q($cfg, "select name, last_update, last_add, last_clean from catalog order by id limit 1");
    $out['catalog'] = $c[0] ?? null;

    $out['recent'] = q($cfg, "select s.title, s.file, s.addition_time added, s.update_time updated,
                                     ar.name artist, al.name album
                              from song s left join artist ar on ar.id = s.artist left join album al on al.id = s.album
                              order by s.addition_time desc, s.id desc limit 12");
    $out['recent_updated'] = q($cfg, "select s.title, s.file, s.update_time updated, ar.name artist
                              from song s left join artist ar on ar.id = s.artist
                              where s.update_time > 0 order by s.update_time desc limit 8");

    // what's on disk vs what Ampache knows about = files left to sync
    $walk = disk_walk($cfg);
    $disk = $walk['files'] ?? null;
    $formats = $walk['formats'] ?? [];
    if ($disk === null) {   // walking is off: take the format split from the library instead
        foreach (q($cfg, "select lower(substring_index(file, '.', -1)) ext, count(*) n from song group by ext") as $r)
            $formats[$r['ext']] = (int) $r['n'];
    }
    arsort($formats);
    $out['formats'] = $formats;
    $known = [];
    foreach (q($cfg, "select file, size from song") as $r) $known[pkey($r['file'])] = (int) $r['size'];
    $checked = $out['db'] && $disk !== null;
    $disk ??= [];
    $notIn = $checked ? array_keys(array_diff_key($disk, $known)) : [];
    $missing = $checked ? array_keys(array_diff_key($known, $disk)) : [];
    $stale = [];
    if ($checked) foreach ($disk as $p => $sz) if (isset($known[$p]) && $known[$p] !== $sz) $stale[] = $p;
    sort($notIn); sort($missing); sort($stale);
    $out['sync'] = [
        'disk' => count($disk), 'library' => count($known), 'checked' => $checked,
        'mode' => $walk['mode'], 'walked_at' => $walk['at'] ?? 0,
        'not_in_library' => count($notIn), 'missing_from_disk' => count($missing), 'stale' => count($stale),
        'lists' => ['not_in_library' => array_slice($notIn, 0, 50), 'missing_from_disk' => array_slice($missing, 0, 50),
                    'stale' => array_slice($stale, 0, 50)],
    ];

    $hist = [];
    foreach (tail_lines($cfg['lib'] . '/history.tsv', 40) as $l) {
        $p = explode("\t", $l);
        if (count($p) < 8 || !ctype_digit($p[0])) continue;
        $hist[] = array_combine(['start', 'end', 'trigger', 'events', 'added', 'removed', 'reread', 'errors'],
                                array_map(fn($v) => ctype_digit($v) ? (int) $v : $v, array_slice($p, 0, 8)));
    }
    $out['history'] = array_reverse($hist);

    $out['errors'] = array_reverse(array_map(function ($l) {
        $p = explode("\t", $l, 3);
        return ['when' => $p[0] ?? '', 'what' => $p[1] ?? '', 'msg' => $p[2] ?? ''];
    }, array_filter(tail_lines($cfg['lib'] . '/errors.log', 20))));

    $out['log_readable'] = is_readable($cfg['log']);
    $out['log'] = tail_lines($cfg['log'], 80);
    return $out;
}

$part = $_GET['part'] ?? 'live';
echo json_encode($part === 'library' ? library($cfg) : live($cfg),
                 JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
