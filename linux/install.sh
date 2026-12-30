#!/bin/sh
# Installs (or restores) the watcher, status page and sync-music on the Alpine PC. Run with sudo.
# Needs: apk add php85 php85-mysqli watchexec rclone
# The read-only DB login (/etc/ampache-status/db.ini) is NOT in this folder on purpose;
# see db.ini.example for how to recreate it.
set -e
cd "$(dirname "$0")/.."
install -d -m 755 /usr/local/lib/ampache-watch /etc/ampache-watch /srv/ampache-status
install -m 644 watcher/ampache-watch.php /usr/local/lib/ampache-watch/
install -m 644 config/watch.alpine.ini /etc/ampache-watch/watch.ini
install -m 755 sync-music /usr/local/bin/sync-music
install -m 755 linux/ampache-watch.initd /etc/init.d/ampache-watch
install -m 755 linux/ampache-status.initd /etc/init.d/ampache-status
install -m 644 status-page/index.php status-page/api.php /srv/ampache-status/
rm -f /usr/local/bin/ampache-watch    # the old shell version
rc-update add ampache-watch default >/dev/null
rc-update add ampache-status default >/dev/null
rc-service ampache-watch restart
rc-service ampache-status restart
echo "Status page: http://127.0.0.1:8812"
