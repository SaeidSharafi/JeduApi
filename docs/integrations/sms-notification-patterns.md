# SMS notification patterns — variables reference

Which variables each configurable SMS option sends, in order, so a provider pattern can be created with
matching placeholders. The authoritative source is
`app/Enums/Sms/SmsNotificationOptionEnum::defaultVariables()` plus each notification's `toSms()`; this
page is the human-readable contract.

The admin API serves the same fact: each option in `GET /api/v1/admin/settings/sms-notifications` returns
`variables` as `[{key, label, example}]` (placeholder name, Persian label, sample value), beside its
`description` (when the SMS is actually sent). The panel renders those fields instead of keeping its own
copy of the pattern or trigger rules.

## How variables are used

- A notification declares **semantic names and values** (`order_id`, `amount`, …).
- Every option is informational, so `SmsChannel` sends it through its pattern and nothing else: no
  `pattern_code` means no SMS, recorded as a `pattern_missing` skip. The `content` a notification also
  builds is never sent for an option — it is only what the log shows, and what a promotional message
  with no option uses.
- IPPanel patterns use **named** variables, so the pattern placeholders must be exactly these names.
- Values are raw: `amount` has no thousand separators, `order_id` is the `increment_id` string.

## Options

| Option key | `log_type` | Sent when | Variables (in order) | Sample values | Logged text |
| --- | --- | --- | --- | --- | --- |
| `otp` | `OTP` | login / verification code | `code` | `123456` | `messages.auth.otp.sms_content` |
| `order_registered` | `ORDER_REGISTERED` | free order (amount zero) is finalized | `name`, `order_id` | `سارا احمدی`, `1001` | «:name» عزیز، سفارش #:order_id شما ثبت شد… |
| `order_paid` | `ORDER` | an online or wallet payment lands; in-app message also reports any remaining balance | `name`, `order_id`, `amount` | `سارا احمدی`, `1001`, `250000` | «:name» عزیز، پرداخت شما برای سفارش #:order_id به مبلغ :amount ریال دریافت شد. |
| `order_completed` | `ORDER_COMPLETED` | order reaches `completed` (auto or admin confirm) | `name`, `course` | `سارا احمدی`, `دوره نمونه` | «:name» عزیز، ثبت‌نام شما در دوره :course تأیید شد. |
| `refund_completed` | `REFUND` | refund reaches `completed` | `name`, `order_id`, `amount` | `سارا احمدی`, `1001`, `250000` | «:name» عزیز، استرداد وجه سفارش #:order_id به مبلغ :amount ریال تأیید شد. |
| `enrollment_ready` | `ENROLLMENT` | provisioning becomes `healthy`; one SMS per order | `name`, `course` | `سارا احمدی`, `آموزش جامع PHP` | «:name» عزیز، دسترسی شما به :course آماده شد. |
| `provisioning_delayed` | `ACCESS_DELAY` | access still not ready at +60 min | `name`, `course` | `سارا احمدی`, `آموزش جامع PHP` | «:name» عزیز، دسترسی شما به :course در حال آماده‌سازی است. |
| `access_expiring` | `ACCESS_EXPIRING` | 30 or 7 days before `access_end_date` | `name`, `course`, `days` | `سارا احمدی`, `آموزش جامع PHP`, `30` | «:name» عزیز، دسترسی شما به :course تا :days روز دیگر به پایان می‌رسد. |
| `wallet_topup` | `WALLET_TOPUP` | wallet top-up payment completes | `name`, `amount` | `سارا احمدی`, `500000` | «:name» عزیز، کیف پول شما به مبلغ :amount ریال شارژ شد. |
| `wallet_campaign_credited` | `WALLET` | campaign gift credited | `name`, `amount` | `سارا احمدی`, `50000` | «:name» عزیز، هدیه‌ای به مبلغ :amount ریال از کمپین :campaign به کیف پول شما اضافه شد. |

Notes:

- `name` is the customer's first + last name, trimmed. OTP deliberately does **not** include
  it: that pattern already exists and adding a variable would break it.
- `course` differs by option: `order_completed` uses the **product short name** of the first item;
  `enrollment_ready`, `provisioning_delayed` and `access_expiring` use the **actual product name**
  (for the order-level access SMS, multiple courses are joined with «، »).
- `order_id` is the customer-facing `orders.increment_id` — the number the shop shows and the student
  quotes in support — not the internal database id.
- `wallet_campaign_credited` sends only `amount` to the pattern; the campaign name appears in the
  fallback text and in-app message, not in the pattern variables.
- `amount` is in rials, as an integer.
- `code` is a string.
- Every option is pattern-only and instant by nature; there is no bulk/free-text fallback and no
  delivery selector. Free text belongs to promotional sends (a message whose type matches no option).

## Creating a pattern

1. In the IPPanel panel, create one pattern per option, with placeholders named exactly as above.
2. Copy the pattern code into admin → «اعلان‌های پیامکی» for that option.
3. Use «ارسال آزمایشی» on the option to send it to your own number. The test send uses the option's
   `sampleValues()` — `code=123456`, `name=مشتری نمونه`, `course=دوره نمونه`, `order_id=1`,
   `amount=100000`, `days=7` — unless you override `variables`.
4. A test returns `mechanism` and `provider_message_id`; check the provider panel for delivery. HTTP
   200 from the provider means accepted, not delivered.
5. Only then enable the option.

## Where this lives

- Option metadata, default variables and sample values: `app/Enums/Sms/SmsNotificationOptionEnum.php`
  (`defaultVariables()`, `sampleValues()`, `variables()`, `description()`), with the copy in
  `lang/fa/sms.php` and `lang/en/sms.php` (`notifications.<value>.description`, `variables.<name>.label`)
- Values: `app/Notifications/Customer/*`, `app/Notifications/Order/RefundCompletedNotification.php`,
  `app/Notifications/Auth/OtpSmsNotification.php`, `app/Notifications/Wallet/WalletGiftAllocatedNotification.php`
- Routing/gating: `app/Notifications/SmsChannel.php`, `app/Services/Sms/SmsManager.php`
