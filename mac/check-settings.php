<?php
// Used by install.sh: checks watch.ini and the db.ini it names, and lists everything to fix.
// Usage: php check-settings.php /path/to/watch.ini
declare(strict_types=1);
$ini = @parse_ini_file($argv[1], true, INI_SCANNER_TYPED);
if (!$ini) { echo "- watch.ini can't be read; check its quotes\n"; exit(1); }
$get = fn(string $s, string $k): string => trim((string) ($ini[$s][$k] ?? ''));
$bad = [];
if (!is_dir($get('music', 'path')))
    $bad[] = "watch.ini, [music] path: no folder at \"{$get('music', 'path')}\"";
if (!is_file($get('ampache', 'dir') . '/bin/cli'))
    $bad[] = "watch.ini, [ampache] dir: no bin/cli in \"{$get('ampache', 'dir')}\"";
if (!is_executable($get('ampache', 'php')))
    $bad[] = "watch.ini, [ampache] php: no program at \"{$get('ampache', 'php')}\"";
if ($get('watch', 'mode') === 'events' && !is_executable($get('watch', 'watchexec')))
    $bad[] = "watch.ini, [watch] watchexec: not found (brew install watchexec)";
foreach (['run', 'lib'] as $k)
    if (!str_starts_with($get('paths', $k), '/')) $bad[] = "watch.ini, [paths] $k: needs a full path";

$d = is_file($get('ampache', 'db_ini')) ? @parse_ini_file($get('ampache', 'db_ini')) : false;
if (!$d) $bad[] = "watch.ini, [ampache] db_ini: can't read \"{$get('ampache', 'db_ini')}\"";
elseif (str_starts_with((string) ($d['password'] ?? ''), '<')) $bad[] = 'db.ini: put in the password of the read-only database user (README, step 2)';
else try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $m = new mysqli($d['host'] ?? 'localhost', $d['user'] ?? '', $d['password'] ?? '', $d['database'] ?? '',
                    (int) ($d['port'] ?? 3306), $d['socket'] ?? null);
    $m->set_charset('utf8mb4');
    $names = array_column($m->query('select name from catalog')->fetch_all(MYSQLI_ASSOC), 'name');
    if (!in_array($get('ampache', 'catalog'), $names, true))
        $bad[] = "watch.ini, [ampache] catalog: Ampache has no \"{$get('ampache', 'catalog')}\"; it has: " . (implode(', ', $names) ?: 'none yet');
} catch (Throwable $e) { $bad[] = 'db.ini: can\'t use the database: ' . $e->getMessage(); }

foreach ($bad as $b) echo "- $b\n";
exit($bad ? 1 : 0);
