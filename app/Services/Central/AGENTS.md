# Central dashboard API (app/Services/Central)

Read only data for the central dashboard. Contract: `docs/integrations/central-dashboard-api.md`. Specs: 0008 (summary), 0021 (customers).

- **One customer rule**: a customer is `lower(trim(client_email))` with a completed payment paid in the window. `CentralCustomers` is the only place that rule lives; the summary badge (`CentralSummary`) and the customer list both call it, so their totals must match. Window edges come only from `CentralWindows`.
- **Personal data**: the customer list and history return names and emails. They answer 404 with an empty body when `central.customers.enabled` is false (default on). Never log an email, a search text or a token; the audit line (`central_audit` channel) holds only `email_hash`, the first 16 characters of an HMAC-SHA256 of the lowercased email keyed with `app.key`.
- **Attempts** (`Attempts/`): `CentralAttemptRegistry` maps every `PaymentProvider` with an exhaustive `match`, so a new provider fails loudly until it has a mapper. A reply carries only `at`, `status` and `reason` from the fixed list in `CentralAttemptLabels`. Never return gateway text, response codes, AVS/CVV/3DS letters, bodies or client info.
- **History reference** is `Payment::formattedReferenceCode()` (account prefix); the account relations load `id,prefix` only, never secrets.
- **SQL runs on MySQL and sqlite** (tests): group by the normalised email, join the latest name through a subquery (MySQL `ONLY_FULL_GROUP_BY`), escape LIKE wildcards with `!`.
- **Range**: the summary takes optional `from` and `to` (both or neither, `CentralSummaryRequest`), answering one `custom` window built by the same `window()`; a breach is 422 `invalid_range`. Cache key includes the range. The customer list takes the same `from`/`to` (replacing `window`, `window.name` is `custom`); both requests share the rules through the `HasCentralRange` trait, so change them there only.
- **Limits**: customer routes allow 30 a minute per token (its own counter, `customers`) plus the per IP limit; the summary keeps 6 a minute. Failures answer 422 `invalid_request`, 404 `customer_not_found`, 503 `customers_unavailable`.
- A change to a reply shape needs the sample files in `docs/integrations/central-dashboard-*sample.json` and `tests/Feature/CentralCustomersTest.php` updated together.
