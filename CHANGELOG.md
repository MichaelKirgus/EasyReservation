# Changelog

## v1.4.6 (2026-12-18) — Bugfix release

Fixes scheduled task execution. Cron-based tasks were either re-running every minute or — with `skip_if_overdue` enabled — silently skipped forever, because the stored `next_run_at` was never advanced after creation. Absolute-time (`run_at`) tasks were verified unaffected.

### Scheduled task scheduling

- **Fix frozen `next_run_at` (cron tasks re-ran every minute or were skipped forever):** `ScheduledTask::getNextRunAtAttribute()` was implicitly registered by Laravel as a get-mutator for the `next_run_at` attribute, so every PHP read returned a freshly computed next-run time instead of the stored value. `ScheduledTaskService::updateCronRunTime()`'s "has it changed?" check then compared the computed value against itself and never persisted an update — the stored `next_run_at` stayed frozen at its creation value, and the SQL due-check (`next_run_at <= now()`) remained true forever. The method is now a plain `computeNextRunAt()` (no longer a mutator); the service and controller call sites were updated accordingly.
- **Fix due-check ordering (tasks would never become due once the above was fixed):** `runDueTasks()` recomputed `next_run_at` from `now()` *before* the due-check on every pass; `getNextRunDate()` always returns a time strictly after its base, so every task was pushed one occurrence into the future before it could be due. `next_run_at` is now only computed when missing; recomputation after a run or skip (based on `last_run_at`) is unchanged. Existing tasks with a stale stored value self-heal on the first tick after deploy.
- **Bound the scheduler mutex TTL:** the live schedule (`bootstrap/app.php`) used `withoutOverlapping()` without an expiry — a scheduler container killed mid-run (e.g. during a redeploy) leaked the Redis lock and silently blocked all scheduled dispatch for up to 24 h. Both scheduler events now use `withoutOverlapping(5)`; both complete in ~1 s.

### Tests

- New `ScheduledTaskCronSchedulingTest` regression suite: an hourly cron task runs exactly once per scheduled hour (not every minute), a missing `next_run_at` is computed and persisted, and absolute-time tasks keep working. Verified red-before/green-after the fix. Full suite: 244 tests, 766 assertions, green.

## v1.4.5 (2026-12-17) — Security release

Rebuilds both images on the latest patched base components and repairs the CI test suite (red since v1.4.4):

### Base image / runtime components

- **PHP 8.3.38** in the backend (`php:8.3-fpm-alpine` floating tag, published 2026-12-17), fixing the [December 2026 PHP security releases](https://www.php.net/archive/2026.php#2026-12-17-1) — 15 vulnerabilities, five critical (CVSS 9.2–9.3), including:
  - CVE-2026-151070 — MySQL string-escaping bypass with the gb18030 charset allows SQL injection via `mysqli_real_escape_string()`, `PDO::quote()` and emulated PDO prepares — the most relevant fix for this app's PDO/MySQL stack
  - CVE-2026-150739 — unbounded loop in `DateTimeZone::getTransitions()` (denial of service)
  - CVE-2026-150691 / CVE-2026-150690 — OPcache/JIT memory corruption (critical)
  - CVE-2026-151113 / CVE-2026-150630 — Apache-module use-after-free / memory corruption (critical; not applicable to the FPM image, fixed regardless)
  - CVE-2024-8928 — temporary files left behind by aborted requests can fill the disk
- **nginx** patched against the [December 9, 2026 nginx security release](https://nginx.org/en/security_advisories.html) — 6 advisories, fixed in mainline 1.31.11 and stable 1.30.9:
  - frontend: `nginx:alpine` now resolves to **1.31.11**
  - backend: Alpine v3.25's nginx package is now **1.30.9-r0**
  - CVE-2026-137663 (use-after-free when discarding request body), CVE-2026-141128 (TLS 1.3 keepalive segfault), CVE-2026-141132 (buffer overflow with `underscores_in_headers` and FastCGI/uwsgi/SCGI backends), CVE-2026-141133 (memory disclosure via `$document_root`), CVE-2026-141135 (HTTP/3 OCSP use-after-free), CVE-2026-141138 (`ngx_http_mp4_module` buffer overflow)
- **Node.js v22.24.0** for the frontend build stage (floating `node:22` tag), picking up the [December 9, 2026 Node.js security releases](https://nodejs.org/en/blog/vulnerability/december-2026-security-releases) for the 22.x LTS line.
- Backend base is now on **Alpine v3.25**; curl, brotli-libs and the remaining Alpine packages refresh via the existing `apk upgrade --available` step.

### CI test suite

The Backend Tests workflow failed with 66 tests since v1.4.4: CI has no `.env` (encrypted model attributes threw `MissingAppKeyException`) and no Redis server (`TranslationService->flush()` during login threw `RedisException` with the default redis translation-cache driver). `backend/phpunit.xml` now provides a test-only `APP_KEY` and selects the `database` translation-cache driver (the `translations` table is created by the existing migration). The suite passes again — 241 tests, verified against a PHP 8.3 runtime matching CI. No application code changed.

## v1.4.4 (2026-11-19) — Security release

Rebuilds both images on the latest patched base components and updates all PHP/JS application dependencies to their fixed versions:

### Base image / runtime components

- **PHP 8.3.37** in the backend (`php:8.3-fpm-alpine` floating tag), fixing the [November 2026 PHP security releases](https://www.heise.de/news/PHP-behebt-17-Sicherheitsluecken-vier-erlauben-Ausfuehrung-von-Schadcode-11531249.html) — 17 vulnerabilities (fixed in 8.2.36 / **8.3.37** / 8.4.28 / 8.5.13), including RCE-capable ones:
  - CVE-2026-129289 — FPM `FCGI_KEEP_CONN` handling (remote code execution)
  - CVE-2026-115560 — deserialization via session upload progress
  - CVE-2026-129496 — use-after-free in the timezone cache
  - plus critical CVE-2026-126714 and CVE-2026-129481.
- **nginx** patched against the [November 2026 nginx security release](https://www.heise.de/news/Webserver-nginx-Update-schliesst-schwere-Luecken-11530216.html) — 10 CVEs, five of them CVSS 9.2 use-after-free issues enabling RCE ("nginx2root"), some present in the code since 2007:
  - frontend: `nginx:alpine` now resolves to **1.31.9** (mainline fix)
  - backend: Alpine's `nginx` package is now **1.30.7-r0** (stable fix)
  - CVE-2026-113425, CVE-2026-118899, CVE-2026-120967, CVE-2026-120993, CVE-2026-121810, CVE-2026-123007, CVE-2026-123633, CVE-2026-123634, CVE-2026-123640, CVE-2026-125283
- **Node.js v22.23.5** for the frontend build stage (floating `node:22` tag).
- curl 8.23.0 / brotli-libs 1.2.1 remain at their latest patched Alpine versions via the existing `apk upgrade --available` step in both runtime stages.

### Backend PHP dependencies (`composer.lock`)

All Composer packages updated to fixed versions — `composer audit` now reports **zero advisories** (previously 15+):

- **laravel/framework v12.46.0 → v12.73.0** — fixes [CVE-2026-114509](https://nvd.nist.gov/vuln/detail/CVE-2026-114509) (critical)
- guzzlehttp/guzzle 7.10.0 → 7.16.3, guzzlehttp/psr7 → 2.13.4
- symfony/* components to the latest patched 7.4.x releases (http-foundation v7.4.23, http-kernel v7.4.23, yaml v7.4.23, mailer v7.4.22, …)
- league/commonmark → 2.10.7

Also added a `config.platform.php = "8.3.99"` pin in `composer.json` so future dependency updates always resolve against the runtime PHP (8.3) instead of whatever version runs on the developer machine — this prevents lock files from containing packages that require a newer PHP than the image actually ships.

### Frontend JS dependencies (`package-lock.json`)

All npm dependencies re-resolved — `npm audit` went from **17 vulnerabilities** (2 critical, 8 high) down to **4 moderate**, all in dev-only test tooling:

- vite → 7.3.8 (fixes GHSA-698v-4r3x-3vcv, GHSA-r825-w8mm-5pxw, GHSA-587h-7wmj-h5pm, GHSA-9jrq-w75r-8gcw, GHSA-rq7h-c2jc-7f22)
- axios → 1.21.1 (prototype-pollution gadgets, ReDoS in `data:` URL parser and proxy bypass, HTTP/2 DNS/proxy control bypass)
- vue + @vue/server-renderer → 3.5.45 (fixes XSS via missing CR in attribute-name blacklist, GHSA-g2v6-rqmx-r4w6)
- source-map-js → 1.2.4 (event-loop DoS), shell-quote → 1.12.0 (critical command injection via concurrently), follow-redirects → 1.16.3 (credential stripping on redirects), dompurify → 3.4.18, vitest/@vitest/mocker → 4.1.12
- happy-dom ^20.11.6 → ^21.0.4 (dev-only; fixes GHSA-834v-8h66-3h79 host code execution and SSRF via iframe/stylesheet parsing)

Remaining: 4 moderate advisories in the dev-only chain `@vue/test-utils` → js-beautify → editorconfig → minimatch <11.0.1 (CPU DoS; not shipped in any production image — fixing would require a breaking change of test tooling).

## v1.4.3 (2026-10-28) — Security release

Rebuilds both images on the latest patched base components:

- **brotli 1.2.1** in both runtime images (frontend `nginx:alpine`, backend `php:8.3-fpm-alpine` + nginx/curl), fixing [CVE-2026-111497](https://nvd.nist.gov/vuln/detail/CVE-2026-111497) — buffer overflow in the Brotli decoder (out-of-bounds write, potential RCE via crafted brotli stream). **Listed in CISA's Known Exploited Vulnerabilities catalog** (added 2026-10-27).
- **Node.js v22.23.4 'Jod' LTS** for the frontend build stage (floating `node:22` tag), fixing the [October 2026 Node.js security releases](https://nodejs.org/en/blog/vulnerability/october-2026-security-releases): CVE-2026-105481/105482/105483, CVE-2026-106069/106070–106074 and the bundled brotli fix (CVE-2026-111497).
- curl updated to 8.23.0 in both images as part of the Alpine security updates.
- `backend/.dockerignore` added: keeps local-only files (`vendor/`, stale `bootstrap/cache/*.php` discovery caches, `.env`) out of the build context so local builds match CI and no secrets leak into image layers.

## v1.4.2 (2026-10-21) — Security release

- Rebuilt on **PHP 8.3.36** to address two critical PHP vulnerabilities:
  - [CVE-2026-109618](https://nvd.nist.gov/vuln/detail/CVE-2026-109618) — memory corruption during request parsing (unauthenticated RCE via crafted HTTP requests, CVSS 8.1/Important)
  - [CVE-2026-109619](https://nvd.nist.gov/vuln/detail/CVE-2026-109619) — use-after-free in error handling / worker state (unauthenticated RCE, CVSS 8.1/Important, 9.2 Critical per PHP Group)
- No application code changes. The backend base image `php:8.3-fpm-alpine` now resolves to the patched 8.3.36 release; this version republishes the images so deployed instances run the fixed PHP.
