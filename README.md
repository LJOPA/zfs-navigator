# ZFS Navigator

ZFS Navigator is a small, read-only web browser for ZFS on FreeBSD: pool sizes and health, datasets, their
properties and snapshots, the snapshot schedule, and I/O history. It is a PHP file per page,
with shared includes in `lib/`, served by lighttpd, plus a once-a-minute collector for the
graphs. The look is deliberately 1990s: plain HTML attributes, almost no CSS, dithered pictures and old-style
JavaScript, so it works in old browsers too.

It only ever runs `zpool list/status/get/iostat` and `zfs list/get`; it never changes anything.

## Pages

- **Pools & Datasets** (`index.php`, the home page)
  - **Cylinder:** each pool drawn as a cylinder, with child datasets as sections and snapshot
    space as dithered bands, grouped by frequency or age.
  - **Pools table:** raw sizes, real free space after RAIDZ expansion, capacity.
  - **Datasets table:** each dataset's share of the pool.
- **A dataset** (`dataset.php?ds=NAME`)
  - **Cylinder:** its children, if it has any.
  - **Snapshots:** each snapshot with **Holds** and **Unique** space. Holds attributes old data
    to the youngest snapshot that still references it.
  - **Properties:** split into "configured here" and "inherited & defaults".
- **A pool** (`pool.php?pool=NAME`): `zpool status` and its properties.
- **Performance & Health of a pool** (`health.php?pool=NAME`)
  - **Status:** the pool's state.
  - **Operations:** progress and time left for scrub, resilver, RAIDZ expansion, removal, trim
    and initialize.
  - **Devices diagram:** the pool, a branch per vdev class (data, special, dedup, log, cache,
    spares), and each vdev with every physical device as a cylinder showing bay, model, serial,
    state, errors and busy %.
  - **Graphs:** RRDtool graphs of pool and per-disk I/O and the ARC over an hour to a year, shaded
    where a pool operation was running.
  - **ARC:** ZFS's read cache in memory, shared by every pool: its size against its target,
    maximum and the system's RAM, what it holds, its breakdown (the same parts as htop), what compression saves, and its hit rate, requests and misses.
    With a cache device, the same for the L2ARC, plus its bandwidth and errors.
- **Snapshot schedule** (`schedule.php`)
  - **Schedule:** the zfstools schedule read from cron.
  - **Coverage charts:** one per dataset, showing how far back each snapshot's changes go.
  - **Coming up:** the next snapshots due.

Picture tabs in the sidebar, like an address book's index tabs, move between the pages.
A grey tab, always at the bottom of the window, holds the display settings, kept in cookies. The
« Hide tab below it folds the sidebar away and shrinks to a small » tab, which brings it back:

- **Units:** binary (KiB) or decimal (kB).
- **Cylinder scale:** linear or logarithmic.
- **Snapshot groups:** by frequency or by age.

## Requirements

FreeBSD with OpenZFS 2.3 or later (for `zpool status -j`), and these packages:

```sh
pkg install lighttpd php84 php84-gd rrdtool
```

PHP needs no extensions beyond the base set and GD; `ctype` is not required. The package
depends on all four (RRDtool is used by the collector and the health page's graphs).

## Install

ZFS Navigator installs as a FreeBSD package. Build it on a FreeBSD host that has the packages
above, from a checkout:

```sh
packaging/build-pkg.sh                        # lint-checks, then writes dist/zfs-navigator-VERSION.pkg
pkg install ./dist/zfs-navigator-*.pkg        # as root
```

The package installs:

| Path | What |
|---|---|
| `/usr/local/www/zfs-navigator/` | the pages (`index.php`, `dataset.php`, `pool.php`, `health.php`, `schedule.php`) and `lib/` (shared includes; requested directly they answer 404) |
| `/usr/local/www/zfs-navigator/img/` | the header, tab and icon pictures, with their credits |
| `/usr/local/libexec/zfs-navigator/collect.php` | the collector |
| `/usr/local/etc/cron.d/zfs-navigator` | runs the collector every minute as `www` (active at once) |
| `/usr/local/etc/lighttpd/conf.d/zfs-navigator.conf` | serves the pages at `/zfs/` (not enabled until you do, below) |
| `/var/cache/zfs-navigator` | owned by `www`, mode 750: rendered PNGs |
| `/var/db/zfs-navigator` | owned by `www`: the RRD files (kept on deinstall) |

Both config files are marked as such, so local edits survive upgrades. Then enable the lighttpd
config, which also sets up PHP (php-cgi) for `/zfs/` only:

```sh
mkdir -p /usr/local/etc/lighttpd/conf-enabled
ln -s ../conf.d/zfs-navigator.conf /usr/local/etc/lighttpd/conf-enabled/
service lighttpd restart
```

(lighttpd's stock `lighttpd.conf` includes `conf-enabled/*.conf`; an `include` line for the file
in `lighttpd.conf` works too.) The app is then at `http://HOST/zfs/`. Links from older
versions (`?ds=`, `?pool=`, `?health=`, `?schedule`) redirect to the matching page.

Versions follow [Semantic Versioning](https://semver.org) and stay below 1.0 for now; `VERSION`
holds the current one. From 0.4 on, any branch but `main` builds a pre-release, such as
`0.4.0-pre.12+25e0fdd`: 12 commits into the work on 0.4.0, built from commit `25e0fdd`. The package's
version is in the ports style, `0.4.0.p.12`, which the release upgrades; `pkg info zfs-navigator`
shows the full one as `semver`.

There is **no authentication**. The page shows device serials and dataset names. Put it behind
lighttpd auth or a firewall if the network isn't trusted.

## How the graphs' data is collected

Cron runs `collect.php` every minute as `www`, which writes to `/var/db/zfs-navigator`.

- **`disk-<serial>.rrd`**
  - **Source:** each disk's running totals since boot from `iostat -x -I`: requests, bytes,
    service time and busy time.
  - **Stored as:** RRD `DERIVE`, so RRDtool turns the totals into exact per-minute rates with no
    gaps.
  - **Naming:** by serial, so a disk keeps its history if it moves bay.
- **`pool-<pool>.rrd`**
  - **Source:** a 50-second `zpool iostat` sample each minute, because ZFS keeps no running
    totals for pool latency. It holds space, operations, bandwidth and latency,
    and latency times operations, so averages over partly idle spans keep their latency.
  - **Operations:** a 1/0 flag for each operation running (from `zpool status -j`), which the
    graphs shade.
- **`arc.rrd`**
  - **Source:** the ARC's counters (`sysctl kstat.zfs.misc.arcstats`): its sizes, and its running
    totals of hits, misses and requests in flight, for data and metadata, asked for and prefetched.
    The system's RAM and the L2ARC's sizes, hits, misses and bytes moved are there too.
  - **Stored as:** the totals as `DERIVE`, like the disks', so there are no gaps.

**Retention:** minutes for 2 days, 5 minutes for 2 weeks, hours for 2 months, days for 5
years. That is 1 to 4 MB per file, and it never grows.

## Caching

- **Cached:** the space cylinders are PNGs drawn with GD and kept in `/var/cache/zfs-navigator`.
  The cache key is a hash of the exact picture, so an unchanged picture is served straight from
  disk. Files unused for 7 days are deleted.
- **Not cached:** the devices diagram, snapshot coverage charts and RRD graphs are drawn on each
  request, because they move with the clock (the devices diagram shows each disk's busy %). The
  browser may keep the devices diagram and RRD graphs for a minute.

## Hardware notes

- **Bay numbers:** these come from the `BAYS` table in `lib/health.php`, which maps AHCI channels to
  the front bays of a QNAP TS-669. Change it for other hardware. Disks not in the table are
  labelled by controller channel.
- **SMART:** SMART data needs root, so it isn't shown.

## License

Copyright (C) 2026 Luke Opalinski

ZFS Navigator is free software: you can redistribute it and/or modify it under the terms of
the GNU General Public License as published by the Free Software Foundation, either version 3
of the License, or (at your option) any later version. It is distributed in the hope that it
will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY
or FITNESS FOR A PARTICULAR PURPOSE. See [LICENSE](LICENSE) for the full text.

The pictures are made from other people's artwork: icons from KDE 1 (GNU GPL) and public-domain,
CC0 and CC BY-SA photos. The Performance & Health tab is made from a photo by André Karwath
(CC BY-SA 2.5) and the Snapshot schedule tab from one by GT1976 (CC BY-SA 4.0); each shares
its photo's licence. [art/vendor/README.md](art/vendor/README.md) lists each source.
