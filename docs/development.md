# Development

## Prerequisites

- Node.js 24 with npm 11
- PHP 8.3+, Composer (the released app still supports PHP 8.2; the development
  dependencies target the Nextcloud 35 API)
- Docker + Docker Compose

## Quick Start

```bash
# install dependencies
npm install

# build the application
npm run build

# start Nextcloud, PostgreSQL and the background job runner
npm run up

# enable the app (required only once)
npm run enable-app

# allow connection, when running a local signd.it dev server
npm run occ -- config:system:set allow_local_remote_servers --value=true --type=boolean

# OR use another signd.it instance for development (e.g. test.signd.it)
npm run occ -- config:app:set integration_signd api_url --value=https://your-signd-instance.com
```

Nextcloud: **http://localhost:8080** — login `admin` / `admin`

## npm Scripts

| Command                    | Description                                          |
|----------------------------|------------------------------------------------------|
| `npm run up`               | Start Nextcloud, PostgreSQL and cron                 |
| `NC_VERSION=34 npm run up` | Start a specific NC version                          |
| `npm run down`             | Stop containers                                      |
| `npm run build`            | Build frontend                                       |
| `npm run watch`            | Build frontend with hot reload                       |
| `npm run enable-app`       | Enable the app in Nextcloud (once per new container) |
| `npm run occ -- <command>` | Run any `occ` command in the container               |
| `npm test`                 | Run frontend tests (Vitest, single run)              |
| `npm run test:watch`       | Run frontend tests in watch mode                     |
| `npm run test:e2e`         | Run E2E tests (Playwright, headless)                 |
| `npm run test:e2e:headed`  | Run E2E tests with browser window                    |

Each NC version gets its own Docker volumes — no conflicts when switching.

## Local background jobs

`npm run up` starts the `cron` service once Nextcloud reports that it is installed.
It runs `cron.php` every minute as `www-data` and shares the web container's
Nextcloud files, app checkout and signd.it connection settings. This runs all
due Nextcloud jobs. The PDF polling interval still applies. Stop any previous
manual cron loop to avoid running two schedulers.

After enabling the app, check the following without opening Nextcloud in a
browser. The cron log should show PHP running as `www-data`. Once a run has
finished, check the last execution time of `DownloadFinishedJob`. A fresh
installation can take more than a minute to process the initial queue.

```bash
docker compose ps
docker compose logs --tail=10 cron
npm run occ -- config:app:get core lastcron
npm run occ -- background-job:list | grep DownloadFinishedJob
```

## Checking automatic transfers

Use a signd.it build that provides GET /api/finished-documents (digisign #22777).
Deploy the API before enabling the feature. Enabling transfers or changing the
rejection or group filter captures the LATEST cursor when the settings are saved.
By default, only PDFs that become available after that point are picked up.
The app stores the import preference with the transfer settings. Enabling it
later resets the cursor once. With the option selected, a new selection also
starts without a cursor and includes all still available matching PDFs from
this Nextcloud instance. Already saved PDFs are skipped. Scheduled checks and
"Check now" advance the same cursor. Clearing the option or changing only the
polling interval or fallback folder keeps the current cursor.
An API URL or key change pauses polling until an administrator saves the settings
again. Disabling transfers pauses queued work.

Nextcloud cron determines the minimum effective interval. Each run reads up to
five pages of 100 results and processes up to 25 due PDFs. Each page and its
cursor commit together. Transient errors initially retry after five minutes,
doubling up to one day. Missing ownership, expired documents and authorization
errors require an explicit retry. The admin view lists all pending documents
in pages of 50. A document retry bypasses its waiting period and refreshes
the current page without polling the feed. A failed feed check remains visible
even when the queue is empty.

For a smoke test, start a PDF from Files, move it and finish signing. Use
"Check now" or run the registered DownloadFinishedJob via occ.
Check the returned file ID in the overview, then repeat the poll and manual save.
There should be only one result. Repeat with the original file deleted, then
with the original folder deleted. For groups, verify that each child receives
its own filename and that a rejected child follows the selected filter.

## Versioning

The app version follows [Nextcloud's release process](https://docs.nextcloud.com/server/latest/developer_manual/app_publishing_maintenance/release_process.html). Changes must be documented in `CHANGELOG.md` before releasing.

After updating the app version in `appinfo/info.xml` (using the same container volume):

```bash
npm run occ -- upgrade
```

## signd Server Configuration

The app resolves the signd API URL in this order (see `SignApiService::getApiUrl()`):

1. **App config** — set manually via occ
2. **Env variable** — `SIGND_BASE_URL` (set in `docker-compose.yml`)
3. **Default** — `https://signd.it`

### Using a local signd instance

`docker-compose.yml` sets `SIGND_BASE_URL=http://host.docker.internal:7755` by default, so the container can reach a signd server running on the host.

Nextcloud blocks requests to local addresses by default. To allow them:

```bash
npm run occ -- config:system:set allow_local_remote_servers --value=true --type=boolean
```

### Using a remote signd instance

Override the URL via app config:

```bash
npm run occ -- config:app:set integration_signd api_url --value=https://your-signd-instance.example.com
```

No `allow_local_remote_servers` needed in this case.

## Tests

### Backend (PHPUnit)

```bash
composer install
vendor/bin/phpunit --testsuite Unit
```

No running NC server required — all tests use mocks.

### Frontend (Vitest)

```bash
npm test              # single run
npm run test:watch    # watch mode
```

### E2E (Playwright)

Requires running Docker environment with the app enabled and built.

```bash
npm run test:e2e           # headless
npm run test:e2e:headed    # with browser window
```

## Releasing

Releases are automated via GitHub Actions. Pushing a version tag triggers the workflow (`.github/workflows/release.yml`), which builds the frontend with Node.js 24 and creates a tarball. Before publishing the GitHub Release, the workflow verifies that the app's top-level `CHANGELOG.md` matches the file in the repository.

1. Update the version in `appinfo/info.xml` and add the matching entry to `CHANGELOG.md`
2. Commit and push to `main`
3. Run the release script:

```bash
./scripts/release.sh
```

The script reads the version from `info.xml`, creates the tag `v<version>`, and pushes it. The GitHub Action validates that the tag matches `info.xml` before building.

## Docker Volumes

Each NC version stores its data in separate named volumes (`integration_signd_nextcloud_<version>`, `integration_signd_db_<version>`). To get a clean state for a specific version:

```bash
npm run down
docker volume rm integration_signd_nextcloud_33 integration_signd_db_33
npm run up
npm run enable-app
```
