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
# (the copy has no .git, so the version is worked out here and passed along)
git ls-files -co --exclude-standard | tar cf - -T - | ssh HOST \
  "rm -rf /tmp/zn-build && mkdir /tmp/zn-build && tar xf - -C /tmp/zn-build && BUILD_VERSION=$(packaging/version.sh) /tmp/zn-build/packaging/build-pkg.sh"
# install it (-f reinstalls the same version):
ssh HOST 'doas pkg install -fy /tmp/zn-build/dist/zfs-navigator-*.pkg'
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

Ask before creating a remote or pushing, and always ask before creating, moving or deleting a
tag.

**Branches:** keep incremental changes on a branch, never straight on `main`. Commit each step
there; it reaches `main` only when the user asks for the merge.

All work towards 0.4 is gathered on `release/0.4`. Start every new branch from it, not from `main`
(a branch just created from `main` with no commits of its own: `git merge --ff-only release/0.4`).
When a step is done and checked, rebase the branch onto `release/0.4` if that has moved on, and
merge it back. Build what goes on the test host from `release/0.4`, or from a branch that contains
all of it, so that installing never undoes another branch's work. `main` stays at the last release
until the user asks for 0.4 to be merged.

**Versions** follow Semantic Versioning 2.0.0 (semver.org) and stay below 1.0 for now: `VERSION` holds it (the build refuses anything else) and
tags are `v` + `VERSION`. A new feature or a change in behaviour bumps MINOR, a fix bumps PATCH.
Don't tag or call anything 1.0 until the user says so.

A released version is never changed or reused: any fix gets a new number. MINOR going up sets PATCH
back to 0.

**Pre-releases:** from 0.4 on, versions not yet released live on branches. `VERSION` there holds only
the release being worked towards (`0.4.0`), set in the branch's first commit, and
`packaging/version.sh` works out the rest: `0.4.0-pre.12+25e0fdd` is 12 commits after `VERSION` was
set, at commit `25e0fdd`. Only `main`, or a commit tagged `v` + `VERSION`, builds a plain `0.4.0`.
Git (and any tag) uses that full version; the package's own is in strict ports style, `0.4.0.p.12`,
because `pkg` takes what follows the last hyphen for the version and would sort it below 0.3. The
full one is stored in the package as the annotation `semver` (`pkg info -A zfs-navigator`), the only
place it names the commit: two branches with the same count build packages with the same version.
Commit before building one to install: the version doesn't show uncommitted changes (the script warns).

**Packaging** (`packaging/`): `build-pkg.sh` stages the files under `/usr/local/www/zfs-navigator`,
`/usr/local/libexec/zfs-navigator` and `/usr/local/etc`, generates the packing list and manifest,
and runs `pkg create`. `zfs-navigator.conf` (lighttpd: alias `/zfs/`, php-cgi for `/zfs/` only) and
`zfs-navigator.cron` are templates (`%%PREFIX%%`, `%%WWWDIR%%`) installed as `@config` files. New
`lib/*.php` files and `img/*.png` are picked up automatically; a new page must be added to `PAGES` in the script. Use `@config`, not `@sample`: plain `pkg create` has no ports-tree keywords.

To try a picture against made-up data (say, vdev types the real pool doesn't have), copy
`lib/` to the NAS and load it from a CLI script with `define('ZFSNAV', 1); require 'lib/all.php';`.
That defines every function and runs no zfs command. Then build a fake model
and call e.g. `devicesImage(devicesLayout(...))` into a file. Run it as `www`, and delete the
output afterwards with `doas -u www rm`.

Check visual changes in the browser too, since the pictures are what matter.

## Conventions

- **Read-only:** only `zpool list/status/get/iostat` and `zfs list/get`, run through
  `run()`/`rows()`, which escape every argument (plus reads of `geom`, `iostat` and `sysctl`). Never anything that changes a pool.
- **90s HTML:**
  - **Markup:** layout with tables and attributes (`bgcolor`, `border`, `<font>`, `<tt>`,
    `<small>`). Bars are flat one-row tables without a border (`flatBar()`):
    the empty part is the headings' warm grey (`BAR_EMPTY`), so their full length shows on any row.
    Every bar fills its column, with a least width in pixels for when that is too short (the user's choice).
  - **Data tables:** the same idea: `TABLE` … `TABLE_END` wraps a borderless table in a one-cell
    outline, with a warm grey (`#d4d0c8`) header row and body rows striped by `bgcolor` via `shade($i)`
    (`#ffffff` / `#e0ffff`). The sort/filter script re-stripes the visible rows (`stripe()`).
    `BOX` is a single boxed cell (health status, `zpool status` output).
  - **CSS:** essentially none; the user wants it minimal. The exceptions, all in `lib/header.php`:
    the font rule (`<font face>` doesn't reach into table cells), the sort cursor, the nav
    tabs, the pinned » link and settings tab (with the sidebar's least height), the sharp
    copies of the sidebar's backgrounds, the section bars' margins (`table.bar`, so the space around a
    bar is the same whatever is next to it), the page's outline, rounded corners and paper (`#band`, `#page`) and the width of notes (`p.note`, 720px); and the bars' least width, inline in `flatBar()`.
  - **Text:** body text is 13px. Explanatory notes go through `note()` at full size, not
    `<small>`, and headings inside a section through `subHead()`.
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
- **Sidebar and nav:** display settings are radio buttons in the sidebar with no "Show"
  heading. The header's full host name comes from `RRD_DIR/hostname`, written hourly by
  `collect.php`, so pages never wait on DNS. The banner is at the top, in dark to mid blues, with binary
  digits streaming out of the drawer, all from one point, on intertwined sine waves (`WAVES` in `art/make.py`): every
  digit sits on a wave, each wave's period grows to the right at its own rate, and the digits
  thin out to the right, their spacing drifting by Perlin noise with no breaks (groups with gaps
  looked too busy). Some streams go off the top or bottom and don't come back. The digits are
  random but checked never to spell ASCII text (`meaningless()`). It has a strip of the bare grey below it; navigation is address-book index tabs
  stacked at the top of the sidebar, full size (as wide as it, 76 px tall), each in its own
  colour: a photo in shades of that colour on the left fading into the plain colour, the whole
  tab a soft CompuServe 3.0 cushion (edges lit top left, shaded bottom right, outer corners
  rounded inside a dark hairline), and the name in bold italic sans-serif at the bottom right.
  The open tab (the current page; dataset and pool pages count as Pools & Datasets) is pressed
  in with a yellow name; its right side is open, flattening to the plain colour, running on
  into a strip of its colour that eases out rightwards down the page's edge. Its top and
  bottom edges curve outward into the strip; 16 px of grey above the first tab and below the last
  leave room for that (`img/platter-head.png`, `img/clock-foot.png`), and the same is left below
  the Hide tab. The
  other tabs run under the page: its edge is a dark line over their right ends with a shadow
  falling on them, and next to the open tab its curve cuts across their corner in its colour
  (`img/NAME-above-OPEN.png`, `-below-OPEN`). The settings sit
  in their own grey tab, always pressed in, under the page like the rest and never open,
  drawn in slices (`img/settings-*.png`). It is apart from the others, always on screen at the
  bottom of the window (sticky: `#settings`' `top` in `lib/header.php` is the window's height
  less 296 px, the height of it, the Hide tab and the room below, and the 8 px margin, so
  change it if theirs does), but in a
  window too short for both it starts below the tabs rather than cover them. Between them the
  page's edge and its shadow run down the bare grey (`img/edge.png`). Directly below the settings, « Hide is
  a grey tab of its own with plain burgundy lettering, pressed in while the sidebar is open
  (`img/hide.png`); it folds the whole sidebar away in place, no reload, and shrinks to a small
  raised » tab (`img/show.png`) in the same corner of the window, which brings it back. The page's
  edge and the open tab's colour strip stay when the sidebar is hidden (`#strip` in
  `lib/header.php` is the narrow column left of them). The sidebar has no colour of its own: the grey
  behind the page shows through. Headings there are burgundy, labels black. The health page's is **Performance & Health** (also
  its heading).
- **Background:** grey mottled paper behind the content only, as a sheet with a dark outline and
  rounded right-hand corners (`#band` and `#page` in `lib/header.php`: the open tab's strip and the
  content, one sheet in two cells); plain darker grey (`#808080`) behind everything else. Pictures the app draws have transparent backgrounds so it
  shows through, except the RRD graphs, which keep their plain grey (`BACK#C0C0C0`).
- **Artwork:** small icons are KDE 1's only (hand-drawn ones stood out); photos are public domain
  or CC0, except the Performance & Health and Snapshot schedule tabs' (CC BY-SA, the user's
  picks; credited in `img/CREDITS.md` and README only, as the user decided). Pages are divided by coloured section bars (`sectionBar()`, teal/maroon/purple) with large
  icons, and dataset names in tables get small ones (`dsIcon()`). Restyle one page at a time,
  taking colours, fonts, images and icons, not layout.
- **Cylinder:** the log-scale setting affects only the cylinder, never bars or tables. Snapshot
  bands are dithered (Bayer / clustered dot, no stripes). Labels sit in one tidy column, joined
  by square leaders and brackets.
- **Coverage charts:** one per dataset, solid tints, shaded by the schedule that took the snapshot.
- **RRD graphs:** big (up to a 720×200 plot), two across, in Pool, ARC, L2ARC (only with a cache
  device) and Disks groups. A script on
  the health page picks the plot width that fits (`?png=rrd&w=`), down to 480 px before it goes
  to one a row; rrdtool draws at that width, as scaling the picture would blur its text. Writes are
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
- Draw the RRD graphs in advance: `collect.php` renders the day range (both units) each minute
  into the cache, other ranges on demand and kept while they can't change. The health page
  takes ~2.3 s, nearly all of it rrdtool (~0.2 s a graph on the Atom). Deferred in 0.3.3.
- Wrap the devices diagram, which gets wide with many vdevs.
- Test the JSON shapes for cache devices, spares, trim/initialize progress and device removal
  (`l2cache`, `spares`, `trim_state`/`trimmed`/`to_trim`, `removal_stats`) on a real pool;
  so far they've only seen made-up data. The same goes for the health page's L2ARC group.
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
10. `arc.php`: the ARC now (`arcStats` from sysctl, `arcSummary` and `l2Summary` tables on the health page).

Loaded separately: `data.php` (the zfs/zpool data every page uses: `$pools`, `$datasets`,
`$GEO`, `$snaps`, `$HELD`), `header.php` (head, banner, sidebar tabs and settings) and `footer.php` (footer line
and the sort/filter script, with `fold()` for the sidebar).

## Pictures (`img/`, `art/`)

`img/` is committed and shipped. Each nav tab comes as `NAME.png` (under the page),
`NAME-on.png` (open), and `NAME-above-OPEN.png` / `NAME-below-OPEN.png` (next to the open tab
OPEN, its curve cut across the corner), each with a `-2x` copy at double size, offered with
`srcset` (or `image-set()` for backgrounds) for sharp screens; `lib/header.php` picks them. Always
link a picture through `img('NAME.png')`, which adds the file's time (`?1798…`): browsers keep
pictures without asking again, and after an update once showed old tabs beside new ones. A new tab needs adding to `BUTTONS`
and to `$nav`. `python3 -I art/make.py` redraws it from `art/vendor/` (macOS
only: photos are read with `sips`, tab names drawn by `art/label.swift`). Sources, licences and
what was altered are in `art/vendor/README.md`, which the package installs as `img/CREDITS.md`:
keep it current.

## RRD files (collect.php)

- **Disk RRDs:** DERIVE counters from `iostat -x -I`. DERIVE accepts integers only, so store
  ms and bytes, printed with `%.0f`.
- **Pool RRDs:** GAUGE averages of a 50 s `zpool iostat` sample, plus operation flags. An idle
  sample has no latency (unknown), so `rms`/`wms` (latency × ops, 0 when idle) are kept too and
  the graph divides them by ops (`latencyDefs()`); `rlat`/`wlat` serve older history.
- **ARC RRD** (`arc.rrd`, one for the system): GAUGE sizes and DERIVE hit/iohit/miss counters from
  `sysctl kstat.zfs.misc.arcstats`, total RAM (`memory_all_bytes`) and the L2ARC's (`l2*`, all 0 without
  a cache device; the page then leaves its group out, `hasL2()`).
- **Adding a data source:** append it to the end of `POOL_DS`/`DISK_DS`/`ARC_DS`. `ensureDs()` adds
  missing ones to existing files with `rrdtool tune`, which keeps history. Changing a DS's type
  needs a new file.
