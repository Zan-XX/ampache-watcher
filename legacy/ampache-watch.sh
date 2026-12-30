#!/bin/sh
# Watches ~/Music and updates the Ampache catalog shortly after changes settle.
# Live progress goes to $RUN (read by the status page on http://127.0.0.1:8812).
MUSIC=/home/you/Music
QUIET=30   # seconds with no changes before scanning
LIB=/var/lib/ampache-watch
STAMP=$LIB/last-scan
HIST=$LIB/history.tsv     # start end trigger events added removed reread errors
ERRS=$LIB/errors.log
RUN=/run/ampache-watch    # tmpfs: live status, one file per key in $RUN/s
EXTS='mp3|mpc|m4p|m4a|aac|ogg|oga|wav|aif|aiff|rm|wma|asf|flac|opus|spx|ra|ape|shn|wv'  # Ampache's catalog_file_pattern
EVENTS=close_write,moved_to,moved_from,delete,create
umask 022
mkdir -p "$LIB" "$RUN/s"
rm -f "$RUN"/s/* "$RUN/pending.log" "$RUN/queue.txt" "$RUN/fifo"
[ -f "$HIST" ] || printf 'start\tend\ttrigger\tevents\tadded\tremoved\treread\terrors\n' > "$HIST"
touch "$ERRS"

# st key value [key value ...] : publish status values (atomic per key)
st() {
    while [ $# -ge 2 ]; do
        printf '%s' "$2" > "$RUN/s/$1.tmp" && mv "$RUN/s/$1.tmp" "$RUN/s/$1"
        shift 2
    done
}
now() { date +%s; }
sql() { mariadb -N -B ampache -e "$1"; }
ampache() { (cd /srv/ampache && setpriv --reuid=nginx --regid=nginx --init-groups php85 bin/cli "$@") 2>&1 | sed 's/\x1b\[[0-9;]*m//g'; }

st pid $$ started "$(now)" quiet "$QUIET" music "$MUSIC" state starting

scan() {   # $1 = trigger (startup|change)
    t0=$(now); nev=$(grep -c . "$RUN/pending.log" 2>/dev/null); nev=${nev:-0}
    mv -f "$RUN/pending.log" "$RUN/last-trigger.log" 2>/dev/null
    errs=0
    st state scanning phase permissions pending 0 scan_started "$t0" trigger "$1" scan_events "$nev" \
       current "" queue_total 0 queue_done 0 add_expected 0 remove_expected 0 settle_deadline 0
    echo "$(date '+%F %T') scanning catalog ($1)"

    # Ampache runs as nginx; files only their owner can read would be skipped silently
    find "$MUSIC" -type f ! -perm -o=r -exec chmod o+r {} + -exec echo "made readable: {}" \;
    find "$MUSIC" -type d ! -perm -o=rx -exec chmod o+rx {} + -exec echo "made readable: {}" \;

    # Work out what the catalog pass will do, so progress can be shown against a total
    st phase comparing
    find "$MUSIC" -type f | grep -iE "\.($EXTS)\$" | LC_ALL=C sort > "$RUN/disk.txt"
    sql "select file from song where catalog=1" | LC_ALL=C sort > "$RUN/db.txt"
    add_exp=$(LC_ALL=C comm -23 "$RUN/disk.txt" "$RUN/db.txt" | grep -c .)
    rm_exp=$(LC_ALL=C comm -13 "$RUN/disk.txt" "$RUN/db.txt" | grep -c .)
    rm -f "$RUN/disk.txt" "$RUN/db.txt"
    base_id=$(sql "select coalesce(max(id),0) from song"); base_n=$(sql "select count(*) from song")
    # the status page counts songs with id > add_baseline to show add progress live
    st phase catalog catalog_started "$(now)" add_expected "$add_exp" remove_expected "$rm_exp" add_baseline "$base_id"

    touch "$STAMP.new"
    out=$(ampache run:updateCatalog -c -a -g)
    printf '%s\n' "$out" | grep -E 'Total|Removed|found|rror'
    printf '%s\n' "$out" | grep 'rror' | while IFS= read -r l; do printf '%s\tcatalog\t%s\n' "$(date '+%F %T')" "$l" >> "$ERRS"; done
    errs=$((errs + $(printf '%s\n' "$out" | grep -c 'rror')))
    added=$(sql "select count(*) from song where id > $base_id")
    removed=$((base_n + added - $(sql "select count(*) from song")))

    # -a only adds new files. Re-read songs that changed: modified since the last scan,
    # or edited with their date kept (their stored size no longer matches the file).
    st phase checking
    {
        [ -f "$STAMP" ] && find "$MUSIC" -type f -newer "$STAMP" | grep -iE "\.($EXTS)\$"
        sql "select size, file from song" | while IFS="$(printf '\t')" read -r size file; do
            [ -f "$file" ] && [ "$(stat -c %s "$file")" != "$size" ] && printf '%s\n' "$file"
        done
    } | sort -u > "$RUN/queue.txt"
    total=$(grep -c . "$RUN/queue.txt"); done_n=0
    st phase rereading queue_total "$total" queue_done 0 reread_started "$(now)"
    while IFS= read -r f; do
        st current "$f"
        echo "re-reading: $f"
        e=$(ampache run:updateCatalogFile -e -g Music "$f" | grep 'rror')
        if [ -n "$e" ]; then
            printf '%s\n' "$e"
            errs=$((errs + 1))
            printf '%s\t%s\t%s\n' "$(date '+%F %T')" "$f" "$(printf '%s' "$e" | head -1)" >> "$ERRS"
        fi
        done_n=$((done_n + 1)); st queue_done "$done_n"
    done < "$RUN/queue.txt"
    mv "$STAMP.new" "$STAMP"

    t1=$(now)
    printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$t0" "$t1" "$1" "$nev" "$added" "$removed" "$total" "$errs" >> "$HIST"
    st state idle phase "" current "" last_scan_end "$t1" last_scan_secs $((t1 - t0)) \
       last_added "$added" last_removed "$removed" last_reread "$total" last_errors "$errs"
}

# One long-running inotifywait feeds a FIFO, so no change is missed while a scan runs
mkfifo "$RUN/fifo"
inotifywait -m -q -r -e "$EVENTS" --format '%e|%w%f' "$MUSIC" > "$RUN/fifo" &
IW=$!
# Heartbeat for the status page (it can't see root's PID: /proc is mounted hidepid)
MAIN=$$
( while kill -0 "$MAIN" 2>/dev/null; do st heartbeat "$(now)"; sleep 5; done ) &
HB=$!
trap 'kill $IW $HB 2>/dev/null; st state stopped; exit' INT TERM
trap 'kill $IW $HB 2>/dev/null' EXIT
exec 3< "$RUN/fifo"
st inotify_pid "$IW"

record() {   # an event line "EVENTS|path" -> pending.log, push back the deadline
    printf '%s\t%s\n' "$(now)" "$1" >> "$RUN/pending.log"
    st settle_deadline $(( $(now) + QUIET )) pending "$(grep -c . "$RUN/pending.log")"
}

scan startup   # catch anything that changed while the service was off
while true; do
    st pending 0
    IFS= read -r ev <&3 || { echo "inotifywait stopped"; exit 1; }
    st state settling
    record "$ev"
    # wait for QUIET seconds of silence
    while IFS= read -r -t "$QUIET" ev <&3; do record "$ev"; done
    kill -0 "$IW" 2>/dev/null || { echo "inotifywait stopped"; exit 1; }
    scan change
done
