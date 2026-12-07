#!/bin/sh
# Copy ZFS Navigator to a FreeBSD host and install it there (needs ssh access and doas).
#
#   ./deploy.sh HOST           install index.php and collect.php (lint-checked first)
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

TMP=/tmp/zfs-navigator-deploy.$$
ssh "$HOST" "mkdir -p $TMP"
scp -q index.php collect.php zfs-navigator.conf zfs-navigator.cron "$HOST:$TMP/"

ssh "$HOST" "TMP=$TMP SETUP='$SETUP' sh -s" <<'EOF'
set -eu
trap 'rm -rf "$TMP"' EXIT
cd "$TMP"
php -l index.php >/dev/null
php -l collect.php >/dev/null
doas install -d -m 755 /usr/local/www/data/zfs /usr/local/libexec/zfs-navigator
doas install -m 644 -o root -g wheel index.php /usr/local/www/data/zfs/index.php
doas install -m 644 -o root -g wheel collect.php /usr/local/libexec/zfs-navigator/collect.php
echo "installed index.php and collect.php"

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
