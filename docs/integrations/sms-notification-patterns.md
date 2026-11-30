# SMS notification patterns — variables reference

Which variables each configurable SMS option sends, in order, so a provider pattern can be created with
matching placeholders. The authoritative source is
`app/Enums/Sms/SmsNotificationOptionEnum::defaultVariables()` plus each notification's `toSms()`; this
page is the human-readable contract.

## How variables are used

- A notification declares **semantic names and values** (`order_id`, `amount`, …).
- When the option has a `pattern_code`, `SmsChannel` sends the pattern and passes those values as the
  pattern variables. The pattern's own text wins; the notification's `content` is only a fallback for
  options without a pattern.
- IPPanel patterns use **named** variables, so the pattern placeholders must be exactly these names.
- Values are raw: `amount` has no thousand separators, `order_id` is an integer.

## Options

| Option key | `log_type` | Sent when | Variables (in order) | Sample values | Fallback text |
| --- | --- | --- | --- | --- | --- |
| `otp` | `OTP` | login / verification code | `code` | `123456` | `messages.auth.otp.sms_content` |
| `order_paid` | `ORDER` | an online payment lands; in-app message also reports any remaining balance | `order_id`, `amount` | `1`, `250000` | پرداخت شما برای سفارش #:order_id به مبلغ :amount ریال دریافت شد. |
| `order_completed` | `ORDER_COMPLETED` | order reaches `completed` (auto or admin confirm) | `order_id` | `1` | سفارش #:order_id شما تأیید شد. |
| `enrollment_ready` | `ENROLLMENT` | provisioning becomes `healthy`; one SMS per order | `order_id` | `1` | دسترسی سفارش #:order_id شما آماده شد. |
| `provisioning_delayed` | `ACCESS_DELAY` | access still not ready at +60 min | `order_id` | `1` | دسترسی سفارش #:order_id در حال آماده‌سازی است. |
| `refund_completed` | `REFUND` | refund reaches `completed` | `order_id`, `amount` | `1`, `250000` | استرداد وجه سفارش #:order_id به مبلغ :amount ریال تأیید شد. |
| `wallet_topup` | `WALLET_TOPUP` | wallet top-up payment completes | `amount` | `500000` | کیف پول شما به مبلغ :amount ریال شارژ شد. |
| `wallet_campaign_credited` | `WALLET` | campaign gift credited | `amount` | `50000` | هدیه‌ای به مبلغ :amount ریال از کمپین :campaign به کیف پول شما اضافه شد. |
| `access_expiring` | `ACCESS_EXPIRING` | 30 or 7 days before `access_end_date` | `days` | `30` or `7` | دسترسی شما تا :days روز دیگر به پایان می‌رسد. |

Notes:

- `order_id` is the internal numeric order id, not the customer-facing `increment_id`. If the pattern
  should show the order number customers see, that needs a code change — say so before creating the
  pattern.
- `wallet_campaign_credited` sends only `amount` to the pattern; the campaign name appears in the
  fallback text and in-app message, not in the pattern variables.
- `amount` is in rials, as an integer.
- `code` is a string.
- Delivery intent per option: all of the above are `instant` except `refund_completed`,
  `wallet_campaign_credited` and `access_expiring`, which are `bulk` (a pattern still wins when set).

## Creating a pattern

1. In the IPPanel panel, create one pattern per option, with placeholders named exactly as above.
2. Copy the pattern code into admin → «اعلان‌های پیامکی» for that option.
3. Use «ارسال آزمایشی» on the option to send it to your own number. The test send uses
   `code=123456`, `order_id=1`, `amount=100000`, `days=7` unless you override `variables`.
4. A test returns `mechanism` and `provider_message_id`; check the provider panel for delivery. HTTP
   200 from the provider means accepted, not delivered.
5. Only then enable the option.

## Where this lives

- Option metadata and default variables: `app/Enums/Sms/SmsNotificationOptionEnum.php`
- Values: `app/Notifications/Customer/*`, `app/Notifications/Order/RefundCompletedNotification.php`,
  `app/Notifications/Auth/OtpSmsNotification.php`, `app/Notifications/Wallet/WalletGiftAllocatedNotification.php`
- Routing/gating: `app/Notifications/SmsChannel.php`, `app/Services/Sms/SmsManager.php`
