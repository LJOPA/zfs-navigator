#!/bin/sh
#
# Print the version of this checkout, by Semantic Versioning 2.0.0 (https://semver.org).
#
#   main, or a commit tagged v<VERSION>   0.4.0
#   any other branch                      0.4.0-pre.12+25e0fdd
#
# 12 is the number of commits since VERSION was set to 0.4.0, which puts pre-releases in order.
# 25e0fdd is the commit, as build metadata: it says which build it is and has no say in the order.
# Versions before 0.4 are always plain.
#
set -eu

TOP=$(cd "$(dirname "$0")/.." && pwd)
VERSION=$(cat "$TOP/VERSION")

case "$VERSION" in
    0.[0-3].*) echo "$VERSION"; exit 0 ;;
esac

# a prefix means the files were unpacked somewhere inside another repository
if ! prefix=$(git -C "$TOP" rev-parse --show-prefix 2>/dev/null) || [ -n "$prefix" ]; then
    echo "warning: not a git checkout, so $VERSION is taken to be a release (set BUILD_VERSION if not)" >&2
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
    since=$(git -C "$TOP" log -1 --format=%H -- VERSION)
    count=$(git -C "$TOP" rev-list --count "$since..HEAD")
    echo "$VERSION-pre.$count+$(git -C "$TOP" rev-parse --short=7 HEAD)"
fi
