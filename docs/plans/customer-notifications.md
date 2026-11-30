# Plan — customer notifications (SMS + in-app) — v3

Scope: **customer-facing notifications only**. Staff/ops notifications are out of scope.

Source: the inventory agreed on 2026-11-30, the v2 plan, and the code review that followed it. Every
trigger below was checked against the current code; file references are in each row.

### What changed in v3

- `payment_received` and `order_completed` are **two separate notifications**.
- **Bank transfer never sends a payment SMS.** It sends only the order-completion SMS.
- **Only one SMS provider may be enabled at a time**, enforced in the write path.
- Fixed the review findings: refund trigger, `sms_logs` columns, config naming, flat settings merge,
  refund pattern risk, test expectations, dedupe seam for the database channel.
- Added the **bank-transfer blocker**: today checkout marks a bank-transfer payment `COMPLETED` and
  fires `PaymentCompletedEvent`, so an unpaid transfer already completes the order. That has to be
  settled before either notification can be correct.

---

## Decisions

1. **Two money notifications, not one.**
   - `payment_received` — an online payment landed (purpose `order`, method not `bank_transfer`,
     amount > 0).
   - `order_completed` — the order reached `completed`, whether by the system after payment or by an
     admin confirming it manually. This is the only SMS a bank-transfer customer gets.
2. **Both SMS are sent when both events happen.** An online checkout that completes instantly will
   send two messages in quick succession. That is the requested behavior; if it proves noisy, a
   `min_gap` coalescing window can be added later without changing the catalog.
3. **Bank transfer is manual.** Checkout must leave the payment pending and the order open; an admin
   records the payment and confirms the order. This is a **behavior change to money flow** and needs
   explicit sign-off before Phase 1 (see "Blocker").
4. **Free orders** (`amount = 0`, `no_payment`) send no `payment_received`; they do send
   `order_completed` (it is a real confirmation).
5. **`payment_failed` is DB-only.** Backing out of a gateway and retrying must not produce
   "failed" then "received" texts minutes apart.
6. **No review notifications.** Review moderation stays silent.
7. **`access_ready` SMS is coalesced per order** (one SMS per order); DB rows stay per enrollment.
8. **`refund_completed` becomes `instant` only after its pattern exists.** Until the pattern is
   registered it stays `bulk`, so refund SMS does not silently stop.
9. **One provider enabled at a time.** `sms.active` is the selected provider; at most one gateway may
   have `enabled = true`, and the write path enforces the invariant atomically.
10. **Timeliness is the requirement; mechanism is provider-specific.** `instant` uses a pattern when a
    code exists, else service-line text. `bulk` is queued text and may take up to an hour. Skipping is
    logged, never silently downgraded.
11. **One pattern per option.** Patterns are a single `pattern_code`; a provider switch means
    re-entering the codes, which is a deliberate admin action, not a per-provider matrix.
12. **Capabilities and senders come from config**: `service_line`, `pattern_from`, `text_from`,
    credentials, sandbox. Pattern and text traffic may use different lines.

### Provider reality (checked 2026-11-30)

- **IPPanel** — pattern is the only send type that bypasses the monitoring queue; webservice text can
  lag. Pattern uses named variables.
- **Melipayamak** — `SendByBaseNumber` is a pattern call (`bodyId` + ordered variables). Free text is
  `SendSimpleSMS2`.
- **Kavenegar** — `sms/send` submits free text immediately from the chosen line; `verify/lookup` is the
  template path (`token`, `token2`, `token3`, positional; tokens cannot contain spaces) and takes no
  sender.

---

## Blocker — bank transfer completes at checkout today

`BankTransferPaymentProcessor::process()` sets the payment `COMPLETED` and dispatches
`PaymentCompletedEvent` immediately (`app/Services/Payment/BankTransferPaymentProcessor.php:37`), so
the order completes before any money arrives and provisioning starts. The checkout controller's own
docblock says the opposite ("pending order awaiting manual payment verification").

Required before Phase 1:

- `process()` leaves the payment `pending` and returns a pending result (new
  `PaymentProcessResultData::pending()`), with the transfer instructions in the checkout response.
- Admin confirmation path: admin records/updates the payment, then sets the order to `completed`
  (`UpdateOrderAction` already dispatches `OrderStatusUpdatedEvent`, which is the `order_completed`
  trigger).
- Tests: checkout with `bank_transfer` → payment `pending`, order not completed, no
  `PaymentCompletedEvent`, no provisioning; admin confirm → order completed, one `order_completed`
  notification.

This is a payment behavior change, not a notification change. Get sign-off before touching it.

---

## Notification catalog (final)

| # | Type key | Channels | Fires when | Priority |
| --- | --- | --- | --- | --- |
| 1 | `payment_received` | DB + instant SMS | online order payment completes (not bank transfer, amount > 0) | P0 |
| 2 | `order_completed` | DB + instant SMS | order reaches `completed` (auto or admin) | P0 |
| 3 | `payment_failed` | DB | gateway attempt fails, not order-closed/timeout | P0 |
| 4 | `access_ready` | DB per enrollment + instant SMS per order | provisioning reaches `healthy` | P0 |
| 5 | `refund_completed` | DB + instant SMS + mail | refund reaches `completed` | P0 |
| 6 | `order_placed` | DB | checkout created an order | P1 |
| 7 | `provisioning_delayed` | DB (+ instant SMS at 60 min) | access not ready 15 min after payment | P1 |
| 8 | `refund_requested` | DB | a refund is opened | P1 |
| 9 | `wallet_topup` | DB + instant SMS | wallet top-up payment completes | P1 |
| 10 | `order_cancelled` | DB | order cancelled by system/admin | P2 |
| 11 | `access_expiring` | DB + bulk SMS | 30 and 7 days before `access_end_date` | P2 |
| 12 | `wallet_gift_allocated` | DB (SMS option exists, off) | campaign credit (already live) | — |

`order_placed` has **no SMS**: for online payments `payment_received` follows immediately, and bank
transfer only gets `order_completed` by decision.

---

## SMS provider model

### Config shape (keeps the existing `gateways` name)

```php
// config/sms.php
'active' => env('SMS_ACTIVE_GATEWAY', 'ippanel'),

'gateways' => [
    'ippanel' => [
        'enabled'      => (bool) env('SMS_IPPANEL_ENABLED', true),
        'service_line' => (bool) env('SMS_IPPANEL_SERVICE_LINE', false),
        'from'         => env('IPPANEL_FROM', '1000'),
        'api_key'      => env('IPPANEL_API_KEY'),
        'sandbox'      => (bool) env('IPPANEL_SANDBOX', false),
    ],
],

'notifications' => [
    'payment_received' => [
        'enabled'  => false,
        'delivery' => 'instant',
        'pattern_code' => '',
        'text_template' => null,
    ],
],
```

No rename to `sms.providers`: `SmsGatewayEnum::defaultConfig()`, `SettingKeyEnum::SMS_IPPANEL`, the
secret-field list and `SmsGatewaySettingData` all read `gateways`. Adding a provider still means an
enum case, a setting key and a secret-field entry — Phase 0 lists them.

### Single-provider invariant

- `sms.active` names the gateway in use; at most one gateway may have `enabled = true`.
- `UpdateSmsGatewaySettingAction` writes both in one settings transaction: enabling provider A sets
  `enabled = false` on every other provider and points `active` at A. Disabling A with no replacement
  is allowed (SMS is then off), but `active` must never name a disabled provider.
- `SmsManager` resolves the enabled gateway at send time. If it finds more than one (manual edit,
  restored backup), it refuses to send, records `ACTIVE_GATEWAY_MISSING` with the reason, and logs —
  no guessing, no failover.
- Admin list exposes one `enabled` switch; the API rejects a second `enabled = true` unless the same
  request disables the current one.

### Contract

```php
interface SmsProviderContract
{
    public function key(): SmsGatewayEnum;

    /** @return list<SmsMechanismEnum> PATTERN, SERVICE_TEXT, BULK_TEXT, from config */
    public function mechanisms(): array;

    /** PatternRef = {code, variables[]}; $values maps semantic name => value */
    public function sendPattern(PatternRef $pattern, array $values, string $to, string $optionKey): SmsSendResult;

    public function sendServiceText(string $to, string $text, string $optionKey): SmsSendResult;

    public function sendBulkText(string $to, string $text, string $optionKey): SmsSendResult;

    public function isConfigured(): bool;
}
```

`SmsSendResult`: `ok`, `provider_message_id`, `http_status`, `raw_body` (truncated), `error`.

Routing in `SmsManager`:

| Option delivery | Pattern code | Service text | Result |
| --- | --- | --- | --- |
| `instant` | yes | — | `PATTERN` |
| `instant` | no | yes | `SERVICE_TEXT` |
| `instant` | no | no | skip: `pattern_missing` / `provider_unsupported` |
| `bulk` | yes | — | pattern |
| `bulk` | no | — | `BULK_TEXT` if supported, else skip |

---

## Observability

`sms_logs` already has `status` (HTTP status), `data` (provider body), `content`, `type`, `to`, `from`,
`sent_at`. Do **not** re-add those.

Add:

- `provider` (string, backfill `ippanel`),
- `mechanism` (`pattern|service_text|bulk_text`, backfill `pattern` for pattern-era types),
- `provider_message_id` (nullable),
- `delivery_status` (nullable, normalized),
- `delivered_at` (nullable).

Backfill is a separate restartable command. Skip reasons: keep `GATEWAY_DISABLED`, `NOT_CONFIGURED`,
`OPTION_DISABLED`, `PATTERN_MISSING`, `EMPTY_MESSAGE`; add `PROVIDER_UNSUPPORTED`,
`ACTIVE_GATEWAY_MISSING`, `NO_PHONE`.

---

## Notification platform

### Type registry

`App\Enums\Notification\CustomerNotificationTypeEnum` maps each type to its translation keys,
resource type and optional SMS option. It is the only place that knows a type's SMS option.

### Classes

`app/Notifications/Customer/{PaymentReceived,PaymentFailed,OrderCompleted,AccessReady,ProvisioningDelayed,
RefundRequested,RefundCompleted,OrderPlaced,WalletTopup,OrderCancelled,AccessExpiring}Notification.php`.

- `via()` → `[CustomerDatabaseChannel::class]` plus `SmsChannel::class` when the type has an SMS option.
- `toDatabase()` → `{type,title,message,resource_type,resource_id}` (unchanged contract).
- `toSms()` → semantic variables + fallback text + option type.

`RefundCompletedNotification` moves here, gains `database`, keeps mail.

### Dedupe (per channel, claim-based)

Table `notification_deliveries`:
`id, user_id, type, resource_type, resource_id, channel, dedupe_key unique, status
(pending|sent|skipped|failed), attempts, last_error, claimed_at, completed_at, created_at`.

`CustomerDatabaseChannel` and `SmsChannel` both go through
`SendCustomerNotificationAction::claim($key, $channel)`:

1. `insertOrIgnore` the row as `pending`.
2. Existing row: `sent`/`skipped` → stop; `pending` younger than 2 min → stop; `failed` or stale
   `pending` → conditional update and proceed only if one row changed.
3. Success → `sent`; gate refusal → `skipped`; provider rejection → `failed` with `last_error`.

Because the database channel is a custom channel class, the claim wraps it the same way it wraps SMS.
`via(['database'])` would bypass the claim and is not used.

Scope keys:

| Notification | Scope key |
| --- | --- |
| `payment_received`, `wallet_topup` | `{type}:payment:{payment_id}` |
| `payment_failed` | `payment_failed:payment:{payment_id}` |
| `order_completed`, `order_placed`, `order_cancelled` | `{type}:order:{order_id}` |
| `access_ready` (db) | `access_ready:enrollment:{enrollment_id}` |
| `access_ready` (sms) | `access_ready:order:{order_id}` |
| `provisioning_delayed` | `provisioning_delayed:enrollment:{enrollment_id}` |
| `refund_*` | `{type}:refund:{refund_id}` |
| `access_expiring` | `access_expiring:enrollment:{id}:{access_end_date}:d{days}` |

### Events and triggers

| Notification | Trigger |
| --- | --- |
| `payment_received` | queued `ShouldHandleEventsAfterCommit` listener on `PaymentCompletedEvent`; require `purpose = order`, method `!== bank_transfer`, `amount > 0`; read the updated order (partial payments never dispatch `OrderStatusUpdatedEvent`, so this event is the reliable hook) |
| `order_completed` | `OrderStatusUpdatedEvent` with status `completed`, plus the admin `UpdateOrderAction` path (it dispatches the same event). Deduped per order, so auto + manual cannot double-send |
| `payment_failed` | `PaymentTransaction` observer: status becomes `failed` → `PaymentFailedEvent`; skip `ORDER_CLOSED` and `STUCK_TIMEOUT`. `FailPaymentAttemptAction` uses a query-builder update (no model events), which is acceptable only because those reasons are skipped — do not rely on it for other failures |
| `order_placed` | `OrderPlacedEvent` after the checkout transaction commits, in `CreateOrderFromCartAction`; DB only |
| `access_ready` | `EnrollmentAccessReadyEvent` after `save()` when `provisioning_status` transitions to `healthy` (in `ProvisioningAttemptService::resolveEnrollment()` and `Enrollment::activateIfNoProvisioningRequired()`), active enrollments only. DB per enrollment. SMS: `NotifyAccessReadyJob(order_id)` delayed ~2 min, unique per order, one SMS if any enrollment is healthy |
| `provisioning_delayed` | `NotifyProvisioningDelayedJob` at +15 min from `OrderStatusUpdateListener`; optional SMS re-check at +60 min |
| `refund_requested` | `Refund` observer on `created` — covers `CreateRefundAction`, `RefundOrderAction`, `RefundBundlePurchaseAction` |
| `refund_completed` | existing `RefundCompletedEvent` / `SendRefundCompletedNotification` (add DB) |
| `wallet_topup` | `UpdateStatusesAfterPaymentListener` wallet branch, after `TopupWalletAction` |
| `order_cancelled` | `OrderStatusUpdatedEvent` → `cancelled` with reason `system`/`admin` |
| `access_expiring` | new `enrollments:notify-expiring` command, scheduled in `bootstrap/app.php` `withSchedule()`, windows 30/7 |
| `wallet_gift_allocated` | existing listener; add the SMS channel |

Access readiness is not enrollment activation: payment sets `enrollment_status = active` immediately;
access can still be missing while provisioning runs. `access_ready` keys off `provisioning_status`.

---

## Phases

### Phase 0 — platform (no new sends)

Build: `SmsDeliveryEnum`, `SmsMechanismEnum`, `PatternRef`, `SmsSendResult`, `SmsProviderContract`,
`SmsManager`, IPPanel adapter, `CustomerNotificationTypeEnum`, `CustomerDatabaseChannel`,
`SendCustomerNotificationAction`, `notification_deliveries`, `sms_logs` columns, single-provider
invariant in the gateway write action, option `delivery` plus a single `pattern_code`,
`pattern_from`/`text_from` gateway fields, and `resolve()` coverage for the new fields.

Acceptance:

- Existing OTP test passes unchanged; **the refund test is updated** (it asserts
  `via() === ['mail', SmsChannel::class]` and the `Notifications\Order` namespace).
- Routing table rows: pattern, service text, skip, bulk.
- Dedupe: first send wins; second is a no-op; failed channel retries once and succeeds; sent channel
  never repeats; stale `pending` is re-claimed; parallel claims → one send.
- Database channel is deduped too (the custom channel is used).
- Enabling a second provider atomically disables the first; `active` never points at a disabled one.
- Legacy `pattern_code` settings still resolve.

### Phase 0.5 — bank transfer pending (blocker, needs sign-off)

Change `BankTransferPaymentProcessor::process()` to leave the payment pending, add
`PaymentProcessResultData::pending()`, return transfer instructions at checkout, and cover the admin
confirmation path. No notification code in this phase.

### Phase 1 — money (P0)

Build: `PaymentReceivedNotification`, `OrderCompletedNotification`, `PaymentFailedNotification`,
`refund_completed` DB, refund option moved to `instant` **only when its pattern is set**.

Acceptance:

- Online payment → one `payment_received` row + SMS; order completion → one `order_completed` row +
  SMS (two messages, as decided).
- Bank transfer checkout → no payment notification; after admin confirms → exactly one
  `order_completed`.
- Free order → no `payment_received`, one `order_completed`.
- Replay `PaymentCompletedEvent` → one row/attempt; repeated `OrderStatusUpdatedEvent` → one.
- SMS failure after the DB row → retry sends SMS, DB does not duplicate.
- Failed transaction: skipped for `ORDER_CLOSED` / `STUCK_TIMEOUT`; never an SMS.
- Refund completion: DB + SMS + mail once each.

### Phase 2 — access and lifecycle (P1)

Build: `EnrollmentAccessReadyEvent`, `AccessReadyNotification`, `NotifyAccessReadyJob`,
`ProvisioningDelayedNotification`, `NotifyProvisioningDelayedJob`, `OrderPlacedNotification`,
`RefundRequestedNotification`.

Acceptance:

- Three-course order → three DB rows, one `access_ready` SMS.
- No `access_ready` while `in_progress`; repeated `resolveEnrollment()` adds nothing.
- Provisioning failure → DB at 15 min; SMS only at 60 min when enabled.
- Refund created through all three actions → one `refund_requested` each.

### Phase 3 — wallet, cancellation, retention (P2)

Build: `WalletTopupNotification`, wallet-gift SMS channel, `OrderCancelledNotification`,
`NotifyExpiringEnrollmentsCommand`, `AccessExpiringNotification`.

Acceptance: top-up notifies once; expiry windows 30/7 once per window, and again after renewal; a
double cancel notifies once.

### Phase 4 — admin surface

Build: option `delivery` in schema/rules (pattern stays a single `pattern_code`), gateway
`pattern_from`/`text_from` fields, single-provider switch, and a read-only SMS log screen backed by
`GET settings/sms-logs`. Optional `POST sms-notifications/{option}/test` (guarded, sandbox-aware).
Keep `SmsNotificationOptionKeyRule`.

---

## Rollout

1. Deploy Phases 0 and 0.5 with every SMS option disabled; DB notifications go live.
2. Create patterns for: payment received, order completed, access ready, wallet top-up, refund
   completed. Register codes in admin.
3. Enable `payment_received` and `order_completed`; watch `sms_logs` (provider, mechanism, status,
   data) for a day.
4. Enable `access_ready`, `wallet_topup`.
5. Enable `refund_completed` as `instant` once its pattern exists.
6. Enable `provisioning_delayed` and `access_expiring` last.

## Out of scope

| Item | Why |
| --- | --- |
| Seminar session reminder | `seminars` has no session datetime; `Term` dates are not linked to a session |
| "New content in a product you own" | content lives in Moodle; no publish event here |
| Coupon expiry / abandoned cart SMS | marketing, own design and cost approval |
| Staff/ops notifications | excluded by the requester |
| Migrating OTP onto `SmsManager` | separate task; avoids login regressions |
| Automatic provider failover | ambiguous timeouts could double-send; manual switch only |
| Delivery-report handlers | columns added now; handlers come later |
| `payment_failed` SMS | noisy; DB only |

## Open questions

1. Sign-off on the bank-transfer change (Phase 0.5): payment pending at checkout, admin confirms. This
   changes money behavior, so it is a product/ops decision, not an implementation detail.
2. For an instantly completed online payment, two SMS arrive together. Accept, or add a `min_gap`
   coalescing window later?
3. Confirm the neutral `payment_received` copy and the `order_completed` copy (order id, amount, no
   links).
