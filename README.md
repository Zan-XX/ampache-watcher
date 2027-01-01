# Ampache Watcher

Keeps an [Ampache](https://ampache.org) music server's library in sync with a music folder (local or an S3 bucket mounted with rclone), with a live status page. Plain PHP, runs on Linux (OpenRC and systemd), macOS, FreeBSD and Windows.

This folder has everything, for every system:

- **The watcher** (`watcher/ampache-watch.php`) keeps Ampache's library in step with the music
  folder: songs you add, change or delete show up in Ampache on their own.
- **The status page** (`status-page/`) is a localhost website, **http://127.0.0.1:8812**, that
  shows live what the watcher is doing: files left, the current file, progress, history,
  library stats, errors and the log.
- **`sync-music`** uploads the music to S3 and tells the other machines to rescan.

The watcher and page are plain PHP (sync-music is a small shell / Command Prompt script around rclone). The same
files run on Linux, macOS, FreeBSD and Windows. Each machine only adds its own settings file
(`watch.ini`) and the start-at-boot files for its system.

---

## How the machines fit together

- **The Alpine PC holds the real music files** (`~/Music`). Music is edited there.
- **`sync-music`** uploads `~/Music` to `S3:my-music-bucket` (the same `rclone sync` as before),
  then uploads a tiny `.ampache-sync` marker file **last**.
- **The other machines only mount the bucket**, so the files take no space there. A mount is
  never told about changes made from another computer, so in `marker` mode their watchers check
  the marker about once a minute instead. When it changes, they rescan. That's one tiny read per minute, not a
  walk of the whole bucket.

Each machine picks one of these in `watch.ini` (`[watch] mode`):

| mode | Use on | How changes are noticed |
|---|---|---|
| `events` | the machine with the real files | **watchexec**, which uses each system's own notifications: inotify (Linux), FSEvents (macOS), kqueue (FreeBSD), ReadDirectoryChangesW (Windows) |
| `marker` | machines that mount the S3 bucket | checks the `.ampache-sync` file every `poll_interval` seconds |
| `poll` | mounted buckets without `sync-music`, or anywhere watchexec doesn't work | a full rescan every `poll_interval` seconds |

### What a scan does

After a change, the watcher waits for `quiet` (30) seconds with no further changes, then:

1. **Permissions** (if `fix_permissions`): makes files readable by the web server user.
2. **Compare**: lists the music files on disk and the songs in Ampache. This gives how many songs
   will be added and removed.
3. **Catalog pass**: `bin/cli run:updateCatalog -c -a -g <catalog>` (removes deleted songs, adds
   new ones, fetches art). The page shows live progress by counting songs added since the pass
   started.
4. **Find changes**: songs whose file was modified since the last scan, or whose size no longer
   matches.
5. **Re-read changed**: `run:updateCatalogFile -e` once per file, with an exact per-file count and
   current file.

A changed song is one whose size or date differs from the previous scan's file list
(`[paths] lib/files.json`), whose date is newer than the last scan, or whose size no longer matches
Ampache's. The file list catches edits that reach a mount after its last scan but carry an older date.

Safety: if the music folder has no music files (or, in `marker` mode, no marker file), the scan stops
before touching the catalog. An unmounted bucket looks like an empty folder, and the catalog clean
would otherwise delete every song. In `marker` mode a failed scan is retried at the next check.

---

### When a scan fails

For example: the database is down, the bucket isn't mounted, or rclone's control socket is
gone. The watcher retries by itself after 1, 2, 4, 8 and 16 minutes, then every 30 minutes
(the steps start at `poll_interval` if that's longer than a minute). It goes back to normal as
soon as a scan works. During the wait, the status page shows "Last scan failed" with the time of
the next try, and the reason is under Errors. A watcher restart also tries again straight away.
New file changes on the machine with the real files still start a scan straight away.

## Folder layout

| Path | What it is |
|---|---|
| `watcher/ampache-watch.php` | **The watcher**: `php ampache-watch.php watch.ini` (add `--stop` to stop it) |
| `status-page/index.php`, `api.php` | **The status page**: `php -S 127.0.0.1:8812 -t status-page` |
| `sync-music` / `windows\sync-music.cmd` | Upload to S3, marker last (`--dry-run` only compares) |
| `config/watch.alpine.ini` | The Alpine PC's real settings (no passwords in it) |
| `config/watch.mac.ini` | Starting settings that `mac/install.sh` copies into place |
| `config/watch.mac.ini.example` | Template for setting up a Mac by hand |
| `config/watch.freebsd.ini.example` | Template for FreeBSD |
| `config/watch.windows.ini.example` | Template for Windows |
| `db.ini.example` | The read-only database login (the real one is never stored here) |
| `linux/` | OpenRC services + `install.sh` (Alpine). `linux/systemd/` has units for systemd distributions |
| `mac/` | launchd files + `install.sh` and its two helper scripts |
| `freebsd/` | rc.d scripts |
| `windows/` | Command Prompt (`.cmd`) files: settings, boot tasks, stop, sync-music. No PowerShell |
| `legacy/ampache-watch.sh` | The old shell-only watcher, for reference |

Keep this folder as the master copy. Edit here, then reinstall (on Alpine: `sudo sh linux/install.sh`).

---

## Setup that's the same on every system

**1. Install the requirements.** PHP 8 with the `mysqli` extension, plus watchexec if you use
`events` mode. Each system's commands are below.

**2. Create the read-only database user** (once per Ampache database), as an admin in
MariaDB/MySQL:

```sql
CREATE USER 'ampache_status'@'localhost' IDENTIFIED BY '<pick a password>';
GRANT SELECT ON ampache.song    TO 'ampache_status'@'localhost';
GRANT SELECT ON ampache.album   TO 'ampache_status'@'localhost';
GRANT SELECT ON ampache.artist  TO 'ampache_status'@'localhost';
GRANT SELECT ON ampache.catalog TO 'ampache_status'@'localhost';
```

Then copy `db.ini.example` to the `db.ini` path named in your `watch.ini` and put the password in
it. Make it readable only by you (or root and you). If there's no database socket at the given
path, replace the `socket` line with `host = "127.0.0.1"` and `port = 3306`.

**3. Write `watch.ini`** from the template for your system. Settings:

| Section / key | Meaning |
|---|---|
| `[music] path` | music folder (or where the bucket is mounted) |
| `[music] extensions` | file types Ampache imports (its `catalog_file_pattern`) |
| `[ampache] dir` | Ampache folder, the one containing `bin/cli` |
| `[ampache] php` | PHP binary used to run Ampache's CLI |
| `[ampache] run_as` | command prefix to run the CLI as the web server user (e.g. `setpriv ...`, `sudo -n -u www`); empty = same user as the watcher |
| `[ampache] catalog` | catalog name (`select id, name from catalog;`) |
| `[ampache] db_ini` | read-only DB login from step 2 |
| `[watch] mode` | `events`, `marker` or `poll` (see above) |
| `[watch] quiet` | seconds without changes before scanning (30) |
| `[watch] poll_interval` | seconds between marker checks or polls (60) |
| `[watch] marker` | marker file name (`.ampache-sync`) |
| `[watch] watchexec` | full path to watchexec |
| `[watch] startup_scan` | scan once when the watcher starts. On a mount this walks the bucket once; set false to wait for the next sync instead |
| `[watch] fix_permissions` | make files readable by the web server user (Unix, real files only) |
| `[watch] rclone_rc` | an rclone mount's control socket (or `http://` rc URL). Before each marker check the watcher refreshes the mount's top folder, and before each scan the whole listing, so the mount's directory cache (`--dir-cache-time`) can't hide a sync. Empty = off |
| `[watch] rclone` | path to rclone, for `rclone_rc` |
| `[watch] timezone` | e.g. `America/New_York`. Optional where the system timezone can be read (Linux, macOS, FreeBSD); needed on Windows |
| `[paths] run` | live status folder the page reads |
| `[paths] lib` | history, errors and scan stamp |

**4. Try it in a terminal first:** `php watcher/ampache-watch.php /path/to/watch.ini`. It should
print `ampache-watch starting: mode ...` and then the startup scan. Press Ctrl+C to stop it, then
run the same command with `--stop` to clean up its watchexec.

**5. Install the start-at-boot files** for the system (below).

**6. Status page settings** are environment variables, set in the service files:

| Variable | Alpine default | Meaning |
|---|---|---|
| `AW_RUN` | `/run/ampache-watch` | same as `[paths] run` |
| `AW_LIB` | `/var/lib/ampache-watch` | same as `[paths] lib` |
| `AW_LOG` | `/var/log/ampache-watch.log` | watcher log shown at the bottom |
| `AW_MUSIC` | `/home/you/Music` | music folder |
| `AW_DB_INI` | `/etc/ampache-status/db.ini` | read-only DB login |
| `AW_DISK_SCAN` | `0` | "left to sync" check: `0` = list the folder on every refresh, `N` = reuse for N seconds, **`off` = never (use on S3 mounts)** |

---

## Alpine Linux (this PC: real files, `events`)

Everything is already installed. To reinstall or restore:

```sh
sudo apk add php85 php85-mysqli watchexec rclone
sudo sh linux/install.sh        # copies everything into place and restarts both services
```

- `install.sh` puts the watcher in `/usr/local/lib/ampache-watch/`, `config/watch.alpine.ini` as
  `/etc/ampache-watch/watch.ini`, the page in `/srv/ampache-status/`, and `sync-music` in
  `/usr/local/bin/`.
- The watcher runs as root (OpenRC `ampache-watch`), so it can run the CLI as `nginx` and fix
  permissions. The page runs as your user (OpenRC `ampache-status`).
- The DB login `/etc/ampache-status/db.ini` (root:you, 640) isn't copied by `install.sh`.
  Recreate it with step 2 above if it's lost.
- Logs: `/var/log/ampache-watch.log`, `/var/log/ampache-status.log`. History:
  `/var/lib/ampache-watch/`.
- `sync-music` replaces running `rclone sync . S3:my-music-bucket` by hand.

## Other Linux distributions

- **Install:** PHP 8 + mysqli + watchexec from the package manager, e.g. Debian/Ubuntu:
  `apt install php-cli php-mysql`. If watchexec isn't packaged, use the static Linux build from
  github.com/watchexec/watchexec/releases.
- **Copy the files into place:**
  - `watcher/ampache-watch.php` to `/usr/local/lib/ampache-watch/`
  - your `watch.ini` to `/etc/ampache-watch/`
  - `status-page/*` to `/srv/ampache-status/`
- **OpenRC:** use `linux/*.initd` as on Alpine. Change `php85` to the distribution's PHP binary.
- **systemd:** edit and copy `linux/systemd/*.service` to `/etc/systemd/system/`, then
  `systemctl enable --now ampache-watch ampache-status`. systemd stops watchexec along with the
  watcher.
- **On a machine that mounts the bucket:** `mode = "marker"`, `fix_permissions = false`, and
  `AW_DISK_SCAN=off` for the page.

## macOS (mounts the bucket, `poll`)

**With the installer:**

1. `brew install php` (Homebrew's PHP includes mysqli). Mount the bucket, and create the database
   user (step 2 above).
2. Run `sh mac/install.sh` as yourself, not with sudo. The first run creates `watch.ini` and
   `db.ini` in `~/Library/Application Support/ampache-watch/`, then lists anything that still needs
   filling in, such as the database password or Ampache's folder.
3. Edit those files and run it again. Once everything checks out, it copies the watcher and page to
   `~/Library/Application Support/ampache-watch/app/` and starts both launchd jobs.

Run it again after updating this folder. It never overwrites an existing `watch.ini` or `db.ini`.

The Mac settings use `mode = "poll"` with a scan every hour, so new music shows up by itself. If
you upload with `sync-music`, `mode = "marker"` with `poll_interval = 60` notices it sooner. If
the bucket is an rclone mount started with `--rc`, set `rclone_rc` to its control socket.

**By hand:**


1. `brew install php` (plus `watchexec` for `events` mode; Homebrew's PHP includes mysqli).
2. Copy this folder to the Mac, e.g. `~/ampache-watch-status`.
3. `mkdir -p ~/Library/Application\ Support/ampache-watch`. Copy
   `config/watch.mac.ini.example` there as `watch.ini` and fill in the `<...>` parts. Do the same
   with `db.ini` (step 2 above).
4. Test in the terminal (step 4 above).
5. Unload the Mac's old watcher, if it has one.
6. Fill in the `[...]` parts of `mac/local.ampache-watch.plist` and
   `mac/local.ampache-status.plist`, copy them to `~/Library/LaunchAgents/`, then load each:
   `launchctl bootstrap gui/$(id -u) ~/Library/LaunchAgents/local.ampache-watch.plist` (and the
   same for `local.ampache-status.plist`). To stop: `launchctl bootout gui/$(id -u)/local.ampache-watch`.
   launchd stops the watcher's whole process group, watchexec included.
7. Open http://127.0.0.1:8812. It should show the startup scan.

- If the Mac's Ampache CLI must run as the web server's user, set `run_as`, e.g.
  `"sudo -n -u _www"` (needs a sudoers rule).
- Mount caching can delay seeing a new marker by the mount's directory-cache time. With
  `rclone mount`, the default `--dir-cache-time` is 5 minutes.
- The Mac runs Ampache 7.9.8. The columns used here exist there too. Check once with
  `describe song`.

## FreeBSD

1. `pkg install php84 php84-mysqli watchexec` (use whichever PHP version Ampache needs).
2. Copy the files into place:
   - `watcher/ampache-watch.php` to `/usr/local/lib/ampache-watch/`
   - `status-page/*` to `/usr/local/www/ampache-status/`
   - `config/watch.freebsd.ini.example`, filled in, to `/usr/local/etc/ampache-watch/watch.ini`
3. Install the services:
   ```sh
   cp freebsd/ampache_watch freebsd/ampache_status /usr/local/etc/rc.d/
   chmod 555 /usr/local/etc/rc.d/ampache_watch /usr/local/etc/rc.d/ampache_status
   sysrc ampache_watch_enable=YES ampache_status_enable=YES ampache_status_user=<you>
   sysrc ampache_status_env="AW_RUN=/var/run/ampache-watch AW_LIB=/var/db/ampache-watch AW_LOG=/var/log/ampache-watch.log AW_MUSIC=/home/<you>/Music AW_DB_INI=/usr/local/etc/ampache-status/db.ini"
   service ampache_watch start && service ampache_status start
   ```
- The rc.d stop also runs `--stop`, so watchexec goes with it.
- kqueue (which watchexec uses on FreeBSD) needs one open file per watched file. If watchexec
  fails on a large library, raise `kern.maxfiles` / the user's open-files limit, or use
  `mode = "poll"`.
- `run_as = "sudo -n -u www"` needs `pkg install sudo`.

## Windows

Everything here uses Command Prompt (`.cmd` files). No PowerShell is needed.

1. Install:
   - **PHP 8** from windows.php.net (the "Non Thread Safe" zip, unzipped to e.g. `C:\php`).
     Copy `php.ini-production` to `php.ini` and remove the `;` in front of `extension=mysqli`.
   - **watchexec:** the Windows zip from github.com/watchexec/watchexec/releases (e.g.
     `C:\Tools\watchexec\watchexec.exe`).
   - **rclone,** if you'll use sync-music or mount the bucket (`rclone mount` needs WinFsp).
2. `mkdir C:\ProgramData\ampache-watch`. Put `watch.ini` there (from
   `config\watch.windows.ini.example`; use forward slashes in paths) and `db.ini`.
3. Edit `windows\settings.cmd`: the PHP path, the data folder, the music folder, and
   `DISK_SCAN=off` if the music is a mounted bucket.
4. Test in a Command Prompt (step 4 above):
   `C:\php\php.exe watcher\ampache-watch.php C:\ProgramData\ampache-watch\watch.ini`
5. Open Command Prompt with **Run as administrator**, go to this folder's `windows` folder, and
   run `install-tasks.cmd`. It registers two scheduled tasks (`ampache-watch`, `ampache-status`)
   that start at boot, run as you with no window, and restart the watcher or page if it stops
   (`ampache-watch.cmd` and `ampache-status.cmd` loop).

| Command (in `windows\`) | Does |
|---|---|
| `install-tasks.cmd` | register and start both tasks (as administrator) |
| `ampache-stop.cmd` | stop both, including the watcher's watchexec (as administrator) |
| `schtasks /Run /TN ampache-watch` | start the watcher again (same for `ampache-status`) |
| `schtasks /Delete /TN ampache-watch /F` | remove a task |
| `sync-music.cmd [--dry-run]` | only if Windows ever holds the real files |

- Logs are in the data folder: `ampache-watch.log`, `ampache-status.log`.
- Paths compare correctly even though Windows mixes `\` and `/` and ignores case.
- Keep the PHP path free of parentheses (not `C:\Program Files (x86)\...`); Command Prompt's
  `if` blocks trip over them.

## Haiku (partial)

PHP is available from HaikuDepot, so the watcher and the page run. watchexec doesn't support
Haiku's change notifications, so use `mode = "marker"` or `"poll"`. The bigger question is
Ampache itself: it needs a web server, PHP 8.5 and MariaDB on Haiku. Start the watcher and page
from `~/config/settings/boot/UserBootscript`, each with `&` at the end.

---

## Uninstalling

Uninstalling never touches your music, the S3 bucket, or Ampache and its library. Ampache just
stops updating by itself.

The commands below use the default locations from this README. If you chose other paths in
`watch.ini` or the service files, change them to match. They also delete `watch.ini`, `db.ini`
(the database password) and the scan history, so copy anything you want to keep first. Always
stop the services **before** deleting files: on some systems, stopping uses the watcher script.

### Alpine and other OpenRC systems

```sh
sudo rc-service ampache-status stop
sudo rc-service ampache-watch stop
sudo rc-update del ampache-status default
sudo rc-update del ampache-watch default
sudo rm -f /etc/init.d/ampache-watch /etc/init.d/ampache-status /usr/local/bin/sync-music
sudo rm -rf /usr/local/lib/ampache-watch /srv/ampache-status /etc/ampache-watch \
    /etc/ampache-status /var/lib/ampache-watch /run/ampache-watch
sudo rm -f /var/log/ampache-watch.log /var/log/ampache-status.log
```

To keep using `sync-music`, leave `/usr/local/bin/sync-music` out of the `rm` line.

### Linux with systemd

```sh
sudo systemctl disable --now ampache-watch ampache-status
sudo rm -f /etc/systemd/system/ampache-watch.service /etc/systemd/system/ampache-status.service
sudo systemctl daemon-reload
sudo rm -rf /usr/local/lib/ampache-watch /srv/ampache-status /etc/ampache-watch \
    /etc/ampache-status /var/lib/ampache-watch /run/ampache-watch
sudo rm -f /var/log/ampache-watch.log
```

### macOS

Run as yourself, not with sudo:

```sh
launchctl bootout gui/$(id -u)/local.ampache-watch
launchctl bootout gui/$(id -u)/local.ampache-status
rm -f ~/Library/LaunchAgents/local.ampache-watch.plist ~/Library/LaunchAgents/local.ampache-status.plist
rm -rf ~/Library/Application\ Support/ampache-watch
rm -f ~/Library/Logs/ampache-watch.log ~/Library/Logs/ampache-status.log
```

`No such process` from `bootout` means that job wasn't loaded; carry on. If `mac/install.sh`
replaced an older watcher, its plist is in `~/Library/Application Support/ampache-watch/old/`;
copy it out before the `rm -rf` if you want it back.

### FreeBSD

As root:

```sh
service ampache_status stop
service ampache_watch stop
sysrc -x ampache_watch_enable ampache_status_enable ampache_status_user ampache_status_env
rm -f /usr/local/etc/rc.d/ampache_watch /usr/local/etc/rc.d/ampache_status
rm -rf /usr/local/lib/ampache-watch /usr/local/www/ampache-status /usr/local/etc/ampache-watch \
    /usr/local/etc/ampache-status /var/db/ampache-watch /var/run/ampache-watch
rm -f /var/log/ampache-watch.log
```

### Windows

In a Command Prompt opened with **Run as administrator**, from this folder's `windows` folder:

```bat
ampache-stop.cmd
schtasks /Delete /TN ampache-watch /F
schtasks /Delete /TN ampache-status /F
rmdir /S /Q C:\ProgramData\ampache-watch
```

If `rmdir` says a file is in use, or http://127.0.0.1:8812 still opens, a `php.exe` is still
running: restart the PC and run the `rmdir` line again.

### Haiku

Remove the watcher and page lines from `~/config/settings/boot/UserBootscript`, restart, then
delete the folders you set as `[paths] run` and `lib`, plus `watch.ini` and `db.ini`.

### Last steps on any system (optional)

- **Database user:** remove it as an admin in MariaDB/MySQL, unless another machine's watcher
  uses the same database: `DROP USER 'ampache_status'@'localhost';`
- **Marker file:** once no machine uses `marker` mode, delete it from the bucket with
  `rclone deletefile S3:my-music-bucket/.ampache-sync` (use your bucket's name).
- **Packages:** PHP, watchexec and rclone are left installed. Ampache needs PHP, and rclone may be
  mounting your bucket, so remove only what nothing else uses.
- **This folder:** delete it last. On Windows, and on a Mac set up by hand, the services run
  straight from it.

---

## How well each part has been tested

| | Tested |
|---|---|
| Alpine (watcher, page, sync-music `--dry-run`, add / change / delete, stop and restart, event-file rotation, marker mode) | Yes, on this PC |
| macOS (`mac/install.sh` first run, settings checks, reinstall, launchd jobs, page, `poll` mode) | Yes, on an Apple silicon Mac |
| systemd units, FreeBSD rc.d scripts | Written to each system's documented format, syntax-checked. Not run on those systems yet |
| Uninstall steps | Written from what each installer creates. Not run yet |
| Windows `.cmd` files | Written but not run (there's no Windows here). The PHP code avoids the known Windows problems (see below) |

Built in for Windows and the BSDs:
- The watcher never waits on process pipes, which don't work with `stream_select()` on Windows.
  watchexec and Ampache's CLI write to files that the watcher reads.
- It uses `NUL` on Windows and `/dev/null` elsewhere.
- Status files are replaced safely even when the page has one open.
- Paths are compared with `\`/`/` and case normalized on Windows.
- The process check works with `/proc` (Linux), `ps -p` (macOS, FreeBSD) and `tasklist` (Windows).

## Troubleshooting

- **Mac: `Bootstrap failed: 5: Input/output error`:** the job is usually already loaded. Check with
  `launchctl list | grep ampache`. To restart it, e.g. after editing `watch.ini`:
  `launchctl kickstart -k gui/$(id -u)/local.ampache-watch`. After editing a plist, run
  `launchctl bootout gui/$(id -u)/local.ampache-watch`, wait a few seconds, then `bootstrap` again.
- **Mac: the second column of `launchctl list` isn't 0:** the job stopped with an error. The reason
  is in `~/Library/Logs/ampache-watch.log`.
- **Page says "Not running":** the watcher's heartbeat (written every 5 s) is older than 20 s.
  Check the watcher log.
- **Page says it can't reach the database:** check `db.ini` (the page reads it as the page's user).
- **Wrong times in the log:** set `[watch] timezone`.
- **A song is missing from Ampache on Linux:** it may be readable only by its owner. Keep
  `fix_permissions = true` on the machine with the real files.
- **A Mac or other mount doesn't pick up a sync:** check that the marker updated
  (`cat <mount>/.ampache-sync`) and allow for the mount's directory-cache time.
