#!/bin/sh
#
# Build a FreeBSD package (zfs-navigator-<version>.pkg) from this checkout.
#
#   packaging/build-pkg.sh
#
# Run it on FreeBSD with the dependencies installed, since the package records the versions
# it was built against:
#
#   pkg install lighttpd php84 php84-gd rrdtool
#
# Environment:
#   PHP_VERSION  PHP to depend on, as "84" (default: the build host's `php`)
#   BUILD_VERSION
#                the version to build (default: what packaging/version.sh prints). Set it when
#                building from a copy without .git, where a pre-release can't be told apart
#   OUTDIR       where the .pkg goes (default: dist/)
#
# Every PHP file is lint-checked first. `pkg create` only exists on FreeBSD: elsewhere the
# script stops after staging (useful for checking the layout) and writes a tarball instead.
#
set -eu

PKGNAME=zfs-navigator
PREFIX=/usr/local
WWWDIR=$PREFIX/www/zfs-navigator
LIBEXECDIR=$PREFIX/libexec/zfs-navigator

TOP=$(cd "$(dirname "$0")/.." && pwd)
cd "$TOP"                                 # globs below (lib/*.php) are relative to the checkout
RELEASE=$(cat "$TOP/VERSION")
WORK="$TOP/build/pkg"
STAGE="$WORK/stage"
OUTDIR=${OUTDIR:-$TOP/dist}

if ! echo "$RELEASE" | grep -qxE '0\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)'; then
    echo "error: VERSION is $RELEASE; it must be 0.MINOR.PATCH, below 1.0 (see CLAUDE.md)" >&2
    exit 1
fi
BUILD_VERSION=${BUILD_VERSION:-$("$TOP/packaging/version.sh")}
if [ "$BUILD_VERSION" != "$RELEASE" ] &&
    ! echo "${BUILD_VERSION#"$RELEASE"}" | grep -qxE -e '-pre\.(0|[1-9][0-9]*)\+[0-9a-f]+'; then
    echo "error: BUILD_VERSION is $BUILD_VERSION, which isn't $RELEASE or a pre-release of it" >&2
    exit 1
fi
# The package's version is in the ports style, as the ports tree would convert it: 0.4.0-pre.12
# becomes 0.4.0.p.12 (pkg takes what follows the last hyphen for the version, and would sort the
# original below 0.3). The commit doesn't fit that style, so the full version is an annotation.
VERSION=$(echo "$BUILD_VERSION" | sed -e 's/+.*//' -e 's/-pre\./.p./')

ON_FREEBSD=no
if [ "$(uname -s)" = FreeBSD ] && command -v pkg >/dev/null 2>&1; then
    ON_FREEBSD=yes
fi

# --- lint ------------------------------------------------------------------
PAGES="index.php dataset.php pool.php health.php schedule.php"
if command -v php >/dev/null 2>&1; then
    for f in $PAGES lib/*.php collect.php; do
        php -l "$TOP/$f" >/dev/null || { echo "error: $f does not lint" >&2; exit 1; }
    done
else
    echo "warning: no php here, so the PHP files were not lint-checked" >&2
fi

# --- dependency names and versions -------------------------------------------
if [ -z "${PHP_VERSION:-}" ]; then
    if command -v php >/dev/null 2>&1; then
        PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION, PHP_MINOR_VERSION;')
    else
        PHP_VERSION=84
    fi
fi
PHP_PKG="php$PHP_VERSION"          # php84
PHPGD_PKG="php$PHP_VERSION-gd"     # php84-gd

dep_version() {
    if [ "$ON_FREEBSD" = yes ]; then
        v=$(pkg query '%v' "$1") || {
            echo "error: $1 is not installed on this host (pkg install $1)" >&2
            exit 1
        }
        echo "$v"
    else
        echo 0
    fi
}
LIGHTTPD_V=$(dep_version lighttpd)
PHP_V=$(dep_version "$PHP_PKG")
PHPGD_V=$(dep_version "$PHPGD_PKG")
RRDTOOL_V=$(dep_version rrdtool)

# --- stage -------------------------------------------------------------------
subst() {
    sed -e "s|%%PREFIX%%|$PREFIX|g" -e "s|%%WWWDIR%%|$WWWDIR|g" "$1"
}

rm -rf "$WORK"
mkdir -p "$STAGE$WWWDIR/lib" "$STAGE$WWWDIR/img" "$STAGE$LIBEXECDIR" "$STAGE$PREFIX/etc/lighttpd/conf.d" \
    "$STAGE$PREFIX/etc/cron.d" "$STAGE/var/cache/zfs-navigator" "$STAGE/var/db/zfs-navigator" "$OUTDIR"

for f in $PAGES; do install -m 0644 "$TOP/$f" "$STAGE$WWWDIR/$f"; done
for f in "$TOP"/lib/*.php; do install -m 0644 "$f" "$STAGE$WWWDIR/lib/"; done
for f in "$TOP"/img/*.png; do install -m 0644 "$f" "$STAGE$WWWDIR/img/"; done
# where the pictures come from, and the licence of the KDE icons among them
install -m 0644 "$TOP/art/vendor/README.md" "$STAGE$WWWDIR/img/CREDITS.md"
install -m 0644 "$TOP/art/vendor/kde1/COPYING" "$STAGE$WWWDIR/img/COPYING.GPL2"
install -m 0644 "$TOP/collect.php" "$STAGE$LIBEXECDIR/collect.php"
subst "$TOP/packaging/zfs-navigator.conf" > "$STAGE$PREFIX/etc/lighttpd/conf.d/zfs-navigator.conf"
subst "$TOP/packaging/zfs-navigator.cron" > "$STAGE$PREFIX/etc/cron.d/zfs-navigator"

# --- packing list (paths relative to PREFIX unless absolute) ---------------------
PLIST="$WORK/plist"
{
    # files are staged as the building user; install them as root:wheel regardless
    echo "@owner root"
    echo "@group wheel"
    # @config: pkg keeps local edits to the config files across upgrades
    (cd "$STAGE$PREFIX" && find . -type f | sed 's|^\./||' | sort) |
        sed 's|^etc/.*|@config &|'
    echo "@owner"
    echo "@group"
    # pkg removes these on deinstall only if empty, so the RRD history survives
    echo "@dir(www,www,0750) /var/cache/zfs-navigator"
    echo "@dir(www,www,0755) /var/db/zfs-navigator"
} > "$PLIST"

# --- manifest ------------------------------------------------------------------
cat > "$WORK/+MANIFEST" <<MANIFEST
name: $PKGNAME
version: "$VERSION"
origin: sysutils/$PKGNAME
comment: "Read-only web browser for ZFS pools, datasets, snapshots and pool health"
www: "https://github.com/LJOPA/zfs-navigator"
maintainer: "root@localhost"
prefix: "$PREFIX"
licenselogic: single
licenses: [ GPLv3+ ]
categories: [ sysutils, www ]
deps: {
  lighttpd: { origin: "www/lighttpd", version: "$LIGHTTPD_V" },
  $PHP_PKG: { origin: "lang/$PHP_PKG", version: "$PHP_V" },
  $PHPGD_PKG: { origin: "graphics/$PHPGD_PKG", version: "$PHPGD_V" },
  rrdtool: { origin: "databases/rrdtool", version: "$RRDTOOL_V" }
}
annotations: { semver: "$BUILD_VERSION" }
desc: <<EOD
A small, read-only web browser for ZFS on FreeBSD, in a deliberately 1990s style:
pool sizes and health (with RAIDZ expansion accounted for), datasets, properties and
snapshots, the zfstools snapshot schedule, a devices diagram and RRDtool graphs of pool
and disk I/O. It only ever runs zpool list/status/get/iostat and zfs list/get.
EOD
messages: [
  { message: <<EOM
ZFS Navigator is installed in $WWWDIR. A cron job
($PREFIX/etc/cron.d/zfs-navigator) records I/O history every minute.

To serve it at http://HOST/zfs/, enable its lighttpd config and restart lighttpd:

  mkdir -p $PREFIX/etc/lighttpd/conf-enabled
  ln -s ../conf.d/zfs-navigator.conf $PREFIX/etc/lighttpd/conf-enabled/
  service lighttpd restart

There is no authentication, and the pages show device serials and dataset names:
put it behind lighttpd auth or a firewall if the network isn't trusted.
EOM
  }
]
MANIFEST

if [ "$ON_FREEBSD" = yes ]; then
    pkg create -M "$WORK/+MANIFEST" -p "$PLIST" -r "$STAGE" -o "$OUTDIR"
    echo "built: $OUTDIR/$PKGNAME-$VERSION.pkg (version $BUILD_VERSION; depends on lighttpd, $PHP_PKG, $PHPGD_PKG, rrdtool)"
else
    tar -czf "$OUTDIR/$PKGNAME-$VERSION-stage.tar.gz" -C "$STAGE" .
    echo "not on FreeBSD: skipped pkg create (dependency versions in the manifest are placeholders)"
    echo "staged tree: $STAGE"
    echo "tarball:     $OUTDIR/$PKGNAME-$VERSION-stage.tar.gz"
fi
