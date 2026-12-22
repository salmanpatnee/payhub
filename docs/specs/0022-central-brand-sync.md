# 0022. Brands come from PayHub Central

**Date**: 2026-12-21
**Status**: Accepted

_Drafted from the PayHub handoff list in the Central repo spec `0014-central-owned-brands` (PayHub Central, `docs/specs/0014-central-owned-brands/index.md`). The decision was made there. This spec turns the handoff into the PayHub build. Run `/architect` in this repo to ratify it._

## Summary

Brands (name, logo, colors, website) move out of PayHub and into PayHub Central. PayHub stops creating and editing brands. When a brand changes, Central sends a small "brands changed" ping and PayHub pulls the full brand list at once. An hourly job does the same pull as a safety net, keeps a saved copy in the existing `brands` table, and downloads logos only when they changed. Payment pages keep working when Central is down, because PayHub always serves from its own copy. A brand is archived in Central, never deleted, and PayHub hides archived brands from the pickers for new work while old payments keep their brand. A temporary read only endpoint lets Central copy this deployment's existing brands once.

## Context

Today each PayHub deployment has its own Admin Brands pages (`Admin/BrandController`, `admin/brands/*`). With ten deployments, the same brand has to be typed ten times and drifts. Central now owns one shared list (Central spec 0014, contract `docs/central-brands-api.md` in the Central repo, v1).

Facts about this codebase that shape the build:
- `brands` has `name`, `slug` (unique), `website_url`, `logo_path`, `primary_color`, `secondary_color` (already nullable) and timestamps. The slug is the shared key. It is made with `Str::slug`, so it is lowercase, but a name with no letters gives an empty slug, which Central refuses.
- Logos are on the `public` disk under `brands/`. Pages build the URL with `asset('storage/'.$brand->logo_path)` (`ClientPaymentController`, line about 1205). The rule is jpg, jpeg, png, webp or svg, up to 2 MB.
- `payments.brand_id`, the `brand_user` pivot and `PAYMENT_DEFAULT_BRAND` (a slug, `config/payments.php`) stay as they are.
- Brand pickers: `PaymentController` (create and edit options, and `formDefaults`), `Admin/UserController` (create and edit lists), validation in `StorePaymentRequest`, `UpdatePaymentRequest`, `StoreUserRequest` and `UpdateUserRequest` (`exists:brands,id`). Payment lists, filters and `DashboardMetrics` also list brands by name.
- The central API group in `routes/api.php` already has `central.enabled`, `central.token` (hash match with `current` and `next` slots, own rate limit counter, one audit line) and a `central_audit` log. Tokens are stored here only as SHA 256 hashes.
- Central holds the plain token for each deployment. PayHub keeps only its hash for incoming calls, so the plain value has to be pasted into a new env value for the outgoing sync.

## Requirements

**User stories**:
- As an admin, I want brands to come from Central so that I do not type the same brand in every deployment.
- As an agent, I want to pick only active brands for a new payment link and keep my old payments unchanged, so that archived brands do not get new work.
- As a client, I want the payment page to keep showing the right name, logo and colors even when Central is down.
- As a Central operator, I want a one time read of this deployment's brands so that nothing has to be retyped.

**Acceptance criteria** (the contract, each one IDed and independently checkable):
- **AC-1**: `brands` has two new nullable columns: `archived_at` (datetime) and `logo_hash` (char 64). `slug` stays unique and is the match key. Nothing else in the table changes.
- **AC-2**: With `CENTRAL_BRANDS_URL` and `CENTRAL_BRANDS_TOKEN` set, a job named `central:sync-brands` runs every hour without overlap (the safety net for a missed ping) and calls `GET {CENTRAL_BRANDS_URL}/api/payhub/v1/brands` with `Authorization: Bearer <token>`. It uses HTTPS only, a 10 second timeout, no redirects and no retry. With either value missing, the job does nothing and writes nothing.
- **AC-2b**: `POST /api/central/v1/brands/changed` (own counter, 12 a minute, same `central.enabled` and `central.token` checks) carries no data. It answers `202` at once and then runs the same sync as AC-2, under a lock so two pings never sync together. With the sync not configured, it still answers `202` and does nothing. Central sends this ping a few seconds after any brand is added, edited, archived or restored (spec 0014).
- **AC-3**: The job accepts only a 200 reply whose `contract_version` is `v1` and whose `brands` is a list, and in which every row has a valid `slug` (`[a-z0-9-]+`, up to 255), a `name` (1 to 255), `primary_color` and optional `secondary_color` as `#RRGGBB`, an optional `website_url` and a boolean `archived`. Anything else (a non 200, bad JSON, one bad row) changes nothing and writes one fixed log line. Unknown keys are ignored.
- **AC-4**: In one transaction, every row is upserted by slug: `name`, `website_url`, `primary_color`, `secondary_color` (null stays null) and `archived_at` (set to now when `archived` turns true, kept if already set, cleared when it turns false). A brand that is new to this deployment is created. A failed transaction changes nothing and leaves no new logo file behind.
- **AC-5**: A logo is downloaded only when the row's `logo_hash` differs from the local `logo_hash`. An empty local hash counts as different, so logos that came from the one time import are downloaded once. The download is HTTPS only, from the same host and port as `CENTRAL_BRANDS_URL`, with no redirects, a 10 second timeout and a 2 MB cap enforced while reading. The type is checked from the bytes (jpeg, png, webp, svg), and the SHA 256 of the bytes must equal the reply's `logo_hash`. The file is saved on the `public` disk under `brands/` with a random name.
- **AC-6**: Logo files are changed in a safe order: the new file is written first, then the row is updated, then the old file is deleted after the commit. A live page never points at a missing file. A logo that fails (bad host, size, type, hash or network) keeps the old logo and does not stop the other brands. A row whose `logo_url` is null clears the local `logo_path` and `logo_hash` and deletes the old file after the commit.
- **AC-7**: A local brand that is missing from the reply is never deleted or changed. Its slug is written once per run in one log line.
- **AC-8**: A 401 is logged at error level with a fixed line that says the token was refused. A 429 pauses the job until `Retry-After` has passed (the job returns early, it never sleeps). A 403, 404 or 5xx, a timeout or a network error changes nothing and logs one fixed line. The token never appears in a log line, an exception message, Sentry or a queue payload.
- **AC-9**: `php artisan central:sync-brands` runs the same code by hand and prints one fixed line with the counts (created, updated, logos downloaded, missing) or a fixed refusal line. It exits 1 on a refused or failed sync.
- **AC-10**: Archived brands are hidden from the pickers for new work. The create payment form, the agent mapping lists on the user create and edit forms and `PAYMENT_DEFAULT_BRAND` (an archived default gives no default) never offer an archived brand. `StorePaymentRequest` refuses an archived `brand_id` on a new payment. `StoreUserRequest` and `UpdateUserRequest` refuse an archived id in `brand_ids`, except one the user is already mapped to.
- **AC-11**: An old payment whose brand is archived still opens, shows and saves. `UpdatePaymentRequest` accepts an archived `brand_id` only when it equals the payment's current `brand_id`, and the edit form still lists that one brand. The user edit form still lists an archived brand the user is already mapped to, marked as archived, so saving the form never silently drops the mapping.
- **AC-12**: Payment lists, filters, exports, `DashboardMetrics` and every client payment page still show archived brands with their name, logo and colors.
- **AC-13**: The Admin Brands pages are gone: `Admin/BrandController`, `StoreBrandRequest`, `UpdateBrandRequest`, `admin/brands/*`, the preview component if nothing else uses it, the `admin.brands.*` routes and the sidebar item. There is no way left to create, edit or delete a brand in PayHub. `brand_user`, `payments.brand_id` and `PAYMENT_DEFAULT_BRAND` still work. Seeders and tests that used `Brand::create` use the factory (with an `archived()` state) or a sync fixture.
- **AC-14**: A temporary endpoint `GET /api/central/v1/brands` sits behind the existing `central.enabled`, `central.token` (own counter, 6 a minute) and HTTPS checks, and writes the usual audit line. It returns 200 with `contract_version` `v1` and `brands[]`, each with `slug`, `name`, `website_url`, `primary_color`, `secondary_color` and `logo_url` (the public absolute URL of the logo on this deployment, or null). It returns every brand, archived ones included, sorted by name. It writes nothing. A database failure gives 503 `{"error":"brands_unavailable"}`.
- **AC-15**: `docs/integrations/central-dashboard-api.md` says the temporary endpoint exists, why, and that it is removed after the import (an exception to "never returns brand names"). A short note in `docs/agent.md` says brands are managed in Central.

## Options considered

The option was chosen in the Central spec. Short record here so this spec stands on its own.

### Option 1: PayHub pulls the list from Central on a schedule into its own copy (chosen)

Pros: payment pages never wait on Central, so they keep working when Central is down. `payments.brand_id` and `brand_user` do not change. The same pull pattern the dashboard already uses for summaries.

Cons: a brand change reaches payment pages within about a minute when the ping arrives, and within an hour if a ping is lost (a new logo one sync later). The plain token now also lives in this deployment's env.

### Option 2: PayHub calls Central live on every payment page

Rejected: Central down means payment pages down.

### Option 3: Central pushes brands into each PayHub

Rejected: Central would need write access to ten deployments, which breaks "Central never writes to a PayHub".

## Decision

**Chosen option**: Option 1: a scheduled pull into the existing `brands` table, with archive instead of delete and a one time read only export for the import.

**Implementation skills**: `laravel-best-practices` (`laravel/boost`, `.claude/skills/laravel-best-practices/`) · `pest-testing` (`laravel/boost`, `.claude/skills/pest-testing/`)

## Rationale

Keeping the local `brands` table as the source for every page means nothing else in PayHub has to learn about Central. Only the writer changes: the admin pages are replaced by one job.

Decisions made while drafting (RECOMMEND items, each with its runner up):
- **One bad row stops the whole sync** (AC-3). Runner up: skip the bad row and carry on. Rejected because Central already validates every row, so a bad row means the contract is broken and a partial copy would hide it.
- **429 pauses the job instead of sleeping** (AC-8). Runner up: sleep for `Retry-After`. Rejected because a sleeping scheduled job blocks the scheduler.
- **A downloaded logo must match `logo_hash`** (AC-5). Runner up: trust the reply. Rejected because the hash is free to check and proves the file is the one Central meant.
- **An archived brand stays visible to a user already mapped to it** (AC-10, AC-11). The handoff only said "hide them". Hiding them completely would make `sync()` on the user form drop that mapping without anyone noticing, so the edit form keeps it visible and marked.
- **A hand command `central:sync-brands`** (AC-9). The handoff did not list it, but the rollout says "wait for one good sync before the next deployment", and an operator needs a way to run and see one.
- **Plain token in env** is an accepted exception (Central spec). Runner up: a second brands only token in Central. Deferred to the "token replacement without a gap" work in Central.

## Feature design

**Data model**: one migration on `brands`: `archived_at` (dateTime, nullable) and `logo_hash` (char 64, nullable). `Brand::$fillable` gets both. `archived_at` is cast to datetime. `BrandFactory` gets an `archived()` state. No other table changes.

**Config** (`config/central.php`, new `brands` key):

| Key | Env | Meaning |
|---|---|---|
| `brands.url` | `CENTRAL_BRANDS_URL` | Central's public base URL, HTTPS |
| `brands.token` | `CENTRAL_BRANDS_TOKEN` | the plain token Central holds for this deployment |

With either empty, the sync is off. The token is read from config only inside the fetch class and passed as a `#[SensitiveParameter]`, like `FetchSummary` in Central. It is never put in a job payload.

**Pieces** (`App\Services\CentralBrands\`):
- `FetchCentralBrands`: the one call (AC-2). Returns the reply or throws a `BrandSyncRefused` with a fixed message per failure.
- `CheckBrandsReply`: pure checks for AC-3.
- `DownloadCentralLogo`: AC-5 download and checks.
- `SyncBrandsFromCentral`: the upsert, the logo order, the missing log and the pause (AC-4, AC-6, AC-7, AC-8). Called by the scheduled `Schedule::call` in `routes/console.php` (same pattern as the stale sweeps, `->name('central:sync-brands')->hourly()->withoutOverlapping()`) and by the command.
- `Console\Commands\SyncBrandsCommand`: AC-9.
- `Api\Central\CentralBrandListController`: the temporary export (AC-14), one query selecting only the needed columns.

**API surface**:

| Endpoint | Method | Auth | Key outputs | Key errors |
|---|---|---|---|---|
| `{CENTRAL_BRANDS_URL}/api/payhub/v1/brands` (outgoing, Central's contract) | GET | bearer `CENTRAL_BRANDS_TOKEN` | `contract_version`, `generated_at`, `brands[]` | 401, 403, 429 + `Retry-After`, 503 |
| `/api/central/v1/brands` (incoming, temporary) | GET | existing central token | `contract_version`, `brands[]` | 401, 403, 404 (central off), 429, 503 `brands_unavailable` |

**Value sourcing** (where every produced or displayed value comes from):

| Value | Source |
|---|---|
| `brands.name`, `website_url`, colors | the reply row, colors saved as sent (already uppercase) |
| `brands.slug` | the reply row, never changed |
| `brands.archived_at` | `archived` in the reply: now when it turns true, unchanged when already set, null when false |
| `brands.logo_path` | a new random file name under `brands/` on the `public` disk |
| `brands.logo_hash` | the reply's `logo_hash`, saved only after the downloaded bytes hash to the same value |
| Logo type | detected from the bytes with `finfo`, never from the URL or file name |
| Pause time after a 429 | `Retry-After` seconds, saved in the cache |
| Export `logo_url` | `asset('storage/'.$brand->logo_path)`, null when there is no logo |

**Key invariants**:
- PayHub never deletes a brand. No route, controller method or job removes a row.
- `payments.brand_id` always points at an existing row, and archived brands keep their row, logo and slug.
- A page never points at a missing logo file (new file first, delete old after commit).
- A bad reply, a non 200 or a failed transaction changes nothing.
- The token is never logged, never in a payload and never in an exception message.
- The sync never writes to Central.

**Security model**:
- The outgoing call carries only the bearer token and reads public data. Brand names, colors and logos are shown to clients anyway.
- The logo download is limited to Central's own host and port, so a bad reply cannot make PayHub fetch other hosts (no SSRF).
- The type and size checks plus the hash match stop a swapped or oversized file.
- The temporary export reuses the existing token and HTTPS checks and the audit line. It returns brand fields only and no payment or personal data.

**Configuration required**: `CENTRAL_BRANDS_URL` and `CENTRAL_BRANDS_TOKEN` in `.env` (never committed). `php artisan config:clear` after setting them on shared hosting. The existing scheduler (`schedule:run` every minute) already runs the job.

**Critical test scenarios** (for `/test`, each maps to an acceptance criterion):
- Happy path: a v1 reply creates new brands and updates existing ones by slug, verifies **AC-4**.
- Happy path: a changed `logo_hash` downloads the logo, saves it under `brands/`, then deletes the old file after the commit, verifies **AC-5**, **AC-6**.
- Failure: a non 200, bad JSON, `contract_version` `v2` and one bad row each change nothing, verifies **AC-3**.
- Failure: a logo on another host, over 2 MB, the wrong type or the wrong hash keeps the old logo and still syncs the other brands, verifies **AC-5**, **AC-6**.
- Failure: a 401 logs the fixed error line, a 429 pauses until `Retry-After`, and neither line contains the token, verifies **AC-8**.
- Edge: a local brand missing from the reply stays unchanged and is logged once, verifies **AC-7**.
- Edge: an archived brand is not offered on the create form, is refused by `StorePaymentRequest`, still passes `UpdatePaymentRequest` for the payment that already has it, and stays visible and marked on the user edit form, verifies **AC-10**, **AC-11**.
- Edge: an archived default brand gives no default, verifies **AC-10**.
- Regression: payment lists, filters and the client payment page still show an archived brand, verifies **AC-12**.
- Auth: the temporary export gives 401 without a valid token and 403 over HTTP, and returns archived brands, verifies **AC-14**.
- No route can create, edit or delete a brand (route list check), verifies **AC-13**.

## Build plan

Build approach follows Central's: a thin working thread first, then one strand at a time.

1. Data and config: the migration, `Brand` fillable and cast, `BrandFactory::archived()`, the `central.brands` config keys, satisfies **AC-1**
2. The temporary export: `CentralBrandListController` and its route in the existing central group, plus the contract doc note, satisfies **AC-14**, **AC-15**. Ship this first, because Central's `brands:import` needs it
3. Stop brand edits: remove the `admin.brands.*` routes and the sidebar item (the files stay until step 8), satisfies the first part of **AC-13**. Deploy with step 2
4. Sync thin thread: `FetchCentralBrands`, `CheckBrandsReply`, `SyncBrandsFromCentral` for text fields only, the command and the schedule line, satisfies **AC-2**, **AC-3**, **AC-4**, **AC-9**
5. Logos: `DownloadCentralLogo` and the safe file order inside the sync, satisfies **AC-5**, **AC-6**
6. Failure handling: the 401 line, the 429 pause, the missing brand log and the secret free logging, satisfies **AC-7**, **AC-8**
7. Archived rules: the pickers, the three requests, the default brand and the user and payment edit forms, satisfies **AC-10**, **AC-11**, **AC-12**
8. Clean up: delete `Admin/BrandController`, the two requests, `admin/brands/*`, the unused preview component, `BrandManagementTest`, and switch seeders and tests to the factory. Add the `docs/agent.md` note. Satisfies **AC-13**, **AC-15**. Do this only after every deployment is imported and syncing
9. Rollout checklist (below), not code

## Rollout (with Central)

1. Deploy Central first.
2. Deploy steps 1 to 3 here: the export endpoint, and no more brand editing in PayHub. From now on nobody creates or edits brands here.
3. Central runs `php artisan brands:import {key}` for this deployment. Any row it refuses (for example an empty slug, a bad color or a bad website) is fixed here first, then the import is run again.
4. Staff review the printed clashes in Central. The first sync makes this deployment's local brand match Central's values, so a clash changes how live pages look. Fix them in Central first.
5. Deploy steps 4 to 7, set `CENTRAL_BRANDS_URL` and `CENTRAL_BRANDS_TOKEN` on one deployment, run `php artisan central:sync-brands` once and check it, then the next deployment.
6. After every deployment syncs, do step 8 and remove the temporary export endpoint.

## Consequences

**Positive**:
- One place for brands, and every deployment shows the same name, logo and colors.
- Payment pages and payments data do not change shape, and keep working when Central is down.
- No brand can be lost by accident, because there is no delete.

**Negative / tradeoffs**:
- A brand change reaches payment pages within about a minute when the ping arrives, and within an hour if a ping is lost. A new logo one sync later.
- Brands can no longer be fixed on the spot in PayHub if Central is down.
- The plain token now lives in `.env`. If the token for this deployment is replaced in Central, `CENTRAL_BRANDS_TOKEN` must be updated too, or the sync stops with 401 (logged loudly).
- Central holds one token while PayHub accepts `current` and `next`, so a rotation here is not seamless for brands.
- Slugs are reserved forever.

**Neutral**:
- The summary contract says it never returns brand names. The temporary export is a short lived exception, documented in the contract file.
- `docs/agent.md` and the nav access matrix lose the Brands item.

## Follow-up

- [x] Ratify this spec with `/architect` (2026-12-21).
- [ ] Remove the temporary `GET /api/central/v1/brands` endpoint after every deployment is imported.
- [ ] Check every deployment for brands with an empty or odd slug before the Central import (`Str::slug` gives an empty slug for a name with no letters).
- [ ] The Central "token replacement without a gap" work must cover `CENTRAL_BRANDS_TOKEN`.
- [ ] If a brand ever needs a hot fix while Central is down, decide whether to allow a temporary local edit (not planned).
