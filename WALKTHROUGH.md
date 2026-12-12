# Change walkthrough — shop payment recovery

## TL;DR

Customers were getting misleading payment results: a gateway timeout could be saved as a definite failure and then look retryable, while wallet shortfalls surfaced as generic errors. This change adds one shared outcome classifier, keeps ambiguous attempts `pending` with an advisory warning, and **never blocks another payment attempt**; bank verification remains the only step that can settle a payment. Missing gateway configuration is now a definitive local failure, not an ambiguous one. The storefront shows payment details inline on the order page, adds a payment-details link and a back action, and uses the shared Radix dialogs. It shipped as `e8870e0a` (`feat(shop-payment): recover payment outcomes without locking retry`).

## Big picture

```mermaid
flowchart LR
  C[Checkout / Retry / Top-up controllers]:::changed --> A[Shop payment actions]:::changed
  A --> P[Payment processors]:::changed
  P --> G[Bank / Digipay / ACECR gateways]
  P --> K[PaymentOutcomeClassifier]:::new
  K --> S[ProcessShopPaymentAction]:::changed
  S --> M[(Payment: status + initiation_outcome)]:::new
  A --> R[RetryOrderPaymentAction: no lock]:::changed
  R --> M
  M --> O[OrderData: advisory warning + payment id]:::new
  O --> F[Storefront basket / order / top-up UI]:::changed
  classDef new fill:#d4f8d4,stroke:#2a7a2a
  classDef changed fill:#fff3c4,stroke:#b58900
```

## How it works now

The main scenario: an ambiguous gateway initiation, then a customer retries immediately.

```mermaid
sequenceDiagram
  participant Shop
  participant API
  participant Proc as Payment processor
  Shop->>API: POST retry-payment
  API->>API: lock order; no unresolved-attempt gate
  API->>Proc: create PENDING, process()
  Proc->>Proc: classify = unknown
  Proc->>Proc: keep Payment PENDING
  Proc-->>API: ShopPaymentProcessingException
  API->>API: store initiation_outcome=unknown (advisory)
  API-->>Shop: 504 unknown, can_retry=false
  Shop->>API: GET order details
  API-->>Shop: payment_attempt_unresolved=true, unresolved_payment_id
  Shop->>API: POST retry-payment again
  API->>Proc: create a new PENDING attempt
  API-->>Shop: 200 redirect to the gateway
  Note over API: Only bank verification can credit the order, so a second attempt cannot double-pay it.
```

The wallet path differs only before payment creation: checkout and retry check wallet activity and the fresh balance against the final/locked amount, return 422 with Rial shortfall metadata, and let the storefront offer a pre-filled top-up.

## Changes by purpose

### Payment outcome and wallet pre-flight (API business logic)

One classifier decides “successful / pending / failed / unknown” for both the API response and what the processor persists. A previous attempt is never a retry gate.

| File | What changed | Why |
| --- | --- | --- |
| `app/Services/Payment/PaymentOutcomeClassifier.php` | New shared classifier; `isDefinitiveFailure()` gates persistence | Prevent the API saying “unknown” while the saved payment says “failed” |
| `app/Actions/Shop/Payment/ProcessShopPaymentAction.php` | Stores `initiation_outcome` on ambiguous attempts; wallet failures still terminalize through `FailPaymentAttemptAction` | Keep the warning information without locking retry |
| `app/Actions/Shop/Payment/BuildPaymentResponseAction.php` | Uses the classifier for the envelope; Mellat code allowlist | Keep envelope and persistence in sync |
| `app/Actions/Shop/RetryOrderPaymentAction.php` | No unresolved-attempt guard; accepts actor/IP/user-agent | Any pending order with a balance can be paid again |
| `app/Exceptions/Gateway/PaymentGatewayConfigurationException.php` | New typed local-config failure | A missing `client_id` is definitive, not an ambiguous gateway result |
| `app/Actions/Wallet/AssertWalletActiveAction.php`, `AssertSufficientWalletBalanceAction.php` | Wallet eligibility separated from balance; pre-flight checks | Reject impossible payments before creating an order/payment |
| `app/Exceptions/Gateway/PaymentGatewayRejectedException.php` | Typed provider rejection (502) | Distinguish a definite refusal from a transport failure |
| `app/Services/Payment/MellatGatewayPaymentProcessor.php`, `DigipayPaymentProcessor.php`, `AcecrLegacyGatewayPaymentProcessor.php` | Persist `FAILED` only for definitive outcomes; ambiguous stays `PENDING`; Digipay config failure is definitive | Same reason as above |

### HTTP boundary and controllers

| File | What changed | Why |
| --- | --- | --- |
| `app/Contracts/Payment/PendingPaymentPreparerContract.php` | Adds typed `ipAddress` / `userAgent` | Payment actions stop reading `Request` |
| `app/Actions/Payment/PreparePendingPaymentAction.php` | Uses the passed context instead of `request()` | Same |
| `app/Http/Controllers/Api/Shop/Sale/CheckoutController.php` | Passes `$request->ip()` / `userAgent()` | Same |
| `app/Http/Controllers/Api/Shop/Student/RetryPaymentController.php` | Passes actor + request context; documents permissive retry | Same |
| `app/Http/Controllers/Api/Shop/Wallet/WalletTopupController.php` | Passes request context | Same |
| `app/Actions/Shop/CreateOrderFromCartAction.php`, `app/Actions/Admin/Payment/CreatePaymentAction.php` | Thread context through | Same, without changing admin contracts |

### Data contracts

| File | What changed | Why |
| --- | --- | --- |
| `app/Data/Shop/Student/Order/OrderData.php` | Adds advisory `payment_attempt_unresolved` and `unresolved_payment_id` | Warn the customer and link to the saved payment; never hide retry |
| `app/Data/Shop/Wallet/WalletTopupRequestData.php` | Enforces the 100,000 Rial minimum and purpose-eligible methods | Match the agreed top-up contract |

### Gateway eligibility

| File | What changed | Why |
| --- | --- | --- |
| `app/Services/Payment/GatewayService.php` | Wallet/bank transfer excluded from top-up; simulator is checkout-only; eligibility receives the method | Do not offer a method its processor cannot handle |

### API docs and examples

| File | What changed | Why |
| --- | --- | --- |
| `resources/responses/shop/payment/retry-wallet-shortfall-error.json`, `retry-wallet-inactive-error.json` | New retry-specific fixtures with a real order ID | Previews previously showed `order_id: null` |
| `resources/responses/shop/payment/wallet-shortfall-error.json`, `wallet-inactive-error.json` | New checkout/top-up fixtures; empty metadata as `[]` | Match the actual envelope |
| `docs/Digestions/DIGEST_API_INTERFACES.md`, `DIGEST_CORE_LOGIC.md`, `docs/payment-response-guide.md` | Document the advisory warning, permissive retry, config failure, and eligibility rules | Keep digests and frontend guide accurate |

### Storefront recovery UX

| File | What changed | Why |
| --- | --- | --- |
| `~/www/JeduFront/shop/src/lib/paymentOutcome.js` | Adds `resolveApiPaymentError()` | One mapping for basket/order/top-up |
| `~/www/JeduFront/shop/src/lib/paymentFailure.js` | Wallet shortfall/hints helpers | Shared recovery data |
| `~/www/JeduFront/shop/src/sections/profile/item-pages/student/financial-reports/OrderDetails.jsx` | Warning only; retry always available for a pending order with balance; links to the saved payment | Never lock the customer |
| `~/www/JeduFront/shop/src/sections/profile/item-pages/student/financial-reports/components/OrderFinancialsSection.jsx` | Shows the latest attempt inline with a “جزئیات پرداخت” link | Payment details on the order page, less friction |
| `~/www/JeduFront/shop/src/sections/profile/item-pages/student/financial-reports/PaymentDetails.jsx` | Adds a back action | No dead-end payment page |
| `~/www/JeduFront/shop/src/sections/profile/item-pages/student/financial-reports/WalletTopUp.jsx` | Radix dialog; sessionStorage block after a lost top-up response; history CTA | Prevent duplicate top-up charges |
| `~/www/JeduFront/shop/src/sections/profile/item-pages/student/financial-reports/components/WalletTopUpForm.jsx` | 16px amount input; `blocked` disables submit | Design-system compliance and duplicate prevention |
| `~/www/JeduFront/shop/src/sections/profile/item-pages/student/financial-reports/ResultModal.jsx` | Rebuilt on shared Radix `DialogContent` + `IconButton` | Remove hand-rolled focus trap/modal |
| `~/www/JeduFront/shop/src/sections/profile/item-pages/student/financial-reports/WalletShortfallDialog.jsx` | Shared shortfall/inactive dialog | One recovery surface for basket and order details |
| `~/www/JeduFront/shop/src/lib/walletTopUp.js` | Shortfall-to-Toman suggestion and initiation result reuse the shared classifier | Message and pre-filled form cannot disagree |

### Tests

| File | What changed | Why |
| --- | --- | --- |
| `tests/Feature/Http/Controllers/Api/Shop/Student/RetryPaymentControllerTest.php` | Shortfall dataset; ambiguous→retry succeeds; completed-payment race; order warning fields | Cover the decisions, not the classes |
| `tests/Feature/Services/Payment/DigipayConfigurationFailureTest.php` | Missing `client_id` marks payment/transaction failed | Prove a local config fault never becomes unknown |
| `tests/Feature/Services/Payment/Digipay/DigipayConfigRepositoryTest.php` | Expects the typed configuration exception | Match the new contract |
| `tests/Feature/Services/Payment/*` | Updated expectations for ambiguous-pending and simulator eligibility | Match the new persistence policy |
| `~/www/JeduFront/shop/src/lib/*.test.mjs` | Shared-error and top-up block cases | Pure logic coverage |

## Decisions and trade-offs

- **Chose warning-only over a hard retry lock.** The customer must never be trapped because a gateway is faulty or a local credential is missing. The bank verification step is the only place that credits the order, so a second attempt cannot double-settle it.
- **Chose to leave ambiguous attempts `pending`.** A failed row would falsely imply a confirmed decline; pending plus a warning keeps the truth visible.
- **Chose a typed `PaymentGatewayConfigurationException`.** A missing `client_id` never reaches the provider and must close the attempt as failed, not unknown.
- **Chose the shared Radix dialogs over keeping the custom modal.** The design system requires `DialogContent`; Radix already handles focus trap, Escape, and focus return.
- **Chose a sessionStorage marker for a lost top-up response.** The client has no payment ID to reconcile; the marker blocks resubmission until the customer opens history. Clearing browser storage bypasses it.
- **Kept the top-up eligibility change.** Wallet and bank transfer cannot fund a top-up; this is now documented rather than silent.
- **No top-up maximum was added.** No verified configured/documented cap exists, so inventing one would be worse than recording the limitation.

## Review focus

1. **Duplicate attempts and stale pending rows** — `app/Actions/Shop/RetryOrderPaymentAction.php`. Retry is intentionally permissive, so several PENDING attempts can exist. Confirm `payments:expire-pending` eventually closes the stale ones after an order leaves PENDING, and that a late callback for an old attempt cannot complete alongside a newer one. This is the spot I am least sure about.
2. **Classifier rules vs provider codes** — `app/Services/Payment/PaymentOutcomeClassifier.php:49`. Mellat `errorId <= 0`, Digipay `9004`/`9009`/`9011`, and “anything not a payment exception” map to unknown; verify that a definitive decline is not kept pending and vice versa. Money risk lives here.
3. **Digipay configuration failure** — `app/Services/Payment/Digipay/DigipayConfigRepository.php:81` and `DigipayPaymentProcessor.php:61`. Confirm the typed exception is caught, transaction/payment become failed, and the customer can pick another method.
4. **ACECR Legacy status mapping** — `app/Exceptions/Gateway/PaymentGatewayRejectedException.php` now extends `BankException` (502). Check that 4xx/no-`RefId` are the only definitive cases and 5xx/transport stays pending.
5. **Order warning shape** — `app/Data/Shop/Student/Order/OrderData.php:110`. It reads the already loaded `payments` collection; confirm every order endpoint that needs the flag loads `payments`, and that the added fields are acceptable to older clients.
6. **Nested Radix dialogs** — `WalletTopUp.jsx:202` and `ResultModal.jsx:40`. The result dialog opens above the top-up dialog; keyboard Escape/outside-click behavior has not been checked in a real browser.
7. **Docs/contract drift** — retry examples show a real order ID, and the guide must not reintroduce a 409 unresolved lock. Re-run Scribe generation if docs are published from these annotations.

## How to verify

Run in `/home/kuro/www/JeduShop`:

```bash
vendor/bin/sail bin pint --dirty --test --format agent
vendor/bin/sail bin pest tests/Feature/Http/Controllers/Api/Shop/Student/RetryPaymentControllerTest.php --parallel
vendor/bin/sail artisan test --compact --parallel
```

Expected: Pint passes; retry tests pass; full suite passes. Full suite result: **5573 passed (28,137 assertions)**.

Run in `~/www/JeduFront/shop`:

```bash
node --test src/lib/paymentFailure.test.mjs src/lib/paymentOutcome.test.mjs src/lib/walletTopUp.test.mjs
npx eslint $(git diff HEAD --name-only | grep -E '\.(js|jsx)$')
npm run build
```

Expected: 44 Node tests pass, ESLint exits 0, Next.js build succeeds. I ran all three; they pass. I did not manually exercise the dialogs or the top-up block in a browser.

## Not done / follow-ups

- No commit, push, or deployment; both working trees are dirty.
- No browser/E2E check of the nested dialogs, focus return, or the top-up block; `next build` is the only frontend integration check.
- Stale PENDING attempts are intentionally left alone so a late callback can still settle; they are closed by the expiry/cancellation jobs. Decide whether a reconciliation report is needed.
- Existing pending attempts created before this change have no `initiation_outcome`; they simply carry no warning and never blocked retry anyway.
- `docs/plans/shop-payment-recovery.md` remains an untracked plan/spec file.
- Top-up initiation still has no server-side idempotency key; a lost response without a payment ID is mitigated only by the client-side block plus history review.
