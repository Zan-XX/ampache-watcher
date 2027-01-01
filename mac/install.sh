#!/bin/sh
# Installs (or updates) the watcher and status page on a Mac. Run as yourself, not with sudo:
#     sh mac/install.sh
# The first run creates watch.ini and db.ini in ~/Library/Application Support/ampache-watch. If
# something in them needs filling in, it says what and stops; edit them and run it again.
# Settings that already exist are never overwritten.
set -e
cd "$(dirname "$0")/.."
[ "$(id -u)" -ne 0 ] || { echo "Run this as yourself, not with sudo."; exit 1; }
D="$HOME/Library/Application Support/ampache-watch"
A="$D/app"
LA="$HOME/Library/LaunchAgents"
U="gui/$(id -u)"

# Homebrew is in /opt/homebrew on Apple silicon and /usr/local on Intel
BREW=/opt/homebrew
[ -x "$BREW/bin/php" ] || BREW=/usr/local
PHP="$BREW/bin/php"
[ -x "$PHP" ] || { echo "PHP not found. Install it with: brew install php"; exit 1; }

mkdir -p "$A/watcher" "$A/status-page" "$D/run" "$D/old" "$LA" "$HOME/Library/Logs"
if [ -f "$D/watch.ini" ]; then
    echo "keeping your $D/watch.ini"
else
    H=$(printf %s "$HOME" | sed 's/[\\&#]/\\&/g')    # characters sed would treat specially
    sed -e "s#/Users/you/#$H/#g" -e "s#/opt/homebrew/#$BREW/#g" config/watch.mac.ini > "$D/watch.ini"
    echo "created $D/watch.ini"
fi
if [ ! -f "$D/db.ini" ]; then
    (umask 077; sed 's#^socket = .*#socket = "/tmp/mysql.sock"#' db.ini.example > "$D/db.ini")
    echo "created $D/db.ini"
fi

# check the settings before touching the running services
"$PHP" mac/check-settings.php "$D/watch.ini" || {
    echo
    echo "Nothing was started or stopped. Fix the above, then run this again. Settings are in:"
    echo "  $D/"
    exit 1
}

install -m 644 watcher/ampache-watch.php "$A/watcher/"
install -m 644 status-page/index.php status-page/api.php "$A/status-page/"
for name in ampache-watch ampache-status; do
    "$PHP" mac/fill-plist.php "mac/local.$name.plist" "$D/watch.ini" "$A" "$HOME" "$PHP" > "$LA/local.$name.plist"
    plutil -lint "$LA/local.$name.plist" >/dev/null
done

# retire the old shell watcher (kept in $D/old for reference)
if [ -f "$LA/com.you.ampache-watch.plist" ]; then
    launchctl bootout "$U/com.you.ampache-watch" 2>/dev/null || true
    mv "$LA/com.you.ampache-watch.plist" "$D/old/"
    echo "old watcher stopped; its plist is in $D/old/"
fi

for name in ampache-watch ampache-status; do
    launchctl bootout "$U/local.$name" 2>/dev/null || true
done
# bootout returns before the job has fully gone, and loading it again too early fails with
# "Bootstrap failed: 5: Input/output error"
for name in ampache-watch ampache-status; do
    n=0
    while launchctl print "$U/local.$name" >/dev/null 2>&1 && [ $n -lt 20 ]; do sleep 1; n=$((n + 1)); done
done
"$PHP" "$A/watcher/ampache-watch.php" "$D/watch.ini" --stop >/dev/null 2>&1 || true
for name in ampache-watch ampache-status; do
    launchctl bootstrap "$U" "$LA/local.$name.plist"
done
echo "Status page: http://127.0.0.1:8812"
