# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

ZFS Navigator, a read-only ZFS web browser for FreeBSD: a PHP file per page (`index.php`,
`dataset.php`, `pool.php`, `health.php`, `schedule.php`) sharing includes in `lib/`, served by
lighttpd via php-cgi, and `collect.php` (a per-minute cron job filling RRD files for the health
page's graphs). README.md covers the pages, install and data collection. It targets FreeBSD
with OpenZFS 2.3+, PHP 8.4, lighttpd and RRDtool; the bay map (`BAYS`) is for a QNAP TS-669.

The host it is tested on, the exact commands for it and that system's quirks are in
`CLAUDE.local.md`, which is not committed. Keep host names, user names, pool layouts and
serials out of committed files.

## Commands

There may be no PHP on the machine you edit on, so build, lint and test on the FreeBSD host
(HOST below, as `user@host`). It installs as a package built by `packaging/build-pkg.sh`, which
lint-checks every PHP file first. To try the working tree (tracked and new files) on the host:

```sh
# build the package there from this checkout's files:
git ls-files -co --exclude-standard | tar cf - -T - | ssh HOST \
  'rm -rf /tmp/zn-build && mkdir /tmp/zn-build && tar xf - -C /tmp/zn-build && /tmp/zn-build/packaging/build-pkg.sh'
# install it (-f reinstalls the same version):
ssh HOST 'doas pkg install -fy /tmp/zn-build/dist/zfs-navigator-$(cat /tmp/zn-build/VERSION).pkg'
# check every page for PHP errors after a change (POOL and DATASET from that host):
for p in '' 'health.php?pool=POOL' schedule.php 'dataset.php?ds=DATASET' 'pool.php?pool=POOL'; do
  curl -s "http://HOST/zfs/$p" | grep -ciE '<b>(warning|fatal|notice|deprecated)'; done
# run the collector by hand (takes ~50 s):
ssh HOST 'doas -u www php /usr/local/libexec/zfs-navigator/collect.php'
# is cron collecting? the two numbers should be within ~60 s:
ssh HOST 'rrdtool last /var/db/zfs-navigator/pool-POOL.rrd; date +%s'
# the PNG cache is mode 750, owned by www:
ssh HOST 'doas -u www ls -lt /var/cache/zfs-navigator'
```

Ask before creating a remote or pushing.

**Versions** stay below 1.0 for now: `VERSION` holds it (the build refuses anything else) and
tags are `v` + `VERSION`. A new feature or a change in behaviour bumps MINOR, a fix bumps PATCH.
Don't tag or call anything 1.0 until the user says so.

**Packaging** (`packaging/`): `build-pkg.sh` stages the files under `/usr/local/www/zfs-navigator`,
`/usr/local/libexec/zfs-navigator` and `/usr/local/etc`, generates the packing list and manifest,
and runs `pkg create`. `zfs-navigator.conf` (lighttpd: alias `/zfs/`, php-cgi for `/zfs/` only) and
`zfs-navigator.cron` are templates (`%%PREFIX%%`, `%%WWWDIR%%`) installed as `@config` files. New
`lib/*.php` files are picked up automatically; a new page must be added to `PAGES` in the script. Use `@config`, not `@sample`: plain `pkg create` has no ports-tree keywords.

To try a picture against made-up data (say, vdev types the real pool doesn't have), copy
`lib/` to the NAS and load it from a CLI script with `define('ZFSNAV', 1); require 'lib/all.php';`.
That defines every function and runs no zfs command. Then build a fake model
and call e.g. `devicesImage(devicesLayout(...))` into a file. Run it as `www`, and delete the
output afterwards with `doas -u www rm`.

Check visual changes in the browser too, since the pictures are what matter.

## Conventions

- **Read-only:** only `zpool list/status/get/iostat` and `zfs list/get`, run through
  `run()`/`rows()`, which escape every argument. Never anything that changes a pool.
- **90s HTML:**
  - **Markup:** layout with tables and attributes (`bgcolor`, `border`, `<font>`, `<tt>`,
    `<small>`). Bars are tables, with an outer one-cell table for the outline (`barFrame()`)
    so there's no divider inside.
  - **Data tables:** the same idea: `TABLE` … `TABLE_END` wraps a borderless table in a one-cell
    outline, with a grey (`#e0e0e0`) header row and body rows striped by `bgcolor` via `shade($i)`
    (`#ffffff` / `#f0f0f0`). The sort/filter script re-stripes the visible rows (`stripe()`).
    `BOX` is a single boxed cell (health status, `zpool status` output).
  - **CSS:** essentially none; the user wants it minimal.
  - **JavaScript:** ES3 / DOM level 1 only. No arrow functions, `let`/`const`, `forEach`,
    `dataset` or `closest`. It must work in old browsers; one modern line once broke the page.
- **Pictures:**
  - **Drawing:** GD with its built-in bitmap fonts. Cylinders are shaded and outlined a pixel
    column at a time from the same runs, so fills never spill past a line.
  - **Fills:** solid tints where the user asked for no dithering (coverage charts), Bayer or
    clustered dither in the cylinder.
  - **Caching:** space cylinders are cached on disk, keyed on `md5(serialize(layout))`, and
    served before any zfs command runs; `sweepCache()` runs when one is written. The devices
    picture (busy % changes every minute) and the coverage and RRD pictures are drawn each time.
- **PHP 8.4 without ctype:** use `isDigits()`. `array_combine` throws on a length mismatch, so
  check the counts first.
- **Settings:** settings live in `SETTINGS` (cookie `zfs<name>`, set via a `?name=value`
  redirect). Page navigation is the top bar and the sidebar holds only settings.
- **Sizes:** `size()` (HTML, `&nbsp;`) / `plainSize()` (for images), honouring the units setting.
  Raw vs deflated space matters: see the RAIDZ expansion section (`raidzRatio`, `geometry`,
  `realFree`). Snapshot "held" space goes to the youngest snapshot that references it.

## Decisions the user made

Keep these unless the user changes them:

- **Words:** units are **Binary (KiB…)** and **Decimal (kB…)**, never "base". Snapshot space
  goes to the **youngest snapshot that references it**, shown as **Holds** ("shared"
  confused them).
- **Sidebar and nav:** display settings are radio buttons in a collapsible sidebar with no
  "Show" heading; navigation is the navy top bar.
- **Cylinder:** the log-scale setting affects only the cylinder, never bars or tables. Snapshot
  bands are dithered (Bayer / clustered dot, no stripes). Labels sit in one tidy column, joined
  by square leaders and brackets.
- **Coverage charts:** one per dataset, solid tints, shaded by the schedule that took the snapshot.
- **RRD graphs:** big (720×200 plot), tiled side by side, in Pool and Disks groups. Writes are
  positive lines, not mirrored below zero. Bands mark when pool operations ran.
- **Graph data:** disk graphs come from `iostat -I` counters (no gaps). Pool graphs stay a
  50-second `zpool iostat` sample, because ZFS keeps no running latency totals; the user
  agreed to that.
- **Devices view:** a tree (pool → class → vdev → device cylinders) that grows a branch for
  each log, cache, special, dedup and spare vdev.
- **Slow-disk marker:** busy time per MiB moved against the vdev's median, not latency: a disk
  given bigger requests shows higher latency without being slow.

## Limits

- **SMART:** needs root, which `www` doesn't have, so it isn't shown.

## Ideas not yet requested (offer, don't do)

- Gap-free pool latency from the cumulative `zpool iostat -w` histograms.
- Wrap the devices diagram, which gets wide with many vdevs.
- Test the JSON shapes for cache devices, spares, trim/initialize progress and device removal
  (`l2cache`, `spares`, `trim_state`/`trimmed`/`to_trim`, `removal_stats`) on a real pool;
  so far they've only seen made-up data.
- Authentication (there is none; the page shows serials and dataset names).
- A configurable bay map (`BAYS` is hard-coded for the TS-669).
- README screenshots.

## Layout of the files

Pages (each does `define('ZFSNAV', 1)`, requires `lib/all.php` and `lib/data.php`, sets `$view`,
then requires `lib/header.php`, prints its body and requires `lib/footer.php`):

- `index.php`: Pools & Datasets, and every `?png=` picture (cylinder, devices, coverage, rrd).
  The cached-cylinder fast path answers before `lib/data.php` runs any zfs command. It also
  redirects the old single-file URLs (`?ds=`, `?pool=`, `?health=`, `?schedule`) to the pages.
- `dataset.php?ds=NAME`, `pool.php?pool=NAME`, `health.php?pool=NAME` (`healthPage()`, `&r=`,
  `&every=`), `schedule.php`.
- Links between pages go through `pageUrl('dataset.php', [...])`; pictures through
  `pageUrl('./', ['png' => ...])`. `url()` is for links to the same page.

Includes in `lib/` (each starts by answering 404 unless `ZFSNAV` is defined), in load order:

1. `all.php`: requires the rest of the shared code below.
2. `common.php`: helpers and settings (the `?name=value` redirect back to the same page).
3. `tables.php`: `td()`, `TABLE`/`TABLE_END`/`BOX`, `shade()`, `propTable`/`snapTable`.
4. `cylinder.php`: the cylinder (layout, column-run renderer, image map) and the PNG cache.
5. `space.php`: space accounting and RAIDZ expansion.
6. `schedule.php`: snapshot schedule (cron parsing of zfstools lines, coverage charts).
7. `health.php`: pool health:
   - status/operations (`poolStatus` = `zpool status -j`, `poolOperations`)
   - disk info from `geom disk list`, `glabel`, `/var/run/dmesg.boot`
   - `BAYS` map
8. `devices.php`: devices diagram (`poolModel` → `devicesLayout` → `devicesImage`, `devicesDiagram`).
9. `rrd.php`: I/O history (RRD helpers, `graphArgs`, `OP_SHADES`).

Loaded separately: `data.php` (the zfs/zpool data every page uses: `$pools`, `$datasets`,
`$GEO`, `$snaps`, `$HELD`), `header.php` (head, top bar, sidebar) and `footer.php` (footer line
and the sort/filter script).

## RRD files (collect.php)

- **Disk RRDs:** DERIVE counters from `iostat -x -I`. DERIVE accepts integers only, so store
  ms and bytes, printed with `%.0f`.
- **Pool RRDs:** GAUGE averages of a 50 s `zpool iostat` sample, plus operation flags.
- **Adding a data source:** append it to the end of `POOL_DS`/`DISK_DS`. `ensureDs()` adds
  missing ones to existing files with `rrdtool tune`, which keeps history. Changing a DS's type
  needs a new file.
