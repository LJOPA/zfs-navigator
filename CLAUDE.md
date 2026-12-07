# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

ZFS Navigator, a read-only ZFS web browser for FreeBSD: `index.php` (the whole web app, served by lighttpd
via php-cgi) and `collect.php` (a per-minute cron job filling RRD files for the health
page's graphs). README.md covers the pages, install and data collection. It targets FreeBSD
with OpenZFS 2.3+, PHP 8.4, lighttpd and RRDtool; the bay map (`BAYS`) is for a QNAP TS-669.

The host it is tested on, the exact commands for it and that system's quirks are in
`CLAUDE.local.md`, which is not committed. Keep host names, user names, pool layouts and
serials out of committed files.

## Commands

There may be no PHP on the machine you edit on, so lint and test on the FreeBSD host (HOST
below, as `user@host`). `deploy.sh` lint-checks before it installs anything:

```sh
./deploy.sh HOST            # lint + install index.php and collect.php
./deploy.sh HOST --setup    # also dirs, lighttpd include, cron, restart
# check every view for PHP errors after a change (POOL and DATASET from that host):
for q in '' 'health=POOL' 'schedule=' 'ds=DATASET' 'pool=POOL'; do
  curl -s "http://HOST/zfs/?$q" | grep -ciE '<b>(warning|fatal|notice|deprecated)'; done
# run the collector by hand (takes ~50 s):
ssh HOST 'doas -u www php /usr/local/libexec/zfs-navigator/collect.php'
# is cron collecting? the two numbers should be within ~60 s:
ssh HOST 'rrdtool last /var/db/zfs-navigator/pool-POOL.rrd; date +%s'
# the PNG cache is mode 750, owned by www:
ssh HOST 'doas -u www ls -lt /var/cache/zfs-navigator'
```

Ask before creating a remote or pushing.

To try a picture against made-up data (say, vdev types the real pool doesn't have), copy
`index.php` to the NAS and include it from a CLI script with `$_GET = ['schedule' => '']`
inside `ob_start()`/`ob_end_clean()`. That defines every function. Then build a fake model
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

## Layout of index.php

Sections, in order:

1. Helpers and settings.
2. The cylinder (layout, column-run renderer, image map).
3. Space accounting and RAIDZ expansion.
4. Snapshot schedule (cron parsing of zfstools lines, coverage charts).
5. Pool health:
   - status/operations (`poolStatus` = `zpool status -j`, `poolOperations`)
   - disk info from `geom disk list`, `glabel`, `/var/run/dmesg.boot`
   - `BAYS` map
6. Devices diagram (`poolModel` → `devicesLayout` → `devicesImage`, `devicesDiagram`).
7. I/O history (RRD helpers, `graphArgs`, `OP_SHADES`).
8. The PNG cache and the `?png=` endpoints, the data loading, then the views (`$view`) and
   `propTable`/`snapTable` plus the sort/filter script.

## RRD files (collect.php)

- **Disk RRDs:** DERIVE counters from `iostat -x -I`. DERIVE accepts integers only, so store
  ms and bytes, printed with `%.0f`.
- **Pool RRDs:** GAUGE averages of a 50 s `zpool iostat` sample, plus operation flags.
- **Adding a data source:** append it to the end of `POOL_DS`/`DISK_DS`. `ensureDs()` adds
  missing ones to existing files with `rrdtool tune`, which keeps history. Changing a DS's type
  needs a new file.
