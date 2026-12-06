# LMS Eight (window.eight.ir) shop API — vendored reference

Vendored on **2026-12-05**. The provider does not publish a documentation site:
the integration guide and its Postman collection in this directory were the
provider's own hand-off and are the only authoritative source for this API.
Spec #217 story 21 requires the source domain to be recorded, so the files are
vendored here rather than linked: a fresh clone must be able to follow the
contract without access to the original hand-off. The guide filename carries the
provider export timestamp `1689204788` (2023-07-12 23:33 UTC); the examples
inside use 2026 dates. The provider has not published a newer guide, so these
files remain the contract this integration was written against.

| File | What it is |
| --- | --- |
| `GUID_shop_apis_1689204788713037569_805917412964018.md` | Provider integration guide (Persian, with an English mirror). |
| `shop_apis_1689204788713037569_805917412964018.json` | Postman collection v2.1. Its default `shop_api_key` value is the deliberately invalid sample `shop_test_SAMPLE_TOKEN_NOT_VALID`; no real credential is committed. |

## Hosts

| Purpose | Host |
| --- | --- |
| API base | `https://apiwindow.eight.ir/api/shop/v1` |
| SSO consume / issued entry URL | `https://apiwindow.eight.ir` |
| Learning application (course, module and panel links) | `https://window.eight.ir` |
| **Retired — never use** | `lms.eight.ir` |

No endpoint of this API connects to `lms.eight.ir`. It is not a legacy base URL
and must never be configured, stored, emitted in a link, or put in a fixture.
The host policy lives in one class, `App\Services\Integrations\LmsEightHostPolicy`:
the client only sends requests to a configured HTTPS `apiwindow.eight.ir` base,
does not follow redirects, and rejects issued URLs outside HTTPS on
`apiwindow.eight.ir` or `window.eight.ir`. Course and module URLs must use the
HTTPS learning host. If a valid stored destination is missing, entry looks up
the enrolled course before asking for a ticket; when no safe destination is
available it still mints a ticket without a redirect (the provider opens its own
panel) rather than dead-ending a real grant.

## Request rules

- Every call, `/health` included, sends `Origin`. The provider authorizes by
  `Origin` → `Referer` → source IP. The current key accepts `eight.ir`,
  `api.eight.ir`, `localhost`, `127.0.0.1` and `::1`; the shop uses the
  configurable **`LMS_EIGHT_ORIGIN`** setting (default `https://api.eight.ir`).
- Bearer token on every call except `GET /health`. The key is server-to-server
  only: it never reaches the browser.
- `Accept: application/json` (and `Content-Type: application/json` on bodies).
- `X-Request-ID`: 8–100 characters from `[A-Za-z0-9._:-]`, unique per attempt.
  The shop passes the provisioning attempt's `correlation_id` (a UUID).
- `POST /users` also sends `Idempotency-Key` (retained 24 h).
- Dates are Gregorian UTC ISO-8601 (`2026-12-04T12:30:00Z`). Never send Tehran
  local strings.

## Identity

`username` is the cross-system learner key, 3–100 chars matching
`^[A-Za-z0-9._~:@%+\-]{3,100}$`, case-sensitive, never changed once assigned.
The shop derives it with `LearnerKey` (`nc`/`fc`/`pp` + normalized civil id).

**Never send `email` or `phone`** on `POST /users` or `POST /sso/login-url`.
If either matches an existing platform user, the provider links the shop
learner to that account.

## Rate limit

**60 requests / minute / API key.** A `429` carries `Retry-After`; the shop
releases the attempt for that delay while queue deliveries remain. The budget is
reserved atomically per outgoing call inside `LmsEightService::request()`, using
an API-key fingerprint rather than the credential itself, because one
provisioning flow makes up to three calls (user sync, grant, active-course read).
Exhausting it raises a recoverable failure with `retry_after` instead of
sleeping; single purchases, reconciliation, revocation and
`provisioning:backfill lms_eight` therefore share one budget.

## SSO tickets

`POST /sso/login-url` returns `{url, expires_at}`. The ticket is valid for at
most **60 seconds**, is consumed **exactly once** (a second use is `410 Gone`),
and the resulting session lasts at most **12 hours**. The URL is a bearer
credential: the backend only mints it, the student's browser must navigate to it
directly, and it is never fetched, prefetched, persisted or logged server-side.
The `redirect_url` must be an absolute URL on `window.eight.ir` or a safe
relative path beginning with `/`.

## Errors

Success is always `{"data": …}`; failure is
`{"error":{"code","message","request_id","details":{"fields":…}}}`. `403` is
overloaded: `source_denied` is a permanent configuration error, while
`course_access_denied` is the ordinary "no live access" answer for module and
progress reads. See the guide's status/code tables (§11) for the full list.

## See also

- `DIGEST_CORE_LOGIC.md` → `LmsEightService`, `Provisioning Provider Adapters`.
- `DIGEST_API_INTERFACES.md` → `Provisioning Provider Settings Controller`.
