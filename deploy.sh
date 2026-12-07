#!/bin/sh
# Copy ZFS Navigator to a FreeBSD host and install it there (needs ssh access and doas).
#
#   ./deploy.sh HOST           install the pages, lib/ and collect.php (each lint-checked first)
#   ./deploy.sh HOST --setup   also create the cache/data directories, install the lighttpd
#                              include and the cron entry, hook the include into
#                              lighttpd.conf if it isn't already, and restart lighttpd
#
# Packages (php84, php84-gd, rrdtool, lighttpd) are not installed for you; see README.md.
set -eu

[ $# -ge 1 ] || { echo "usage: $0 HOST [--setup]" >&2; exit 2; }
HOST=$1
SETUP=${2:-}
cd "$(dirname "$0")"

# The web app: one file per page, and the shared includes in lib/.
PAGES="index.php dataset.php pool.php health.php schedule.php"
LIBS="lib/*.php"

TMP=/tmp/zfs-navigator-deploy.$$
ssh "$HOST" "mkdir -p $TMP/lib"
scp -q $PAGES collect.php zfs-navigator.conf zfs-navigator.cron "$HOST:$TMP/"
scp -q $LIBS "$HOST:$TMP/lib/"

ssh "$HOST" "TMP=$TMP SETUP='$SETUP' PAGES='$PAGES' sh -s" <<'EOF'
set -eu
trap 'rm -rf "$TMP"' EXIT
cd "$TMP"
for f in $PAGES lib/*.php collect.php; do php -l "$f" >/dev/null; done
WEB=/usr/local/www/data/zfs
doas install -d -m 755 $WEB $WEB/lib /usr/local/libexec/zfs-navigator
for f in $PAGES; do doas install -m 644 -o root -g wheel "$f" "$WEB/$f"; done
doas rm -f $WEB/lib/*.php                     # no stale includes from an older version
for f in lib/*.php; do doas install -m 644 -o root -g wheel "$f" "$WEB/$f"; done
doas install -m 644 -o root -g wheel collect.php /usr/local/libexec/zfs-navigator/collect.php
echo "installed $PAGES, lib/ and collect.php"

if [ "$SETUP" = --setup ]; then
    doas install -d -m 750 -o www -g www /var/cache/zfs-navigator
    doas install -d -m 755 -o www -g www /var/db/zfs-navigator
    doas install -d -m 755 /usr/local/etc/lighttpd/conf.d /usr/local/etc/cron.d
    doas install -m 644 -o root -g wheel zfs-navigator.conf /usr/local/etc/lighttpd/conf.d/zfs-navigator.conf
    doas install -m 644 -o root -g wheel zfs-navigator.cron /usr/local/etc/cron.d/zfs-navigator
    CONF=/usr/local/etc/lighttpd/lighttpd.conf
    LINE='include "/usr/local/etc/lighttpd/conf.d/zfs-navigator.conf"'
    if ! grep -qF "$LINE" "$CONF"; then
        printf '%s\n' "$LINE" | doas tee -a "$CONF" >/dev/null
        echo "added the include to $CONF"
    fi
    doas service lighttpd restart
    echo "setup done"
fi
EOF
