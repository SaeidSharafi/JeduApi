# Handoff — admin UI for SMS notifications

Base API commit: `741d0ea4e7d720b103d130ee67d8ba0623cc712c` (`main`)
Scope: what the admin panel must add or change to work with the customer-notification
release. The customer-facing UI changes are out of scope here; only the admin panel is covered.

Verify any claim below against the API at that commit:

```bash
vendor/bin/sail artisan route:list --path=api/v1/admin/settings/sms --no-ansi
```

## Endpoints

All routes live under `/api/v1/admin/settings`, require an authenticated staff token, and use the
existing `settings.view_any` / `settings.update` permissions.

| Method | Path | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `sms-gateways` | `settings.view_any` | Gateway list + field schema |
| GET | `sms-gateways/{gateway}` | `settings.view_any` | One gateway (same shape) |
| PUT | `sms-gateways/{gateway}` | `settings.update` | Save gateway |
| GET | `sms-notifications` | `settings.view_any` | Notification options + schema |
| PUT | `sms-notifications` | `settings.update` | Save options |
| POST | `sms-notifications/{option}/test` | `settings.update` | Send one test SMS |
| GET | `sms-logs` | `settings.view_any` | Delivery log (new) |

## 1. Gateway form — two new sender numbers

The gateway schema gains two optional text fields. Render them from `schema`, do not hardcode:

- `pattern_from` — the line used for instant/pattern SMS (خط خدماتی)
- `text_from` — the line used for normal/bulk SMS

`from` stays and acts as the fallback for both. If IPPanel gives you a single number today, leave the
two new fields empty; the API resolves both to `from`. Sending already picks the right number per
mechanism, so this is purely a form change.

```json
{
  "enabled": true,
  "label": "IPPanel",
  "from": "1000",
  "pattern_from": "1000",
  "text_from": "2000",
  "api_key": "***REDACTED***",
  "sandbox": false
}
```

`api_key` comes back masked. Omit it (or send the masked value) to keep the stored key; send `""` to
clear it. Enabling without a stored key is rejected with `422` on `api_key`.

## 2. Notification options — 9 rows, one pattern each

`GET sms-notifications` returns the same `schema` and shape as before, but nine options instead of
five. Order matters if the screen is hardcoded:

1. `otp` — کد ورود (OTP)
2. `refund_completed` — تأیید استرداد وجه
3. `order_paid` — پرداخت موفق سفارش (this is the `payment_received` SMS)
4. `order_completed` — تأیید سفارش **new**
5. `enrollment_ready` — آماده‌سازی دسترسی آموزشی (the `access_ready` SMS)
6. `wallet_topup` — شارژ کیف پول **new**
7. `wallet_campaign_credited` — واریز هدیه/کمپین کیف پول
8. `provisioning_delayed` — تأخیر در آماده‌سازی دسترسی **new**
9. `access_expiring` — نزدیک شدن پایان دسترسی **new**

There is **one** `pattern_code` per option. Per-provider pattern maps were rejected: only one provider
is enabled at a time, so switching provider means re-entering codes. Do not build a provider matrix.

Each option is `{key, label, state{enabled, configured, ready}, settings{enabled, pattern_code}}`.
`configured` means the pattern the option requires is present; `ready` means `enabled && configured`.

## 3. SMS log page (new)

`GET sms-logs`, paginated (default 25, max 100). Filters: `type`, `status`, `provider`, `mechanism`,
`to`, `from_date`, `to_date`, `per_page`.

Row fields: `id`, `status`, `type`, `to`, `from`, `content`, `provider`, `mechanism`,
`provider_message_id`, `delivery_status`, `data`, `sent_at`.

- `status` is the provider HTTP status, or `0` when nothing was sent.
- `status = 0` → skipped; `data.reason` explains why:
  `gateway_disabled`, `not_configured`, `option_disabled`, `pattern_missing`, `empty_message`,
  `active_gateway_missing`, `provider_unsupported`, `no_phone`.
- `mechanism` is `pattern`, `service_text` or `bulk_text`; show it as a badge. It is the answer to
  "why did this arrive an hour late".
- `provider_message_id` is what support needs when raising a ticket with the provider.

Suggested columns: sent_at, type, recipient, status badge, mechanism, provider message id; row detail
opens `data` (provider response) and the message content.

## 4. Test send (new)

One button per option row. `POST sms-notifications/{option}/test`

```json
{ "phone": "09123456789", "variables": { "order_id": 42 } }
```

Response:

```json
{ "ok": true, "mechanism": "pattern", "provider_message_id": "123", "http_status": 200, "error": null }
```

Behavior the UI must reflect:

- It **sends even when the option is disabled** — that is intentional, so a pattern can be verified
  before enabling. Do not grey the button out with the toggle.
- The gateway sandbox switch still applies; a sandbox send returns a `Sandbox_*` id and delivers
  nothing.
- Missing pattern on an instant option → `422` with `errors.pattern_code`; show that message.
- `404` for an unknown option key.
- The attempt appears in the SMS log as `type = TEST`.

Sample variables: `code=123456`, `order_id=1`, `amount=100000`, `days=7`. Only pass `variables` when
testing a specific case; the defaults are fine for a smoke test.

## 5. Behavior the admin should see in copy

- Marking an order **completed** (admin update) sends the `order_completed` SMS when that option is
  enabled. Add a hint to the confirmation modal.
- Creating a **refund** sends an in-app "refund requested" notice; completing it sends the refund
  SMS/mail. No extra admin action.
- All new SMS options ship **disabled**. In-app notifications are always on.
- **Bank transfer caveat:** checkout still auto-completes a bank-transfer payment, so the
  `order_completed` SMS fires at checkout today, not after manual verification. The fix is tracked as
  Phase 0.5 in `docs/plans/customer-notifications.md`; do not write copy promising "after we verify
  your transfer" until that lands.

## 6. Not available yet — do not build UI for it

- `delivery` per option (`instant`/`bulk`): the backend supports it, the admin schema does not expose it.
- Per-provider patterns.
- A single-provider selector: with only IPPanel this is just the existing `enabled` toggle; a second
  provider needs a radio and backend enforcement.
- Delivery-report (DLR) status handling: the columns exist, nothing fills them yet.

## 7. Verification

One Pest process per Sail stack. Focused run for everything this handoff touches:

```bash
vendor/bin/sail bin pest tests/Feature/Api/V1/Admin/Settings --parallel
```

Contract sources, if the UI needs to read the code rather than the response:
`routes/Api/V1/admin/setting.php`, `app/Data/Admin/Settings/Sms/`, and
`app/Http/Controllers/Api/Admin/Settings/SmsNotificationSettingsController.php`.
