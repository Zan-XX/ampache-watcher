#!/bin/sh
# Installs (or restores) the watcher and status page on this Mac, replacing the old shell watcher
# (com.you.ampache-watch). Run as yourself, not with sudo: sh mac/install.sh
# The read-only DB login (db.ini) is NOT in this folder on purpose; see db.ini.example.
set -e
cd "$(dirname "$0")/.."
D="$HOME/Library/Application Support/ampache-watch"
A="$D/app"
LA="$HOME/Library/LaunchAgents"
MUSIC="$HOME/Music/Music Collection"
U="gui/$(id -u)"

[ -f "$D/db.ini" ] || { echo "missing $D/db.ini (see db.ini.example)"; exit 1; }
mkdir -p "$A/watcher" "$A/status-page" "$D/run" "$D/old"
install -m 644 watcher/ampache-watch.php "$A/watcher/"
install -m 644 status-page/index.php status-page/api.php "$A/status-page/"
install -m 644 config/watch.mac.ini "$D/watch.ini"

for name in ampache-watch ampache-status; do
    sed -e "s#\[folder\]#$A#g" -e "s#\[home\]#$HOME#g" -e "s#\[mount point of the S3 bucket\]#$MUSIC#g" \
        "mac/local.$name.plist" > "$LA/local.$name.plist"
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
# bootout returns before the job has fully gone; clean up the watcher's leftovers the same way
/opt/homebrew/bin/php "$A/watcher/ampache-watch.php" "$D/watch.ini" --stop >/dev/null 2>&1 || true
sleep 1
for name in ampache-watch ampache-status; do
    launchctl bootstrap "$U" "$LA/local.$name.plist"
done
echo "Status page: http://127.0.0.1:8812"
