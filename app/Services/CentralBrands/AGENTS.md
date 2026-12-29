# Brand sync from PayHub Central (app/Services/CentralBrands)

## Overview

Brands (name, logo, colors, website) are managed in PayHub Central, not here. This area copies Central's list into the local `brands` table, and every page reads only that local copy, so payment pages keep working when Central is down. It is a different thing from `app/Services/Central`, which answers Central's questions about payments.

## Key files

| File | Owns |
|---|---|
| `SyncBrandsFromCentral.php` | The whole run: pause check, logo files, one transaction, the log line |
| `FetchCentralBrands.php` | The one outgoing call (`GET {CENTRAL_BRANDS_URL}/api/payhub/v1/brands`) |
| `CheckBrandsReply.php` | Checks the reply. One bad row refuses the whole reply |
| `DownloadCentralLogo.php` | Downloads and checks one logo |
| `BrandSyncRefused.php` | A sync that must change nothing, always with a fixed message |

It is started from three places: Central's ping (`POST /api/central/v1/brands/changed`, `CentralBrandsChangedController`), the hourly `central:sync-brands` schedule in `routes/console.php`, and the command below.

## Commands

```bash
php artisan central:sync-brands   # run one sync by hand, prints one line with the counts, exits 1 when refused
```

## Conventions

- Off until both `CENTRAL_BRANDS_URL` (https only) and `CENTRAL_BRANDS_TOKEN` are set. Read them through `config('central.brands.*')`.
- `slug` is the match key and never changes. PayHub never deletes a brand and never writes to Central. A local brand missing from the reply is left alone and named in one log line.
- Use `Brand::active()` in pickers for new work. Lists, filters, exports and pay pages keep showing archived brands, and an old payment or user mapping keeps its archived brand.
- Logo order matters: write the new file, commit the row, then delete the old file. A failed transaction deletes the new files.
- Logos come only from Central's own host and port, over https, with no redirects, up to 2 MB, with the type read from the bytes and the SHA 256 matching the reply. A bad logo keeps the old one and never stops the other brands.
- Never put the token, a URL, a reply body or an exception message in a log line. Log only fixed text.

## Gotchas

- A 429 from Central pauses every sync, the command included, for up to one hour (`central:brands:paused_until` in the cache).
- The ping always answers 202, even when the sync is off or fails. Look in the log for the result line.
- `GET /api/central/v1/brands` is a temporary export for Central's one time import. Remove it once every site's brands are in Central.

## Related specs

- [0022 Central brand sync](../../../docs/specs/0022-central-brand-sync.md)

_Drafted by /audit from the repo, worth a quick human pass. Edit freely: once a line stops matching this draft, later runs treat it as curated and will flag rather than overwrite it._
