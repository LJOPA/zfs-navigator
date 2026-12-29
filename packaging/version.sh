#!/bin/sh
#
# Print the version a package built from this checkout gets.
#
#   main, or a commit tagged v<VERSION>   0.4.0
#   any other branch                      0.4.0.pre.25e0fdd  (the commit it is built from)
#
# ".pre" is there because pkg sorts it before the release: with the bare hash, 0.4.0.25e0fdd
# would count as newer than 0.4.0. Versions before 0.4 are always plain.
#
set -eu

TOP=$(cd "$(dirname "$0")/.." && pwd)
VERSION=$(cat "$TOP/VERSION")

case "$VERSION" in
    0.[0-3].*) echo "$VERSION"; exit 0 ;;
esac

# a prefix means the files were unpacked somewhere inside another repository
if ! prefix=$(git -C "$TOP" rev-parse --show-prefix 2>/dev/null) || [ -n "$prefix" ]; then
    echo "warning: not a git checkout, so $VERSION is taken to be a release (set PKG_VERSION if not)" >&2
    echo "$VERSION"
    exit 0
fi

if [ -n "$(git -C "$TOP" status --porcelain)" ]; then
    echo "warning: there are uncommitted changes, which the version doesn't show" >&2
fi

if [ "$(git -C "$TOP" symbolic-ref --quiet --short HEAD || true)" = main ] ||
    git -C "$TOP" tag --points-at HEAD | grep -qxF "v$VERSION"; then
    echo "$VERSION"
else
    echo "$VERSION.pre.$(git -C "$TOP" rev-parse --short=7 HEAD)"
fi
