# PhotoSort for Nextcloud

A Nextcloud app that adds a web UI (a tab in the top bar) for the
[PhotoSort](https://github.com/) photo/video organiser. Pick a source folder
from your Files, choose how the output should be organised, confirm a
destination folder, and the server sorts your media into a clean
camera/date hierarchy — running the **real, bundled PhotoSort Python engine**.

- **Tested on:** Nextcloud 33, PHP 8.4, the `nextcloud:apache` Docker image
  (Python 3.13 in the container). Declared compatible with Nextcloud 30–33.
- **No build step** — plain vanilla-JS frontend.
- **No system packages required** — Pillow + hachoir are vendored into the app.
- **No reliance on Nextcloud cron** — sorting runs as a detached worker.

---

## What PhotoSort does

PhotoSort scans a source folder recursively and **moves** each photo/video into
a `<device>/YYYY/YYYY-MM/YYYY-MM-DD/` hierarchy (or date-first, see options):

| File | Goes to |
|---|---|
| Photo with EXIF camera model | `<model>/<date>/` |
| Photo, no EXIF, screenshot filename | `screenshots/<date>/` |
| Photo, no EXIF, no pattern | `misc/<date>/` |
| Video with container metadata | `<model>/<date>/` |
| Video matched to a nearby photo (proximity) | `<model>/<date>/` |
| Video, screen-recording filename | `screenshots/<date>/` |
| Video, no match | `unmatched-videos/<date>/` |
| Filename collision, same SHA256 | `<device>/duplicates/.../D1/` |
| Filename collision, different content | `_1`, `_2` suffix |

Date is resolved by a configurable priority: **EXIF → filename → created →
modified**. After a live run it also writes `photosort-log.csv`, report files,
and `photosort-undo.sh` / `.bat` to the destination so a sort can be reversed.

### Options exposed in the UI

| UI control | PhotoSort flag | Values |
|---|---|---|
| Date hierarchy | `--format` | `%Y/%Y-%m/%Y-%m-%d` (default), `%Y/%Y-%m`, `%Y/%Y-%m-%d`, `%Y` |
| Layout | `--date-first` | Device/Date (default) or Date/Device |
| Date priority | `--priority` | ordered list of `exif,filename,created,modified` |
| Video proximity (min) | `--proximity-window` | minutes; `0` disables |
| Workers | `--workers` | parallel threads (1–16) |
| Dry run | `--dry-run` | **on by default** — preview without moving |

---

## Requirements

- Nextcloud 30–33 running in a Docker container (or any host where you can
  reach `occ` and the app directory).
- `python3` available **inside the container** at `/usr/bin/python3`
  (the official `nextcloud:apache` image ships it). The app puts its bundled
  dependencies on `PYTHONPATH` — it never installs anything into the container.
- The **source and destination folders must be backed by local storage** —
  either the user's home/data directory, or a *Local* external-storage mount.
  PhotoSort moves real files on disk, so storage backends that don't expose a
  real local path (e.g. remote SMB/S3 external storage) are not supported.

> **Server-side encryption:** if Nextcloud encryption is enabled, files on disk
> are ciphertext. PhotoSort reads/writes plaintext on disk, so use it on
> unencrypted storage.

---

## How it works

The container ships `python3` but typically **no pip and no Python site
packages**. So:

1. **`fetch-binaries.sh`** vendors PhotoSort's dependencies as **Linux x86_64
   wheels matching the container's CPython** into `vendor/`. Pillow is a C
   extension, so the wheel must match the container's platform — the script
   cross-targets the Linux wheel explicitly (a wheel built for your dev machine
   would `ImportError` in the container). hachoir is pure Python.
2. The **real PhotoSort engine** lives in the app dir as `photosort/`. Both
   `vendor/` and the app dir are put on `PYTHONPATH` at runtime
   (`lib/Service/PythonLocator.php`).
3. The worker invokes `python3 -m photosort <src> <dst> <flags>`.

### Files API ↔ disk

1. The app resolves the chosen Nextcloud source/destination folders to their
   **local disk paths** via `getStorage()->getLocalFile()` at enqueue time (so
   errors surface immediately; the destination is created via the Files API
   first so the path exists).
2. PhotoSort runs directly on those disk paths — real in-place moves, real
   reports/undo scripts.
3. The app then **rescans** source and destination
   (`storage->getScanner()->scan(...)`) so the Nextcloud file cache reflects the
   moves and the results appear in Files.

### Detached worker

`enqueue` inserts a `photosort_jobs` row and spawns
`nohup php occ photosort:run &`. `drain()` takes an flock so only one sort runs
at a time, self-heals stale `running` rows, and processes the queue. The
frontend polls `GET /api/jobs` (every 2s while active, 10s idle), parses
`[n/m]` progress, and shows the final summary in a results panel.

---

## File layout

```
appinfo/info.xml          App metadata, namespace, nav entry, occ command
appinfo/routes.php        page#index + api#{enqueue,getJobs,getJob,cancel,clearDone,browse}
lib/AppInfo/Application.php       IBootstrap; pure autowiring
lib/Controller/PageController.php #[NoAdminRequired,NoCSRFRequired] index → main template
lib/Controller/ApiController.php  #[NoAdminRequired] JSON API
lib/Db/SortJob.php               Entity (JsonSerializable) — one row per sort job
lib/Db/SortJobMapper.php         QBMapper queries
lib/Migration/Version1000...php  Creates photosort_jobs table
lib/Command/Run.php              occ photosort:run → SortService::drain()
lib/Service/PythonLocator.php    Resolves python3 + vendor/ + photosort/ → PYTHONPATH
lib/Service/SortService.php      Orchestration: enqueue, flock drain, detached spawn,
                                 path resolution, run python3 -m photosort, progress
                                 parsing, summary capture, file-cache rescan
lib/Service/CancelledException.php  Clean mid-flight cancel unwind
templates/main.php        Folder pickers + option controls + jobs panel
js/photosort-main.js      Vanilla JS: OC.dialogs.filepicker, submit, polling, render
css/style.css             Styling (uses Nextcloud CSS variables)
photosort/                Bundled PhotoSort Python engine
vendor/                   Vendored Pillow + hachoir (generated by fetch-binaries.sh)
fetch-binaries.sh         Populates vendor/ reproducibly
deploy.sh                 rsync → docker cp → chown → occ app:enable
```

`vendor/` is git-ignored; run `fetch-binaries.sh` to (re)generate it.

---

## Install

You need the bundled PhotoSort engine in `photosort/`. If this repo does not
already contain it, copy the `src/photosort` package from the upstream
[PhotoSort](https://github.com/) project into a top-level `photosort/` directory
(remove the GUI subpackage — only the CLI engine is used).

```bash
# 1. Vendor the Python dependencies (matches the container's CPython version).
#    Override PY_VERSION / PLATFORM if your container differs from cp313 / manylinux2014_x86_64.
bash fetch-binaries.sh

# 2. Deploy into the container and enable the app.
#    SERVER=user@dockerhost if docker runs on a remote host; omit to run locally.
#    CONTAINER defaults to nextcloud-app-1.
CONTAINER=nextcloud-app-1 bash deploy.sh
```

`deploy.sh` rsyncs the app, `docker cp`s it into
`/var/www/html/custom_apps/photosort`, fixes ownership, and runs
`occ app:enable photosort` (which applies the DB migration).

To install by hand instead:

```bash
docker cp . <container>:/var/www/html/custom_apps/photosort
docker exec <container> chown -R www-data:www-data /var/www/html/custom_apps/photosort
docker exec -u www-data <container> php occ app:enable photosort
```

### Lint a PHP file in the container before deploying

```bash
docker exec -i <container> php -l < lib/Service/SortService.php
```

---

## Verify the install

```bash
# App enabled (proves autoload / namespace / DI / migration)
docker exec -u www-data <container> php occ app:enable photosort

# Vendored deps import in the container
docker exec <container> sh -c \
  'PYTHONPATH=/var/www/html/custom_apps/photosort/vendor /usr/bin/python3 -c "import PIL, hachoir; print(PIL.__version__)"'
```

Then open Nextcloud, click the **PhotoSort** tab, choose a small **throwaway**
source folder of photos and a destination, leave **Dry run** on to preview, then
uncheck it to run for real.

> **Never run a live sort against your only copy of your photo library** — a live
> run *moves* files. Dry run (the default) previews without touching anything.

---

## Configuration / customisation

- **Container Python version / platform:** `fetch-binaries.sh` defaults to
  CPython 3.13 / `manylinux2014_x86_64`. Set `PY_VERSION` and `PLATFORM` if your
  container uses a different Python or architecture.
- **php path inside the container:** the worker resolves `php` and `python3`
  absolutely (`/usr/local/bin/php`, `/usr/bin/python3`) because Apache's PATH is
  minimal. Adjust `PythonLocator`/`SortService` if your image differs.

---

## License

AGPL-3.0 (matches the Nextcloud app ecosystem). The bundled PhotoSort engine
retains its own upstream license.
