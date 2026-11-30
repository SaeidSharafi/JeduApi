# Digest: Core Business Logic (Actions/Services)

Reference for uploaded-doc chat: workflows, side effects, events/jobs, invariants, and failure behavior. Read affected sections and documented dependencies. Code paths identify locations; repo access optional. Missing details or unsupplied ADR context → flag gap. Reading guide: `CODEBASE_DIGEST.md` when uploaded.

## Actions Pattern (`app/Actions/`)

### E2E Actions (`app/Actions/Testing/`)

#### ResetE2eEnvironmentAction (`app/Actions/Testing/ResetE2eEnvironmentAction.php`)
- **Purpose:** Rebuilds the isolated E2E database and returns fresh bootstrap identities for black-box tests.
- **Concurrency:** Acquires the distributed `e2e:database-reset` lock for five minutes through Laravel's native `Cache::lock()` on the default cache store's lock connection. That connection is cleared by the reset's own `Redis::connection('default')->flushdb()`, so the lock may be released before the reset finishes — accepted because the environment is a throwaway CI/CD one. It marks the E2E application as resetting, drains active jobs, and prevents new HTTP/queue work until cleanup is complete; returns `null` when another reset already owns the lock.
- **Functionality:** Terminates E2E Horizon workers, flushes the dedicated E2E Redis queue database plus the E2E cache store via the framework's `cache:clear e2e` command, clears the dedicated E2E media disk, runs `migrate:fresh`, synchronizes staff/user permissions, creates one super-admin staff identity and one complete customer identity, issues Sanctum tokens for both, and waits for a worker heartbeat before returning.
- **Failures:** Cleanup and worker readiness failures are logged with the reset ID and raised as `E2eResetFailedException`; the API exposes only the stable `E2E_RESET_FAILED` code and correlation ID.
- **Output:** Returns a unique `reset_id`, `readiness: ready`, and each bootstrap identity's ID, email, phone, password, and token.

#### SimulatorPaymentProcessor (`app/Services/Payment/SimulatorPaymentProcessor.php`)
- **Purpose:** Provides the browser-facing gateway boundary used by black-box E2E payment scenarios.
- **Availability:** Registered and advertised only when `APP_ENV=e2e` and `PAYMENT_SIMULATOR_ENABLED=true`; direct production use fails closed.
- **Initiation:** Creates one `PaymentTransaction`, sends the exact order/payment references, amount, callback URL, optional `delay_seconds` in the range 0–15, and an HMAC-SHA256 signature to the standalone simulator.
- **Verification:** Validates the signed callback's references, amount, and `success`/`failure` outcome before making a terminal transition. Terminal transactions and repeated callbacks are idempotent; failed payments remain retryable and retries create a new `Payment` for the same `Order`.

### Black-box E2E safety boundary
- **Stack contract:** `docs/e2e/BLACK_BOX_STACK.md` version 1 defines the isolated Compose services, required variables/images, health checks, startup order, shutdown, reset protocol, browser boundary, and external Mailpit/gateway controls.
- **Provider isolation:** `E2eServiceProvider` binds every outbound integration contract to its deterministic in-process fake in E2E: IMS, Moodle/Moodle Quiz, SpotPlayer, Skyroom, and Niliroom. These fakes do not make provider HTTP calls; the E2E Compose network is internal and denies undeclared egress. Niliroom is not a `ProvisioningProviderEnum` case (ADR 0013), so its fake is asserted explicitly rather than through the provisioning-provider loop — the guard exists so a later adapter cannot silently reach a real panel.
- **Verification:** Provider binding, production fail-closed configuration, reset authorization/isolation, simulator callback validation, retry semantics, and callback idempotency are covered by the provider, reset, gateway, and simulator tests described in the runbook.

### Admin Actions (`app/Actions/Admin/`)

#### Utility Actions
- **GetThumbnailUrlAction** (`app/Actions/Admin/GetThumbnailUrlAction.php`)
  - `handle(array $media): ?string`: Extracts the first cover-tagged media ID and resolves its CDN URL through Mediable. Centralized helper for admin### Jobs (`app/Jobs/`)

#### SMS Settings Actions (`app/Actions/Admin/Settings/Sms/`)
- **BuildSmsGatewaySettingAction** (`app/Actions/Admin/Settings/Sms/BuildSmsGatewaySettingAction.php`)
  - `handle(SmsGatewayEnum $gateway): array`: Resolves one SMS gateway into the admin payload `{key, label, schema, settings}`. Settings are the stored `SettingKeyEnum::SMS_IPPANEL` row merged over `config/sms.php` defaults, filtered to the keys the config declares (unknown stored keys are dropped), with the config `label` translation key resolved to the active locale only while it is still the effective value. The secret is always masked through `SettingSecretRedactor`.
- **UpdateSmsGatewaySettingAction** (`app/Actions/Admin/Settings/Sms/UpdateSmsGatewaySettingAction.php`)
  - `handle(SmsGatewayEnum $gateway, SmsGatewaySettingData $data): array`: Persists the flat gateway settings through `SettingsService::set()` (group `sms`). A `null`/omitted/`***REDACTED***` `api_key` reuses the stored secret, a real string overwrites it, and `""` clears it; the action passes the raw value and `SettingsService::set()` owns preservation and encryption. Enabling a gateway with no sender number or no stored key throws a `ValidationException` naming `api_key`. Returns the fresh read payload from `BuildSmsGatewaySettingAction`.
- **BuildSmsNotificationsAction** (`app/Actions/Admin/Settings/Sms/BuildSmsNotificationsAction.php`)
  - `handle(): array`: Returns `{schema, options}` for the SMS notification area. Every `SmsNotificationOptionEnum` case is resolved through the enum's `resolve()` (the stored `SettingKeyEnum::SMS_NOTIFICATIONS` entry merged field-by-field over its `config/sms.php` default, with stored keys the config does not declare dropped), so a never-saved option still returns both fields. `state` is computed from the effective values, never from an adapter: `configured` when the pattern the option requires is present, `ready` when the option is also enabled.
- **UpdateSmsNotificationsAction** (`app/Actions/Admin/Settings/Sms/UpdateSmsNotificationsAction.php`)
  - `handle(UpdateSmsNotificationsData $data): array`: Merges the submitted `options` map into the stored row per option and persists the whole merged map through `SettingsService::set()` (group `sms`, type `json`), so an omitted option is untouched and a later partial save cannot fall back to stale configuration. The map is rebuilt from the declared fields only, so keys an older stored row carries are dropped rather than written back. Disabling an option with an empty `pattern_code` keeps the previously effective code (stored value, else config default); enabling one with an empty code saves and simply leaves it not ready. Returns the fresh read payload from `BuildSmsNotificationsAction`.

#### Provisioning Provider Settings Actions (`app/Actions/Admin/Settings/Provisioning/`)
- **BuildProvisioningProviderSettingAction** (`app/Actions/Admin/Settings/Provisioning/BuildProvisioningProviderSettingAction.php`)
  - `handle(ProvisioningProviderSettingsEnum $provider): array`: Resolves one provider into the admin payload `{key, label, state, schema, settings}`. Settings are the stored setting row merged over `config/provisioning.php` defaults, filtered to the keys the config declares (unknown stored keys such as the retired `create_studets` flags are dropped), and the secret is always masked through `SettingSecretRedactor`. `state.configured` comes from `ProvisioningProviderSettingData::isConfigured()` — the provider's schema, not its adapter — and `state.ready` is `enabled && configured`.
- **UpdateProvisioningProviderSettingAction** (`app/Actions/Admin/Settings/Provisioning/UpdateProvisioningProviderSettingAction.php`)
  - `handle(ProvisioningProviderSettingsEnum $provider, ProvisioningProviderSettingData $data): array`: Persists the provider's flat settings through `SettingsService::set()` (group `integrations`). Non-sensitive fields follow full-replace semantics — a field the request omits or clears falls back to its config default — while a secret that is omitted, `null` or `***REDACTED***` keeps the stored value, a real string overwrites it, and `""` clears it. The action no longer translates those cases into masks or carries over secrets itself: `SettingsService::set()` restores every registered secret the request omits, including one the panel does not expose (such as Skyroom's legacy `secret`), so a save cannot drop a credential it never showed. Enabling a provider whose schema still reports unconfigured throws a `ValidationException` naming every empty required field with its translated label. Returns the fresh read payload from `BuildProvisioningProviderSettingAction`.

#### UpdateProductPricingJob (`app/Jobs/UpdateProductPricingJob.php`)
- **Purpose:** Asynchronous batch pricing index update for products
- **Signature:** `handle(ProductPriceService $priceService): void`
- **Functionality:** Accepts array of product IDs, recalculates pricing data via `ProductPriceService`, upserts to `product_prices` table, updates `price_data_cache` JSON column on products, then bumps `CacheTag::Catalog` and `CacheTag::Search` through the `CacheStore` gateway, and dispatches `StorefrontCacheInvalidated` with `StorefrontTag::catalog()` + `HomeBlocks` so the storefront's cached prices are cleared in the same step (see [Storefront Cache Revalidation](#storefront-cache-revalidation-appeventsstorefrontcacheinvalidatedphp))
- **Dispatch:** Triggered by `ProductCacheInvalidated` event listener, admin pricing changes, and scheduled commands
- **Performance:** Processes products in batches to avoid memory exhaustion

#### UpdateProductAvailabilityJob (`app/Jobs/UpdateProductAvailabilityJob.php`)
- **Purpose:** Recomputes denormalized availability snapshots for a batch of products
- **Signature:** `handle(CacheStore $cache, BundleAvailabilityService $bundleAvailabilityService): void`
- **Functionality:** Loads products with published delivery options, productable, and term; computes the snapshot columns (`has_published_delivery_option`, `productable_status`, `is_term_active`, `earliest/latest` registration & availability window boundaries, `near_capacity`, `max_capacity_utilization`) where capacity utilization counts committed seats (`enrolled_count + reserved_count`) against `config('products.availability.capacity_threshold', 0.8)`; persists only changed rows via `saveQuietly()`
- **Side effects:** Bumps `CacheTag::Catalog` and `CacheTag::Search` through the gateway, dispatches `ProductSearchIndexInvalidated` for products whose snapshot changed, and dispatches `StorefrontCacheInvalidated` (`StorefrontTag::catalog()` + `HomeBlocks`) so storefront availability is not served from its cache
- **Dispatch:** From `IndexAllProductAvailabilityCommand`, and triggered by availability-affecting mutations (term/productable status flips)

#### SynchronizeProductSearchIndexJob (`app/Jobs/SynchronizeProductSearchIndexJob.php`)
- **Purpose:** Syncs the search engine index (Typesense) for a batch of products
- **Signature:** `handle(CacheStore $cache): void`
- **Functionality:** Loads products with productable, category slugs, price, delivery options, and term; splits into searchable (`shouldBeSearchable()` true → `searchableUsing()->update()`) and unsearchable (→ `searchableUsing()->delete()`) sets, then bumps `CacheTag::Search` through the `CacheStore` gateway so cached result pages cannot outlive the index they were built from
- **Dispatch:** Listens on `ProductSearchIndexInvalidated` events

### Console Commands (`app/Console/Commands/`)

#### ReclaimExpiredGiftsCommand (`app/Console/Commands/Wallet/ReclaimExpiredGiftsCommand.php`)
- **Purpose:** Reclaims unspent gift balance that has passed its expiry date
- **Signature:** `wallet:reclaim-expired-gifts {--dry-run}`
- **Functionality:** Invokes `ReclaimExpiredGiftsAction`; prints the number of reclaimed gifts or "No expired gift balances found." `--dry-run` reports what would be reclaimed without writing.
- **Usage:** Scheduled daily (`->daily()->withoutOverlapping()`) in `bootstrap/app.php`.

#### PublishPostCommand (`app/Console/Commands/PublishPostCommand.php`)
- **Purpose:** Automated blog post publication for scheduled content
- **Signature:** `post:publish`
- **Functionality:** Publishes blog posts with SCHEDULED status where `published_at` date has passed, updating status to PUBLISHED via a mass query-builder update; because that bypasses the model events and the blog post actions, it bumps `CacheTag::Search` through the `CacheStore` gateway itself (a no-op run leaves the caches untouched)
- **Usage:** Intended for cron job scheduling to automate content publication workflow

#### ExpirePendingPaymentsCommand (`app/Console/Commands/ExpirePendingPaymentsCommand.php`)
- **Purpose:** Expires PENDING payment attempts that no PENDING order owns. Attempts on a PENDING order belong to `orders:cancel-abandoned` (it cancels the inactive order and cascades the attempt), so this command skips them and never races the canceller for the same row. It owns the rest: wallet top-ups (`order_id` null) have no order to close them, a PROCESSING order can no longer start an attempt and has no canceller, and a terminal order whose synchronous cascade was missed (crash, manual status edit) is covered as a safety net.
- **Signature:** `payments:expire-pending {--threshold=}`
- **Functionality:** Queries PENDING payments whose order is null or not `pending`. An attempt is stale when nothing on it is in flight: no `INITIATED` transaction newer than the threshold, and either an `INITIATED` transaction older than it or no `INITIATED` transaction at all with `created_at`/`last_attempted_at` older than it (a processor call that died before reaching the gateway). For each match it calls `FailPaymentAttemptAction`, which re-reads the payment under `lockForUpdate`, skips it if it is no longer `PENDING` (a gateway callback may have completed it between the query and the lock), marks every still-`INITIATED` transaction `FAILED` with `completed_at` and `$errorCode->translate()`, and fails the payment. The code is `ORDER_CLOSED` when the order status closes payment attempts (terminal), otherwise `STUCK_TIMEOUT` (top-ups, PROCESSING). Logs a warning and prints the expired attempts. The payment lock serializes this with `VerifyPaymentAction`, so a completed payment is never overwritten.
- **Usage:** Scheduled every 15 minutes as bare `payments:expire-pending` in `bootstrap/app.php`, after `orders:cancel-abandoned` so the owner of pending-order attempts runs first. When `--threshold` is omitted the command reads `config('order.abandonment_minutes')` itself, so the schedule carries no window. Live (PENDING) orders are handled by the canceller; this command is the timeout/failsafe for top-ups and missed cascades.

#### IndexAllProductPricesCommand (`app/Console/Commands/IndexAllProductPricesCommand.php`)
- **Purpose:** Batch re-index or initialize pricing index for products
- **Signature:** `prices:index-all {--queue=default} {--sync} {--missing-only}`
- **Functionality:** Dispatches `UpdateProductPricingJob` for published products in chunks of 200; supports sync execution, custom queue, and missing-only mode for initial setup
- **Options:**
  - `--missing-only`: Only process products without price index entries (useful for initial setup)
  - `--sync`: Run jobs synchronously for immediate updates
  - `--queue`: Specify queue name for job dispatch
- **Locking:** Uses distributed lock `price-indexing` with 30-minute timeout to prevent concurrent executions
- **Usage:** `php artisan prices:index-all --missing-only` for first run, `php artisan prices:index-all` for full refresh

#### IndexAllProductAvailabilityCommand (`app/Console/Commands/IndexAllProductAvailabilityCommand.php`)
- **Purpose:** Batch recompute denormalized availability snapshots for all products
- **Signature:** `products:index-availability {--queue=default} {--sync}`
- **Functionality:** Dispatches `UpdateProductAvailabilityJob` for product IDs in chunks of 200; supports sync execution and custom queue
- **Locking:** Uses distributed lock `product-availability-indexing` with 60-minute timeout to prevent concurrent runs
- **Usage:** Run after deployment or when availability snapshots need full refresh

#### CancelAbandonedOrdersCommand (`app/Console/Commands/CancelAbandonedOrdersCommand.php`)
- **Purpose:** Cancels PENDING orders with no activity (order change or payment attempt) for `--timeout` minutes, freeing reserved seats and promotion slots
- **Signature:** `orders:cancel-abandoned {--timeout=} {--dry-run}`
- **Eligibility:** `status = pending`, `created_at` and `updated_at` both older than the threshold, and no blocking payment. A payment blocks cancellation when its status is `completed` (money received, even if the order status is stale) or when it was created or last attempted at/after the threshold (the retry window restarted). Failed and abandoned PENDING attempts do **not** block once they are outside the window — every paid checkout creates a payment row before the processor runs, so a "no payments at all" filter would match no real checkout.
- **Functionality:** Counts matching orders, then walks them in chunks of 100. For each order, inside a DB transaction: re-locks the order row (`lockForUpdate`), re-checks status and blocking payments (a retry can start between selection and cancellation), then delegates the transition to `CancelOrderAction::handle($locked, ABANDONED)` — status, `cancelled_at`/`cancelled_reason`, slot and seat release, enrollment revocation and `OrderStatusUpdatedEvent` all live there. Orders already changed or that gained a fresh payment attempt since selection are skipped silently. After each order transaction commits, `FailPendingOrderPaymentsAction` closes its open payment attempts with `ORDER_CLOSED`.
- **Options:**
  - `--timeout`: Minutes of inactivity after which a pending order is considered abandoned (omitted → `config('order.abandonment_minutes')`)
  - `--dry-run`: Show orders that would be cancelled without making changes
- **Usage:** Scheduled every 10 minutes as bare `orders:cancel-abandoned` in `bootstrap/app.php`. When `--timeout` is omitted the command reads `config('order.abandonment_minutes')` itself; the same window drives `payments:expire-pending`. `discounts.reservation_hold_minutes` falls back to `ORDER_ABANDONMENT_MINUTES` unless `DISCOUNT_RESERVATION_HOLD_MINUTES` is set, so the promotion hold and the cancellation window default to one value (30) without being the same setting.

#### EncryptSettingSecretsCommand (`app/Console/Commands/EncryptSettingSecretsCommand.php`)
- **Signature:** `settings:encrypt-secrets {key?} {--dry-run}`
- **Purpose:** Batch encryption of integration setting secret fields at rest. Scans all `Setting` records matching integration `SettingKeyEnum` values, encrypts any plaintext secret fields using `Crypt::encryptString()`. Supports targeting a specific setting key and dry-run mode for previewing which secrets would be encrypted.

#### CheckExpiredFeaturedPricesCommand (`app/Console/Commands/CheckExpiredFeaturedPricesCommand.php`)
- **Purpose:** Automated cleanup of expired featured prices with price index synchronization
- **Signature:** `prices:check-expired-featured {--dry-run} {--queue=default}`
- **Functionality:** Finds delivery options with expired `featured_price_end_date`, dispatches `UpdateProductPricingJob` for affected products to recalculate index
- **Options:**
  - `--dry-run`: Preview affected products without making changes
  - `--queue`: Specify queue for job dispatch
- **Locking:** Uses same distributed lock as index command to prevent conflicts
- **Usage:** Intended for scheduled task (e.g., daily at midnight) to automatically update pricing when featured prices expireses that need lightweight thumbnail references without hydrating full media relations.

#### ListCacheKeysCommand (`app/Console/Commands/Cache/ListCacheKeysCommand.php`)
- **Purpose:** Operator audit of the cache key registry without reading code
- **Signature:** `cache:keys`
- **Functionality:** Walks `CacheKey::cases()` and prints a table of every registry case with its name, key template, `ttl()` (`forever` when null), `staleTtl()` (`none` when null) and invalidation group. Generated from the enum, so the listing cannot drift from the registry.

#### ShowCacheVersionsCommand (`app/Console/Commands/Cache/ShowCacheVersionsCommand.php`)
- **Purpose:** Prove an invalidation actually fired by showing the current generation of each group
- **Signature:** `cache:versions`
- **Functionality:** Prints a `Group`/`Version` table for every `CacheTag` case, reading each counter through `CacheStore::version()`.

#### InvalidateCacheGroupCommand (`app/Console/Commands/Cache/InvalidateCacheGroupCommand.php`)
- **Purpose:** Recover from a bad deploy by invalidating one cache group without flushing the whole cache
- **Signature:** `cache:invalidate {group}`
- **Functionality:** Resolves `{group}` against `CacheTag` and calls `CacheStore::invalidate()` on exactly that tag, then prints the bumped version. An unknown group prints the available groups and exits with `Command::FAILURE`, leaving every counter untouched.

#### RevalidateStorefrontCacheCommand (`app/Console/Commands/Storefront/RevalidateStorefrontCacheCommand.php`)
- **Purpose:** Operator escape hatch for the storefront cache webhook — after a deploy, after a tag drift was logged, or when someone suspects the storefront is stale and will not wait for its TTL
- **Signature:** `storefront:revalidate {--tag=* : repeatable} {--all}`
- **Functionality:** Resolves the requested tags against `StorefrontTag` (an unknown tag prints the available list and exits `Command::FAILURE`, like `cache:invalidate`), refuses to run when `storefront.url`/`storefront.revalidate_secret` are unset rather than reporting a success that sent nothing, and runs the revalidation **synchronously** through the service (`revalidate()` returns whether the storefront cleared the tags) so the operator sees the storefront's answer and gets a truthful exit code — `1` when the storefront refuses the payload, instead of a success message for a call that changed nothing. See [Storefront Cache Revalidation](#storefront-cache-revalidation-appeventsstorefrontcacheinvalidatedphp).

#### SetSearchEngineCommand (`app/Console/Commands/SetSearchEngineCommand.php`)
- **Purpose:** Choose the deployment's full-text search engine and make the database match it, as one operation
- **Signature:** `pgroonga:engine {engine}` — `pgroonga` or `typesense`
- **Functionality:** Validates `{engine}` against the `SearchEngine` enum (unknown value → error listing the available engines and `Command::FAILURE`). Persists the engine through `SearchEngineService::setEngine()`, then creates the five PGroonga indexes for `pgroonga` or drops them for `typesense`, so the stored setting and the database cannot disagree. Refuses `pgroonga` when the extension is not installed; warns (but proceeds) for `typesense` when no Typesense API key is configured, because searches would fall back to the database. Idempotent — re-running with the engine already in effect performs no DDL.
- **Usage:** `deploy.php` runs `pgroonga:engine typesense` on every deploy as the explicit statement of this environment's engine. The argument is not read back from the setting: the row is removed by `migrate:fresh`, and the migrations that once created the indexes never run again on a live database, so the deploy task is the only thing that both establishes and retires them.

#### SearchEngineStatusCommand (`app/Console/Commands/SearchEngineStatusCommand.php`)
- **Purpose:** Make engine/database drift visible
- **Signature:** `pgroonga:status`
- **Functionality:** Prints the engine in force (stored setting or the configuration default), the installed PGroonga extension version, and how many of the five PGroonga indexes exist. Exits `SUCCESS` when the database matches the engine; exits `FAILURE` when the engine is `pgroonga` with indexes missing, or `typesense` with indexes still present, naming the command that fixes it.

#### CreateFirstAdminStaffCommand (`app/Console/Commands/CreateFirstAdminStaffCommand.php`)
- **Purpose:** Bootstrap the first production super-admin staff account without placing its password in shell history.
- **Signature:** `staff:create-first-admin`
- **Functionality:** If a super-admin already exists, reports that and exits successfully without creating another account. Otherwise it prompts for name, email, Iranian phone number, and a masked, confirmed password; validates the fields and creates the staff row with `is_admin = true` in a transaction. No role is assigned: the admin panel receives every staff permission through the `is_admin` branch of `GetStaffAccessAction`, matching the `Gate::before()` bypass.
- **Usage:** `install.sh` invokes it after the API becomes healthy during interactive installs; noninteractive installs run `docker compose exec api php artisan staff:create-first-admin` manually after startup.

#### Order Actions (`app/Actions/Admin/Order/`)
  - `handle(OrderCreateData $data): Order`: Delegates all totals to `OrderCalculationService`, locks delivery options while validating requested payment types/quantities against live capacity (`enrolled_count + reserved_count`), **validates registration window (`registration_start_date`/`registration_end_date`) and availability window (`available_from`/`available_to`)**, reserves capacity via `ProductReservationService::reserve()` for each item, snapshots product data per item, increments promotion usage counts when coupon-driven contexts are present, and populates `pricing_metadata` JSON on each order item via `ProductPriceService::getPriceDataForOption()`. The `pricing_metadata` stores `{original_price, base_price_amount, paid_amount, product_discount_amount, cart_discount_amount, total_discount_amount, discount_type, discount_amount, discount_percentage}` — with zero discount values for `PRE_PAYMENT` items. The `price` field on order items is always set to `product_delivery_option.price` (base price) without any discounts applied. Enrollments are not created by this action — they are created by `OrderStatusService` after payment completion.
  - `handle(OrderUpdateData $data, Order $order): Order`: Updates existing order details and status. Locks the order row (`lockForUpdate`) before reading the previous status. A cancelled order cannot be reopened — any other status raises a `status` validation error and the row is left untouched. A transition to CANCELLED is delegated to `CancelOrderAction::handle($order, ADMIN)` (reason `admin`, idempotent for an already-cancelled order); `FAILED` keeps its own slot release, `COMPLETED` its settle step, and `REFUNDED` its seat/enrollment cleanup. An order created already cancelled receives the `admin` reason in `CreateOrderAction`. After the transaction commits, any status where `OrderStatusEnum::closesPaymentAttempts()` is true (CANCELLED, FAILED, REFUNDED, PARTIALLY_REFUNDED, COMPLETED) calls `FailPendingOrderPaymentsAction`; PROCESSING deliberately leaves attempts open.
  - `handle(Order $order): void`: Handles order deletion and cleanup
- **CancelOrderAction** (`app/Actions/Order/CancelOrderAction.php`)
  - `handle(Order $order, OrderCancellationReasonEnum $reason): Order`: The single implementation of the cancellation transition and its effects. Refuses to re-cancel (`status = cancelled` returns untouched), otherwise `Order::markCancelled()` (status + `cancelled_at` + internal reason), releases promotion usage slots, releases reserved seats only for items still `pending`, revokes every enrollment not already `cancelled` (a valid unpaid order only carries `AWAITING_PAYMENT`, so the wider filter is defensive, not a second policy), and dispatches `OrderStatusUpdatedEvent`. Callers own the transaction and the eligibility checks (customer ownership/status, admin DTO, abandonment window); it deliberately opens no transaction and closes no payment attempts — each caller runs `FailPendingOrderPaymentsAction` after commit, because payment locks must not be taken while the order row is locked.
- **ApproveOrderAction** (`app/Actions/Admin/Order/ApproveOrderAction.php`)
  - `handle(Order $order): Order`: Manually approves order for fulfillment/provisioning. Wraps the flow in `Cache::lock("approve_order_{$order->id}", 15)->block(5, ...)` to prevent concurrent approvals. Validates: order not already completed/cancelled/refunded, sufficient payment coverage (considering prepayment amounts per item). The external Digipay `deliver` call runs outside the DB transaction; on failure the order does not reach COMPLETED. Transactionally marks order as COMPLETED, completes each item, triggers enrollment provisioning via `OrderStatusService`, and consumes product reservations via `ProductReservationService`. Permission-gated via `OrderPolicy::approve()` using `PermissionEnum::ORDER_APPROVE`.

#### Payment Actions (`app/Actions/Admin/Payment/`)
- **CreatePaymentAction** (`app/Actions/Admin/Payment/CreatePaymentAction.php`)
  - `handle(PaymentCreateData $data): Payment`: Processes payment applications to orders. For free orders (grand total 0) delegates to `CompleteFreeOrderPaymentAction`.
- **UpdatePaymentAction** (`app/Actions/Admin/Payment/UpdatePaymentAction.php`)
  - `handle(PaymentUpdateData $data, Payment $payment): Payment`: Handles payment status updates and cascading effects
- **DeletePaymentAction** (`app/Actions/Admin/Payment/DeletePaymentAction.php`)
  - `handle(Payment $payment): void`: Removes payment records
- **GetNextPaymentDetailsAction** (`app/Actions/Admin/Payment/GetNextPaymentDetailsAction.php`)
  - `handle(Order $order): NextPaymentDetailsData`: Calculates next payment requirements for orders

#### Product Actions (`app/Actions/Admin/Product/`)
- **CreateProductAction** (`app/Actions/Admin/Product/CreateProductAction.php`)
  - `handle(ProductCreateData $data): Product`: Creates new sellable products with polymorphic relationships; bumps `CacheTag::Catalog` so good-for-start listings refresh
- **UpdateProductAction** (`app/Actions/Admin/Product/UpdateProductAction.php`)
  - `handle(ProductUpdateData $data, Product $product): Product`: Updates product details and delivery options; bumps `CacheTag::Catalog` for the good-for-start listing
- **ArchiveProductAction** (`app/Actions/Admin/Product/ArchiveProductAction.php`)
  - `handle(Product $product): Product`: Archives a product and bumps `CacheTag::Catalog` for the good-for-start listing
- **DeleteProductAction** (`app/Actions/Admin/Product/DeleteProductAction.php`)
  - `handle(Product $product): void`: Deletes a product with no order history and bumps `CacheTag::Catalog` and `CacheTag::Search`

#### RelatedProduct Actions (`app/Actions/Admin/RelatedProduct/`)
- **CreateRelatedProductAction** (`app/Actions/Admin/RelatedProduct/CreateRelatedProductAction.php`)
  - `handle(Product $product, RelatedProductSyncData $data): void`: Syncs related products for a specific relation type by replacing all existing relations of that type; validates that a product cannot be related to itself; performs transactional delete and bulk attach operations
- **DeleteRelatedProductAction** (`app/Actions/Admin/RelatedProduct/DeleteRelatedProductAction.php`)
  - `handle(Product $product, RelationTypeEnum $relationType, ?Product $relatedProduct = null): void`: Removes related product relationships filtered by relation type; optionally removes a specific related product or all products of the given type

#### Course Actions (`app/Actions/Admin/Course/`)
- **CreateCourseAction**: Creates new course instances with content structure; bumps the `CacheTag::HomePage` and `CacheTag::Catalog` generations so student stories and good-for-start listings are not served stale
- **UpdateCourseAction**: Updates course metadata and structure; bumps `CacheTag::HomePage` and `CacheTag::Catalog` because the story and good-for-start queries filter on course slug
- **DeleteCourseAction**: Rejects deletion when a LearningPath references the Course, then handles course cleanup and bumps `CacheTag::HomePage` and `CacheTag::Catalog`

#### Public and private media storage

`MEDIABLE_DEFAULT_DISK` selects public uploads (`public` or `s3-public`; `e2e` is reserved for test deployments). `MEDIABLE_PRIVATE_DISK` selects private uploads (`local` or `s3-private`). Both settings affect new uploads only; readers use the disk recorded on each media row. The two S3 disks share credentials and the default bucket but prepend `public/` or `private/` to object keys. Anonymous read of `public/` comes from a bucket policy scoped to that prefix (`Principal: "*"`, `s3:GetObject`, resource `arn:aws:s3:::bucket/public/*`); SeaweedFS 4.x honours that policy while leaving `private/` at 403, so no second bucket is required. `AWS_PUBLIC_BUCKET` / `AWS_PRIVATE_BUCKET` (and `AWS_PUBLIC_PREFIX` / `AWS_PRIVATE_PREFIX`, `AWS_PUBLIC_URL`) remain available for providers that need a dedicated public bucket. Public files are addressed through `GET /storage/{path}` (`PublicMediaController`, no session or API middleware), which streams the object from the configured public disk with a one-day cache header; the `s3-public` disk therefore builds URLs on `APP_URL/storage` instead of the bucket host, so a standalone storefront build never needs to trust an environment-specific storage host. Signed download redirects use the configured S3 API endpoint, which must be reachable from the buyer's browser. Thumbnails stay on their source disk and match their original object's visibility. DigitalAsset creation and updates require the main paid attachment to reside on a private disk. Admin private-file metadata exposes the authorized download route instead of generating an object URL, and the general media view excludes private disks. After changing production environment values, recreate API and worker containers to load them; no new image is needed once this support is deployed.

#### DigitalAsset download picker (`app/Services/DigitalAsset/DownloadFileLibrary.php`)

Attaches an already-uploaded private file instead of streaming it through the API. `browse()` lists one folder level of the configured private disk (default root = disk root), returning that folder's subfolders plus its files newest first; a search term switches to a recursive filename match inside the current folder. It drops dotfiles and directories named in `digital_asset.download_library.ignore` (default `imports`), hides blocked script/executable extensions, and pages files through an opaque cursor built from `modified_at|path`. `register()` rejects absolute paths, backslashes, NUL bytes, `.`/`..`/empty segments, ignored directories, blocked extensions and files above `max_size_bytes`, then finds or force-creates the `media` row for `disk`/`directory`/`filename`/`extension`, deriving MIME from the extension and falling back to Mediable's inferred aggregate type. The configured disk must appear in `mediable.allowed_disks` with `visibility=private`, so a public disk is refused with 422. The controller only returns relative paths, never storage URLs or credentials; the returned media ID goes through the existing `attachments.main` validation and save path, so no new write contract exists.

#### DigitalAsset Actions (`app/Actions/Admin/DigitalAsset/`)
- **CreateDigitalAssetAction**: Creates new digital asset products; bumps `CacheTag::Search` so search results and suggestions drop the new asset's stale absence
- **UpdateDigitalAssetAction**: Updates digital asset metadata and files; bumps `CacheTag::Search`
- **DeleteDigitalAssetAction**: Rejects deletion when a LearningPath references the DigitalAsset, then handles asset removal and bumps `CacheTag::Search`

#### Seminar Actions (`app/Actions/Admin/Seminar/`)
- **CreateSeminarAction**: Creates new seminar events and bumps `CacheTag::Search`, because the deleted model observer used to clear it on every Seminar save
- **UpdateSeminarAction**: Updates seminar scheduling and details; searchable-field and status changes are still covered by `ProductableAvailabilityObserver`, which dispatches `ProductSearchIndexInvalidated`
- **DeleteSeminarAction**: Rejects deletion when a LearningPath references the Seminar, then handles seminar cleanup and bumps `CacheTag::Search`

#### ProductDeliveryOption Actions (`app/Actions/Admin/ProductDeliveryOption/`)
- **CreateProductDeliveryOptionAction** (`app/Actions/Admin/ProductDeliveryOption/CreateProductDeliveryOptionAction.php`)
  - `handle(ProductDeliveryOptionCreateData $data, Product $product): ProductDeliveryOption`: Creates new delivery methods for products with automatic SKU generation via `SkuGeneratorService` when SKU not provided in request data. Bundle PDOs are normalized to structural `composite + bundle` delivery with empty details and prepayment disabled (`is_prepayment_available=false`, `prepayment_amount=null`). Bumps `CacheTag::Catalog`.
- **UpdateProductDeliveryOptionAction** (`app/Actions/Admin/ProductDeliveryOption/UpdateProductDeliveryOptionAction.php`)
  - `handle(ProductDeliveryOptionUpdateData $data, ProductDeliveryOption $option): ProductDeliveryOption`: Updates delivery option pricing and terms while reasserting the same Bundle structural and no-prepayment invariants. Bumps `CacheTag::Catalog`.
- **DeleteProductDeliveryOptionAction** (`app/Actions/Admin/ProductDeliveryOption/DeleteProductDeliveryOptionAction.php`)
  - `handle(ProductDeliveryOption $option): void`: Removes delivery options and bumps `CacheTag::Catalog`.
- **GetDeliveryDetailsValidationRulesAction** (`app/Actions/Admin/ProductDeliveryOption/GetDeliveryDetailsValidationRulesAction.php`)
  - `handle(string $deliveryType): array`: Provides validation rules for different delivery option types
- **SyncBundleCompositionAction** (`app/Actions/Admin/ProductDeliveryOption/SyncBundleCompositionAction.php`)
  - Validates and atomically replaces Bundle PDO components, rejecting nested bundles, self-reference, duplicate PDOs, invalid quantities, invalid allocations, unpublished components on publication, and allocations whose sum differs from the Bundle price.

#### Bundle Actions (`app/Actions/Admin/Bundle/`)
- **CreateBundleAction** and **UpdateBundleAction**: Persist Bundle metadata transactionally; bump `CacheTag::Search` so search results and suggestions reflect the change.
- **DeleteBundleAction**: Deletes unused Bundle products/PDOs and archives identity when orders exist; enrollment-linked bundles cannot be deleted. Bumps `CacheTag::Search` on both paths.

#### Learning Path Actions (`app/Actions/Admin/LearningPath/`)
- **CreateLearningPathAction** (`LearningPathCreateData`): Persists a draft or valid non-empty published LearningPath aggregate transactionally, requires `media.cover` and `media.gallery` ID arrays, stores `thumbnail_url` from the first cover, attaches the submitted shared media, and creates ordered `LearningPathStep` rows containing only validated Course, Seminar, or DigitalAsset references. It never creates Products, ProductDeliveryOptions, or other commercial records.
- **UpdateLearningPathAction** (`LearningPathUpdateData`): Replaces editable aggregate metadata for draft, published, or archived paths, requires the complete `media.cover` and `media.gallery` payload, recalculates `thumbnail_url` from the first cover, synchronizes all media tags from the submitted payload, and atomically replaces the ordered step set. Published content edits are immediate. It permits `draft -> published` only when validation supplies at least one step, permits `published -> archived` only through the archive lifecycle, and rejects every non-draft -> draft transition and archived reopening. Productable references remain type/id references rather than copied product data.
- **ArchiveLearningPathAction**: Atomically changes only a published LearningPath to `archived`; archived paths remain staff-visible and are excluded from public discovery. Draft and already archived paths are rejected with a validation error.
- **SyncLearningPathStepsAction**: Deletes and recreates the validated step set in position order; validation requires contiguous positions beginning at 1 and forbids a duplicate reference within one path while allowing reuse across paths.
- **DeleteLearningPathAction**: Deletes only a draft that has never entered a non-draft lifecycle state and detaches its media; published or archived paths are rejected rather than converted into commercial side effects.
- **EnsureProductableHasNoLearningPathReferencesAction**: Queries all LearningPaths that reference a Course, Seminar, or DigitalAsset through `LearningPathStep` and rejects deletion with deterministic `id`, `title`, `slug`, and `status` details for every affected path. Draft, published, and archived paths are equally protective; an unreferenced productable proceeds through its existing deletion action.
- **Productable deletion guards** (`DeleteCourseAction`, `DeleteSeminarAction`, `DeleteDigitalAssetAction`): Reject deletion while any `LearningPathStep` references the productable, preventing dangling editorial references.
- **Validation:** `LearningPathCreateData`/`LearningPathUpdateData` enforce required introduction/conclusion content, unique editable slugs, optional SEO fields, required `media.cover` and `media.gallery` arrays containing existing media IDs, allowed productable types/existence without publication or purchasability checks, step editorial fields, and draft-only empty step sets. Archived creation is rejected because archiving is a published-path transition.

#### Shop Learning Path catalog resolution (`LearningPathController`)
- **Published listing:** The shop controller returns only `LearningPath` rows with `status=published`, eager-loads public media and step counts, and paginates in explicit `display_order ASC, id ASC` order. Draft and archived paths are excluded before pagination.
- **Published detail:** The shop controller resolves a path by slug only when it is published, eager-loads the ordered steps and each referenced Productable, then delegates to `LearningPathStepResolverService`. The service resolves current Products in one catalog query through the type-aware `Product::forProductables()` scope plus the existing published/visible Product, published delivery option, published Productable, and active-term gates. A missing or unavailable Productable therefore leaves the path and step intact.
- **Current Product presentation:** `LearningPathStepResolverService` returns `ResolvedLearningPathStep` value objects containing the step, matching Product, `ProductPriceService` data, and delivery-option capacity availability. `LearningPathProductData` exposes one merged `product` object: Product name, short description, and slug override productable values when populated; productable full name, description, slug, and thumbnail provide fallbacks. `price` and `price_data` are null when no current Product resolves. `LearningPathStepActionData` serializes a translated `{value, label}` state; `view_product` is enabled only for a current Product with an available published delivery option, while missing Products are `coming_soon` and unavailable Products are disabled. These reads do not create carts, orders, reservations, or enrollments.

#### Refund Actions (`app/Actions/Admin/Refund/`)
- **RefundBundlePurchaseAction** (`app/Actions/Admin/Refund/RefundBundlePurchaseAction.php`)
  - `handle(BundlePurchase $bundlePurchase, RefundBundlePurchaseData $data): BundleRefundData`: Refunds one Bundle Purchase as a single indivisible operation. Validates that every component item is refundable through `BundlePurchaseRefundGuard` (rejecting already-refunded items and any active component refund), resolves the Bundle-level deduction policy (percentage of the snapshotted Base Value or a fixed amount, rejecting a conflicting pair), distributes it through `BundleRefundDeductionCalculator`, performs exactly one gateway refund for the Bundle total, then completes one component `Refund` per line and writes the policy/effective/redistribution audit into each refund's `transaction_details.bundle_refund`. Component items become `REFUNDED`; their Enrollments become `SUSPENDED` and revocation-pending through `EnrollmentRevocationService`. Unrelated standalone and Bundle units are untouched, and a Digipay Bundle refund inside a mixed order is rejected unless `payments.digipay.allow_partial_refund` is enabled.
- **RefundOrderAction** (`app/Actions/Admin/Refund/RefundOrderAction.php`)
  - `handle(Order $order, RefundOrderData $data): Collection<Refund>`: Refunds a complete mixed Order atomically. It discovers commercial units exactly once — each standalone Order Item individually and each Bundle Purchase as one indivisible unit (internal Bundle Component Order Items are never separate units) — and validates every unit before any gateway call or local financial mutation, so one closed, ineligible, or in-flight-refund unit aborts the whole operation. Percentage deductions are calculated per unit from its snapshotted base value; a fixed deduction is apportioned across units by base-value weight and then distributed within each Bundle by the Bundle rules. Unit base/paid values are derived from the same component snapshots the refund lines use, so the single combined gateway amount always equals the sum of the refund lines. A previously refunded or cancelled standalone unit is skipped; a standalone unit with an in-flight refund aborts the operation; a Bundle Purchase is validated as one indivisible unit. Every refunded unit's Enrollment enters the revocation flow — `SUSPENDED` + revocation-pending, or immediate `REVOKED`/`CANCELLED` when no provider granted external access — and its provider revocations are dispatched after financial success.
- **BundlePurchaseRefundGuard** (`app/Services/BundlePurchaseRefundGuard.php`)
  - `assertRefundable(BundlePurchase): void` and `isFullyHandled(BundlePurchase): bool`: the shared component eligibility rules (empty composition, `REFUNDED`, `CANCELLED`, active refund request) used by both refund actions.
- **BundleRefundDeductionCalculator** (`app/Services/BundleRefundDeductionCalculator.php`)
  - `calculate(int $paidAmount, list<array{...}> $components, int $policyDeductionAmount): array`: Pure, deterministic split of a Bundle deduction. Apportions by snapshotted base price with largest-remainder rounding (stable lowest-index tie-break), caps each share at the component's actual paid allocation, redistributes shortfalls to components with remaining paid value, and caps the effective total at the amount actually paid so a refund can never go negative. Returns per-component policy share, effective deduction, signed redistribution, and refund amount. Uses `WeightedApportionment`.
- **MixedOrderRefundCalculator** (`app/Services/MixedOrderRefundCalculator.php`)
  - `calculate(list<array{...}> $units, ?int $deductionAmount, ?int $deductionPercent): array`: Pure planner for the full-order split. Resolves the policy per unit (percentage from each unit's base value, or a fixed amount apportioned across unit base values with deterministic remainder handling), delegates each unit to `BundleRefundDeductionCalculator` (standalone units are single-component units), and returns per-unit and per-line policy/effective/redistribution/refund amounts plus the totals. A conflicting amount/percent pair throws `deduction_conflict`.
- **WeightedApportionment** (`app/Services/WeightedApportionment.php`)
  - `distribute(int $amount, list<int> $weights): list<int>`: Largest-remainder apportionment with a stable lowest-index tie-break, splitting an integer amount so the parts always sum exactly to it; falls back to an equal split when all weights are zero.
- **RefundPaymentGuard** (`app/Services/RefundPaymentGuard.php`)
  - Shared by both refund actions: `resolveCompletedPayment(Order): ?Payment` and `assertRefundWithinPaymentLimit(Payment, int): void` (cumulative completed refunds plus the new amount must not exceed the payment).
- **Ordinary item refund still rejects Bundle components**: `CreateRefundAction` throws a validation error when the Order Item is an internal Bundle component. The order-level endpoint now handles mixed orders (see `RefundOrderAction` above).

#### Discount Actions (`app/Actions/Admin/Discounts/`)
- **InvalidateDiscountCachesAction** (`app/Actions/Admin/Discounts/InvalidateDiscountCachesAction.php`)
  - `handle(): void`: Bumps `CacheTag::Catalog`, `CacheTag::Search` and `CacheTag::Discounts` through the gateway. Every discount-promotion write uses it, so a promotion change cannot leave cached prices, search pages or the handler registry stale. Reindexing the discounted-price rows remains the caller's job.
- **CreateDiscountPromotionAction** (`app/Actions/Admin/Discounts/CreateDiscountPromotionAction.php`)
  - `execute(DiscountPromotionCreateData $data): DiscountPromotion`: Creates a promotion with its rules and coupons, sets `requires_coupon` to `true` exactly when the promotion is cart-checkout and carries coupons (same rule as the update action, so a coupon promotion never doubles as an always-on automatic discount), dispatches `RegeneratePromotionDiscountPricesJob` for product-specific promotions, then calls `InvalidateDiscountCachesAction`
- **ResolvePerCustomerPromotionEligibilityAction** (`app/Actions/Admin/Discounts/ResolvePerCustomerPromotionEligibilityAction.php`)
  - `filterExhausted(Collection $promotions, ?int $customerId): Collection`: Single owner of the per-customer allowance rule. Drops promotions whose `usage_limit_per_customer` the customer has used up, preserving priority order; returns the input untouched for guests/`null` customers or unlimited promotions. The count comes from `DiscountPromotionUsage::active()`, so stale holds and released orders do not count.
  - `blockingMessage(DiscountPromotion $promotion, int $customerId): ?string`: Translated limit message when the allowance is gone, naming the pending order that holds the slot when one exists (a stale hold is never named — it no longer counts); `null` while the promotion is still available.
- **ValidatePromotionPerCustomerLimitAction** (`app/Actions/Admin/Discounts/ValidatePromotionPerCustomerLimitAction.php`)
  - `handle(?string $appliedCouponCode, ?int $customerId): void`: Transaction-only. Resolves the promotion owning the explicitly supplied code with `findPromotionByCoupon(..., lockForUpdate: true)` and throws a `coupon` ValidationException when its per-customer allowance is gone. Automatic promotions never reach it — the eligibility filter has already dropped them.
- **UpdateDiscountPromotionAction** (`app/Actions/Admin/Discounts/UpdateDiscountPromotionAction.php`)
  - `execute(DiscountPromotion $promotion, DiscountPromotionCreateData $data): DiscountPromotion`: Replaces rules and coupons, reindexes product-specific promotions, then calls `InvalidateDiscountCachesAction`
- **DeleteDiscountPromotionAction** (`app/Actions/Admin/Discounts/DeleteDiscountPromotionAction.php`)
  - `execute(DiscountPromotion $promotion): void`: Removes the promotion with its rules and coupons, then calls `InvalidateDiscountCachesAction`
- **UpdateDiscountPromotionStatusAction** (`app/Actions/Admin/Discounts/UpdateDiscountPromotionStatusAction.php`)
  - `handle(DiscountPromotion $promotion): DiscountPromotion`: Toggles `is_active`, dispatches `RegeneratePromotionDiscountPricesJob` synchronously for product-specific promotions so the indexed prices are corrected before the caches are dropped, then calls `InvalidateDiscountCachesAction` so displayed prices change without waiting for the hourly reindex.

#### Category Actions (`app/Actions/Admin/Category/`)
- **CreateCategoryAction**: Creates new product categories with media attachments; bumps `CacheTag::HomePage` so student stories filtered by category slug are not served stale and `CacheTag::Catalog` so the good-for-start listing refreshes
- **UpdateCategoryAction**: Updates category details and hierarchy; bumps `CacheTag::HomePage` because the story query filters on category slug and `CacheTag::Catalog` for the good-for-start listing
- **DeleteCategoryAction**: Handles category removal and reassignment; bumps `CacheTag::HomePage` and `CacheTag::Catalog`
- **SetGoodForStartAction**: Flags categories as "good for start" recommendations; bumps `CacheTag::Catalog` through the gateway so the cached listing refreshes

#### Wallet Actions (`app/Actions/Admin/Wallet/`)
- **CreateWalletAction** (`app/Actions/Admin/Wallet/CreateWalletAction.php`)
  - `handle(User $user): Wallet`: Initializes a wallet for a user (one per user). Invoked via the `users/{user}/wallet` singleton store endpoint.
- **GetWalletBalanceAction**: Retrieves current wallet balance and history
- **DepositToWalletAction** (`app/Actions/Admin/Wallet/DepositToWalletAction.php`)
  - `handle(WalletDepositData $data, Wallet $wallet): WalletTransaction`: Adds credits via `RecordWalletTransactionAction`.
- **WithdrawFromWalletAction** (`app/Actions/Admin/Wallet/WithdrawFromWalletAction.php`)
  - `handle(WalletWithdrawalData $data, Wallet $wallet): WalletTransaction`: Removes credits via `RecordWalletTransactionAction`; enforces sufficient balance.
- **AdjustWalletAction** (`app/Actions/Admin/Wallet/AdjustWalletAction.php`)
  - `handle(WalletAdjustmentData $data, Wallet $wallet): WalletTransaction`: Applies signed balance adjustments (positive credit / negative debit).

#### WalletCampaign Actions (`app/Actions/Admin/WalletCampaign/`)
- **TriggerCampaignAllocationAction**: Single allocation funnel for campaign gifts. Event/sweep triggers use the business key `wallet-campaign:{campaign}:user:{user}:trigger:{type}:event:{event}:occurrence:{occurrence}` and dedupe on `metadata.trigger_event`, plus `metadata.occurrence` for recurring events (the birthday Jalali year). Admin grants pass a request-scoped key (`{Idempotency-Key}:c:{campaign}:u:{user}`) and repeat freely, capped by the campaign's total/per-user limits. Replays return the prior ledger row before eligibility is checked, so a retried request never fails on an expired campaign or a reached limit. Resolves the gift expiry deadline from campaign config: relative `metadata.expiry_days` (days from receipt) wins over absolute `ends_at`; no config = no expiry.
- **ManualCampaignAllocationAction**: Grants a `manual_allocation` campaign to 1..100 customers (422 for any other type). Each user is allocated independently and reported as success/failure; the `Idempotency-Key` header is derived per user so a bulk retry does not double-credit.
- **AllocateBirthdayGiftsAction**: Daily sweep over active `birthday_gift` campaigns and customers whose birthday is today. The occurrence is the Jalali year, so re-runs are safe and an ongoing campaign pays again next year; the per-user limit counts the current occurrence only.
- **CreateWalletCampaignAction**: Sets up new wallet campaigns
- **UpdateWalletCampaignAction**: Modifies campaign parameters; the type is frozen once `total_usage_count > 0`.
- **DeleteWalletCampaignAction**: Cancels and cleans up campaigns
- **EvaluateThresholdRewardAction** (`app/Actions/Admin/WalletCampaign/EvaluateThresholdRewardAction.php`)
  - `handle(User $user, WalletCampaign $campaign): ?WalletTransaction`: Evaluates a payment-completed event against a `loyalty_reward` or `milestone_reward` campaign. `loyalty_reward` measures the user's cumulative paid order total (`metadata.threshold_amount`, rials); `milestone_reward` measures the user's paid order count (`metadata.threshold_order_count`). A paid order is one with a completed ORDER-purpose payment (wallet top-ups and non-completed payments never count). Measurement honors `threshold_scope`: `lifetime` measures all history, `windowed` bounds by the campaign's `starts_at`..`ends_at`. Returns the allocation when the measured value crosses the threshold, null otherwise. Refire protection comes from the shared allocation action (the `payment_completed` business key returns the existing allocation on replay).
- **Allocation notification:** every new allocation dispatches `WalletCampaignAllocationTriggeredEvent` (`app/Events/Wallet/WalletCampaignAllocationTriggeredEvent.php`) inside the allocation transaction. Its only listener, `SendWalletGiftAllocatedNotification` (`app/Listeners/`), is queued on the `notifications` queue and writes one `database` notification for the customer through `WalletGiftAllocatedNotification` (`app/Notifications/Wallet/`) with payload `type: wallet_gift_allocated` (`WalletGiftAllocatedNotification::DATABASE_TYPE`, the public kind the feed returns — never the class name), `title`, `message`, `resource_type: wallet_transaction`, `resource_id` (the ledger row). A replay returns the existing transaction **before** the event is dispatched, so a retried grant never duplicates the notification; because the listener is queued (queue connections run `after_commit`), a notification failure can never roll back the gift. The allocation itself stays synchronous — manual grants return transaction ids in the response, and `CampaignEventSubscriber` runs inside the payment/profile transaction by design.

#### Wallet Campaign Event Dispatch (`app/Subscribers/CampaignEventSubscriber.php`)
- **CampaignEventSubscriber**: Single explicit subscriber (registered via `Event::subscribe` in `EventServiceProvider::boot` — the codebase's first subscriber, a deliberate deviation from auto-discovered one-listener-per-event). Maps domain events to active campaigns of a type and allocates through `TriggerCampaignAllocationAction`. Event names come from `CampaignTriggerEventEnum` (`profile_completed`, `payment_completed`, `birthday_sweep`); manual admin grants are not events.
  - `ProfileCompletedEvent` → all active, in-date-range `registration_bonus` campaigns. Ineligible campaigns (inactive/expired/limits) and wallet-less users are skipped, never breaking the event flow.
  - `PaymentCompletedEvent` → active `loyalty_reward` and `milestone_reward` campaigns, evaluated via `EvaluateThresholdRewardAction` (only ORDER-purpose payments; wallet top-ups are ignored). Threshold not yet crossed → no allocation; crossed → gift allocated once; a replayed event returns the existing allocation.
- **ProfileCompletedEvent** (`app/Events/ProfileCompletedEvent.php`): Dispatched by `UpdateProfileAction` only on the first false→true transition of `User::profileCompleted()` (requires first_name, last_name, email, civil_id, date_of_birth, father_name). Already-complete profiles and repeated updates never re-fire.

#### Staff Actions (`app/Actions/Admin/Staff/`)
- **CreateStaffAction**: Creates new admin user accounts
- **UpdateStaffAction**: Updates staff details and permissions, then forgets the affected token lookup and tokenable snapshots after commit
- **BanStaffAction**: Sets the ban flag, snapshots the staff member's tokens, deletes them, and only after the transaction commits forgets each token's lookup and user snapshot through `PersonalAccessToken::forgetCachedIdentifiers()`, so a concurrent request cannot re-cache a still-live token
- **DeleteStaffAction**: Removes staff access and archives records; likewise forgets the deleted tokens' cache entries after the transaction commits

#### User Actions (`app/Actions/Admin/User/`)
- **CreateUserAction** (`app/Actions/Admin/User/CreateUserAction.php`)
  - `handle(UserCreateData $data): User`: Creates new customer accounts; supports avatar media attachment.
- **UpdateUserAction** (`app/Actions/Admin/User/UpdateUserAction.php`)
  - `handle(UserUpdateData $data, User $user): User`: Updates customer profile information; supports avatar media attachment and forgets the user's cached token lookup and tokenable snapshots after commit.
- **BanUserAction**: Sets the ban flag, snapshots and deletes the customer's tokens, and forgets their cache entries only after the transaction commits
- **DeleteUserAction**: Handles customer account deactivation; likewise snapshots the tokens inside the transaction and forgets their cache entries after it commits

#### Teacher Actions (`app/Actions/Admin/Teacher/`)
- **CreateTeacherAction** (`app/Actions/Admin/Teacher/CreateTeacherAction.php`)
  - `handle(CreateTeacherData $data): Teacher`: Creates new instructor profiles with UUID auto-generation, avatar support, and social media links
- **UpdateTeacherAction** (`app/Actions/Admin/Teacher/UpdateTeacherAction.php`)
  - `handle(UpdateTeacherData $data, Teacher $teacher): Teacher`: Updates instructor information including bio, avatar, rate, and social links
- **DeleteTeacherAction** (`app/Actions/Admin/Teacher/DeleteTeacherAction.php`)
  - `handle(Teacher $teacher): void`: Removes instructor profiles

#### Vendor Actions (`app/Actions/Admin/Vendor/`)
- **CreateVendorAction**: Creates new vendor/department records
- **UpdateVendorAction**: Updates vendor information
- **UpdateVendorAction cache behavior:** After a successful transaction, forgets the cached OrganizationPage projections for limits 1 through 20 so a linked department rename is visible immediately.
- **DeleteVendorAction**: Removes vendor relationships, but rejects deletion when the Vendor has Products or is linked to the OrganizationPage.

#### Organization Page Actions (`app/Actions/Admin/Organization/`)
- **UpdateOrganizationPageAction** (`app/Actions/Admin/Organization/UpdateOrganizationPageAction.php`): Fully replaces the singleton OrganizationPage content and Vendor association in a transaction, synchronizes its `hero` and `educational_calendar` Mediable tags, stores their public URLs in `hero_image_url` and `educational_calendar_url`, and forgets cached public projections for limits 1 through 20.

The public Organization page controller (`app/Http/Controllers/Api/Shop/OrganizationPageController.php`) builds the read projection directly and caches it by requested limit through `CacheKey::OrganizationPage`. It loads the fixed singleton and linked Vendor without the media relation. When a Vendor is linked, it queries published Course records associated with any Course Product belonging to that Vendor. Course `created_at`/`id` provide the stable newest-first ordering and bounded limit. It separately loads eligible Product shells with published/visible, published-delivery-option, published-Course-productable, and active-term gates plus the default Course listing's event-not-ended and current content-availability filters; those shells are optional overlays for price and commercial delivery data. A Course remains in the projection when no eligible Product resolves, and `ProductCardData` uses the Course identity/presentation fields while leaving commercial fields absent. Availability windows and other Product eligibility filters are intentionally not used to exclude recent Course cards.

#### Organization Training Request Actions (`app/Actions/Shop/Organization/`)
- **CreateOrganizationTrainingRequestAction** (`app/Actions/Shop/Organization/CreateOrganizationTrainingRequestAction.php`): Normalizes manually entered course names, creates the pending request, stores an optional private PDF through `UploadFileAction`, and sends `OrganizationTrainingRequestSubmittedNotification` after the transaction to every staff member with `ORGANIZATION_TRAINING_REQUEST_VIEW_ANY`. It reads no OrganizationPage and no Vendor, so request intake works whether or not the page singleton exists.

#### Organization Training Request Admin Actions
- **UpdateInboundRequestAction** now also handles OrganizationTrainingRequest status and assignment changes, including assignment notifications.
- The Organization Training Request policy applies dedicated view-any/view and update-any/update-own permissions. Its attachment metadata uses the shared PrivateFileData contract and private-file download boundary.

#### Term Actions (`app/Actions/Admin/Term/`)
- **CreateTermAction**: Sets up academic terms and periods
- **UpdateTermAction**: Modifies term schedules and details
- **DeleteTermAction**: Archives completed terms

#### Blog Category Actions (`app/Actions/Admin/Blog/Category/`)
- **CreateBlogCategoryAction** (`app/Actions/Admin/Blog/Category/CreateBlogCategoryAction.php`)
  - `handle(BlogCategoryCreateData $data): BlogCategory`: Creates new blog categories with hierarchical structure and media attachments
- **UpdateBlogCategoryAction** (`app/Actions/Admin/Blog/Category/UpdateBlogCategoryAction.php`)
  - `handle(BlogCategory $category, BlogCategoryUpdateData $data): BlogCategory`: Updates blog category details and icon management
- **DeleteBlogCategoryAction** (`app/Actions/Admin/Blog/Category/DeleteBlogCategoryAction.php`)
  - `handle(BlogCategory $category): void`: Removes blog categories and associated media

#### Blog Post Actions (`app/Actions/Admin/Blog/Post/`)
- **CreateBlogPostAction** (`app/Actions/Admin/Blog/Post/CreateBlogPostAction.php`)
  - `handle(BlogPostCreateData $data, ?Staff $staff = null): BlogPost`: Creates new blog posts with publication workflow, read time calculation, and content relationships, then bumps `CacheTag::Search` since posts are a search collection. `published_at` is derived from `status`: an explicit value wins, `PUBLISHED` without one stamps `now()`, and any other status leaves it null.
- **UpdateBlogPostAction** (`app/Actions/Admin/Blog/Post/UpdateBlogPostAction.php`)
  - `handle(BlogPost $post, BlogPostUpdateData $data): BlogPost`: Updates blog post content, status, and relationships, then bumps `CacheTag::Search`. `published_at` follows the same rule except that an already-published post keeps its original date unless the request supplies a new one; leaving `PUBLISHED` clears it.
- **DeleteBlogPostAction** (`app/Actions/Admin/Blog/Post/DeleteBlogPostAction.php`)
  - `handle(BlogPost $post): void`: Removes blog posts and cleans up media attachments, then bumps `CacheTag::Search`

#### Rich Text Sanitization at the Write Boundary
- **One seam:** every rich HTML value is sanitized by the spatie/laravel-data cast declared on its **write DTO property** — `#[WithCast(SanitizeRichText::class, RichTextLevelEnum::ARTICLE)]` (`App\Data\Casts\SanitizeRichText` → `App\Services\RichText\RichTextSanitizer`). Hydrating the write class *is* the inbound boundary: the cast runs after validation, so validation never protects the column, and pasted markup is removed silently instead of rejecting the save. `blog_posts.body` is the only `article` field, wired on both `BlogPostCreateData` and `BlogPostUpdateData`.
- **Fields wired at `compact`:** `CreateCourseData::$description` and `$career_prospects_text`; both seminar groups (`CreateSeminarData::$description`, `$curriculum_summary_text`, `$target_audience`, `$prerequisites` — the update builder reuses the class); `BundleCreateData::$description` and `BundleUpdateData::$description`; `CreateDigitalAssetData::$description`; `LearningPathCreateData` / `LearningPathUpdateData` `$description`, `$introduction_description` and `$conclusion_description`; `WalletCampaignCreateData::$description`; `DiscountPromotionCreateData::$description`; `OrganizationPageUpdateData::$hero_description` and `$request_section_explanation`; `ArticleSectionCreateData::$content` (the five about-us blocks); `CollaborationPageCreateData::$content`; and every FAQ `answer` array through `SanitizeRichTextArray` (course, seminar, bundle, digital asset, organization page).
- **Settings payloads are rich too:** the five about-us blocks hydrate into the nested write DTO `App\Data\ArticleSectionCreateData`, so its `$content` is wired at `compact` once for all five, and `CollaborationPageCreateData::$content` is `compact`. Both controllers store `$data->toArray()`, so the already-sanitized nested value serialises straight into the settings blob; every other key in those payloads (title, subtitle, icon, image) is stored byte-identical.
- **Fields wired at `inline`:** the values spliced into markup the caller already opened — `StudentStoryCreateData::$story_text`, `CreateTeacherData::$bio`, `BlogCategoryCreateData::$description` and `BlogCategoryUpdateData::$description` (two distinct classes), `CreateCategoryData::$description`, `CreateCourseData::$curriculum_summary_text` (rendered as a chapter title) / `$default_teacher_info` (rendered as an instructor name), `FooterCreateData::$certifications[].html`, and the home-page banner `content` / webinar-banner `text` picked by `SanitizeHomePageBlockContent`. A multi-paragraph paste is flattened to `<br>`-separated text with the trailing break trimmed, so no nested paragraph is stored. `categories.description` is `TEXT` (see [Schema](DIGEST_SCHEMA.md)) because sanitized output can exceed the old 255-character limit.
- **Levels are declared at the field**, as the cast attribute's constructor argument, and never sent by the panel: `inline` carries no block tags (its value is spliced into markup the caller already opened), `compact` adds paragraphs, headings and lists, `article` adds figures, images and tables. The level is readable at the field it governs; declare it in `App\Enums\Content\RichTextLevelEnum`.
- **The policy is one file:** `config/rich-text.php` holds the tags per level, the per-element attribute allowlists (`class` and `data-*` stripped everywhere, `id` only on `a`), the allowed inline-CSS properties and the elements each may appear on, the URL policy, the elements dropped together with their subtree, the `home_page_block_keys` type → rich-key map and the 500,000-**character** multibyte input cap. No policy lives in code. The cap is applied **before** the pre-pass: the sanitizer truncates with `mb_substr`, while the library's own byte cap is set to 4× the character cap so it never re-truncates (a byte cut inside a codepoint returns an empty value). Link `href`s are limited to `http`, `https`, `mailto` and `tel`, image `src`s to `http` and `https`; relative URLs are **not** allowed — a path or fragment loses its `href`/`src` while the element and its other allowed attributes are kept.
- **Pre-pass, then allowlist:** the sanitizer first rewrites what an allowlist cannot express — `h1` → `h2`, block boundaries → `<br>` for `inline` (adjacent `<br>`s that flattening produced are collapsed, and the trailing break is trimmed even when it sits inside the last inline element — `<a><p>x</p></a>` becomes `<a>x</a>`), class-matched raw-HTML-embed / page-break removal with their contents, `<oembed>` → `<a href>` — then runs Symfony's `html-sanitizer` allowlist. Unknown elements are unwrapped (text kept), not dropped, and an inline-CSS property is filtered as a Symfony attribute sanitizer, never as post-processing.
- **Read paths never sanitize:** the cast is only on write DTOs — never on serve DTOs, never on a model — so stored bytes are served bytes, re-saving clean content returns identical bytes (idempotence), and reads cost nothing extra. Request and response shapes are unchanged; see [API Interfaces](DIGEST_API_INTERFACES.md) for the endpoints.
- **Home page blocks pick the rich key from the declared type:** `HomePageBlockCreateData::$content` is a plain `array` (never hydrated into `BannerBlockContentData` / `WebinarBannerBlockContentData`, which are validation/serve classes), so `App\Data\Casts\SanitizeHomePageBlockContent` reads the sibling `type` — enum or raw string, since arrival order follows the client's JSON key order — and sanitizes the key that `rich-text.home_page_block_keys` maps the type to (`content` for `BANNER`, `text` for `WEBINAR_BANNER`) at `inline` — a type missing from that map has no rich field, so making one rich is a policy change, never a code change. The choice never falls back to which key is present: other block types, an absent/unrecognised type, and every non-rich key (`image_id`, `image_url`, `action`, `action_title`, `preset`, `product_id`, `items`, …) pass through byte-identical, and the cast returns a plain array because `StoreHomePageBlockAction` / `UpdateHomePageBlockAction` mutate `image_url` afterwards.
- **Arrays of rows sanitize one key per element:** rich values stored inside arrays use `App\Data\Casts\SanitizeRichTextArray` (`#[WithCast(SanitizeRichTextArray::class, 'answer', RichTextLevelEnum::COMPACT)]`) — FAQ `answer` at `compact` on `CreateCourseData`, `CreateSeminarData`, `CreateDigitalAssetData`, `BundleCreateData`, `BundleUpdateData` and `OrganizationPageUpdateData::$faqs`, and footer `certifications[].html` at `inline` on `FooterCreateData` (the real element shape is `{name, image, html}`; `FooterData`'s "array of HTML strings" comment is stale). Each element is sanitized independently, so one hostile answer cannot affect its siblings, and every other key (`question`, `name`, `image`, `is_visible`, …) is returned byte-identical. A non-array element, an element missing the key, or a non-string value passes through unchanged — bundle FAQs are validated as `array` only, so the key cannot be assumed. Empty and `null` arrays pass through unchanged.
- **Warning — writers that bypass a write DTO are NOT sanitized:** seeders, factories, console commands and direct `Model::create()` / `update()` calls (including the scheduled publish command's mass status update and the demo seed data) write whatever they are handed. A new rich write path must declare the cast on its own write DTO; sanitizing at the model would be a second source of truth that drifts from the field.
- Sanitization is silent (no logging, no audit event, no "we removed some content" response field).

#### Setting Actions (`app/Actions/Admin/Setting/`)
- **StoreHomePageBlockAction** (`app/Actions/Admin/Setting/StoreHomePageBlockAction.php`)
  - `handle(HomePageBlockCreateData $data): HomePageBlock`: Creates new homepage content blocks
- **UpdateHomePageBlockAction** (`app/Actions/Admin/Setting/UpdateHomePageBlockAction.php`)
  - `handle(HomePageBlockUpdateData $data, HomePageBlock $block): HomePageBlock`: Updates homepage block content and positioning
- **DeleteHomePageBlockAction** (`app/Actions/Admin/Setting/DeleteHomePageBlockAction.php`)
  - `handle(HomePageBlock $block): void`: Removes homepage blocks

#### Enrollment Actions (`app/Actions/Admin/Enrollment/`)
- **ChangeEnrollmentStatusAction** (`app/Actions/Admin/Enrollment/ChangeEnrollmentStatusAction.php`)
  - `handle(Enrollment $enrollment, EnrollmentStatusChangeData $data): Enrollment`: Validates status transitions against an allowed transition matrix (`awaiting_payment → cancelled`, `active → suspended|expired|cancelled`, `suspended → active|cancelled`). Every transition triggers `ProvisioningAttemptService::recordAccessReconciliation()` so applicable providers receive remote reconciliation attempts and unsupported ones become manual-action-required. Appends timestamped, staff-attributed status change notes to the enrollment record. Throws `ValidationException` on invalid transitions.
- **DeleteEnrollmentAction** (`app/Actions/Admin/Enrollment/DeleteEnrollmentAction.php`)
  - `handle(Enrollment $enrollment): void`: Deletes enrollment only if status is not `ACTIVE` — prevents deletion of active enrollments.
- **RetryProvisioningAction** (`app/Actions/Admin/Enrollment/RetryProvisioningAction.php`)
  - `handle(Enrollment $enrollment): void`: Re-dispatches canonical provisioning jobs when `provisioning_data` contains failed/manual-action providers, or dispatches the full required set when provisioning was never attempted (`provisioning_data` null). Retry eligibility is owned by the provisioning state, not the lifecycle status.
- **UpdateEnrollmentAction** (`app/Actions/Admin/Enrollment/UpdateEnrollmentAction.php`)
  - `handle(EnrollmentUpdateData $data, Enrollment $enrollment): Enrollment`: Updates enrollment metadata including access dates, notes, and survey completion status. Access-date changes trigger `recordAccessReconciliation()` (remote re-enrollment with new dates for providers supporting it, manual-action otherwise) and append a staff-attributed audit note when a reason is supplied.

#### Enrollment Provisioning Plan (`app/Services/Enrollment/ProvisioningPlanResolver.php`)
- Resolves the sole canonical provider matrix at Enrollment creation. IMS applies when `ims_course_code` is present; the delivery method selects Moodle, SpotPlayer, or Skyroom; a separate numeric `moodle_quiz_course_id` selects Moodle Quiz for non-Moodle delivery methods. `LIVE_SESSION_NILIROOM` selects nothing: Niliroom has no resource to create, so the method plans zero providers (ADR 0013).
- Each applicable provider records `ready`, `disabled`, or `invalid` readiness. Disabled or invalid required providers remain visible and produce aggregate `manual_action_required` health instead of being omitted.
- The persisted aggregate status is `healthy`, `ready`, `in_progress`, `degraded`, or `manual_action_required`. Provider adapters update this aggregate through the shared attempt lifecycle.
- A structural Bundle PDO (delivery method `bundle`) is rejected here with `BundleStructuralInvariantException` (`messages.product.bundle_not_directly_provisionable`). The same domain-invariant guard also fires at `ProvisioningAttemptService::queue`, `OrderStatusService::completeOrderItemAfterPayment`, the live-session join seam (`GetJoinUrlAction`), digital-asset downloads, teacher Moodle SSO, and the student enrollment detail action — a parent Bundle never provisions, joins, downloads, or enrolls; only its components do.
- Payment grants the local entitlement (`ACTIVE`) immediately; no-provider paid enrollments are already active. Lifecycle status is `awaiting_payment | active | suspended | expired | cancelled` — provisioning-pending and provisioning-failed lifecycle cases are removed; aggregate provisioning health owns that concern. Occupying statuses are `ACTIVE` and `SUSPENDED`.

#### Provisioning Attempt Lifecycle

`ProvisioningAttemptService` records queued, running, succeeded, retry-scheduled, failed, and manual-action-required states for provider executions. `ProvisionEnrollmentProviderJob` runs Moodle and IMS through provider adapters and `ProvisioningProviderRegistry`; lifecycle transitions and enrollment snapshot merges lock fresh rows in short transactions, with external calls outside those locks. Failure metadata is whitelisted and canonical provider references are persisted without raw provider payloads.

Skyroom also runs through `ProvisionEnrollmentProviderJob` using a dedicated adapter. It consumes only the canonical plan and the staff-created room reference (`room_id`); it never creates provider rooms. Missing or invalid references become manual-action-required attempt failures. `live_session_niliroom` has no adapter and dispatches nothing — the legacy live-session jobs are no longer dispatched by order completion or retry flows.

Authorized staff can manually resolve or waive a canonical provider through `ManualProvisioningRecoveryAction`. Resolution requires provider-specific safe references and a reason; waiver requires a separate permission and reason. Both append staff-attributed manual attempts and recalculate aggregate health. Plan rebuilds expose an explicit provider diff, require confirmation, increment the plan version, and preserve the prior snapshot and all attempts.

#### Access Reconciliation

Administrative status and access-date changes reconcile deliberately with applicable providers while local `Enrollment` state stays authoritative. `recordAccessReconciliation()` (in `ProvisioningAttemptService`) marks `provisioning_data.reconciliation.status` and creates one attempt per planned provider: providers whose adapter `supportsAccessReconciliation()` and whose references resolve dispatch `ProvisionEnrollmentProviderJob` with `failure_metadata.kind = access_reconciliation`; the rest become manual-action-required. The job's `reconcileOrProvision()` routes to `reconcileAccess()` for such attempts; `MoodleProvisioningProvider::reconcileAccess()` re-enrolls on `active` and un-enrolls on `suspended`/`expired`/`cancelled` (Moodle `unenrollUser`), while IMS and others report `supportsAccessReconciliation() = false` so they stay manual. Reconciliation outcomes update `reconciliation.status` (`in_progress`, `succeeded`, `failed`, `manual_action_required`, `not_applicable`) but never flip the local lifecycle status — aggregate health distinguishes initial provisioning failures from later access-reconciliation problems.

#### Student Story Actions (`app/Actions/Admin/Setting/StudentStory/`)
- **CreateStudentStoryAction** (`app/Actions/Admin/Setting/StudentStory/CreateStudentStoryAction.php`)
  - `handle(StudentStoryCreateData $data): StudentStory`: Creates new student success stories and bumps the `CacheTag::HomePage` generation, because the shop story endpoint caches one entry per filter hash and cannot forget them by key
- **UpdateStudentStoryAction** (`app/Actions/Admin/Setting/StudentStory/UpdateStudentStoryAction.php`)
  - `handle(StudentStoryUpdateData $data, StudentStory $story): StudentStory`: Updates student story content and media, then bumps `CacheTag::HomePage`
- **DeleteStudentStoryAction** (`app/Actions/Admin/Setting/StudentStory/DeleteStudentStoryAction.php`)
  - `handle(StudentStory $story): void`: Removes student stories and bumps `CacheTag::HomePage`

#### Slider Actions (`app/Actions/Admin/Slider/`)
- **CreateSliderAction**: Wraps slider creation with media synchronization for hero imagery, then forgets `CacheKey::Slider`
- **UpdateSliderAction**: Updates slider copy, media, and ordering metadata, then forgets `CacheKey::Slider`
- **UpdateSliderStatusAction**: Applies publication state changes using `ChangeStatusData`, ensuring enum-safe transitions, then forgets `CacheKey::Slider`
- **DeleteSliderAction**: Removes sliders and detaches associated media assets, then forgets `CacheKey::Slider`

#### Review Actions (`app/Actions/Admin/Review/`)
- **ApproveReviewAction**: Approves customer reviews for publication
- **RejectReviewAction**: Rejects inappropriate reviews
- **UpdateReviewFeaturedStatusAction**: Manages featured review selection

#### Refund Actions (`app/Actions/Admin/Refund/`)
- Refund creation persists `note` separately from `admin_notes`, including every component generated by whole-order and Bundle Purchase refunds. Pending metadata edits replace/clear the note; status and gateway processing preserve it. See the [refund API notes contract](DIGEST_API_INTERFACES.md#refund--order-refund-endpoints).
- **CreateRefundAction** (`app/Actions/Admin/Refund/CreateRefundAction.php`)
  - `handle(RefundCreateData $data): Refund`: Creates refund records with native cache locking (`Cache::lock("refund_order_item_{id}", 15)` with a 5s block) to prevent double-refund race conditions. Calculates `amountPaid` vs `deductionAmount` for each item. Wraps all work in a DB transaction and catches `Throwable` to surface gateway failures as domain errors. Delegates gateway-specific processing logic to `RefundProcessorFactory` after creation. Updates `OrderItem.total_refunded` and re-evaluates parent order status via `UpdateOrderRefundedAmountAction`. On `COMPLETED`, the refunded item's Enrollment enters the revocation flow through `EnrollmentRevocationService` (`SUSPENDED` + revocation-pending, or immediate `REVOKED`/`CANCELLED` when no provider granted external access) and its provider revocations are dispatched after the transaction commits. Dispatches `RefundCompletedEvent` on completion.
- **RefundOrderAction** (`app/Actions/Admin/Refund/RefundOrderAction.php`)
  - `handle(Order $order, RefundOrderData $data): Collection<Refund>`: Refunds a complete mixed order atomically — see the full contract in the Bundle/Refund Actions section above.
- **UpdateOrderRefundedAmountAction** (`app/Actions/Admin/Refund/UpdateOrderRefundedAmountAction.php`)
  - `handle(Order $order): void`: Recalculates `total_refunded` across all order items and updates parent order status accordingly.
- **UpdateRefundAction** (`app/Actions/Admin/Refund/UpdateRefundAction.php`)
  - `handle(RefundUpdateData $data, Refund $refund): Refund`: Updates refund metadata and transaction details.
- **UpdateRefundStatusAction** (`app/Actions/Admin/Refund/UpdateRefundStatusAction.php`)
  - `handle(RefundStatusUpdateData $data, Refund $refund): Refund`: Transitions refund status with validation of allowed transitions (e.g., PENDING → COMPLETED/FAILED). Uses a two-phase safe-completion pattern: locks the refund to a PREP state inside the DB transaction, performs the gateway call (e.g., Digipay refund) outside the DB transaction, and marks success atomically; on gateway failure marks the refund FAILED via `markRefundFailed`. The finalize step is idempotent and blocks on terminal states. On `COMPLETED`, the refunded item's Enrollment enters the revocation flow through `EnrollmentRevocationService` (provider revocations dispatched after the transaction commits), and `RefundCompletedEvent` is dispatched.

#### Audit Actions (`app/Actions/Admin/Audit/`)
- **DetectSuspiciousActivityAction**: Analyzes admin actions for security risks; report window bounds (start/end dates) are validated and normalized.
- **GenerateComplianceReportAction**: Creates audit and compliance reports; respects report window parameters and applies audit-log redaction rules.

#### Role Actions (`app/Actions/Admin/Role/`)
- **CreateRoleAction** (`app/Actions/Admin/Role/CreateRoleAction.php`)
  - `handle(RoleCreateData $data): Role`: Creates a new role; guards against reserved role names and syncs permissions.
- **UpdateRoleAction** (`app/Actions/Admin/Role/UpdateRoleAction.php`)
  - `handle(RoleUpdateData $data, Role $role): Role`: Updates role metadata and permission assignments; `UpdateRoleData` includes validation rules for role name uniqueness and permission existence.
- **DeleteRoleAction**: Removes unused roles
- **OutputPermissionsAction**: Generates permission reports

#### Partner Actions (`app/Actions/Admin/Partner/`)
- **CreatePartnerAction**: Persists partner showcase cards, linking uploaded media and deriving alt text automatically
- **UpdatePartnerAction**: Updates partner metadata and resyncs media while handling nullified assets
- **DeleteCPartnerAction**: Performs transactional deletion and cleans up linked media assets
- **ForgetPartnerCachesAction**: Forgets `CacheKey::PartnersInHome`, `CacheKey::PartnersInCourse` and `CacheKey::Partners`; the three write actions above call it after their transaction so every shop partner listing is regenerated on the next request

#### AdviceRequest Actions (`app/Actions/Admin/AdviceRequest/`)
- **UpdateAdviceRequestAction**: Records staff notes and marks handlers while keeping existing status intact
- **UpdateAdviceRequestStatusAction**: Transitions advice request status (e.g., pending → completed) and stamps handler attribution

### Shop Actions (`app/Actions/Shop/`)

#### Customer Profile & Utilities
- **UpdateProfileAction** (`app/Actions/Shop/UpdateProfileAction.php`)
  - `handle(UpdateProfileData $data, User $user): User`: Transactionally updates customer profile fields, respecting immutable civil ID constraints and returning a fresh model instance; after commit, forgets the user's cached token lookup and tokenable snapshots so authenticated profile reads see the new values.
- **UpdateUserAvatarAction** (`app/Actions/User/UpdateUserAvatarAction.php`)
  - `handle(User $user, UploadedFile $file): Media`: Replaces the customer's avatar media and mirrored URL inside a transaction, dispatches supported image variants, and forgets the user's cached token lookup and tokenable snapshots after commit.
- **UploadFileAction** (`app/Actions/Shop/UploadFileAction.php`)
  - `handle(UploadedFile $file, bool $isPublic = true): Media`: Streams uploaded attachments into Mediable storage with duplicate-safe filenames, reused by form actions.

#### Home Page Composition
- **GetHomePageBlocksListAction** (`app/Actions/Shop/GetHomePageBlocksListAction.php`)
  - `handle(): Collection<HomePageBlockListData>`: Fetches active blocks ordered by location/order for lightweight listings.
- **GetHomePageBlockAction** (`app/Actions/Shop/GetHomePageBlockAction.php`)
  - `handle(HomePageBlock $block): HomePageBlockData`: Hydrates individual blocks (curated, dynamic, banner, webinar) by preloading products/categories using `ProductQueryService` for unified querying, leveraging `RequestDataCacheService` + `ProductPriceService` to avoid N+1 pricing calculations. Dynamic lists support popular/featured sorting via ProductQueryService methods.

#### Shop Form Actions (`app/Actions/Shop/Forms/`)
- **CreateCollaborationRequestAction** (`app/Actions/Shop/Forms/CreateCollaborationRequestAction.php`)
  - `handle(CreateCollaborationRequestData $data): void`: Stores collaboration enquiries, optionally persisting private attachments via `UploadFileAction`.
- **StoreContactUsRequestAction** (`app/Actions/Shop/Forms/StoreContactUsRequestAction.php`)
  - `handle(ContactUsRequestData $data): void`: Persists contact form submissions for staff follow-up.
- **StoreAdviceRequestAction** (`app/Actions/Shop/Forms/StoreAdviceRequestAction.php`)
  - `handle(AdviceRequestCreateData $data): void`: Records phone numbers from users requesting educational consultation callbacks.
- **CreateOrganizationTrainingRequestAction** (`app/Actions/Shop/Organization/CreateOrganizationTrainingRequestAction.php`)
  - `handle(OrganizationTrainingRequestCreateData $data): OrganizationTrainingRequest`: Atomically stores public organization contact details, normalized manual course names, and an optional private PDF, then dispatches authorized staff database notifications. No OrganizationPage or Vendor read.

#### Student Dashboard Actions (`app/Actions/Shop/Student/`)
- **GetEnrollmentDetailAction** (`app/Actions/Shop/Student/GetEnrollmentDetailAction.php`)
  - `handle(Enrollment $enrollment): EnrollmentDetailData`: Returns enriched enrollment detail — the delivery-option card, `teachers`, `files` (digital assets), `quizzes`, `delivery_access`, `review_info`, `certificate_info` and `survey_block`. Delivery-specific data lives in `delivery_access` (join URL path, course URL, license key, player URL, address, map URL — see the `DeliveryAccessData` entry below); there are no separate per-delivery-method block DTOs.
  - `review_info` (`EnrollmentReviewInfoData`): the authenticated student's own review for the enrollment's productable, matched by morph alias (`$productable->getMorphClass()`) — never the FQCN — and limited to live statuses (`pending`/`approved`), so `review` carries a `ReviewData` (rating, title, comment, translated status, created_at) and `has_reviewed` is true while moderation is in flight. A `rejected` review clears both, re-offering the form.
  - Course/Seminar survey state comes only from the Enrollment's exact PDO. `ProductableEnum::supportsEnrollmentSurvey()` owns product-type capability; `EnrollmentSurveyPolicyAction` owns enrollment access and completion eligibility. State precedence is optional (`not_required`), recorded completion (`completed`), required with no configured PDO URL (`awaiting_survey`), then required with a configured URL (`pending`). This state uses PDO configuration even when enrollment access suppresses the generated URL; the URL remains hidden while access is future, awaiting payment, suspended, cancelled, or revoked. The survey block includes `results_locked`, true only for the last two states. While locked, detail response course grades, activity scores, certificate availability, list provider grades, and live quiz results are redacted; learning/access data remains available under existing rules. `RedactStudentEnrollmentResultsAction` applies list redaction before `EnrollmentData` maps the response. Digital Asset enrollments and structural Bundle PDOs do not use this gate; Course/Seminar component enrollments remain subject to it. `EnrollmentSurveyStateEnum` carries the four serialized state values.
  - `grade_info.state` reports IMS course-grade availability and `grade_info.report` carries grade details only for available results. It is `not_supported` if neither the PDO IMS course code nor persisted IMS enrollment reference exists; survey-locked or otherwise ineligible/revoked access is `locked` and skips IMS. An eligible IMS enrollment calls `GET /api/v2/enrollment/{id}/grade` with its persisted external enrollment ID plus the customer's civil ID/type; IMS verifies identity and returns only that enrollment's `GradeReportData`, with no identifiers or roster. A valid report status `none` maps to `pending` with `report: null`; `passed`, `rejected`, and `incomplete` map to `available` with the report's translated status and configured grade items (`name`, `label`, `value`, `pass_grade`, `is_passed`). Zero is a recorded grade. Missing references, unready service, malformed replies, HTTP failures, and connection errors map to `unavailable` with `report: null`, never `pending`. Locked and ineligible states also have no report. Persisted IMS identity remains sufficient if the PDO code is later cleared. Moodle grade fields retain their existing contract and are not used to derive this state.
  - `GenerateEnrollmentSurveyUrlAction` returns a link only for an exact Course/Seminar PDO with a URL when enrollment is `active` or `expired`, its start date is not in the future, and no revocation is recorded. The end date alone does not block it. It preserves unrelated raw query pairs/fragments, replaces the five application-owned variables, and uses Product `slug`/`name` plus Course/Seminar `full_name` and type. New model-created enrollments get tokens immediately; existing rows and raw-insert demo rows initialize under a row lock. Opening a link never changes `survey_completed_at`. Configured optional PDO URLs can still be offered, but do not activate result gating.
  - The bearer token is 256-bit random, Laravel-encrypted in `survey_token`, and indexed for lookup through unique SHA-256 `survey_token_digest`; both are hidden from ordinary model serialization. Telescope hides `data.survey_block.url` before its local-environment early return so logged responses do not retain the bearer link.
  - **CompleteEnrollmentSurveyAction** accepts only an exact eligible Course/Seminar Enrollment token through the unauthenticated Porsline route. It resolves SHA-256 digest under a transaction row lock, permits only active or expired enrollments whose start date is not future and which have no revocation, then sets the existing `survey_completed_at` once. Retries succeed without overwriting the first timestamp; unknown/malformed tokens return generic 422 errors. Completion changes no access, provisioning, PDO configuration, or sibling enrollment state and clears only that customer's cached student quiz list after commit. Question, answer, and respondent payloads are not retained; secrets and plaintext tokens are not logged. The encrypted token and digest remain stored as described above. Telescope ignores the webhook path, and `App\Services\Integrations\Sentry\ScrubSurveyWebhookEvent` removes its request body and secret header from Sentry events and transactions for the route.
- **ListStudentEnrollmentsAction** (`app/Actions/Shop/Student/ListStudentEnrollmentsAction.php`)
  - `handle(User $user, ProductableEnum $productableType, array $filters, int $perPage): LengthAwarePaginator`: Paginates one customer's enrollments restricted to a single productable type through `Product::ofType()` — the one query shared by the student course and seminar listings, so neither endpoint can leak the other's products (a seminar never appears in the course list and vice versa; digital assets and bundle products appear in neither). Supports `filter[fulfillment_type]` on the delivery option and `filter[name]` on the product, eager-loads `productableWithAllRelations`, `teachers.media` and `orderItem.vendor`, and keeps the query string on the paginator.
  - Before response mapping, `RedactStudentEnrollmentResultsAction` applies the shared required-incomplete predicate to the exact PDO and nulls `course_grade`, activity `score`, and legacy `grade` values in the in-memory provisioning payload for both providers. The DTO only maps the representation; stored values remain unchanged.
- **SubmitReviewAction** (`app/Actions/Shop/Student/SubmitReviewAction.php`)
  - `handle(SubmitReviewData $data, Enrollment $enrollment, User $user): Review`: Creates the student's review for the productable behind an enrollment (Course/Seminar/DigitalAsset; Bundle productables are rejected as `not_reviewable`). Requires `enrollment_status === ACTIVE` and rejects a second submission while a `pending`/`approved` review exists (`already_reviewed`); a `rejected` review does not block resubmission. The new review is always `PENDING` with `is_featured = false`, so it stays invisible to the public catalog until staff approve it. Public aggregates are **not** touched here — they only count approved reviews and are recomputed by the admin approve/reject actions.
- **GetJoinUrlAction** (`app/Actions/Shop/Student/GetJoinUrlAction.php`)
  - `handle(Enrollment $enrollment): JoinUrlData`: Lazy-generates a join URL for an enrollment from its delivery method, on demand rather than pre-computed. `LIVE_SESSION_SKYROOM` reads `room_id` from the enrollment's `provisioning_data` and returns `type: skyroom`; `LIVE_SESSION_NILIROOM` is served by Niliroom alone (ADR 0013) and returns `type: niliroom` with a null `expires_at`, because a meeting join grant carries no panel lifetime. The Niliroom path reads only `nili_room_id` from the delivery option's `details_json` — a staff-entered opaque public ID, so anything but a non-empty string is `ResourceNotProvisionedException` (`messages.provisioning.niliroom_room_id_missing`) — then gates on `NiliroomClientContract::isReady()` (`messages.enrollments.niliroom_not_configured`) before delegating the sync/enroll/meeting-resolve/join-grant flow to `NiliroomService::issueStudentMeetingJoinGrant()`. There is no `BbbService` branch and no BBB provisioning state on this path. Both failures surface as 503 through the controller's `ResourceNotProvisionedException` arm; any other delivery method raises `InvalidArgumentException` (`messages.enrollment.delivery_no_join_url`).
- **CancelOrderByCustomerAction** (`app/Actions/Shop/Student/CancelOrderByCustomerAction.php`)
  - `execute(Order $order, int $userId): Order`: Allows customers to cancel their own pending orders. Validates: order belongs to user, order is PENDING, no completed payments exist. Transactionally delegates to `CancelOrderAction::handle($order, CUSTOMER)` (status, `cancelled_at`/`cancelled_reason`, slot and seat release, enrollment revocation, event). After the transaction commits it calls `FailPendingOrderPaymentsAction`, so the response never carries a pending attempt for the cancelled order.
- **ForgetStudentQuizCacheAction** (`app/Actions/Shop/Student/ForgetStudentQuizCacheAction.php`)
  - `handle(int $userId): void`: Drops one student's cached Moodle quiz list (`CacheKey::StudentQuizzes`) through the gateway. Provisioning, revocation and progress sync all change what that list should show, so they share this action instead of repeating the `forget()` call.

#### Teacher Dashboard Actions (`app/Actions/Shop/Teacher/`)
- **GetTeacherJoinUrlAction** (`app/Actions/Shop/Teacher/GetTeacherJoinUrlAction.php`)
  - `handle(User $user, ProductDeliveryOption $deliveryOption): JoinUrlData`: Generates the teacher's own session login URL for a live seminar, on demand, per request. Gates the delivery method to `DeliveryMethodEnum::getSeminars()` first (`InvalidArgumentException`, `messages.enrollments.not_seminar`). `LIVE_SESSION_SKYROOM` reads `room_id` from the delivery option's `details_json` (a staff-created room — the flow never creates provider rooms) and calls `SkyroomService::createLoginUrl()` with presenter access (`access: 2`, `ttl: 3600`) and username `user-{userId}`, so no Skyroom user is created or duplicated per seminar. The returned `JoinUrlData` carries `type: skyroom` and an `expires_at` derived from the TTL (a Jalali `Verta`, like every response date). The room id follows the same contract as `SkyroomProvisioningProvider` (positive integer, numeric strings accepted); anything else raises `ResourceNotProvisionedException` (`messages.provisioning.skyroom_room_id_missing`), and seminar methods without a handler yet raise `InvalidArgumentException` (`messages.enrollment.delivery_no_join_url`).
  - `LIVE_SESSION_NILIROOM` is served by Niliroom alone — BBB is retired (ADR 0013), so there is no `BbbService` fallback. It reads `nili_room_id` from `details_json` (an opaque public ID staff paste from the panel, so anything but a non-empty string is a delivery-option mistake: `ResourceNotProvisionedException`, `messages.provisioning.niliroom_room_id_missing`), then gates on `NiliroomClientContract::isReady()` — `assertConfigured()` deliberately ignores the `enabled` switch, so the caller owns that check (`messages.enrollments.niliroom_not_configured`). It then delegates the whole three-call flow to `NiliroomService::issueTeacherLoginGrant()` and returns `type: niliroom` with the **provider's own** `expires_at` (a Jalali `Verta`), never a locally computed TTL. Both failures surface as 503 through the controller's existing `ResourceNotProvisionedException` arm.

#### Checkout & Payment Actions (`app/Actions/Shop/*`)
- **CreateOrderFromCartAction** (`app/Actions/Shop/CreateOrderFromCartAction.php`)
  - `handle(CheckoutData $checkoutData, User $user): PaymentProcessResultData`: Wraps the entire checkout pipeline—loads/validates the active cart with `lockForUpdate` (capacity, **registration window, availability window**, publication, Productable-level Purchase Eligibility, order velocity), converts it into `OrderCreateData` inside a DB transaction, and reuses `CreateOrderAction`. `CreateOrderAction` locks the Customer, parent Bundle and component PDO rows in deterministic order, rechecks the Bundle composition version/review/availability/full-payment constraints and Purchase Eligibility, then reserves every actual component atomically. A selected Bundle creates one `BundlePurchase`, internal component Order Items, and AWAITING_PAYMENT component Enrollments; it never creates a parent item or Enrollment. Deletes the cart inside the transaction, then dispatches the selected payment processor **outside** the transaction. Uses `PreparePendingPaymentAction` to create a PENDING Payment before calling `processor->process($payment)`. Free orders (grand total 0) complete immediately through `CompleteFreeOrderPaymentAction` (creates a COMPLETED `NO_PAYMENT` payment record and dispatches `PaymentCompletedEvent` inside the transaction). Uses `ProcessShopPaymentAction` for the paid processor call. A processing failure carries the already committed Payment/order into `ShopPaymentProcessingException`; cart deletion is not rolled back after gateway initiation. Free-order completion failures also carry the saved order even when their separate payment transaction rolls back and no Payment survives. HTTP outcome and recovery fields are documented in [Shared Shop Payment Outcome](DIGEST_API_INTERFACES.md#shared-shop-payment-outcome). Returns redirect info for multi-step gateways or finalizes wallet/no-payment flows.
- **TopupWalletAction** (`app/Actions/Shop/Wallet/TopupWalletAction.php`)
  - `handle(Payment $payment): void`: Credits wallet from a completed `WALLET_TOPUP` payment. Validates payment purpose and status. Creates wallet if missing. Records DEPOSIT transaction linked to the payment.
- **RetryOrderPaymentAction** (`app/Actions/Shop/RetryOrderPaymentAction.php`)
  - `handle(Order $order, PaymentMethodEnum $method, ?int $amount = null): PaymentProcessResultData`: Allows customers to retry failed/pending orders. Inside the DB transaction it re-reads the order with `lockForUpdate` and then validates outstanding balance and order status before reissuing a processor-specific payment request through `ProcessShopPaymentAction` (partial amounts supported via `amount`). The lock serializes the retry with `orders:cancel-abandoned`: a cancelled order rejects the retry, and a payment created by the retry blocks cancellation. Failures preserve the same existing order and attach the attempted Payment to the shared API recovery outcome.
- **VerifyPaymentAction** (`app/Actions/Shop/Payment/VerifyPaymentAction.php`)
  - `handle(Payment $payment, array $gatewayResponse): Payment`: Locks the Payment row inside a DB transaction, returns already COMPLETED payments unchanged, and delegates PENDING payments to the processor for gateway-specific verification/settlement. Failed simulator payments are also returned unchanged; other non-PENDING payments raise validation errors. Before delegating, it locks the payment's order row and rejects a PENDING payment whose order is `cancelled` (`messages.checkout.payment_order_cancelled`), so a late gateway callback cannot resurrect an order cancelled by `orders:cancel-abandoned`. Only the canceller re-checks under the row lock; the customer and admin cancellation paths write the status without that re-read, so a COMPLETED payment left on a cancelled order is treated as payment history and reconciled by a refund rather than by resurrecting the order. `GatewayCallbackController` catches handled verification failures and sends the customer to details through `RedirectPaymentResultAction`, using the shared outcome mapping.


### Auth Actions (`app/Actions/Auth/`)
- **GenerateOtpAction** (`app/Actions/Auth/GenerateOtpAction.php`)
  - `handle(string $identifier): string`: Creates time-limited verification codes
- **InitiateAuthAction** (`app/Actions/Auth/InitiateAuthAction.php`)
  - `handle(AuthInitiateData $data): AuthResponseData`: Starts authentication process for both guards. Creates the user/staff record race-safely (unique-constraint race recovery) when the identifier does not exist yet.
  - **Registration velocity caps:** When creating a new customer user (guard `user`, phone identifier), `RegistrationVelocityService::assertWithinLimits()` checks daily caps per IP address and per device hash (sha256 of IP + user-agent). Exceeding `config('registration_velocity.max_per_day', 3)` throws `RegistrationVelocityExceededException` (429, `messages.auth.register.throttled`). On successful creation, `record()` inserts the device fingerprint row. Existing-user logins (SIGNIN), staff auth, and email identifiers are unaffected.
- **PasswordLoginAction** (`app/Actions/Auth/PasswordLoginAction.php`)
  - `handle(PasswordLoginData $data): AuthTokenData`: Manages password-based login flows
- **VerifyOtpAction** (`app/Actions/Auth/VerifyOtpAction.php`)
  - `handle(OtpVerifyData $data): AuthTokenData`: Handles OTP-based authentication for both guards
- **RequestOtpAction** (`app/Actions/Auth/RequestOtpAction.php`)
  - `handle(OtpRequestData $data): OtpResponseData`: Manages OTP generation and delivery
- **ForgotPasswordAction** (`app/Actions/Auth/ForgotPasswordAction.php`)
  - `handle(ForgotPasswordData $data): PasswordResetResponseData`: Initiates password reset process
- **ResetPasswordAction** (`app/Actions/Auth/ResetPasswordAction.php`)
  - `handle(ResetPasswordData $data): PasswordResetCompleteData`: Completes password reset with OTP verification
- **AuthenticateUserAction** (`app/Actions/Auth/AuthenticateUserAction.php`)
  - `handle(AuthenticationData $data): AuthenticatedUserData`: General user authentication handler
- **AuthAction** (`app/Actions/Auth/AuthAction.php`)
  - `handle(AuthData $data): AuthResultData`: Generic authentication action wrapper
- **ChangePasswordAction** (`app/Actions/Auth/ChangePasswordAction.php`)
  - `handle(Staff|User $authenticatable, ChangePasswordRequest $request): Staff|User`: Validates `current_password` (required when the account has a password set, surfaces `validation.password.current_password_required`) and updates the hash. Mismatched current password surfaces the `validation.password.current_password_does_not_match` message. When the account has no password set (null), any supplied `current_password` is ignored and no verification happens. Shared by the staff and customer change-password endpoints.

### Admin Profile Actions (`app/Actions/Admin/`)
- **UpdateStaffProfileAction** (`app/Actions/Admin/UpdateStaffProfileAction.php`)
  - `handle(UpdateStaffProfileData $data, Staff $staff): Staff`: Updates the authenticated staff member's own profile fields (name, email, avatar) and forgets the affected token lookup and tokenable snapshots after commit.

### Payment Actions (`app/Actions/Payment/`)
- **FailPaymentAttemptAction** (`app/Actions/Payment/FailPaymentAttemptAction.php`)
  - `handle(int $paymentId, PaymentTransactionErrorCodeEnum $errorCode): bool`: Locks the payment row, returns false when it is no longer `PENDING`, otherwise closes every still-`INITIATED` transaction with the given code, its translated label as `error_message` (`$errorCode->translate()`, no literal English) and `completed_at`, sets the payment `FAILED`, and returns true. The single implementation shared by the terminal-order cascade and `payments:expire-pending`. System error codes are registered in `App\Enums\Payment\PaymentTransactionErrorCodeEnum` (`ORDER_CLOSED`, `STUCK_TIMEOUT`); gateway codes remain raw external strings in `payment_transactions.error_code`.
- **FailPendingOrderPaymentsAction** (`app/Actions/Payment/FailPendingOrderPaymentsAction.php`)
  - `handle(int $orderId): void`: Called synchronously after a terminal order transaction commits (customer cancel, admin status update, abandoned-order canceller). Fails every `PENDING` payment of the order through `FailPaymentAttemptAction` with `error_code = ORDER_CLOSED`. Best-effort per payment: a cascade failure is logged and left to `payments:expire-pending`, so it never turns a successful cancellation into an error. Deliberately outside the order transaction to avoid inverting the `payment -> order` lock order used by verification.
- **PreparePendingPaymentAction** (`app/Actions/Payment/PreparePendingPaymentAction.php`)
  - `handle(actor, customerId, method, purpose, amount, ?order, ?adminNotes, ?data): Payment`: Creates a PENDING Payment record with `attempt_count`, `last_attempted_at`, `ip_address`, `user_agent` tracking. Used by both shop and admin payment flows before handing off to processor.
- **CompleteFreeOrderPaymentAction** (`app/Actions/Payment/CompleteFreeOrderPaymentAction.php`)
  - `handle(Order $order, ?Authenticatable $actor, ?string $adminNotes): PaymentProcessResultData`: Completes an order with grand total 0 by creating a COMPLETED `NO_PAYMENT` payment record and dispatching `PaymentCompletedEvent` inside the DB transaction. Shared by `CreateOrderFromCartAction` and `CreatePaymentAction` so free orders follow one path.

### Shop Payment Outcome Actions (`app/Actions/Shop/Payment/`)
- **ProcessShopPaymentAction:** Runs the selected processor outside the cart/order preparation transaction. On any thrown exception, reloads the persisted Payment and throws `ShopPaymentProcessingException` carrying it and the original cause. The free checkout branch attaches its saved Order with a null Payment when completion rolls back. Order retry and wallet top-up share this boundary. Existing failed transaction/payment bookkeeping remains the processor's responsibility.
- **BuildPaymentResponseAction:** Builds existing-shaped success payloads directly from the payment processing result, and maps authoritative payment state to the minimal recovery error DTO. Messages are emitted only at the API envelope top level. Recognizes nested SOAP/HTTP connection errors and ambiguous gateway responses as unknown, preventing the UI from offering immediate retry; known declines can advertise retry only for eligible pending orders. Pre-processing validation resolves an existing retry order through the authenticated customer's relationship.
- **RedirectPaymentResultAction:** Routes callbacks by payment purpose to the configured order or top-up detail path, adding the same outcome status/payment identifier and optional error code. Transport/unrecognized verification errors use unknown; already completed payments remain successful. For the complete HTTP and redirect contract, see [Shared Shop Payment Outcome](DIGEST_API_INTERFACES.md#shared-shop-payment-outcome).

### Wallet Actions (`app/Actions/Wallet/`)
- **RecordWalletTransactionAction** (`app/Actions/Wallet/RecordWalletTransactionAction.php`)
  - `execute(RecordTransactionData $data): WalletTransaction`: Single entry point for all wallet ledger writes. Runs inside a DB transaction, locks the wallet row (`lockForUpdate`), rejects duplicate `idempotency_key` values, and enforces wallet status (throws `WalletNotActive` on inactive wallets). For `PAYMENT`/`ORDER` transactions debits gift balance first (before regular balance) consuming gift credits oldest-first (FIFO by receipt) via each gift's `remaining_amount`, then normal balance, and tracks the split in `wallet_debit_split` metadata (including per-gift `gift_consumptions`). For `EXPIRY` transactions (with `gift_transaction_id`) reclaims a gift's unspent `remaining_amount` as a negative debit: reduces `gift_balance`, zeroes the gift's remaining slice, and never reclaims more than the unspent amount (clamped); throws `GiftAlreadyFullyReclaimedException` when there is nothing left to reclaim. Gift/bonus credits record their full amount as `remaining_amount`.
- **ReclaimExpiredGiftsAction** (`app/Actions/Wallet/ReclaimExpiredGiftsAction.php`)
  - `execute(bool $dryRun = false): array{reclaimed: int, skipped: int}`: Daily sweep that reclaims every expired, unspent gift/bonus credit through an `EXPIRY` ledger debit. Candidates are gift/bonus credits with `remaining_amount > 0` and past `expires_at` on ACTIVE wallets, excluding gifts that already have an EXPIRY transaction (idempotent, deterministic key `wallet-gift-expiry:{gift_id}`). Fully-spent, not-yet-expired, and non-gift credits are never candidates. Gifts consumed concurrently between query and lock are counted as skipped. Supports `--dry-run` counting.

## Services Pattern (`app/Services/`)

### LearningPathStepResolverService (`app/Services/LearningPath/LearningPathStepResolverService.php`)
- **Purpose:** Isolates catalog resolution for public Learning Path steps from the HTTP controller and DTO mapping layers.
- **Workflow:** Expects `steps.productable` to be eager-loaded, returns an empty collection for a path with no steps, builds typed `{productable_type, productable_id}` references, resolves eligible Products in one query, computes price data through `ProductPriceService`, and returns one `ResolvedLearningPathStep` per editorial step in position order. The typed key prevents a Course ID and Seminar ID with the same integer from being conflated.
- **Boundary:** Read-only; it does not mutate LearningPath, Product, delivery-option, cart, order, reservation, or enrollment state.

### PaymentProcessorFactory (`app/Services/Payment/PaymentProcessorFactory.php`)
- **Purpose:** Resolves the appropriate `PaymentProcessorContract` implementation for a requested `PaymentMethodEnum`
- **Mechanism:** Receives the tagged processor list from `PaymentServiceProvider`, iterates over `canHandle()` implementations, and surfaces meaningful exceptions when no processor supports the requested method

### WalletPaymentProcessor (`app/Services/Payment/WalletPaymentProcessor.php`)
- **Purpose:** Handles immediate wallet debits without redirects
- **Workflow:** Injects `PaymentTransactionReferenceService`. Generates transaction reference, validates sufficient balance (throws `InsufficientWalletBalanceException` with available/required/shortfall details on failure), records debit via `RecordWalletTransactionAction`, creates Payment + PaymentTransaction (COMPLETED) with wallet metadata (wallet_id, available_balance, new_balance), sets `last_gateway_reference`/`attempt_count`/`last_attempted_at` on Payment, and dispatches `PaymentCompletedEvent`. `verify()` is unsupported and throws by design.

### BankTransferPaymentProcessor (`app/Services/Payment/BankTransferPaymentProcessor.php`)
- **Purpose:** Supports both staff-recorded confirmations and customer-initiated bank transfers
- **Workflow:**
  - Staff flows require `BankTransferPaymentData` metadata and immediately complete the payment + dispatch completion events
  - Customer flows create a pending payment awaiting offline review; validation errors raise `ValidationException`
- **Redirect:** Not required; entirely manual/async.

### MellatGatewayPaymentProcessor (`app/Services/Payment/MellatGatewayPaymentProcessor.php`)
- **Purpose:** Implements the multi-step Mellat (بانک ملت) online gateway with per-attempt transaction tracking
- **Process:**
  - `process()`: SOAP transport errors preserve the original SoapFault as the exception cause so the shared shop boundary can return HTTP 504 with unknown outcome. Generates unique transaction reference via `PaymentTransactionReferenceService`. Creates Payment + PaymentTransaction (INITIATED) records with full gateway request/response capture. Uses the shared random numeric-string transaction reference (not order increment_id) as gateway `orderId`. Sends the gateway setting `config.payer_id` as `payerId` (integer, `0` when unset or empty) so a terminal shared between services stays distinguishable in Mellat's reports. On response 41, records the rejected attempt as FAILED with its request/error code and retries with a fresh reference, up to three gateway requests total. Exhaustion or other errors mark the payment FAILED and propagate the exception; SOAP/connection failures are never automatically retried. Tracks attempt count, IP address, user agent.
  - `verify()`: Starts with a verification gatekeeper — if the payment is already `COMPLETED`, returns early; if the order has any other completed payment, throws `RuntimeException` preventing double-verification. Loads latest transaction for the payment. Maps `ResCode` to error messages for failures. On success (`ResCode === '0'`): performs `bpVerifyRequest` + `bpSettleRequest`. Both must succeed before marking transaction as COMPLETED and dispatching `PaymentCompletedEvent`. Failure at any step (verification fail, settlement fail, SOAP fault) updates transaction to FAILED with error details, error codes, timestamps. Settlement code 45 (already settled) treated as success.
  - **Transaction Lifecycle:** Every gateway interaction creates a `PaymentTransaction` record tracking `initiated_at`, `completed_at`, `gateway_request`, `gateway_response`, `error_code`, `error_message`. This provides full audit trail per payment attempt.

### AcecrGatewayPaymentProcessor (`app/Services/Payment/AcecrGatewayPaymentProcessor.php`)
- Uses the Rouyesh signed REST API, separate from the existing Mellat SOAP integration. `POST /api/v1/payments` sends the reserved transaction reference as `orderId` and `Idempotency-Key`, the amount in rial, and the public HTTPS callback URL. An HMAC signs `timestamp + '.' + rawBody`. Stores the provider payment UUID and returns a GET redirect to a trusted ACECR hosted payment URL. No `payerId`, terminal ID, or direct bank requests. Uses saved center credentials ahead of deployment fallbacks and passes an optional provider gateway override.
- Checks the browser callback signature and timestamp (five-minute tolerance), the local transaction reference, provider payment UUID, and amount. Queries `GET /api/v1/payments/{paymentId}` with a signed empty body and checks the response identity and amount again. Only authoritative `paid` completes the payment and dispatches `PaymentCompletedEvent`. Definite provider rejections fail the attempt; transport failures and malformed confirmation leave it pending. No automatic charge retries, separate server-to-server webhook receiver, or provider-side refunds.

### AcecrLegacyGatewayPaymentProcessor (`app/Services/Payment/AcecrLegacyGatewayPaymentProcessor.php`)
- A third, independent integration: unlike direct Mellat SOAP (which sends `payerId`), ACECR Legacy uses `POST /Mellat/ProceedPayment` with `MerchantID=Integrated:<identifier>`, the configured center routing domain as `additionaldata` (defaults to Qazvin), price in rial and a unique payment-attempt `orderId`. The hosted response supplies a `RefId`; the shop returns a POST form to the trusted Mellat payment URL without rendering provider HTML.
- Binds the forwarded callback to the attempt’s `SaleOrderId` and saved `RefId`. Completes only after `VerifyRequest` and `SettleRequest` succeed using the documented `0`/`43`/`45` results. Uses the existing payment completion event and manual refund flow; no SOAP or REST credentials.

### DigipayAuthenticator (`app/Services/Payment/Digipay/DigipayAuthenticator.php`)
- **Purpose:** Mints and caches the Digipay OAuth access token used by `DigipayClient`.
- **Caching:** `getAccessToken(): string` reads `CacheKey::DigipayAccessToken` through the `CacheStore` gateway. The stored payload is `['token' => string, 'expires_at' => int]`, where `expires_at` is the OAuth response's `expires_in` minus `payments.digipay.token_cache.buffer` (300 s), so a token is never served after the gateway stops honouring it. The registry lifetime (3300 s) is only an upper bound on how long the payload may sit in the store. `SettingsService::set()` forgets the key when `SettingKeyEnum::DIGIPAY` is written, so rotating gateway credentials mints a new token on the next call instead of reusing one built from the old credentials.

### DigipayPaymentProcessor (`app/Services/Payment/DigipayPaymentProcessor.php`)
- **Purpose:** Implements the multi-step Digipay (دیجی‌پی) REST gateway with token-based authentication, callback verification, delivery confirmation, and refund operations
- **Process:**
  - `process()`: Requests access token via `DigipayAuthenticator` (client_credentials grant with `client_id`/`client_secret`). Reserves an INITIATED transaction through `PaymentTransactionReferenceService`, then calls `DigipayClient::createTicket()` with amount, customer phone, the transaction reference as a string `providerId`, callback URL, and description. Saves the ticket and latest reference, then returns the redirect URL. Numeric strings use the same generator as Mellat. Gateway exceptions mark the transaction/payment FAILED and propagate.
  - `verify()`: Starts with a verification gatekeeper — if the payment is already `COMPLETED`, returns early; if the order has any other completed payment, throws `RuntimeException` preventing double-verification. Validates callback payload via `CallbackPayload::fromRequest()`. On `SUCCESS` result, performs settlement via `DigipayClient::verify()` with tracking code. Completes the payment and dispatches `PaymentCompletedEvent`.
- **Data Objects:** `CallbackPayload` (amount, providerId, trackingCode, result, rrn, psp, pspCode, pspName), `VerifyResponse`, `DeliverResponse`, `RefundResponse`, `RefundInquiryResponse`, `ReverseResponse`, `TicketResponse`.
- **Admin Operations** (`DigipayAdminService`): `refund(Payment $payment, int $amount)` — initiates gateway reversal; `deliver(Payment $payment)` — confirms digital goods delivery; `reverse(Payment $payment)` — voids unsettled transaction; `inquireRefund(string $trackingCode)` — checks refund status.

### RefundProcessorFactory (`app/Services/Payment/Refund/RefundProcessorFactory.php`)
- **Purpose:** Resolves the appropriate `RefundProcessorInterface` implementation by `PaymentMethodEnum`
- **Available Processors:**
  - `DigipayRefundProcessor` — processes refunds through Digipay gateway API with cumulative cap validation (prevents over-refund)
  - `ManualRefundProcessor` — records manual/offline refunds without gateway interaction (used for ACECR_GATEWAY, ACECR_LEGACY_GATEWAY, MELLAT_GATEWAY, and BANK_TRANSFER)
  - `WalletRefundProcessor` — credits refund amount back to customer wallet
- **Resolution:** Uses `PaymentMethodEnum::tryFrom()` for type-safe method matching.

### SoapClientFactory (`app/Services/Payment/SoapClientFactory.php`)
- **Purpose:** Minimal helper that instantiates `SoapClient` instances from remote or local WSDL endpoints; wrapped to simplify mocking in unit tests

### OrderStatusService (`app/Services/OrderStatusService.php`)
- **Purpose:** Centralized order and enrolment status management with provisioning trigger awareness
- **Public Methods:**
  - `handlePaymentCompletion(Order $order): void`: Reads `config('order.provisioning.trigger')` to determine auto-provisioning behavior:
   - `any_payment` (default): Immediately completes items/enrollments
   - `full_payment`: Provisions only when `balance_due <= 0`
   - `manual_approval`: Never auto-provisions — sets order to PROCESSING, requiring staff to call `ApproveOrderAction`
   - When payment completion completes items on an order already marked `COMPLETED` (the admin create-order flow), it still dispatches `OrderStatusUpdatedEvent` so provisioning attempts are created; repeated completion with no item changes does not dispatch a duplicate event.
   - `updateEnrollmentStatus(OrderItem $item): void`: Updates enrolment access based on order item status changes (completed items set enrolments to `ACTIVE`, setting `access_start_date` when first activated; refunded/cancelled items set `CANCELLED`). Uses `save()` to fire model events for `enrolled_count` synchronization.
  - `completeOrderItemAfterPayment(OrderItem $item): void`: Internal method for item-level status updates. Creates enrollment via `firstOrCreate()` if none exists (status `ACTIVE`), then calls `updateEnrollmentStatus()`. Structural Bundle lines never legitimately exist as Order Items (checkout expands them into component items); if one still reaches this seam it raises `BundleStructuralInvariantException` rather than silently skipping.
  - `updateParentOrderStatus(Order $order): void`: Determines parent order status from collective item states: all refunded → REFUNDED, all cancelled → CANCELLED, any refunded → PARTIALLY_REFUNDED, all completed → COMPLETED, default → PROCESSING. On the transition to CANCELLED it stamps `cancelled_at` and `cancelled_reason = system`.
- **Reservations:** Depends on `ProductReservationService` — consumes reservations (`consume()`) for items reaching a paid/completed state so `enrolled_count + reserved_count` stays within capacity.

### ProductReservationService (`app/Services/ProductReservationService.php`)
- **Purpose:** Manages capacity reservations on `product_delivery_options.reserved_count` for PENDING orders
- **Public Methods:**
  - `reserve(int $deliveryOptionId, int $qty): void`: Atomically increments `reserved_count` (guarded against exceeding remaining capacity)
  - `consume(int $deliveryOptionId, int $qty): void`: Decrements `reserved_count` when a payment completes (seat converts to `enrolled_count`)
  - `release(int $deliveryOptionId, int $qty): void`: Decrements `reserved_count` when an order is cancelled/abandoned
- **Lifecycle:** `reserve` on order creation (`CreateOrderAction`), `consume` on payment completion (`OrderStatusService`, `ApproveOrderAction`), `release` on cancellation/abandonment (`CancelOrderByCustomerAction`, `DeleteOrderAction`, `CancelAbandonedOrdersCommand`). Decrements never go below zero.

### CartService (`app/Services/CartService.php`)
- **Purpose:** Single façade for cart lifecycle management across authenticated and guest flows
- **Key Capabilities:**
  - `findOrCreateCart(?User $user = null, bool $lockForUpdate = false): Cart`: Resolves carts via the `CartIdentifier` contract (user or guest token) and eagerly loads delivery options/products. Supports `lockForUpdate` for transactional checkout flows.
  - `addItem(AddCartItemData $data): CartData`: Enforces the Quantity Rule against any row already holding the option, so a repeated add of a single-quantity option is refused as a duplicate (`shop.cart.errors.product_already_in_cart` on `product_delivery_option_uuid`). Validates payment type, invokes `ValidateNoDuplicatePurchasesAction` so known Customer ownership and Bundle-versus-standalone/Bundle-versus-Bundle cart overlap are rejected by underlying `(productable_type, productable_id)` identity before checkout, then inserts or sums the row and refreshes the Bundle composition snapshot.
  - `updateItem(int $cartItemId, UpdateCartItemData $data): CartData`: Applies the requested absolute quantity and payment type to the scoped row, revalidating payment type and Purchase Eligibility and refreshing the Bundle composition snapshot. The add-time duplicate guard is **add-only**: the row being changed is not passed to it, so setting a line to its current quantity succeeds. An unsupported quantity is refused with a `quantity` error (`shop.cart.errors.multiple_quantity_not_allowed`), never the duplicate message.
  - `removeItem(int $cartItemId): void`: Deletes the scoped row and returns nothing. It deliberately performs no pricing, no cart reload, and no `buildCartDataWithTotals()` call, because the DELETE endpoint answers `204`; the cart is resolved only to scope which row may be deleted.
  - `applyCoupon(ApplyCouponData $data): CartData`: Validates coupon codes via `PromotionService::findPromotionByCoupon()`, builds the order context once (`buildOrderContext()`) and checks condition gates via `promotionConditionsPass()`. It then rejects the code with a `coupon_code` error when the customer's per-customer allowance for that promotion is already used up, and also when a non-empty cart has no discountable line and every action rule of the promotion resolves to a line-markdown handler (`shop.cart.errors.coupon_nothing_discountable`). Tracks the code on the cart and recalculates totals through `OrderCalculationService`
  - `buildCartDataWithTotals(Cart $cart): CartData`: Hydrates DTOs with current pricing/discount context for API responses
- **Internal:** `resolveCart()` implements the find-or-create pattern with unique constraint race recovery for concurrent requests.
- **Special Notes:** Enforces an order velocity limit (5 orders/hour) during checkout and delegates cart persistence cleanup post-successful conversion

### Purchase Eligibility (`app/Actions/Admin/Order/ValidateNoDuplicatePurchasesAction.php`)
- Expands each Bundle PDO into its component PDO Productables and deduplicates repeated underlying `(productable_type, productable_id)` identities within that Bundle.
- Rejects overlap between separate selected offerings and Customer ownership through any alternate PDO. Component Enrollments created by Bundle checkout therefore block later standalone or overlapping Bundle purchases without treating the structural Bundle PDO as an entitlement.
- `ACTIVE` and `SUSPENDED` Enrollments block repurchase; only non-occupying states such as `CANCELLED` restore eligibility, keeping incomplete revocation conservative. A `revocation_status` of `pending`, `failed`, or `manual_action_required` blocks eligibility even when the Enrollment is already `CANCELLED`, so a financial refund alone never restores repurchase. The composition setting `products.bundles.allow_repeated_productables` does not weaken ownership or overlap checks.
- Supports guest cart-overlap checks without an ownership query. `CreateOrderAction` owns the Customer row lock before invoking this rule for authoritative transactional checkout validation.

### Enrollment Revocation (`app/Services/Provisioning/EnrollmentRevocationService.php`)
- Owns the per-Enrollment external provider revocation lifecycle, independent of provisioning health. It is triggered by every refund that completes — a single Order Item refund, a full-order refund (standalone units and Bundle units alike), or a Bundle Purchase refund. `begin()` marks the refunded Enrollment `SUSPENDED` (still occupying its seat) plus `revocation_status`, and queues one `ProvisioningAttempt` per required provider; supported providers get a `RevokeEnrollmentProviderJob`, unsupported ones become `manual_action_required`. A provider is required only when it actually granted external access (`provisioning_data.providers.<provider>.status = success`) or when its provisioning attempt is still in flight and could still grant access; a provider that failed, was waived, or was never provisioned is skipped. When no provider is required it completes immediately (`REVOKED` + `CANCELLED`).
- `succeed()`/`fail()`/`scheduleRetry()` derive the state from the immutable attempt log; `retry()` re-queues only providers that have not succeeded; `confirmManually()` records staff confirmation for providers with no revocation API. Once `REVOKED`, a provider is never re-opened, so a later component failure cannot restore access.
- The database allows one active attempt per `(enrollment, provider)` across provisioning, reconciliation, and revocation, so `begin()` waits when another attempt is already running and queues the revocation once that attempt succeeds. `MoodleProvisioningProvider` and `MoodleQuizProvisioningProvider` implement `RevocationProvider`; IMS, SpotPlayer, and Skyroom do not.

### RequestCartIdentifier (`app/Services/Cart/RequestCartIdentifier.php`)
- **Purpose:** HTTP-scoped implementation of `CartIdentifier` that decides whether to use an authenticated user ID or a persistent guest token (via `X-Guest-Token` header)
- **Responsibilities:** Exposes `userId()`, `guestToken()`, and `ensureGuestToken()` helpers used by `CartService` and middleware to keep carts consistent across sessions. Bound as a scoped binding; `userId()` and `guestToken()` check auth on each call, ensuring dynamic auth state reflection across a request lifecycle. `isGuest()` delegates directly to `auth->check()`.

### Discount Services (`app/Services/Discounts/`)

#### PromotionService (`app/Services/Discounts/PromotionService.php`)
- **Purpose:** Central promotion matching, coupon resolution, and order-context building for cart and product discounts
- **Public Methods:**
  - `findPromotionByCoupon(string $couponCode, bool $lockForUpdate = false): ?DiscountPromotion`: Resolves an active promotion from a coupon code, enforcing `is_active`, `starts_at`/`ends_at` window and the coupon's own active state. Capacity is a reservation count, not a completion counter: the promotion is returned only while its `usage_limit_total` and the code's `usage_limit` have room among `active()` reservation rows, so an exhausted code resolves to `null` and the caller rejects it explicitly. `$lockForUpdate` (transaction-only) locks the promotion row so concurrent checkouts serialize their limit checks.
  - `findAllApplicableCartPromotions(?string $appliedCouponCode = null, ?int $customerId = null): Collection`: Returns the eligible CART_CHECKOUT promotions sorted by `priority` ascending. With no code only `requires_coupon = false` promotions qualify; a matching active coupon adds its coupon-gated promotion. Promotions whose `usage_limit_total`, whose supplied code's `usage_limit`, or whose `usage_limit_per_customer` is filled by `active()` reservations are dropped from the result (eligibility, never an error). The cap count is a single grouped query and is not serialized, so concurrent checkouts may overshoot a cap by their own number (bounded overshoot, spec #150 decision a).
  - `buildOrderContext(OrderCreateData $data, bool $useFreshData = false): OrderContextData`: Normalizes order data into the shared calculation context and snapshots `OrderContextData::$effective_subtotal_all_items` — the sum of every line's `total` (product-level discounts already applied, prepayment lines at their deposit, not their course price)
  - `promotionConditionsPass(DiscountPromotion $promotion, OrderContextData $context): bool`: Evaluates all rules of a promotion against the context

#### OrderCalculationService (`app/Services/Discounts/OrderCalculationService.php`)
- **Purpose:** Comprehensive discount and pricing calculation engine integrated with ProductPriceService
- **Public Methods:**
  - `calculate(OrderCreateData $data): OrderContextData`: Builds the order context via `promotionService->buildOrderContext()`, collects all applicable CART_CHECKOUT promotions (`findAllApplicableCartPromotions($data->applied_coupon_code, $data->customer_id)`), and applies their actions in priority order — respecting `stop_processing_subsequent_rules` to prevent stacking. Passing the customer id makes per-customer-exhausted promotions drop out here, so cart preview and checkout always agree. Uses ProductPriceService for consistent pricing hierarchy.
- **Dependencies:** `PromotionService`, `ProductPriceService`, `DiscountHandlerRegistry` for action execution

#### DiscountHandlerRegistry (`app/Services/Discounts/DiscountHandlerRegistry.php`)
- **Purpose:** Registry that auto-discovers discount condition/action handlers by contract
- **Mechanism:** Scans registered handlers grouped by interface — `DiscountConditionContract` (cart conditions), `DiscountActionContract` (cart actions), `ProductDiscountConditionContract` (product conditions), `ProductDiscountActionContract` (product actions). Resolves handlers by rule `key` from each group; results are cached forever through the `CacheStore` gateway under `CacheKey::DiscountHandlers`. `discounts:clear-cache` retargets the same gateway key so the next use re-discovers handlers.
- **Consumers:** `OrderCalculationService`, `ProductDiscountIndexer`, `DiscountMetadataService`

#### DiscountMetadataService (`app/Services/Discounts/DiscountMetadataService.php`)
- **Purpose:** Exposes discount rule metadata and configuration schema for the admin discount-builder UI
- **Public Methods:**
  - `getMetadata(): array` / `getConditions()` / `getActions()` / `getOperators()` / `getTypes()`: Catalog endpoints (back `DiscountInfoController`)
  - `extractConfigSchema(string $configClass, string $key, array $visited = []): array`: Introspects a config Data class into a schema tree
  - `getConfigurationClass(string $handlerClass): ?string` / `getParameterType(...)`: Resolve config class and parameter types for a handler
- **i18n:** Label/description strings resolve through the `discount.php` language file (en/fa) via an auto-resolver, so handler labels localize without code changes.

#### ProductDiscountIndexer (`app/Services/Discounts/ProductDiscountIndexer.php`)
- **Purpose:** Indexes product discount prices for efficient price projection
- **Public Methods:**
  - `reIndexComplete(): void`: Truncates `product_delivery_option_discount_prices` and rebuilds it from the active product-specific promotions; bumps `CacheTag::Catalog`, `CacheTag::Search` and `CacheTag::Discounts` through the `CacheStore` gateway after commit, including when there is nothing to rebuild.
  - `reIndexPromotion(DiscountPromotion $promotion): void`: Rebuilds the indices for one promotion and re-lays the active promotions. The dispatched `ProductCacheInvalidated` events drive the pricing job's catalog/search invalidation.
  - `reIndexProductsByDeliveryOptionIds(Collection $deliveryOptionIds): void`: Rebuilds the given delivery options against the active promotions.
  - `getActivePromotions(): Collection`: Returns promotions whose `starts_at`/`ends_at` window is active.

#### ProductDiscountPriceCalculator (`app/Services/Discounts/ProductDiscountPriceCalculator.php`)
- **Purpose:** Calculates discounted prices for individual products
- **Public Methods:**
  - `calculateDiscountedPrice(Product $product, User $user = null): float`: Calculates final price after discounts
  - `getApplicableDiscounts(Product $product): Collection`: Returns all applicable discounts for product

#### Cart Action Handlers (`app/Services/Discounts/Cart/Actions/`)
- `ApplyFixedAmountOffAction`, `ApplyPercentageDiscountToItemsAction`, `ApplyTieredPercentageOffAction`, `GiftProductAction` — mutate cart totals per rule config.
- `AddGiftCreditAction`, `AddWalletCreditAction` — do **not** mutate totals and no longer write to the wallet; each appends a `RewardIntentData` entry to `OrderContextData::$reward_intents` (see Discounts Evaluation & Counters). Wallet ownership is not checked here: it is an execution concern of `GrantOrderRewardsAction`.
- Central markdown invariant: every line-markdown handler (`LineMarkdownActionContract`, `app/Contracts/Discounts/Cart/LineMarkdownActionContract.php` — `ApplyFixedAmountOffAction`, `ApplyPercentageDiscountToItemsAction`, `ApplyTieredPercentageOffAction`) iterates `OrderContextData::discountableItems()` and applies its amount through `CalculatedOrderItemData::applyDiscount()`, which itself refuses bundle and prepayment lines. A non-markdown action (wallet/gift credit, gift product) must **not** implement `LineMarkdownActionContract`.
- `ApplyFixedAmountOffAction` removes exactly `min(configured amount, discountableTotal())`, split by integer largest-remainder apportionment over the discountable lines' current totals (ties broken by cart order), so the per-line parts always sum to the target and no line goes below zero.
- `ApplyTieredPercentageOffAction` is configuration-free (`ApplyTieredPercentageOffData` is an empty Data class) and consumes the selection published by `CartValueTierCondition`; a missing or non-positive selection produces **no** markdown.

#### Reward Settlement Actions (`app/Actions/Admin/Discounts/`)
- **SettleCompletedOrderAction** (`app/Actions/Admin/Discounts/SettleCompletedOrderAction.php`)
  - `handle(Order $order): void`: The single entry point for "this order became COMPLETED". Calls `IncrementDiscountUsageCountsAction` (usage counters, guarded by `orders.discount_usage_incremented_at`) and then `GrantOrderRewardsAction`. Called by `OrderStatusService` on the completed transition, by admin `UpdateOrderAction` on a flip to completed, and by admin `CreateOrderAction` when the order is created already completed.
- **GrantOrderRewardsAction** (`app/Actions/Admin/Discounts/GrantOrderRewardsAction.php`)
  - `handle(Order $order): void`: Executes the reward intents stored in `orders.reward_intents_json`. Locks the order row in a transaction and writes one wallet ledger row per intent through `RecordWalletTransactionAction` with a deterministic `idempotency_key` (`order-reward:{order}:{promotion}:{type}:{index}`), so repeated settlement never pays twice and distinct rewards from one promotion are all paid. Gift `expires_at` is computed at grant time from the intent's `expires_days`. A per-intent failure (typically a missing wallet) is logged and skipped so a paid order still completes. Orders with no intents are a no-op.

#### Cart Condition Handlers (`app/Services/Discounts/Cart/Conditions/`)
- `CartItemCountOverCondition`, `CartValueCondition`, `CartValueTierCondition`, `FirstOrderOnlyCondition`, `ProductCategoryCondition`, `SpecificProductsInCartCondition`, `UserNeverPurchasedCategoryCondition` — gate cart-level rule eligibility.
- `CartValueTierCondition` (`cart_value_tier`) owns the `tiers` ladder. It measures `discountableTotal()`, selects the single highest satisfied tier (no tier reached ⇒ the promotion is ineligible) and publishes the matched `App\Services\Discounts\Configs\TierData` (`min_amount`, `percentage`) on `OrderContextData::$condition_selections` under its own handler key. Conditions may publish selections but still never write prices.

#### Product Action Handlers (`app/Services/Discounts/Product/Actions/`)
- `ApplyFixedDiscountToProductAction`, `ApplyFixedPriceProductAction`, `ApplyPercentageDiscountToProductAction`, `ApplyTieredPercentageOffProductAction` — adjust product pricing.

#### Product Condition Handlers (`app/Services/Discounts/Product/Conditions/`)
- `DeliveryMethodIsCondition`, `LowCapacityRemainingCondition`, `PriceBetweenCondition`, `ProductCategoryCondition`, `RegistrationClosingSoonCondition`, `VendorIsCondition` — gate product-level rule eligibility.

#### Config Data Classes (`app/Services/Discounts/Configs/`)
- Per-handler configuration DTOs (`CartValueConditionConfigData`, `CartValueTierConditionConfigData`, `DeliveryMethodIsData`, `GiftProductData`, `ProductCategoryConditionConfigData`, `SpecificProductsInCartData`, `TierData`, `UserNeverPurchasedCategoryData`, etc.) define the typed `rules[].config` payload validated against each handler's schema.
- `CartValueConditionConfigData` uses `measure_whole_commitment` (renamed from the former prepayment-inclusion flag) — a measurement-only choice that never changes what gets discounted. The key is optional and defaults to `false` (the narrower full-payment measurement, the meaning the old `include_prepayments = false` had), so a stored configuration that predates the rename or a client that omits it still instantiates instead of throwing `CannotCreateData` on the pricing path; the admin metadata reports it as not required. Its `operator` accepts both the stored symbol (`>=`) and the snake_case name the admin metadata endpoint publishes (`greater_than_or_equal`), through `MathOperatorEnum::fromAlias()`; `MathOperatorEnum::acceptedValues()` is the one list the config validation and the `MathOperatorCast` both use, because `rules[].configuration` is persisted verbatim while `DiscountMetadataService::getOperators()` emits the names. `CartValueTierConditionConfigData` carries `tiers` of `TierData` (`min_amount`, `percentage`). `ApplyTieredPercentageOffData` is now config-free (empty rules).

### ProductPriceService (`app/Services/ProductPriceService.php`)
- **Purpose:** Centralized product pricing logic with hierarchy support and caching
- **Public Methods:**
  - `getPriceDataForProduct(Product $product, ?int $selectedDeliveryOptionId = null): ProductPriceData`: Returns comprehensive pricing data following pricing hierarchy (product-specific discounts > featured prices > standard prices)
  - `getMinCurrentPrice(Product $product, ?int $selectedDeliveryOptionId = null): int`: Gets minimum effective price for product
  - `getPriceDataForOption(ProductDeliveryOption $option): ProductDeliveryOptionPriceData`: Gets pricing data for specific delivery option
  - `getPriceDataForProducts(Collection $products): Collection`: Efficiently processes multiple products
  - `hasActiveDiscount(Product $product, ?int $selectedDeliveryOptionId = null): bool`: Checks if product has active discounts
  - `getPriceRangeForProduct(Product $product): array`: Returns min/max price range
  - `getHighestDiscountPercentage(Product $product, ?int $selectedDeliveryOptionId = null): float`: Calculates maximum discount percentage
- **Dependencies:** `RequestDataCacheService` for performance optimization

### GatewayService (`app/Services/Payment/GatewayService.php`)
- **Purpose:** Centralized gateway settings resolution with config fallback for shop-facing and admin-facing endpoints, scoped to a payment purpose
- **Public Methods:**
  - `getShopActiveGateways(PaymentPurposeEnum $purpose = PaymentPurposeEnum::ORDER): array`: Returns array of active gateway method values (e.g., `['mellat', 'wallet', 'bank_transfer']`) for checkout validation.
  - `getShopActiveGatewaysDetails(PaymentPurposeEnum $purpose = PaymentPurposeEnum::ORDER): array`: Returns array of `GatewayData` DTOs for shop gateway listing.
- **Eligibility:** Both methods share one private `isEligible(array $gatewayData, PaymentPurposeEnum $purpose): bool`. `enabled` is the master switch for every purpose; each purpose then requires its own context flag — `shop_enabled` for `ORDER`, `wallet_topup_enabled` for `WALLET_TOPUP`. The two flags are independent, so a gateway can fund a wallet while being hidden from checkout (and vice versa). The default purpose is `ORDER`, keeping the checkout call sites (`CheckoutData::rules()`) unchanged.
- **Mechanism:** Resolves each `PaymentMethodEnum` with a `settingKey()` against `SettingsService`, falling back to `PaymentMethodEnum::defaultConfig()` (reads from `config/payments.php`) when no stored settings exist. `config/payments.php` therefore carries the wallet top-up default: `mellat`/`digipay` true, `wallet`/`bank_transfer` false. The E2E simulator gateway is offered for every purpose when available.
- **Purpose routing:** `GatewayListController` accepts `?purpose=order|wallet_topup`; `WalletTopupRequestData::eligiblePaymentMethods()` uses the `WALLET_TOPUP` list to build its validation rule, so the gateway setting — not a hard-coded list — decides which methods the top-up endpoint accepts.

### SettingSecretRedactor (`app/Services/SettingSecretRedactor.php`)
- **Purpose:** Redacts secret field values from setting arrays before API responses and audit logging. The field list is built once per process from `SettingKeyEnum::readableSecretFields()` — canonical dot paths plus legacy flat aliases — so a key cannot be registered without also being redacted.
- **Methods:**
  - `redact(string $settingKey, mixed $value): mixed`: Replaces registered secret values with `***REDACTED***`, including dot-path secrets such as `config.password`; a path that is absent is not created.
  - `hasSecrets(string $settingKey): bool`: Whether a setting key has any registered secret fields
- **Registered secret fields:** IMS (`api_key`), Moodle (`token`, `auth_userkey_token`), SpotPlayer (`api_key`), Skyroom (`api_key`, `secret`), Niliroom (`api_token`), SMS IPPanel (`api_key`), Mellat (`config.password`, legacy `password`), Digipay (`config.client_secret`, `config.password`, legacy `client_secret`, `password`), ACECR REST (`config.api_key`, `config.api_secret`, `config.webhook_secret`).
- **Usage:** Applied in `SettingData::fromModel()` (the general admin settings read path), in `BuildPaymentGatewaySettingAction` (gateway list/show/update), in the SMS and provisioning build actions, in `SettingsService::auditIntegrationWrite()`, and during `set()` for placeholder detection. Runtime consumers that need the real credential call `SettingsService::get()` directly and must never let the value reach a response.

### Integration Services (`app/Services/Integrations/`)

#### AbstractIntegrationService (`app/Services/Integrations/AbstractIntegrationService.php`)
- **Purpose:** Abstract base class providing shared configuration resolution, HTTP error handling, and lifecycle guards for all integration services
- **Abstract Methods:**
  - `getSettingKey(): SettingKeyEnum` — which settings key holds credentials
  - `getConfigFallbackPath(): string` — config fallback path
  - `validateConfig(): bool` — validates mandatory config fields
- **Concrete Methods:**
  - `isEnabled(): bool` — checks `config['enabled']`
  - `assertConfigured(): void` — throws `UnrecoverableProvisioningException` if config invalid
  - `isReady(): bool` — combines `isEnabled()` + `validateConfig()`
  - `resolveConfig(): void` — resolves the stored settings row for `getSettingKey()`, falling back to the `getConfigFallbackPath()` config array when no row exists
  - `handleHttpErrors(Response $response, string $endpoint): void` — standardized error handler for JSON REST integrations (throws `RecoverableProvisioningException` for 5xx, `UnrecoverableProvisioningException` for 4xx)
- **Subclasses:** ImsService, MoodleService, SpotPlayerService, SkyroomService, NiliroomService all extend this base

#### SkyroomClientContract (`app/Contracts/Integrations/SkyroomClientContract.php`)
- **Purpose:** Narrow boundary shared by the real Skyroom API client and the deterministic E2E simulated client.
- **Consumers:** Skyroom provisioning and Jedu-side join URL generation depend on this contract.

#### SkyroomService (`app/Services/Integrations/SkyroomService.php`)
- **Purpose:** Skyroom video conferencing API client for meeting management and user provisioning
- **Methods:**
  - `createLoginUrl(string $userId, string $username): string`: Generates SSO login URL for Skyroom platform
  - `findOrCreateUser(User $user): array`: Finds the stable `user-{local id}` username or creates that account; import calls no room operation
  - `addUserToRoom(int $roomId, int $skyroomUserId, string $role = 'normal'): void`: Enrolls user in a Skyroom room with specified role

#### ImsService (`app/Services/Integrations/ImsService.php`)
- **Purpose:** Real IMS (Internal Management System) REST API client implementing `ImsClientContract` for student & enrollment CRUD operations and teacher dashboard data
- **Methods:**
  - `setConfig(array $config): void`: Injects runtime configuration (credentials, endpoint)
  - `storeStudent(array $payload): array`: Creates or matches the student via POST `/api/v2/student` (Bearer auth). Copies `civil_id` to `national_code` when absent and drops `null` optionals before sending, so IMS's enum normaliser never receives an explicit null; `gender` is already the IMS integer (1 male / 2 female).
  - `storeEnrollment(User $user, array $payload): array`: Creates the enrollment via POST `/api/v2/enrollment/`; maps the response's `data.enrolment_id` (British spelling) to `data.enrollment_id`.
  - `getEnrollmentGradeReport(int $enrollmentId, string $civilId, CivilIdTypeEnum $civilIdType): array`: Reads one student's configured course-grade report from GET `/api/v2/enrollment/{id}/grade` using required civil identity query parameters; the report exposes only configured grade fields and no student/enrollment identifiers.
  - `getTeacherCourses(array $payload): array`: Lists courses taught by a teacher (drives teacher dashboard)
  - `getAttendance(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdType, array $queryParams): array`: Reads attendance sessions/records for a course
  - `storeAttendance(...)`, `updateAttendance(...)`, `destroyAttendance(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdType, array $payload): void`: Creates/updates/deletes attendance records
  - `getGrades(...)`, `storeGrade(...)`, `storeBulkGrades(...)`: Course grade read/write operations
- **Security:** PII redaction in logs (email, phone via `sanitizeBody()`); credentials resolved via `SettingsService`

#### ImsClientContract (`app/Contracts/Integrations/ImsClientContract.php`)
- **Purpose:** Shared boundary for IMS provisioning, teacher dashboard operations, and the student-scoped grade-report read. The real client is used in normal environments; `FakeImsService` implements the same contract in E2E with stable, credential-free identifiers and no outbound requests.

#### MoodleClientContract (`app/Contracts/Integrations/MoodleClientContract.php`)
- **Purpose:** Narrow client boundary shared by the real Moodle Web Services client and the deterministic E2E simulated client. Provisioning, read-side consumers, SSO, quizzes, progress sync, and access reconciliation depend on this contract.
- `canAccessQuiz(moodleUserId, courseModuleId, asTeacher)` checks current Moodle enrollment, student visibility or teacher course capability, and the specific quiz before issuing quiz SSO. It never trusts the cached Shop quiz list.

#### GenerateMoodleSsoUrlAction and GenerateQuizMoodleSsoUrlAction (`app/Actions/Shop/`)
- `GenerateMoodleSsoUrlAction` shares login URL generation across the student and teacher course and quiz controllers. `GenerateQuizMoodleSsoUrlAction` resolves the Shop account's Moodle identity, verifies current role-specific quiz access, and derives `/mod/quiz/view.php?id={courseModuleId}`. The course controllers derive `/course/view.php?id={moodle_course_id}` from their authorized Shop records.

#### MoodleService (`app/Services/Integrations/MoodleService.php`)
- **Purpose:** Real Moodle Web Services API client implementing `MoodleClientContract` for user management, enrollment, grades, and SSO
- **Configuration:** Resolved in the constructor through `AbstractIntegrationService` (stored `moodle` setting first, `config('services.moodle')` as fallback). Two independent credentials are mandatory: the service token (`token`) for administrative calls and the login token (`auth_userkey_token`), which may only call `auth_userkey_request_login_url`. `validateConfig()` requires `base_url`, `token` and `auth_userkey_token`, so a Moodle provider without the login token reports itself as unconfigured.
- **Methods:**
  - `findOrCreateUser(User $user): array`: Finds or creates Moodle user → returns `[moodleUserId, moodleUsername]`
  - `isCourseCompleted(int $moodleCourseId, int $moodleUserId): bool`: Checks course completion status
  - `getActivityCompletionStatus(int $moodleCourseId, int $moodleUserId): array`: Returns per-activity completion states
  - `getGrades(int $moodleCourseId, int $moodleUserId): array`: Returns course grade + activity-level grades
  - `getCourse(int $moodleCourseId): LmsMoodleBlockData`: Fetches course content structure
  - `enrollUser(int $moodleUserId, int $moodleCourseId, ?int $startTime, ?int $endTime, int $roleId = 5): void`: Manual enrollment
  - `createUserKey(string $username, ?string $token = null): string`: Generates SSO login URL key; `auth_userkey_request_login_url` always carries the login token, never the service token
  - `generateSsoUrl(username, wantsUrl)`: Appends an encoded `wantsurl` to the returned login URL; relative Moodle paths are expanded using configured `base_url`, so the URL itself redirects to the destination after login.

#### FakeMoodleService (`app/Services/Fakes/FakeMoodleService.php`)
- **Purpose:** Deterministic, credential-free Moodle client used only when `APP_ENV=e2e`; returns stable user/course/login references and implements the same `MoodleClientContract` without outbound requests.

#### SpotPlayerService (`app/Services/Integrations/SpotPlayerService.php`)
- **Purpose:** Real SpotPlayer video platform client implementing `SpotPlayerClientContract` for license provisioning
- **Provider protocol:** `POST` to the configured `endpoint` (default `https://panel.spotplayer.ir/license/edit/`) with headers `$API: <api_key>` and `$LEVEL: -1`. Body `{test, course: [spotId], name, watermark: {texts: [{text: <customer phone>}]}}`; `test` is the `sandbox` setting — SpotPlayer has no separate sandbox host, a test licence is requested with `test: true`. The API answers `{_id, key, url}` with a licence-relative `url`.
- **Methods:**
  - `issueLicense(string $spotId, User $user): array`: Issues license → returns `{license_key, player_url, raw}`; `license_key` = response `key`, `player_url` = `https://dl.spotplayer.ir` + response `url`.
- **Error taxonomy:** SpotPlayer reports business failures with an `ex` envelope (`{ex: {msg, status}}`) even on a 5xx; the service surfaces `ex.msg` as an `UnrecoverableProvisioningException` because replaying the same request cannot succeed. A non-2xx without an `ex` envelope falls back to `handleHttpErrors()` (4xx unrecoverable, 5xx recoverable). A non-JSON body, or one missing `key`/`url`, is `invalid_response`.

#### SpotPlayerClientContract (`app/Contracts/Integrations/SpotPlayerClientContract.php`)
- **Purpose:** Shared boundary for SpotPlayer provisioning and readiness checks. The real client is used in normal environments; `FakeSpotPlayerService` implements the same contract in E2E with stable, credential-free license references and no outbound requests.

#### NiliroomService (`app/Services/Integrations/NiliroomService.php`)
- `ensureUser(User): string` upserts only the stable provider identity at `PUT /api/v1/users/eshop/user-{id}` and returns its opaque ID; no enrollment or grant. Existing teacher/student flows reuse it. `NiliroomClientContract` and its deterministic fake expose the same standalone operation.
- **Purpose:** Niliroom panel adapter implementing `NiliroomClientContract`, binding `NiliroomClientContract` in `AppServiceProvider`. It owns the teacher login-grant and student meeting-join flows and never creates rooms — the room is a staff-created public ID the caller supplies. The panel owns the room's meeting lifecycle, so the platform stores no meeting reference of its own.
- **Configuration:** Stored `niliroom` setting (`SettingKeyEnum::NILIROOM`) with `config('provisioning.providers.niliroom')` fallback; reads `enabled`, `base_url` and `api_token` (env `NILIROOM_ENABLED` / `NILIROOM_BASE_URL` / `NILIROOM_API_TOKEN`). `validateConfig()` needs both `base_url` and `api_token`, which is what the admin provider area's schema-derived `configured`/`ready` state mirrors.
- **Methods:**
  - `issueTeacherLoginGrant(User $user, string $roomId): array{url: string, expires_at: CarbonInterface}`: sync user, enroll as teacher, issue the login grant. `assertConfigured()` runs first, so an unconfigured panel fails before any request.
  - `issueStudentMeetingJoinGrant(User $user, string $roomId): string`: sync user, enroll as student, resolve the room's meeting, then issue the meeting join grant and return its `join_url`. The platform holds no meeting ID: `startOrGetRoomMeeting()` asks the panel for the room's running meeting (the panel starts one when nobody has yet), so all meeting lifecycle logic stays panel-side (ADR 0013) and a student who joins before anyone opened the room still gets a working URL. A meeting join grant carries no lifetime, so there is no expiry.
- **Provider protocol (Niliroom public API v1):** Bearer auth via `withToken()`, `application/json`, base URL = host and `/api/v1` as the path prefix (the IMS convention). Every call is a mutation and carries a freshly generated `Idempotency-Key`; a reused key would be replayed by the provider with its stored response body, which is exactly how a participant would be handed a grant they already redeemed.
  1. `PUT /api/v1/users/eshop/user-{shopUserId}` with `{name, phone}` — one identity per shop user, `provider=eshop`, `subject=user-{id}`; returns the opaque identity public ID that the next calls address. A `data.id` of `null` (the provider's "no identity" case) is unrecoverable.
  2. `PUT /api/v1/rooms/{room}/enrollments/{identity}` with `{role: teacher}` or `{role: student}` — upsert, so an unenrolled participant works on first login. One identity holds either role per room, and the panel derives the meeting role from that enrollment.
  3. Teacher flow: `POST /api/v1/login-grants` with `{user_id, room_id}` — returns `{url, expires_at}`; the single-use redemption URL and its expiry are what the teacher join endpoint hands back (as `type: niliroom`).
  4. Student flow: `POST /api/v1/rooms/{room}/meetings/start` — returns the room's running meeting or starts one, and its `data.id` is the meeting public ID; then `POST /api/v1/meetings/{meeting}/join-grants` with `{user_id}` — addressed to the enrolled identity rather than the `guest` alternative, because a guest grant would mint a throwaway participant outside the room roster; returns `{meeting_id, join_url, guest_id?}`, and the missing `join_url` case is unrecoverable.
- **Error taxonomy:** `handleHttpErrors()` classifies provider responses — every `4xx` (401/403 and the 404/409/422 the provider's own spec declares) is `UnrecoverableProvisioningException`, `5xx` is `RecoverableProvisioningException` — while `ConnectionException` is caught in the shared `send()` wrapper and rethrown as recoverable. A response missing the identity ID, the meeting identity, or the grant URL/expiry is unrecoverable (`messages.integration.niliroom.*`).
- **Tests:** `tests/Integration/Services/Integrations/NiliroomServiceTest.php` fakes the endpoints and asserts both call sequences with payloads and idempotency headers, the returned grant/join URL, fresh keys per call, and the taxonomy.

#### NiliroomClientContract (`app/Contracts/Integrations/NiliroomClientContract.php`)
- **Purpose:** Narrow boundary for the Niliroom panel adapter so the teacher session-login flow depends on an interface rather than the HTTP client; it also carries the `isEnabled()`/`assertConfigured()`/`isReady()` readiness trio every integration contract exposes.

### Provisioning Jobs (`app/Jobs/Provisioning/`)

#### ProvisionEnrollmentProviderJob (`app/Jobs/Provisioning/ProvisionEnrollmentProviderJob.php`)
- **Purpose:** Generic canonical provisioning worker. Starts a `ProvisioningAttempt`, resolves the provider adapter via `ProvisioningProviderRegistry`, runs `provision()` (or `reconcileAccess()` for attempts tagged `kind = access_reconciliation`), then records success, schedules a retry, or fails the attempt. On success it drops the customer's cached quiz list through `ForgetStudentQuizCacheAction`. Tries: 3, backoff: [60, 180, 600]s, unique per attempt. Failure writes the exception message to `failure_message` and the upstream context to `failure_metadata` through `ProvisioningErrorContext::redactSecrets()`, a **deny-list**: every key is stored except secret-bearing ones (`license_key`, `player_url`, `wstoken`, `token`, `api_token`, `api_key`, `password`, `secret`, bare `key`, plus any key name containing `token`, `secret`, `password`, `passwd`, `credential`, `authorization`, `api_key`, `apikey`, `api-key`, `license` or `licence`), which become `[REDACTED]`. An unrecognised key is **kept**, so a provider field added later is visible rather than silently discarded — the earlier key allow-list is what once reduced every failure to a placeholder. Learner PII is deliberately kept in `failure_metadata`: it is already plaintext on `users` and shown to the same administrators on the enrollment page, and the PII rules would also redact unrelated 10-digit identifiers. `validation_errors` is flattened to `field => message` (array values joined) so diagnostics can render one line per field; that flattener is not PII-scrubbed either. `sanitize()` — used only for the `provisioning` log channel and the `app.debug` payload — layers PII scrubbing on top of the same secret redaction. The diagnostics service re-runs `redactSecrets()` on read for rows predating the write-time guarantee.

#### RevokeEnrollmentProviderJob (`app/Jobs/Provisioning/RevokeEnrollmentProviderJob.php`)
- **Purpose:** Asynchronous per-Enrollment external access revocation. Starts a revocation `ProvisioningAttempt`, resolves the adapter, and calls `RevocationProvider::revoke()` when supported. Adapters without a revocation API become explicit `manual_action_required` work. Records its outcome through `EnrollmentRevocationService` rather than `ProvisioningAttemptService`, and drops the customer's cached quiz list through `ForgetStudentQuizCacheAction` on success. Tries: 3, backoff: [60, 180, 600]s, unique per attempt (`revocation:<id>`).

#### SyncMoodleProgressJob (`app/Jobs/Provisioning/SyncMoodleProgressJob.php`)- **Purpose:** Syncs Moodle course completion, activity statuses, and grades into enrollment `provisioning_data.providers.<key>.sync` for both `moodle` and `moodle_quiz`. Grades are retained regardless of survey completion; student-facing detail, list, and live quiz reads apply survey redaction. Triggered on enrollment detail view (rate-limited to 5-min throttle per enrollment). This is a background sync task, not a provisioning task. It is also where a Moodle-side quiz submission becomes visible, so it drops the customer's cached quiz list through `ForgetStudentQuizCacheAction`.

#### Provisioning Provider Adapters (`app/Services/Provisioning/Providers/`)
- **MoodleProvisioningProvider:** Finds/creates the Moodle user, validates the course, and enrolls them; returns safe canonical references (`moodle_user_id`, `moodle_user_name`, `moodle_course_id`, `course_url`, `login_path`, `provisioned_at`). Supports access reconciliation (re-enroll on `active`, un-enroll on `suspended`/`expired`/`cancelled`) and implements `RevocationProvider`; reconciliation and revocation share one `unenroll()` primitive.
- **ImsProvisioningProvider:** Creates/updates the IMS student and stores the enrollment with payment details; ambiguous outcomes require manual verification. Does not support access reconciliation. The student payload sends the profile with `update_student=false` and the IMS integer `gender` (1 male / 2 female), and omits the customer UUID — IMS matches students by phone/civil_id and has no external-user-id column. For a Bundle component OrderItem (`bundle_purchase_id` set) the payload uses the immutable per-item snapshot: `payment.amount` = allocation, `payment.discount_amount` = PDO base price − allocation, `discount_type` = `manual` (zero allocations send 0 paid + full base as manual discount), `payment.discount_code` is always null, and the note carries the Bundle name/SKU line plus the JeduShop order number.
- **SpotPlayerProvisioningProvider:** Issues a SpotPlayer licence from the canonical delivery-option plan and returns safe licence references; uncertain issuance outcomes require manual verification.
- **MoodleQuizProvisioningProvider:** Finds/creates the Moodle user and enrolls them in the canonical quiz course without a date window.
- **SkyroomProvisioningProvider:** Consumes only the canonical plan and the staff-created room reference; it never creates provider rooms. Missing or invalid references become manual-action-required attempt failures.

### Provisioning Orchestration

#### OrderStatusUpdateListener (`app/Listeners/OrderStatusUpdateListener.php`)
- **Purpose:** Dispatches provisioning after Order completion through the canonical entry point
- **Trigger:** Listens on `OrderStatusUpdatedEvent` (queued)
- **Logic:** For each order item with completed status, resolves the canonical plan, then for each planned provider calls `ProvisioningAttemptService::queue()` and dispatches `ProvisionEnrollmentProviderJob`:
  - `ims_course_code` in details → IMS adapter
  - `LMS_MOODLE` delivery → Moodle adapter
  - `VIDEO_PLATFORM_SPOTPLAYER` delivery → SpotPlayer adapter
  - applicable `moodle_quiz_course_id` → Moodle Quiz adapter
  - `LIVE_SESSION_SKYROOM` delivery → Skyroom adapter (join URL generated lazily via `GetJoinUrlAction` at request time)
  - `LIVE_SESSION_NILIROOM` delivery → no adapter: Niliroom plans no provider (ADR 0013), so the seminar is active without provisioning
  - No planned providers → `activateIfNoProvisioningRequired()` (keeps `provisioning_status` healthy)
- The legacy per-provider jobs (ProvisionMoodleEnrollmentJob, ProvisionImsEnrollmentJob, ProvisionSpotPlayerEnrollmentJob, ProvisionBbbEnrollmentJob, ProvisionSkyroomEnrollmentJob, ProvisionMoodleQuizJob), `AbstractProvisioningJob`, and the `HandlesProvisioningStatus` trait are removed — provisioning runs exclusively through the canonical job and adapters.

#### UpdateStatusesAfterPaymentListener (`app/Listeners/UpdateStatusesAfterPaymentListener.php`)
- **Purpose:** Routes payment completion events based on payment purpose:
  - `WALLET_TOPUP`: Calls `TopupWalletAction::handle()` to credit the customer's wallet.
  - `ORDER`: Calls `OrderStatusService::handlePaymentCompletion()` to complete order/enrollment lifecycle.

### RequestDataCacheService (`app/Services/RequestDataCacheService.php`)
- **Purpose:** Request-scoped caching service to prevent duplicate database queries and calculations
- **Public Methods:**
  - `hasProduct(int $id): bool`: Checks if product is cached
  - `getProduct(int $id): ?Product`: Retrieves cached product
  - `storeProducts(Collection $products): void`: Stores multiple products in cache
  - `hasPriceData(int $productId): bool`: Checks if price data is cached
  - `getPriceDataForProduct(int $productId): ?ProductPriceData`: Retrieves cached price data
  - `storeProductPriceData(int $productId, ProductPriceData $priceData): void`: Caches price calculations
- **Pattern:** Singleton service registered in AppServiceProvider for request lifecycle management

---

### Exception Hierarchy
- `ExternalProvisioningException` — abstract base; subclasses: `RecoverableProvisioningException` (transient 5xx errors), `UnrecoverableProvisioningException` (permanent 4xx/config errors).
- `Gateway\BankException` — abstract base for gateway-specific bank exceptions; subclasses include `MellatException`.
- `Gateway\DigipayException` — Digipay gateway exception in `App\Exceptions\Gateway` namespace.
- `Payment\DuplicatePaymentException` — thrown when attempting to create a duplicate payment.
- `Payment\InvalidPaymentPurposeException` — thrown when payment purpose does not match expected context.
- `Payment\OrderFullyPaidException` — thrown when calculating next payment for an already fully paid order.
- `Payment\PaymentException` — base payment domain exception implementing `PaymentExceptionContract`.
- `Payment\PaymentTransactionNotFoundException` — thrown when a payment transaction is not found.
- `Wallet\WalletException` — abstract base for wallet domain exceptions.
- `Wallet\WalletNotActive` — thrown when attempting to use an inactive wallet.
- `Wallet\WalletNotFoundException` — thrown when wallet does not exist for a user.
- `Wallet\WalletUserNotFoundException` — thrown when user not found for wallet operations.
- `Wallet\WalletInsufficientBalanceException` — thrown when wallet balance is insufficient; includes `availableBalance`, `requiredBalance`, `shortfall`, `sourceType`, `sourceId`.
- `ResourceNotProvisionedException` — thrown when a requested provisioning resource is unavailable.
- Order cancellation throws `ValidationException`.
- Wallet/user creation errors use domain-specific wallet exceptions.

### PermissionEnum
- `PermissionEnum` is generated from resource/action definitions in `config/permission-generator.php`; manual enum additions are overwritten on regeneration. Run `vendor/bin/sail artisan permissions:generate-enum --force` after updating the config, then `vendor/bin/sail artisan permissions:sync --guard=staff` to synchronize staff permissions. The `import` resource declares `approve`, `results`, `preview` and `template`; the `user` resource declares `export`, preserving the five import/export permissions through generation and deployment synchronization.
- `ENROLLMENT_RETRY_PROVISION` permission gates retry provisioning authorization.
- `GetStaffAccessAction` (`app/Actions/Admin/Staff/GetStaffAccessAction.php`) builds the client access payload for both staff login responses and `/api/v1/admin/profile`: `is_admin`, `roles`, and effective `permissions`. A staff member with `is_admin = true` bypasses every `Gate::before()` check in `AuthServiceProvider`, so its effective list is every `staff`-guard permission (sorted); a regular staff gets the sorted union of direct and role permissions via `getAllPermissions()`. The admin panel uses this payload for navigation and button visibility instead of calling the Gate, which is why a super admin created by `staff:create-first-admin` (no roles) must still receive the full list. The all-permissions lookup is intentionally uncached: it runs on login/profile reads, not per request, and commit 3ebb2899 measured the ~172-row scan at ~43 µs, cheaper than a Redis round trip and without a cache-invalidation surface.

## Behavior Clarifications

### Gateway Verification Gatekeeper
- Verification starts with a gatekeeper in each processor: if `Payment.status` is already `COMPLETED`, returns early. If the order has any other completed payment, throws `RuntimeException` preventing double-verification.
- Only `PENDING` payments transition to `COMPLETED`.
- A `PENDING` payment whose order is already `cancelled` is rejected before the processor runs; it is then closed by `FailPendingOrderPaymentsAction` on the actor cancellation paths (or by `payments:expire-pending` for derived/system paths), and the order is never flipped back from cancelled.

### Capacity & Concurrency at Checkout
- Capacity is enforced at checkout time; cart additions do not reserve capacity.
- In last-spot race scenarios, the first successful checkout wins; subsequent checkouts receive validation errors on `items.0`.

### Duplicate Ownership Across Options
- Ownership is defined by `(productable_type, productable_id)` and prevents repurchase of the same underlying productable via different delivery options.

### Discounts Evaluation & Counters
- Promotions/coupons are evaluated at checkout time; expired promotions at checkout are ignored even if applied earlier.
- `requires_coupon` separates the two cart-promotion modes: it is `true` only for cart-checkout promotions that carry coupons, so those activate solely when a matching code is present in `carts.applied_coupon_code`; automatic cart promotions (`requires_coupon = false`) apply by conditions alone. Clearing the code via `CartService::removeCoupon()` therefore drops the coupon discount, while an automatic promotion keeps applying with no coupon set.
- `DiscountPromotion.total_usage_count` and `DiscountCoupon.usage_count` increment only on successful checkout, and are never decremented. They are the completion/reporting metric; the caps below are decided by reservations.
- **The total caps are reservation counts, not completion counters.** `PromotionService::findAllApplicableCartPromotions()` drops a promotion once the `active()` reservation rows for it reach `usage_limit_total`, and drops a coupon-gated promotion once the applied code's own active rows reach that coupon's `usage_limit`; `findPromotionByCoupon()` applies the same two checks to an explicitly supplied code and returns `null` when either cap is full. The counts come from one grouped query over `DiscountPromotionUsage::active()`, so cart preview, shop checkout, admin order creation and admin preview agree by construction. The count is not serialized, so a cap may be exceeded by the number of genuinely simultaneous checkouts — caps are budget targets, and this bounded overshoot is stated where admins configure them (spec #150 decision a).
- The per-customer allowance (`discount_promotions.usage_limit_per_customer`) is **eligibility, not a gate**: `ResolvePerCustomerPromotionEligibilityAction::filterExhausted()` drops an exhausted promotion from the calculation for cart preview and checkout alike (`OrderCalculationService` passes `customer_id`), counting only `active()` usage rows (stale holds and released orders excluded — see below), so a spent automatic promotion is simply not applied — it never blocks the sale and never suppresses the other stacked promotions.
- An explicitly supplied coupon is handled differently: `CartService::applyCoupon()` returns a `coupon_code` error naming the blocking pending order, and `CreateOrderAction` re-checks the same code inside the transaction with a `coupon` error (locking the promotion row, so concurrent checkouts serialize). An exhausted code is therefore never silently dropped.
- `discount_promotion_usages` holds the reserved capacity: one row per applied promotion per order, created at order creation. Pending/processing reserve it, completed/refunded consume it, cancelled/failed delete it (refunds never restore usage). The per-customer allowance and `usage_limit_total` count all active rows of a promotion (so all coupon codes of one promotion share them); a coupon's `usage_limit` counts only the active rows carrying that `discount_coupon_id`.
- **Held slots go stale; consumed slots never do.** `DiscountPromotionUsage::active()` is the single "still counts" predicate used by the per-customer eligibility filter, `blockingMessage()`, cart/checkout evaluation and admin order creation. A row counts while its order is neither cancelled nor failed AND either the order is settled (`completed`/`refunded`/`partially_refunded` — consumed permanently) or the row is younger than `config('discounts.reservation_hold_minutes')` (env `DISCOUNT_RESERVATION_HOLD_MINUTES`, defaulting to `ORDER_ABANDONMENT_MINUTES` and 30 when neither is set, so it mirrors the `orders:cancel-abandoned` window (`config('order.abandonment_minutes')`) without being the same setting). A pending/processing hold past the window stops counting toward a cap even while its order still exists; the `orders:cancel-abandoned` command also cancels pending orders with no activity past the same window, which releases the slot outright via `ReleasePromotionUsageSlotsAction`, and the action still releases on every real cancellation/failure. Paying an order whose hold expired is not blocked: it completes normally and may push usage past a cap, the accepted bounded overshoot (spec #150 decision a). The expiry is evaluation-only, so a stale row is still present in the table. Admin reporting uses the narrower `held()` scope instead (`active()` rows whose order has not settled), so `reserved_usage_count` shows fresh holds only and never re-reports settled completions alongside `total_usage_count`. The comparison itself has one owner: `App\Services\Discounts\PromotionCapacity::exhausted(?int $limit, int $count)` (a null limit is unlimited) is asked by the promotion total cap, a coupon's own cap and the per-customer allowance alike, and each caller still supplies its own grouped count so the queries stay N+1-free.
- The `total_usage_count`/`usage_count` increment happens once per order at the COMPLETED transition, guarded by `orders.discount_usage_incremented_at`: via `OrderStatusService::updateParentOrderStatus()`, via an admin `PUT /api/v1/admin/orders/{order}` flip to completed, and via an admin `POST /api/v1/admin/orders` that creates the order already completed. Counters are never decremented. The promotions counted are the order's **used** set: `Order::usedPromotionIds()` unions `applied_cart_discounts_json` with `reward_intents_json` (deduplicated), so a promotion that only granted a reward consumes its caps as well — and `RecordPromotionUsageAction` records the same union as usage rows at order creation. Reading only the price-discount log would leave a reward-only promotion's `usage_limit_total`, coupon `usage_limit` and per-customer allowance permanently unconsumed.
- **A cart promotion never marks down a Bundle line or a prepayment (deposit) line.** Enforced twice: `OrderContextData::discountableItems()` is the set every markdown handler iterates (bundles and prepayment lines excluded), and `CalculatedOrderItemData::applyDiscount(int): int` no-ops for those lines, clamps the markdown to the line's remaining `total`, accumulates `discount_amount` and returns the amount actually applied. A deposit line therefore records `order_items.discount_amount = 0` with `total = prepayment_amount × qty`, and its `pricing_metadata` discount fields stay 0, so the billable total and the recorded discount always agree.
- **One measurement basis for value thresholds.** `PromotionService::buildOrderContext()` snapshots two amounts: `OrderContextData::$effective_subtotal_all_items` = the sum of every line's `total` (product-level discounts already applied; prepayment lines at their deposit, not their course price) and `OrderContextData::$effective_subtotal_discountable_items` = the same product-effective worth over exactly the lines a markdown may land on (no bundles, no deposit lines — the set `discountableItems()` exposes). `OrderContextData::thresholdBasis(bool $measureWholeCommitment)` is the single amount a value condition measures: the customer's whole commitment or the discountable line set. Both are context-build snapshots that no cart action mutates, so a gift line added earlier in the same calculation cannot move a later promotion's threshold; the flag selects the line set only, never a price basis. Thresholds are always measured on product-effective values, never base prices. The legacy `subtotal_all_items`/`subtotal_full_payment_items` fields stay as the full-value audit trail and `GiftProductAction` still bumps them by the gift's list price, but they are no longer measurements: base-priced `subtotal_all_items` still feeds `orders.full_value_grand_total`, the order balance references and the admin-preview response field. The persisted rule key is `measure_whole_commitment` (renamed from the former prepayment-inclusion flag) and it is a measurement-only choice — it never changes what gets discounted.
- **Flat-amount coupons grant the advertised amount.** `ApplyFixedAmountOffAction` removes exactly `min(configured amount, discountable worth)` and splits it over the discountable lines' current totals with `App\Services\WeightedApportionment::distribute()` (integer largest-remainder, ties broken by cart order), applying each share through `applyDiscount()`, so the per-line parts always sum to the target and no line goes below zero.
- **The tier ladder is eligibility, not an action config.** `CartValueTierCondition` (`cart_value_tier`) owns the `tiers` ladder, measures `discountableTotal()`, selects the single highest satisfied tier (no tier reached ⇒ the promotion is ineligible) and publishes the matched `TierData` (`min_amount`, `percentage`) on `OrderContextData::$condition_selections` under its own handler key. Unlike the value-condition snapshots, `discountableTotal()` is recomputed from the current line totals, so a markdown an earlier promotion already applied lowers the rung a later campaign selects. `ApplyTieredPercentageOffAction` is configuration-free (`ApplyTieredPercentageOffData` is an empty Data class) and consumes that published `TierData`; a missing, non-`TierData` or non-positive selection produces **no** markdown. Conditions may publish selections but still never write prices. `CheckDiscountConfigurationRule` rejects a promotion that pairs the consuming action with no `cart_value_tier` condition and vice versa (`discount.validation.tier_pair_incomplete`).
- **A coupon that can do nothing is refused at apply time.** `CartService::applyCoupon()` builds one context, checks the promotion's conditions through `promotionConditionsPass()` and the per-customer allowance, and additionally rejects with a `coupon_code` error (`shop.cart.errors.coupon_nothing_discountable`) when a non-empty cart has no discountable line and every action rule of the promotion resolves to a registered line-markdown handler (`LineMarkdownActionContract` via `DiscountHandlerRegistry::isLineMarkdownAction()`). A promotion whose actions can produce a non-markdown effect (gift product, wallet/gift credit) is still accepted on such a cart.
- **A code that stops being applicable is reported, not silently dropped.** The cart keeps `applied_coupon_code`, but when the calculation attributes no discount to it (`OrderContextData::$triggered_by_coupon_code` stays null — the coupon was deactivated, its window closed, its cap filled, or the cart no longer meets the conditions) `CartService::buildCartDataWithTotals()` fills `CartData::$applied_coupon_error` with `shop.cart.errors.coupon_not_applied`. The discount is simply absent, the checkout is never blocked, and no coupon usage row is written. The finder's own active-coupon requirement means a deactivated code cannot reach the cap accounting at all, so this is presentation only. `triggered_by_coupon_code` is per-promotion while a promotion's actions run (an automatic promotion never inherits the code in its audit entry) but **accumulates** after each one, so a coupon promotion that runs first is not erased by a later automatic promotion — `CreateOrderAction` persists the field into `orders.applied_coupon_code`, and `IncrementDiscountUsageCountsAction` resolves the coupon to increment from that same column.
- Pricing a cart is **side-effect free**: reward actions (`add_wallet_credit`, `add_gift_credit`) no longer write wallet ledger rows. They append a reward intent to `OrderContextData::$reward_intents` (promotion id/name, ledger type, amount, resolved description, rule configuration snapshot, `expires_days`), and `CreateOrderAction` persists that list into `orders.reward_intents_json` inside the order-creation transaction. Opening a cart therefore cannot mint money, however often it is priced (a shop checkout still prices the cart three times).
- Rewards are executed only when the order reaches COMPLETED. All three completion paths (status service, admin `PUT` flip, admin order created already completed) call `SettleCompletedOrderAction`, the single entry point for "this order became completed": it runs `IncrementDiscountUsageCountsAction` and then `GrantOrderRewardsAction`. A new completion path therefore cannot forget either effect.
- `GrantOrderRewardsAction` locks the order row, then writes one wallet transaction per intent with a deterministic idempotency key derived from the order, the promotion, the credit type and the intent's position in the snapshot, so a repeated settlement is a no-op while two distinct rewards from the same promotion are both paid. Gift expiry is computed at grant time from the stored `expires_days`, so the window counts from the day the gift is granted rather than the day the cart was priced. A reward that cannot be written — most commonly because the customer has no wallet — is logged and skipped; it never fails order completion. Refunds and cancellations do not claw a granted reward back. Orders created before this change carry no intents and therefore grant nothing.
- Reward amounts and destinations are unchanged: `add_wallet_credit` still writes a `bonus` credit and `add_gift_credit` a `gift` credit, both landing in the non-withdrawable `wallets.gift_balance`; `per_item` still counts only non-`PRE_PAYMENT` quantities. Rewards are deliberately not exposed on cart or order payloads. Because the credit is not withdrawable, the action's admin metadata reads as a bonus grant (`discount.handlers.add_wallet_credit` name/description in both locales, surfaced by `DiscountInfoController`), never as a plain wallet top-up.

### Wallet Insufficient Balance Flow
- Wallet checkout with insufficient funds returns a `wallet_balance` validation error; retry after top-up completes normally.

### Price Field Invariant on Order Items
- `order_items.price` always stores the base price from `product_delivery_option.price` at order creation. It never includes any discounts (product-level or cart-level). Discount information is tracked separately: product-level discounts in `pricing_metadata`, cart-level discounts in `discount_amount`.
- A prepayment (deposit) line's cart discount is always zero at both levels: `CalculatedOrderItemData::applyDiscount()` refuses prepayment lines, so `order_items.discount_amount` stays `0` and the `pricing_metadata` discount fields stay `0`, while the billable `total` is `prepayment_amount × qty`.

### Bundle Pricing Invariants
- A Bundle PDO always prices at its reviewed selling price (its `price` column). `ProductPriceService::getPriceDataForOption()` short-circuits Bundle PDOs so featured prices, indexed product-promotion discount prices, and prepayment never affect the effective price.
- Admin Bundle PDO create/update DTOs prohibit `is_featured`, `featured_price`, `featured_price_start_date`, `featured_price_end_date` (plus the existing prepayment/teachers/details prohibitions) so the frontend schema exposes no senseless fields; the create/update actions additionally force these off for composite PDOs, mirroring the prepayment normalization.
- `ProductDiscountIndexer` never writes a `product_delivery_option_discount_price` row for a Bundle PDO; product-level promotions cannot mark a Bundle down regardless of condition scope.
- `CalculatedOrderItemData.is_bundle` (set in `PromotionService::buildOrderContext`) marks Bundle lines. `OrderContextData::discountableItems()` is the set every markdown handler iterates (bundles and prepayment lines excluded), and `CalculatedOrderItemData::applyDiscount()` refuses the same two line kinds as a central guard, so coupons/cart promotions discount unrelated standalone lines in a mixed cart but never the Bundle line.

### Discount Snapshots on Orders
- `Order.applied_cart_discounts_json` and `OrderItem.applied_discount_details_json` persist the applied discounts as immutable snapshots of checkout state.
- `OrderItem.pricing_metadata` stores the immutable financial snapshot (`original_price`, `base_price_amount`, `paid_amount`, `product_discount_amount`, `cart_discount_amount`, `total_discount_amount`, `discount_type`, `discount_amount`, `discount_percentage`) for each order item. Pre-payment items receive zero discount metadata at both the `discount_amount` column and the `pricing_metadata` discount fields.
- Two-layer discount tracking: product-level discounts (featured prices, auto-promotions) are stored in `pricing_metadata` and exposed via `productDiscountAmount` accessor; cart-level discounts (coupons) are stored in the `discount_amount` column. The `total_discount_amount` accessor combines both layers.

### SkuGeneratorService (`app/Services/SkuGeneratorService.php`)
- **Purpose:** Automatic SKU generation for product delivery options based on product type, term, and delivery method
- **Public Methods:**
  - `generateBaseSku(ProductDeliveryOptionCreateData $data, Product $product): string`: Generates SKU following pattern: `{PRODUCT_CODE}-{TERM_CODE}-{FULFILLMENT_CODE}-{DELIVERY_CODE}` (e.g., "PYT-F1402-OFF-VID" for Python course, Fall 1402, Offline, Video)
- **SKU Structure:**
  - Product code: 3-char abbreviation from short_name
  - Term code: Academic year + season (F/W/S/SU/X for Fall/Winter/Spring/Summer/Unknown)
  - Fulfillment: OFF/ONL/DIG/INP/OTH
  - Delivery: VID/DL (Video platform/Direct download)
- **Dependencies:** Integrated into `CreateProductDeliveryOptionAction` for automatic SKU assignment

### ProductQueryService (`app/Query/ProductQueryService.php`)
- **Purpose:** Central query layer for all shop product listings with smart Typesense → database fallback and score-aware ordering
- **Key Capabilities:**
  - `getCourseList()`, `getSeminarList()`, `getDigitalAssetList()`: Shared pagination pipelines driven by `ProductListRequestData`
  - `globalSearch(ProductListRequestData $requestData)`: Uses Scout/Typesense multi-field search when available, automatically falling back to SQL full-text and ordered scoring
  - `globalSearchProductsDatabase()` / `globalSearchProductsScout()`: Driver-specific search implementations used by the primary entry point
  - `availableProducts()`: Ensures published product, productable, delivery options, and active term status
  - `availableNow()`: Filters to delivery options currently within registration and availability windows
  - `registrationWindow(Carbon $from, Carbon $to)` / `availabilityWindow(Carbon $from, Carbon $to)`: Overlap-aware date filtering for storefront scheduling needs (supports direct date range params and scope usage)
  - `availabilityStatus(AvailabilityStatusEnum)`: Filters products by temporal state — `PAST` (available_to < now), `UPCOMING` (available_from > now), `ONGOING` (within window). Applied as deferred relationship constraint on `productDeliveryOptions`
  - `nearingCapacity(float $threshold = 0.8)`: Filters to products where at least one delivery option has `enrolled_count / capacity >= threshold`
  - `withoutFullProducts()`: Excludes delivery options where `capacity IS NOT NULL AND capacity <= enrolled_count`
  - `sortByCapacityUtilization(float $threshold = 0.8)`: Uses `LEFT JOIN LATERAL` subquery to compute `max_ratio` and `near_capacity_flag` in a single pass; orders by near-capacity first, then utilization ratio descending. `sortBy` accepts `capacity_utilization` parameter
  - `inCategories()` / `inCategoryIds()`: Deferred category constraints using collected relationship callbacks
  - `goodForStart(array $categorySlugs)`: Limits to course productables flagged as `good_for_start` within the pivot table
  - `byCourseLevel()` / `byFulfillmentTypes()`: Filters using enums for consistent DTO integration
  - `withDiscounts()` / `priceRange()`: Joins the price index when required without duplicating joins
  - `sortBy()` & `query->orderByScore()`: Supports deterministic ordering with optional PGroonga scoring metadata. New allowed sort field: `capacity_utilization`
  - Terminal methods (`paginate`, `get`, `first`, `getQuery`) execute after deferred relationship constraints are applied
- **Pattern:** Maintains the deferred constraint collector ensuring `whereHas`/`whereHasMorph` consolidation, preventing redundant joins and enabling reusable query presets.
- **Scout fallback:** When `capacity_utilization` sorting or capacity-related filters are used, automatically falls back to database query (Typesense cannot handle these natively)

### Public Bundle storefront actions (`app/Actions/Shop/Bundle/`)
- `ListBundlesAction`: Loads only eligible Bundle Products with an available composite PDO, applies stable default ordering, eager-loads storefront relations, and returns bounded pagination with standard Product card fields.
- `ShowBundleAction`: Resolves an eligible Product slug, filters unavailable/review-required composite PDOs, and maps component fulfillment details and server-produced base value, selling price, savings, percentage, and current standalone comparison totals into the Bundle storefront DTOs. Provider configuration is not exposed.

### CategoryQueryService (`app/Query/CategoryQueryService.php`)
- **Purpose:** Category-focussed product loader that reuses the shared query engine and hydrates pricing in bulk
- **Public Methods:**
  - `getProductsForCategory(Category $category, ProductableEnum $type, int $limit, bool $paginate = false)`: Returns limited or paginated product card DTO collections for a category/type combination, applying `ProductListingScope::forCategoryListing()` (catalogue invariants + productable type) and `ProductPriceService` batch hydration
- **Integration:** Backing service for category detail endpoints and curated block hydration (e.g., "good for start" lists). The three category listings publish the Price Bound of the same category/type scope through `CataloguePriceBoundService::forCategoryCatalogue()`; `/good-for-start/category/{slug}/courses` carries none.

### ProductAvailabilityFilter (`app/Query/ProductAvailabilityFilter.php`)
- **Purpose:** Static filter suite for product availability, each method transparently switching between denormalized snapshot columns and relationship-based queries based on `config('products.availability.use_denormalized')`
- **Key Methods:**
  - `applyPublishedAndVisible`: PUBLISHED + `is_visible`
  - `applyHasPublishedDeliveryOption`: snapshot flag vs `whereHas` published delivery options
  - `applyPublishedProductable`: snapshot `productable_status` vs `whereHasMorph` published productable
  - `applyActiveTerm`: snapshot `is_term_active` vs term null-or-ACTIVE
  - `applyAvailableNow`: snapshot date windows vs per-option registration + availability date windows (null = unbounded)
  - `applyContentAvailableNow`: content-availability-only variant (availability window only, no registration)
  - `applyEventStatus` / `applyEventNotEnded`: delegates to Product `availabilityStatus` / `eventNotEnded` scopes
  - `applyRegistrationWindow` / `applyAvailabilityWindow`: overlap-aware date range filtering (snapshot or relationship mode)
  - `applyNearCapacity(float $threshold = 0.8)`: snapshot `max_capacity_utilization >= threshold` vs raw ratio on `(enrolled_count + reserved_count) / capacity`

### ProductListingScope (`app/Query/ProductListingScope.php`)
- **Purpose:** The single definition of the storefront listing scope: publish/visibility invariants, productable type restriction, every user-facing `ProductFilterData` clause and the default availability window. One definition renders as a Typesense `filter_by` expression or as equivalent database constraints; availability policy is delegated to `ProductAvailabilityFilter`.
- **Factories:** `forListing(?ProductableEnum, ?ProductFilterData, ?CarbonInterface $now, ?float $capacityThreshold)` is the full listing scope used by both listing paths; `forCategoryListing(ProductableEnum)` is the category-listing scope (catalogue invariants + type, no request filters, no availability window); `forGlobalSearch(?ProductableEnum, ?ProductFilterData)` is the global-search product mapping (publish/visible/no-bundle, the shared user filters with `with_discounts: false` rendered explicitly, and the listing availability window and capacity clause; it deliberately omits the catalogue invariants).
- **Renderers:** `toTypesenseFilter(): string` (pure literal expression: `status`/`is_visible`, catalogue snapshot invariants `productable_status` / `has_published_delivery_option` / `is_term_active`, productable type, discount/category/price/difficulty/fulfillment/capacity clauses, then availability); `applyToScout(ScoutBuilder)` applies the same clauses as Scout `where()` calls so Typesense renders the equivalent expression; `applyToDatabase(Builder)` applies the equivalent Eloquent constraints.
- **Availability policy (shared by every renderer, including global search):** `is_available_now` supersedes everything and requires open registration + content windows; registration window filters stack on top of the default window; `availability_status` supersedes the window filters (`PAST` / `UPCOMING` / `ONGOING` event tests); explicit `available_from` / `available_to` replace the default window; with no availability filter the Typesense default window is `earliest_availability_start_ts <= now`, `latest_availability_end_ts >= now` and `latest_event_ended_ts >= today`, and the database default is `applyEventNotEnded` + `applyContentAvailableNow`.
- **Helpers:** `capacityThreshold()` resolves `filter.capacity_threshold` over the scope default; `joinsProductPrices()` reports whether the scope already joined the materialised price row. Both it and the database renderer derive from the one private price-constraint predicate, so they cannot drift: `min_price` / `max_price` count whenever present (a bound of `0` is a real constraint — a free product reports `0`) and `with_discounts` when truthy.
- **Preserved divergences (the scope changes no listing results):** the database and literal renderers treat empty `category_slugs` / `fulfillment_types` arrays as absent while the Scout renderer still passes them through; global search deliberately omits the catalogue invariants, and its database fallback continues to run through `ProductSearch::searchDatabase()`, so it applies the full listing scope, matching the Typesense mapping that now carries the same capacity filter and availability window (status, registration/availability date windows and the default available-now window).

### ProductListing (`app/Query/ProductListing.php`)
- **Purpose:** Static facade over shared listing scopes and sorting used across listing/search entry points
- **Methods:** `forListing()` / `forDetail()` delegate to Product scopes; `sortBy` validates field against `ProductSortFieldEnum::ALLOWED` and routes `capacity_utilization` / `price` to dedicated paths; `sortByCapacityUtilization`; `popular` (orderItems count); `paginate` (with query string preservation)

### ProductSearch (`app/Services/ProductSearch.php`)
- **Purpose:** Product listing/search orchestrator with Typesense → database graceful fallback
- **Methods:**
  - `search(ProductListRequestData $requestData): LengthAwarePaginator`: Entry point; uses Scout/Typesense when available (with warning-logged fallback on exceptions), otherwise database pipeline
  - `searchDatabase(ProductListRequestData $requestData)`: Applies `ProductListingScope::forListing()`, `ProductListing::forListing`, scoring + `orderByScore()` for queries, price/capacity sort paths
  - `searchScout(ProductListRequestData $requestData)`: Typesense query via `Product::scoutSearch()` with the listing scope applied as Scout `where()` clauses (catalogue invariants, type, `category_slugs`, `difficulty_level`, `fulfillment_types`, price range, `has_discount`, `max_capacity_utilization`) and timestamp-based availability filters (`*_ts` fields)
- **Typesense gating:** `config('scout.driver') === 'typesense'` with a non-empty API key and not running unit tests; injectable closure override for tests

### CataloguePriceBoundService (`app/Services/CataloguePriceBoundService.php`)
- **Purpose:** Computes the catalogue **Price Bound** a listing publishes in its response envelope `metadata.filters.price`: `MIN`/`MAX` of `product_prices.min_price` (the materialised Purchase Price) over the products of the endpoint's **default** scope, with **every request filter ignored** — including the request's own price filter. The bound is therefore a per-scope catalogue constant, so the price-slider domain does not move with the result set (ADR 0018).
- **Scope basis:** `forCatalogue(ProductableEnum $type)` serves the type listings (`/courses`, `/seminars`, `/digital-assets`) and builds `ProductListingScope::forListing($type, new ProductFilterData())`, so the bound carries the catalogue invariants (`publishedAndVisible`, `hasPublishedDeliveryOption`, `publishedProductable`, `activeTerm`) plus the listing's **default availability window**. `forCategoryCatalogue(Category $category, ProductableEnum $type)` serves the three category listings and builds `ProductListingScope::forCategoryListing($type)` — the same scope `CategoryQueryService::getProductsForCategory()` lists with: the catalogue invariants and the type, but **deliberately no availability window**, so a category bounds exactly the catalogue it lists, including a product the type listing's available-now window excludes — plus the category constraint, so a category reports its own range rather than the type-wide one. `forScope(string $scope, ProductListingScope $listingScope)` is the general entry point both use and the seam for any further scope. In database mode the type listing's default window is `ProductAvailabilityFilter::applyEventNotEnded()` (product `event_ended_at` null, or `>= today start`) followed by `applyContentAvailableNow()` (a published delivery option whose `available_from` is null or `<= today start` and whose `available_to` is null or `>= today end`; the denormalized `earliest_availability_start` / `latest_availability_end` snapshot columns when `products.availability.use_denormalized` is true). `availability_status`, `is_available_now` and every other request filter change what the page returns, never the bound. A product with no `product_prices` row (no published priced delivery option) is outside the bound by construction.
- **Listing envelope:** `BuildListingMetadataAction` (`app/Actions/Shop/Product/`) is the single author of the envelope metadata of the six priced listings — `forListing(ProductableEnum)` for the three type listings and `forCategory(Category, ProductableEnum)` for the three category listings — so the controllers stay thin and the metadata shape has one definition alongside `BuildSearchMetadataAction`.
- **Global search scope:** `BuildSearchMetadataAction` (`app/Actions/Shop/Search/`) passes `forScope('search', ProductListingScope::forListing(null))` when the request names no `productable_type`, and `forScope('search:{type}', ProductListingScope::forListing($type))` when it does, so the search bound is the listing catalogue of that type (or of every non-bundle type) with the request's `filter.*` and `q` ignored. It returns an empty metadata array instead of a bound when the search can never return a product: when `result_types` excludes `product` (`SearchData::returnsProducts()`, the one definition of that rule, also used by `GlobalSearchService`), or when the requested `productable_type` is outside the shopped catalogue (a bundle), which has no price range to describe.
- **Cache:** `CacheStore::flexible()` under `CacheKey::CataloguePriceBound` (`shop.catalogue.price-bound.{scope}`, `ttl()` 1800 s + `staleTtl()` 900 s, group `CacheTag::Catalog`). The key carries the **scope**, not the productable type alone: a type catalogue uses the productable type value (`course`, `seminar`, `digital_asset`), a category catalogue uses `{type}.category.{slug}` (`course.category.programming`), and global search uses `search` and `search:{type}`. Two categories with different ranges, the type-wide range and the search scopes are therefore independent entries. Every existing `CacheTag::Catalog` writer — product/course/category/delivery-option writes and the price-index jobs — invalidates all of them through the tag version; no new writer, scheduled job or tag is involved.
- **Empty catalogue invariant:** an empty scope is cached as the non-null array `['min' => null, 'max' => null]`. The gateway never stores a null value, so caching `null` itself would be a permanent miss that regenerates on every request (ADR 0014). Both members are null together — an empty catalogue never reports `0..0` — while a free product legitimately reports `0`.

### GlobalSearchService (`app/Services/GlobalSearchService.php`)
- **Purpose:** Multi-model search façade that unifies products and blog posts with Scout, Typesense, and SQL fallbacks
- **Public Methods:**
  - `search(SearchData $searchData): LengthAwarePaginator`: Performs union searches with optional Typesense multi-search, hydrates models in the returned order, and logs analytics
  - `suggest(string $query, int $limit = 5): array`: Returns product suggestion DTOs (`name`, `slug`, translated `product_type`) cached through `CacheStore::flexible()` under `CacheKey::SearchSuggest`, leveraging Typesense when available
- **Implementation Notes:** Builds its Typesense product `filter_by` through `ProductListingScope::forGlobalSearch()` (publish/visible/no-bundle plus the shared `ProductFilterData` clauses, the capacity filter and the listing availability window — availability status, registration/availability date windows and the default available-now window; only the catalogue invariants remain outside global search) and declares the product facets, respects `result_types`, and streams results through DTO transformers in controllers. A request carrying any product filter (`requestCarriesProductFilter()`: any field of `ProductFilterData` that is neither null nor an empty array) never returns blog posts on either the Typesense union or the database fallback, because every filter field selects on a product's own attributes (categories, delivery method/fulfillment type, difficulty, price, discounts, capacity, availability) and no article can satisfy one. That holds when the client explicitly asks for blog posts: `result_types[]=blog_post` plus a product filter yields a successful, empty page (`total: 0`, HTTP 200) rather than an error, while a search with products in scope plus a product filter still returns products and no articles. Without a product filter, a blog-only search still returns published articles. The Typesense search path caches through `CacheStore::flexible()` under `CacheKey::Search`; the database fallback is uncached. Typesense search first runs a strict keyword union query (`drop_tokens_threshold=0`) after normalizing a spaced dash used as a display separator. If it returns no hits and the query has at least four characters, it runs a vector-only semantic query; if that also returns no hits, it retries with the query terms reversed and a configurable, slightly wider vector distance threshold. Search-parameter changes use the existing indexed embeddings. Product hydration batch-loads each delivery option's `product` relation because `ProductPriceService` reads its productable type while building the response card. Embedding models are configured in `config/scout.php`; Products and BlogPosts currently use `multilingual-e5-small` (384 dimensions). Changing this model requires restarting Typesense, deleting the affected collection index, and importing its model again so Typesense recreates the collection schema and embeddings. Scout `scout:flush` alone retains the collection embedding schema. The search cache key version changes when ranking behavior changes to prevent old loose results from being served.

### CacheStore Gateway (`app/Contracts/Cache/CacheStore.php`, `app/Services/Cache/LaravelCacheStore.php`)
- **Purpose:** Single entry point every cache read and write goes through; its one implementation is the only class permitted to touch Laravel's cache. Introduced in phase 1 of the cache consolidation (ADR 0014); after the migration completed, every caller — settings/config, discount handlers, discount promotions, PGroonga, OTP, access tokens, home page sliders/partners/student stories, good-for-start, search, quizzes and the catalog write pipeline — reads and writes through it, and the legacy `SmartCache` stack is gone.
- **Interface:**
  - `get(CacheKey $key, array $params = []): mixed`: Reads the value stored under the registry key; a miss is always null.
  - `put(CacheKey $key, array $params, mixed $value): void`: Writes using the key's registered lifetime; a null value is ignored.
  - `remember(CacheKey $key, array $params, Closure $callback): mixed`: Generates and stores the value on a miss.
  - `rememberForever(CacheKey $key, array $params, Closure $callback): mixed`: Generates and stores the value with no expiry.
  - `flexible(CacheKey $key, array $params, Closure $callback): mixed`: Native stale-while-revalidate read; serves the fresh value, then the stale value while refreshing after the response under a single-flight lock the caller cannot omit.
  - `forget(CacheKey $key, array $params = []): void`: Deletes one exact key.
  - `version(CacheTag $tag): int`: Current invalidation generation of a tag, starting at zero and increasing on every bump; this is what the operator commands read to prove an invalidation fired.
  - `invalidate(CacheTag ...$tags): void`: Seeds and increments each tag's version counter, making that tag's previous generation unreachable.
- **Key registry (`app/Enums/System/CacheKey.php`):** Each case owns its key template, `ttl()`, `staleTtl()` and `group()`; `resolve()` substitutes named parameters and throws when one is missing. A null `ttl()` means no expiry; a null `staleTtl()` means the key must not be read through `flexible()`. `staleTtl()` is the window *after* the fresh lifetime, so `flexible()` stores for `ttl() + staleTtl()`.
- **Tag vocabulary (`app/Enums/System/CacheTag.php`):** `HomePage`, `Content`, `Catalog`, `Search`, `Discounts`, `Settings`, `Auth`, `Dashboard`. Deliberately not an `AdvanceEnum` adopter — the tag has no translated label, only `values()` for the operator commands.
- **Storage keys:** Values are stored at `cache:{tag}:v{version}:{template}`; version counters live at `cache.version:{tag}` and only `invalidate()` bumps them. Invalidation behaves identically on the array, database and Redis stores.
- **Binding:** `AppServiceProvider` binds `CacheStore` to `LaravelCacheStore`.
- **Enforcement (`tests/Architecture/CacheGatewayTest.php`):** An architecture test scans application source outside `app/Contracts/Cache` and `app/Services/Cache` and fails on any ad-hoc cache storage access — `Cache::` (every method except `lock()`), the `cache()` helper, or `SmartCache::`. A second test derives the writers from literal `invalidate(CacheTag::X)` and `forget(CacheKey::Y)` calls and fails when a tag in the vocabulary has no writer clearing it, except the explicitly listed TTL-only tags (`CACHE_TAGS_WITHOUT_WRITERS`); `Dashboard` is the only member today because the admin reports have no write path and recompute one block with `fresh=1`.
- **Notes:** Locks are deliberately not wrapped — call sites use Laravel's `Cache::lock()` directly, which the architecture rule allows as coordination rather than storage. Null values are never stored through the gateway.

### Dashboard Reports (`app/Services/Dashboard/`, `app/Http/Controllers/Api/Admin/Dashboard/`)
- **Purpose:** Five read-only projections for the admin home (summary, money, live, wallet, rankings), split by freshness, query cost, permission and failure domain so the SPA can render each block independently and retry one failing block. Explicit exception to the write-path Actions convention: each block delegates its calculations to its own report service (`DashboardSummaryReport`, `DashboardMoneyReport`, `DashboardLiveReport`, `DashboardWalletReport`, `DashboardRankingsReport`); the controllers only authorize, resolve/cache and map the DTO, and wrapping each query set in an Action would only add pass-through files. There is no Action layer for this feature.
- **`DashboardPeriod` (`app/Services/Dashboard/DashboardPeriod.php`):** The only place dashboard date math happens. `resolve(?string $key = null, ?DateTimeInterface $now = null)` accepts `today|7d|30d|mtd` (default `30d`), resolves in `Asia/Tehran`, and returns current/previous/trend/previous-trend `DashboardPeriodWindow`s (inclusive start/end; Gregorian Carbon boundaries for queries, response DTOs format Jalali). `7d`/`30d` include today and compare with the immediately preceding equal-length window; `mtd` starts on the Jalali 1st and mirrors its day span into the previous Jalali month (clamped when shorter); `today` compares with yesterday and its trend is the seven days ending today, overlaid with the seven days before. Unknown keys throw — no silent fallback. For `mtd`, the previous and previous-trend windows are that clamped span, so `previous_points` can be one or two shorter than `points` (e.g. Farvardin 30 → 30 vs 29); equal length holds for `7d`/`30d`.
- **`DashboardBlockCache` (`app/Services/Dashboard/DashboardBlockCache.php`):** Wraps one block's read/compute/store through `CacheStore`. Each entry stores `{generated_at, payload}` so a cache hit reports when the numbers were generated; returns `{payload, metadata}` where metadata is `generated_at` (Jalali `Y-m-d H:i:s`), `cached`, `cache_ttl`, `timezone`, `currency`. `fresh=1` skips the read, recomputes and refreshes that one block. Cache keys are `CacheKey::AdminDashboard*` (summary 60 s, money 60 s, live 30 s, wallet 300 s, rankings 300 s), grouped under the TTL-only `CacheTag::Dashboard`; keys are never per user.
- **Permissions:** `dashboard.view` gates live (available without financial access); `dashboard.financials` gates summary, money, wallet and rankings. Missing permission → 403, never a 200 with null values. Both are synced by `PermissionsSeeder` (`permissions:sync --guard=staff`).
- **Metric ownership:** all calculations live in the block's report service (`app/Services/Dashboard/Dashboard*Report.php`). Summary: net revenue = completed order payments − completed refunds (refunds are dated by `COALESCE(refunded_at, created_at)` and `refunds.amount` is already net of `deduction_amount`), top-ups excluded, paid orders exclude free orders, AOV = net revenue ÷ paid orders, new learners = first Enrollment per customer, unfinished = still-pending payments created in the window, including pending wallet top-ups (all payment purposes). Money: cohort = in-period orders with a completed order payment and positive `grand_total`; deposit = has a `pre_payment` line; product type through the delivery option's product morph alias, Bundle Purchases at `selling_price` as `bundle`; product-type amounts allocate each order's `grand_total` across its lines by line value, so both mixes report the same money (per-bucket rounding is to the nearest rial); offline remainder = `price × qty_ordered − total` over pre-payment lines (production stores `price` as unit price and `total` as line total). Live: last-24h gateway failures exclude `PaymentTransactionErrorCodeEnum` lifecycle codes (`ORDER_CLOSED`, `STUCK_TIMEOUT`); provisioning failures are the latest attempt per enrollment+provider; refunds counted in `pending`+`processing`; stuck = `processing` older than 48 h; SMS rate = 2xx ÷ (`status <> 0`) with skipped sends reported separately; imports = `ImportRunStatusEnum::PROCESSING`; support tickets are omitted until the external service exists. Rankings: line value = `total × (order paid ÷ grand total) − total_refunded`, Bundle Component Order Items excluded and a Bundle Purchase counted once at `selling_price` as the Bundle product; vendors attribute a Bundle Purchase to the Bundle's vendor; categories read both productable and Product-level categorizables and overlap deliberately (shares are of the cohort's total line revenue, so they may sum above 100 % and must not be summed into a total). Caps: products 6, categories 6, vendors 4.
- **Known deviation:** the spec's sketch budgets `live ≤5` queries; the payload spans seven independent tables and the controller runs seven single-purpose aggregates. Summary stays at 4 queries, money 3, wallet 1, rankings 2.
- **Tests:** `tests/Feature/Http/Controllers/Api/Admin/Dashboard/` proves the HTTP contract, permission split, cache/`fresh` behaviour and every metric rule above; `tests/Unit/Services/Dashboard/DashboardPeriodTest.php` proves the period math without a database.

### SearchEngineService (`app/Services/SearchEngineService.php`)
- **Purpose:** The single answer to which full-text search engine a deployment uses, and the owner of the PGroonga index definitions that go with that choice. Replaced `PgroongaService`, which reported PGroonga as "in use" merely because the extension was installed.
- **Model:** The engine is an operator decision stored as `SettingKeyEnum::SEARCH_ENGINE` (`search.engine`) and read through `SettingsService`, so it is served from the cached settings collection and can be changed on a running deployment. `SearchEngine` (`app/Enums/System/SearchEngine.php`) has exactly two cases, `pgroonga` and `typesense`. This is a mutually exclusive choice, not a runtime fallback: nothing switches engines because the chosen one fails.
- **Public Methods:**
  - `engine(): SearchEngine`: The engine this deployment uses — never null. The stored setting wins; with no row (a fresh clone, `migrate:fresh`, a database never configured) the engine falls back to the Scout configuration: `typesense` when a Typesense connection is configured, `pgroonga` otherwise. A deployment therefore always has a working engine, including one where `pgroonga:engine` was never run.
  - `usesPgroonga(): bool`: Whether the PGroonga query path may run: the engine must be `pgroonga` **and** the PGroonga extension must be present. The extension half is a misconfiguration guard, not detection: selecting `pgroonga` on a database without the extension yields the non-PGroonga path rather than broken SQL. All three PGroonga gates in `FullTextSearchProvider` and the un-gated `withPgroonga()` macro call this.
  - `setEngine(SearchEngine $engine): void`: Persists the engine through `SettingsService::set()`, which invalidates the settings cache and creates the row when it does not exist. Authoritative — the caller's argument wins, including on a database whose engine setting is absent.
  - `extensionVersion(): ?string`: Installed PGroonga extension version from `pg_extension.extversion`, or `null` when it is not installed or the catalog is unreachable.
  - `typesenseIsConfigured(): bool`: Whether a Scout Typesense API key is configured. A guard for the operator, not detection.
  - `indexes(): array`: The five PGroonga index definitions (table → index name + columns), the single source for their DDL: `products_pgroonga_index`, `courses_pgroonga_index`, `seminars_pgroonga_index`, `digital_assets_pgroonga_index`, `blog_posts_pgroonga_index`.
  - `createIndexes(): void` / `dropIndexes(): void`: Idempotent DDL (`CREATE INDEX IF NOT EXISTS` / `DROP INDEX IF EXISTS`) over all five.
  - `existingIndexes(): list<string>`: Which of the five actually exist, read from `pg_index`/`pg_am` where `amname = 'pgroonga'`.
- **Why the indexes are plain, not partial:** They were originally `... WHERE use_pgroonga()`, with the query path emitting the matching predicate. A predicate can never avoid the cost it was meant to avoid: the planner opens every index of the table and resolves its access-method handler **before** evaluating predicates, so a `WHERE false` PGroonga index still cost ~159 ms of planning on a fresh connection. The real cost is the PGroonga shared library load, paid once per database connection, and PHP-FPM opens a connection per request. The `use_pgroonga()` helper is now called by nothing — the query path stopped emitting it and the indexes that used it as a predicate are gone — but it is deliberately left defined, because a PL/pgSQL function that is never called costs nothing and removing it is not a performance concern. No migration creates or drops indexes.
- **Engine choice decides the indexes:** the five indexes exist exactly when the engine is `pgroonga`. `pgroonga:engine` moves the setting and the indexes together so the two cannot disagree — which prevents both `&@~` querying without an index (where `pgroonga_score()` errors) and an index surviving on a deployment that never searches with PGroonga (where every request pays the library load).
- **Upgrade note:** the engine check replaces the old `config('scout.driver') === 'typesense' && api_key` test that `GlobalSearchService` and `ProductSearch` used privately. A Typesense deployment that has not yet run `pgroonga:engine typesense` still resolves to `typesense`, because that is the configuration default — the removal of the private check does not change which engine answers there.
- **Not covered by CI:** the DDL tests (creating/dropping the five indexes) are not part of the suite. Index DDL on the shared tables deadlocks against the schema the shared `TestCase` tears down when the suite runs with `--parallel`, which is how CI runs, so pinning it would mean a test that cannot run in CI. The DDL is verified against a real environment via `pgroonga:engine`; the suite covers the engine decision behaviourally instead (which engine answers a search, and what the command stores and refuses).

### SettingsService (`app/Services/SettingsService.php`)
- **Purpose:** `CacheStore` gateway-backed facade over `Setting` models powering CMS content payloads and integration credentials
- **Public Methods:**
  - `get(SettingKeyEnum $key, mixed $default = null): mixed`: Reads a single setting from cached collection. Skips `witImages()` for the integration keys (listed in `INTEGRATION_KEYS`) to avoid unnecessary media queries — payment gateways are excluded so their `icon` still hydrates into `MediaData`. Automatically tries decryption of registered secret fields via `Crypt::decryptString()` on read.
  - `set(SettingKeyEnum $key, mixed $value, string $type = 'json', ?string $group = null): Setting`: Persists value. Owns the shared secret-write contract for registered paths: an omitted, `null`, or `***REDACTED***` secret keeps the stored credential (including a flat legacy alias), a non-empty string replaces it and is encrypted with `Crypt::encryptString()`, and an explicit `""` clears it. A retained plaintext credential is encrypted on that save; an already-encrypted one is not re-encrypted. Creates audit log entries for secret-bearing key writes via `SettingSecretRedactor`. Forgets the settings key through the gateway after the write. When the key is `SettingKeyEnum::DIGIPAY`, also forgets `CacheKey::DigipayAccessToken`, so rotated gateway credentials cannot be answered from a token minted with the old ones.
  - `forget(): void`: Forgets `CacheKey::Settings` through the gateway. Every write path calls it explicitly — `set()`, the header/footer actions (`UpdateHeaderSettingAction`, `UpdateFooterSettingAction`) and `settings:encrypt-secrets` — because no model observer clears settings any more.
- **INTEGRATION_KEYS:** IMS, Moodle, SpotPlayer, Skyroom, Niliroom and the SMS IPPanel gateway skip `witImages()` media hydration, because they store credentials rather than content with media references. The list is explicit: deriving it from the secret registry would also skip media for Mellat/Digipay, whose top-level `icon` the payment-gateway endpoints still hydrate.
- **Encryption on Write:** Canonical secret paths defined by `SettingKeyEnum::secretFields()` are encrypted at rest using Laravel's `Crypt::encryptString()`. Flat pre-nesting gateway paths are listed by `legacySecretFields()` for read/masking only; a save that carries a legacy value forward writes it to the canonical nested path.
- **Decryption on Read:** `get()` transparently decrypts every path from `readableSecretFields()` (canonical plus legacy aliases), with graceful fallback for legacy plaintext. `get()` is the internal read: it returns usable credentials, so only admin response builders may expose its result after masking.
- **Audit Logging:** Writes to any secret-bearing key are logged via `AdminActionLog` with secrets redacted, risk level "high" (staff-guard only — unauthenticated writes are not logged)
- **Nested credentials:** The registry supports dot paths: Mellat registers `config.password`, Digipay `config.client_secret`/`config.password`, ACECR REST `config.api_key`/`config.api_secret`/`config.webhook_secret`. Admin reads are produced by `BuildPaymentGatewaySettingAction`, which masks every registered path (including configuration fallbacks) for list/show/update responses; SMS and provisioning keep their existing masked builders. `UpdateAcecrGatewaySettingsAction` owns only ACECR-specific merge and enable validation.
- **Implementation Notes:** Caches the full settings collection forever through the gateway under `CacheKey::Settings`, ensuring single query hydration per deploy cycle. The `SettingObserver` that used to clear it is deleted; explicit `forget()` calls carry the invalidation.

## Observers, Events & Async Processing

### ProductableAvailabilityObserver (`app/Observers/ProductableAvailabilityObserver.php`)
- **Purpose:** Keeps availability snapshots and search index in sync when productable (Course/Seminar/DigitalAsset/**Bundle**) content changes
- **Registered for:** `Course`, `Seminar`, `DigitalAsset` and `Bundle` (`app/Providers/EventServiceProvider.php`). Bundle is the fourth productable and carries the same contract, so omitting it left a bundle status change unable to refresh its products' denormalized availability snapshot — with `products.availability.use_denormalized` (default true) that meant a published bundle could stay out of the catalogue listings and an archived one stay in them until the hourly `products:index-availability` command. Bundle products are never searchable (`Product::shouldBeSearchable()` returns false for `productable_type = bundle`), so only the availability half of the observer has an effect for them.
- **Mechanism:** On `updated`:
  - If `status` changed (either direction — PUBLISHED↔non-published both flip availability): dispatches `ProductAvailabilityCacheInvalidated` for all linked product IDs
  - If any searchable field changed (`full_name`, `short_name`, `description`, `difficulty_level`, `slug`): dispatches `ProductSearchIndexInvalidated` for linked product IDs

### TermAvailabilityObserver (`app/Observers/TermAvailabilityObserver.php`)
- **Purpose:** Recomputes availability when a Term's status flips
- **Mechanism:** On `updated` with a `status` change (ACTIVE↔non-active both flip availability), chunks all products linked via the term and dispatches `ProductAvailabilityCacheInvalidated` per chunk

### CategorySearchIndexObserver (`app/Observers/CategorySearchIndexObserver.php`)
- **Purpose:** Re-indexes products when a Category slug changes (slug is a search filter field)
- **Mechanism:** On `updated` with a `slug` change, chunks linked products and dispatches `ProductSearchIndexInvalidated` per chunk

### Availability & Search Invalidation Events
- `ProductAvailabilityCacheInvalidated` (`app/Events/ProductAvailabilityCacheInvalidated.php`): carries `productIds`; dispatched after DB commit (`ShouldDispatchAfterCommit`); listeners invalidate availability snapshot caches so storefront availability reflects term/productable status changes
- `ProductSearchIndexInvalidated` (`app/Events/ProductSearchIndexInvalidated.php`): carries `productIds`; dispatched after DB commit; listener runs `SynchronizeProductSearchIndexJob` to push/remove products from the Typesense index, which then bumps `CacheTag::Search`
- **Search cache freshness for product index changes:** `SynchronizeProductSearchIndexJob` bumps `CacheTag::Search` after the engine write, so a searchable-field edit on a Course, Seminar, DigitalAsset or Product (which only re-syncs the index) still clears cached search results and suggestions.

### Review Aggregation Pipeline
- **Event:** `ReviewableAggregatesChanged` (`app/Events/ReviewableAggregatesChanged.php`) carries the reviewable ID/type whenever reviews change.
- **Listener:** `RecalculateReviewableAggregates` (`app/Listeners/RecalculateReviewableAggregates.php`) runs on the queue, filters to models using the `HasReview` trait, recomputes `review_count` & `average_rating` from approved reviews, then bumps `CacheTag::Search` because cached search result pages carry those aggregates, and dispatches `StorefrontCacheInvalidated` (`StorefrontTag::catalog()` + `BlogPosts`) because `reviews_count`/`average_rating` are also fields of the cached course, digital-asset and blog payloads. `UpdateReviewFeaturedStatusAction` dispatches the same payload.
- **Impact:** Keeps course/seminar/digital asset review snapshots synchronized for storefront queries without heavy joins.
- **Student submissions do not move aggregates:** `SubmitReviewAction` creates `PENDING` reviews and dispatches nothing; only the admin `ApproveReviewAction`/`RejectReviewAction`/`UpdateReviewStatusAction` change approved-review counts, and each of those dispatches the event. On a model without the `HasReview` trait the listener is a no-op.

### Product Price Cache Refresh
- **Event:** `ProductCacheInvalidated` (`app/Events/ProductCacheInvalidated.php`) is dispatched when pricing-sensitive data mutates.
- **Listener:** `QueueProductPriceCacheUpdate` (`app/Listeners/QueueProductPriceCacheUpdate.php`) asynchronously dispatches `UpdateProductPricingJob` for the affected product.
- **Job:** `UpdateProductPricingJob` (`app/Jobs/UpdateProductPricingJob.php`) recalculates price data via `ProductPriceService`, persists it to `price_data_cache`, and invalidates `CacheTag::Catalog` and `CacheTag::Search` through the gateway.
- **Result:** Ensures shop endpoints read precomputed pricing snapshots while remaining consistent after admin edits.

### Storefront Cache Revalidation (`app/Events/StorefrontCacheInvalidated.php`)
- **Purpose:** clears the storefront's Next Data Cache when an admin write changes public content, instead of waiting for that cache's TTL. The contract is the storefront repository's `docs/caching-plan.md` §5: `POST {storefront}/api/revalidate`, header `x-revalidate-secret`, body `{"tags": [...]}`.
- **Chain:** a write path dispatches `StorefrontCacheInvalidated` (variadic `StorefrontTag ...$tags`, `ShouldDispatchAfterCommit`) → `QueueStorefrontCacheRevalidation` (auto-discovered listener, synchronous) → `RevalidateStorefrontCacheJob` (queued; `$tries = 3`, `$timeout = 15`, `backoff() = [5, 30]`) → `StorefrontRevalidationService` (`app/Services/Storefront/StorefrontRevalidationService.php`), the only class that knows the URL shape and the status-code semantics.
- **Vocabulary:** `StorefrontTag` (`app/Enums/System/StorefrontTag.php`) holds the 19 tag strings the storefront accepts, copied from its `REVALIDATE_TAGS`, plus `catalog()` returning the four catalogue collection tags. `CacheTag`/`CacheKey` are deliberately untouched: the two vocabularies are not isomorphic — `Search` (Typesense) is not cached on the storefront at all, and `Auth`/`Discounts` have no storefront meaning.
- **Ordering rule (load-bearing):** dispatch after the *last* backend invalidation for that change. Content, marketing, blog, settings, review, teacher and term writes dispatch from the action; price and availability dispatch from inside `UpdateProductPricingJob` and `UpdateProductAvailabilityJob`, because those jobs are the only writers of the price projection and the availability snapshot and they are queued. Dispatching earlier (for example from a listener on `ProductCacheInvalidated`) races them, and the storefront would re-fetch from this API while its cache still holds the previous generation — caching the stale response under a fresh TTL that this API's own invalidation can no longer reach.
- **Tag selection is deliberately coarse:** a catalogue write clears all four collection tags plus `home:blocks` (home blocks reference products, categories and blog posts by id); a category write additionally clears `catalog:categories`, `settings:categories` and `settings:footer` (the footer embeds category names/slugs); a blog write clears `blog:posts` and `home:blocks`; settings writes clear only their own `settings:*`/`cms:*` tag via a `SettingKeyEnum → StorefrontTag[]` map in `SettingsService::set()` — site identity (`site_identity`), including homepage text and metadata, publishes `settings:site`.
- **Unconfigured is a no-op:** with no `storefront.url` or `storefront.revalidate_secret` the service sends nothing and logs at debug. `STOREFRONT_URL` has **no fallback**: it is a server-to-server target, and the browser-facing `FRONTEND_SHOP_DOMAIN` resolves to the API container itself, so defaulting to it turned "only the secret is set" into connection errors on every write, so local development and the test suite (sync queue plus `Http::preventStrayRequests()`) never reach out, and a half-deployed environment degrades to TTL-based freshness instead of erroring.
- **Failure behaviour:** `200` clears. `400` (a tag the storefront's allowlist refuses — the response's `rejected` names it), `401` (the two secrets differ), `404` (the running storefront build predates the endpoint), `405`, and `503` (the storefront is missing its own `REVALIDATE_SECRET`) are logged at error and **not** retried, because an identical request fails identically. Transport failures and 5xx other than `503` throw so the queue retries; revalidating twice is idempotent. The secret is never logged.
- **Fan-out:** the only burst sources are bundle component loops and bulk spreadsheet imports; the import path dispatches once per batch rather than per row. There is no job-level de-duplication, because a `ShouldBeUnique` lock keyed on the tag set can drop a superset payload that arrives while a subset is queued.
- **Not gaps, already checked (do not re-derive):** a seminar or other productable edit *does* refresh
  search results — `ProductableAvailabilityObserver` plus `SynchronizeProductSearchIndexJob` bump
  `CacheTag::Search`, and Scout's `toSearchableArray()` is a document definition rather than an
  invalidation hook; the spreadsheet import engine imports **users only** (`SpreadsheetResourceEnum` has
  one case), which no storefront tag covers; and a wallet gift allocation only writes a per-customer
  database notification — wallet balances and the notification feed are fetched client-side by the
  storefront, have no cache tag, and change nothing in the public catalogue.
- **Deployment dependencies:** nothing is sent without a running queue worker, and `queue:work` workers
  keep the configuration they booted with — a secret change needs `config:clear` **and** `queue:restart`
  (`queue:listen` reloads per job). The rule for adding a new write path, including the "ask the developer
  when the storefront has no tag for it yet" step, is `.ai/rules/storefront-cache.md`.
- **Per-instance caveat:** the storefront's cache is a file inside each container, so one call clears one replica. The current deployment runs a single container; scaling it needs fan-out or accepting the TTL on the other replicas.
- **Enforcement:** `tests/Architecture/StorefrontRevalidationTest.php` pins the enum against a frozen copy of the storefront's allowlist and checks the dispatch inventory, so drift or a forgotten dispatch fails the suite instead of silently serving stale content. See [ADR 0019](../adr/0019-storefront-revalidation-is-an-explicit-outbound-side-effect.md).

### FullTextSearchProvider (`app/Providers/FullTextSearchProvider.php`)
- **Purpose:** Registers database-agnostic full-text search macros for Eloquent builders.
- **Macros:**
  - `fullTextSearch(array|string $columns, string $value, ?string $scoreAs = null)`: Chooses PGroonga, native PostgreSQL, MySQL MATCH AGAINST, or LIKE fallbacks, optionally selecting a score column
  - `orFullTextSearch(...)`: Convenience wrapper for grouped OR full-text clauses
  - `orderByScore(string $column = 'score', string $direction = 'desc')`: Adds score ordering when PGroonga is active
  - `selectScore(string $column = 'score', string $table = '')`: Appends score selection for PGroonga-powered queries
  - `withPgroonga()`: A marker only. It no longer emits anything: it used to add `WHERE use_pgroonga()` so queries matched the partial predicate on the PGroonga indexes, and since those indexes are now plain and the helper is retired, there is no predicate to match. Call sites keep it as a statement of intent.
- **Dependency:** Resolves `SearchEngineService` and uses `usesPgroonga()` to decide between the PGroonga path and the native `whereFullText()` fallback; scoring and score-ordering are no-ops when PGroonga is not the engine. `GlobalSearchService` and `ProductSearch` resolve the same service for their Typesense checks, so one answer drives both engines.
- **Limitation (deliberate, out of scope):** when the engine is not PGroonga, the `whereFullText()` fallback compiles `to_tsvector(...)` with **no GIN index** behind it, so it is correct but unindexed. It is a degradation path, not a fast one.

### Payment Services (`app/Services/Payment/`)

#### PaymentTransactionReferenceService (`app/Services/PaymentTransactionReferenceService.php`)
- **Purpose:** Generates cryptographically secure positive numeric strings in the signed 64-bit `long` range (1–9223372036854775807), shared by Mellat (`orderId`) and Digipay (`providerId`), wallet, and simulator processors. PHP runs on 64-bit infrastructure.
- **Methods:**
  - `generate(): string`: Uses PHP `Random\Randomizer` with its default secure engine. Does not derive references from database contents, time, or a configurable starting number; resetting the application database does not restart a sequence. Random collisions remain possible.
  - `generateFor(Payment): PaymentTransaction`: Saves an INITIATED attempt before gateway contact, retaining per-payment attempt numbering, initiation time, IP and user agent. The existing database unique constraint rejects local collisions; allocation retries in separate transactions up to three times, then propagates the unique-constraint exception. `generate()` alone does not reserve its result.
- **Gateway failures:** Mellat's explicit duplicate response 41 triggers a fresh saved attempt, with at most three gateway requests total. Connection failures and other gateway errors are not automatically retried. See the Mellat processor entry for bookkeeping.

#### PaymentProcessorContract (`app/Contracts/Payment/PaymentProcessorContract.php`)
- **`process(Payment $payment): PaymentProcessResultData`**: Processes a pre-created Payment record. Payment is created by `PreparePendingPaymentAction` before processing. Returns redirect info or completion result.
- **`verify(Payment $payment, array $callbackData): Payment`**: Verifies payment after gateway callback.

### OtpManagerService (`app/Services/OtpManagerService.php`)
- **Purpose:** Manages OTP generation, validation, attempt limiting and delivery
- **Public Methods:**
  - `send(string $identifier, string $guard, ?OtpTypeInterface $type = null, array $params = []): SentOtpDto`: Generates a code, stores it and dispatches `OtpPrepared`
  - `sendAndRetryCheck(...)`: Sends only when the stored marker is older than `config('otp.waiting_time')`, otherwise throws a throttle `ValidationException`
  - `verify(string $identifier, string $guard, int $otp, string $trackingCode, ?OtpTypeInterface $type = null): bool`: One-time check of code and tracking code, run inside a native `Cache::lock()`
  - `getVerifyCode()`, `deleteVerifyCode()`, `getSentAt()`, `isVerifyCodeHasBeenSent()`: Read, delete and inspect the stored code and its send marker
  - `cacheParams(string $identifier, string $guard, ?OtpTypeInterface $type = null): array`: The named-parameter triple every OTP registry key resolves against — the single home for it, shared by the service, the model factories and the test helper
- **Storage:** Codes, send markers and verify-attempt counters go through the `CacheStore` gateway under `CacheKey::OtpValue`, `CacheKey::OtpMarker` and `CacheKey::OtpAttempts`, keyed by identifier, guard and OTP type. The registry declares their lifetimes, sourcing the business-tunable values from `config('otp.ttl_seconds')`, `config('otp.marker_ttl_seconds')` and `config('otp.verify_attempt_window_seconds')`. Locks are deliberately not wrapped — they stay on Laravel's native `Cache::lock()`.
- **Hardening:**
  - Resend throttled per identifier by the send marker (`config('otp.waiting_time')`, default 10 seconds)
  - Codes are one-time-use; a failed verify increments the attempt counter, and exceeding `config('otp.max_verify_attempts')` deletes the code and throws
  - Expiry is decided from the marker timestamp plus the `CacheKey::OtpValue` lifetime, so the read window and the stored duration cannot drift apart
  - Verify-attempt counting is a read-then-write through the gateway rather than an atomic `Cache::increment()`, which is safe because `verify()` holds the per-key `Cache::lock()` for the whole read-modify-write

### InsufficientWalletBalanceException (`app/Exceptions/Payment/InsufficientWalletBalanceException.php`)
- **Purpose:** Domain exception for wallet balance validation failures
- **Properties:** `availableBalance`, `requiredBalance`, `shortfall`, `orderIncrementId` (nullable)
- **Thrown by:** `WalletPaymentProcessor::process()` when wallet balance is insufficient for payment amount
- **Message:** Localized via `validation.custom.insufficient_wallet_balance` language key
- **Response Metadata:** Includes `error_code`, `available_balance`, `required_balance`, `shortfall`, and `order_id` (when `orderIncrementId` is set) so frontend can retry the failed payment.

### DefaultOtpGenerator (`app/Services/DefaultOtpGenerator.php`)
- **Purpose:** Default implementation of OTP generation
- **Public Methods:**
  - `generate(): string`: Generates random OTP codes
  - `setLength(int $length): self`: Sets OTP code length

### IpPanelSmsService (`app/Services/IpPanelSmsService.php`)
- **Purpose:** SMS delivery service integration; the send path obeys the admin gateway setting
- **Config resolution:** `resolveGatewaySettings()` reads the stored `SettingKeyEnum::SMS_IPPANEL` row through `SettingsService` (secret decrypted on read) and resolves it with `SmsGatewayEnum::resolvedSettings()`, the one precedence rule shared with the admin read path: the stored row wins field-by-field over `config('sms.gateways.ippanel')`, and stored keys the config does not declare are dropped. A key saved through the settings API therefore takes effect on the next send without a deployment; a never-saved gateway keeps its config-derived values. `setApiKey()`/`setFrom()` remain explicit per-instance overrides.
- **Kill switch:** `sendConfig()` blocks the send before any HTTP call when the resolved `enabled` is false, and also when the resolved `api_key` is null/empty or `from` is empty. In both cases the attempt is recorded in `sms_logs` with `SmsLog::STATUS_SKIPPED` (`0`) and a `data.reason` of `SmsSkipReasonEnum::GATEWAY_DISABLED` / `NOT_CONFIGURED`, and the method returns instead of throwing — so a switched-off or misconfigured gateway never fails a queued notification job (login codes included).
- **Sandbox:** reads the single `sandbox` key from the same resolved gateway settings (no `services.ippanel.sand_box`), recording a `Sandbox_*` `sms_logs` row and skipping the HTTP call.
- **Sender selection:** pattern sends use `pattern_from`, text sends use `text_from`, and each falls back to `from` when unset; `setFrom()` overrides both for the instance.
- **Public Methods:**
  - `send(array $to, string $message, string $type = 'custom'): void`: Free-text send; logs the provider response under its HTTP status and rethrows failed responses.
  - `sendPattern(string $pattern, array $parameters, string $to, string $message = '', string $type = 'pattern'): void`: Legacy pattern send; same gating, logging and error behaviour.
  - `sendPatternMessage(PatternRef $pattern, array $values, string $to, string $optionKey): SmsSendResult`: Contract pattern send; maps the pattern's ordered semantic variables to named IPPanel variables.
  - `sendServiceText(string $to, string $text, string $optionKey): SmsSendResult` / `sendBulkText(...)`: Contract text sends; both use the webservice endpoint and differ only in the recorded mechanism.
  - `recordSkipped(array|string $to, string $content, string $type, SmsSkipReasonEnum $reason): void`: Records an attempt the notification-option gate blocked before the gateway was consulted, reusing the gateway's resolved sender so both gates write the same `sms_logs` shape.
  - `setApiKey(string $apiKey): void`, `setFrom(int|string $from): void`: Per-instance credential overrides.

### SmsChannel (`app/Notifications/SmsChannel.php`)
- **Purpose:** The send seam for every SMS notification; the send path obeys the admin notification-option settings.
- **Option gate:** maps the outgoing `SmsMessage::$type` to an `SmsNotificationOptionEnum` through `fromLogType()`. A disabled option records a skip (`SmsSkipReasonEnum::OPTION_DISABLED`) and returns; a non-empty resolved `pattern_code` sends through `IpPanelSmsService::sendPattern()` with the message's `parameters`; an option that is not `isConfigured()` (it requires a pattern but has none) records `PATTERN_MISSING` and returns rather than falling back to custom text (the provider filters it); otherwise an option that is enabled but carries neither a pattern nor free text records `EMPTY_MESSAGE`. A type with no option stays ungated.
- **Refund free text:** `refund_completed` does not require a pattern, so with no `pattern_code` the channel falls back to the free-text `send()` while still honouring a configured pattern when one is present.
- **Settings source:** the raw stored `SettingKeyEnum::SMS_NOTIFICATIONS` map is read through `SettingsService` and each option is resolved with `SmsNotificationOptionEnum::resolve()`, the same precedence the admin read path uses.
- **SmsMessage (`app/Notifications/SmsMessage.php`):** carries `content`, `parameters` (the variables a configured pattern may reference) and `type`. It no longer carries a pattern code: pattern codes live only in the notification-option settings, so `OtpSmsNotification` and `RefundCompletedNotification` declare their variables and type and leave the code to the channel.

### Customer notification pipeline (`app/Notifications/Customer/`, `app/Actions/Notification/`)
- **Types:** `CustomerNotificationTypeEnum` maps each public type key to its translation keys, resource type and optional `SmsNotificationOptionEnum`.
- **Channels:** `CustomerDatabaseChannel` claims and inserts the `notifications` row itself (Laravel's built-in database channel cannot be claimed); `SmsChannel` claims, then resolves the option and sends through `SmsManager`. OTP has no dedupe contract and keeps its previous behavior.
- **Dedupe:** `SendCustomerNotificationAction` claims `notification_deliveries` per `dedupe_key` (`type:resource:id:channel`); `sent`/`skipped` are terminal, `failed` and `pending` older than two minutes are re-claimable. Scope keys include `payment_received:payment:{id}`, `order_completed:order:{id}`, `access_ready:enrollment:{id}` (DB) / `access_ready:order:{id}` (SMS), and `access_expiring:enrollment:{id}:{date}:d{days}`.
- **Triggers:** `PaymentCompletedEvent` → `payment_received` (only `purpose=order`, method not `bank_transfer`, amount > 0); `OrderStatusUpdatedEvent` status `completed` → `order_completed` (auto and admin paths); `OrderPlacedEvent` → `order_placed` (DB only); `PaymentTransactionObserver` → `payment_failed` (DB only, skips `ORDER_CLOSED`/`STUCK_TIMEOUT`); `RefundObserver::created` → `refund_requested`; `RefundCompletedEvent` → `refund_completed` (DB + mail + SMS); `EnrollmentObserver` when `provisioning_status` transitions to `HEALTHY` on an active enrollment → `access_ready` (DB per enrollment, one SMS per order via `NotifyAccessReadyJob` after two minutes); `OrderStatusUpdateListener` schedules `NotifyProvisioningDelayedJob` at +15 min (DB) and +60 min (SMS); `WalletToppedUpEvent` → `wallet_topup`; `OrderStatusUpdatedEvent` cancelled with reason `system`/`admin` → `order_cancelled`; `enrollments:notify-expiring` daily at 09:00 → `access_expiring` (30/7 days).
- **SMS routing:** `SmsManager` resolves the single enabled gateway and refuses to send (logs `ACTIVE_GATEWAY_MISSING`) if more than one is enabled. `instant` options use a pattern when the provider has a code, otherwise service-line text when configured, otherwise skip; `bulk` options use bulk text. The mechanism actually used is recorded on `sms_logs.mechanism`.
- **Bank transfer:** excluded from `payment_received`. Current checkout still auto-completes a bank transfer (see the plan's Phase 0.5 blocker), so bank transfer receives `order_completed` at checkout until that money-flow change lands.

### ResponseService (`app/Services/ResponseService.php`)
- **Purpose:** Centralized API response builder (`apiResponse()->success()`, etc.)
- **Methods:**
  - `success(mixed $data = null, string $message = 'Success', int $code = 200, array $extra = []): JsonResponse` — wraps data in standardized `{data, message, ...extra}` envelope
  - `created(mixed $data = null, string $message = 'Created'): JsonResponse` — shorthand for 201 responses
  - `noContent(): JsonResponse` — 204 No Content
  - `error(string $message, int $code = 400, ?array $errors = null): JsonResponse` — standardized error responses with optional field-level error map
  - `notFound(?string $message = null): JsonResponse` — 404 shorthand
  - `forbidden(?string $message = null): JsonResponse` — 403 shorthand
  - `unauthenticated(?string $message = null): JsonResponse` — 401 shorthand
- **Usage:** All controllers use this service (via `apiResponse()` helper).

## Middleware (`app/Http/Middleware/`)

### AdminAuditMiddleware (`app/Http/Middleware/AdminAuditMiddleware.php`)
- **Purpose:** Comprehensive audit trail for all admin actions, writing `AdminActionLog` records with rich metadata
- **Mechanism:**
  - Snapshots `auth('staff')->id()` before the request runs so endpoints that mutate auth state (logout, token revocation) still resolve the correct actor
  - Skips logging for: `*.index` routes, `admin.select-option.*`, health/status endpoints, GET requests (only POST/PUT/PATCH/DELETE are logged)
  - Resolves resource info from model-bound route parameters (implicit binding covers every model); falls back to explicit param→model mappings (user, wallet, walletCampaign, staff, category, course, teacher, term, seminar, discountPromotion)
  - Action types: `deposit`, `withdrawal`, `adjustment`, `allocation` for wallet routes; CRUD `create`/`bulk_create`/`update`/`delete`/`view` otherwise
- **Risk assessment:** `high` for 5xx responses, all DELETEs, and wallet amounts > 10M Toman; `medium` for wallet amounts > 1M Toman, bulk operations, and actions outside business hours (7 AM–10 PM); `low` otherwise
- **Redaction:** Recursively sanitizes request data (any depth) replacing sensitive keys (`password`, `password_confirmation`, `current_password`, `new_password`, `token`, `api_key`, `secret`) with `[REDACTED]`; uploaded files logged as `[FILE: name]`; payloads over 10KB truncated
- **Metadata:** execution time (ms), memory usage, timestamp, request/response sizes
- **Failure safety:** Logging errors are caught and logged (never break the request)
- **Spreadsheet operations:** The named routes `imports.preview`, `imports.approve`, `exports.create`, and `exports.download` each produce one authenticated staff audit record. Preview/approval remain POST `create`; export generation/download are GET `view`. Bulk run/artifact UUIDs live in metadata, never numeric `resource_id`. Metadata records `operation` (`import_preview`, `import_approve`, `export_create`, `export_download`), registered resource, safe request outcome/failure code, applicable UUID/identity/run status, persisted preview or approval counts, generated filename, export filters/sort and timing/status/risk fields. Approval replay is determined inside the approval transaction after locking the run, explicitly marked, and uses persisted result counts, including when another approval commits while the request waits.
- **Spreadsheet redaction:** These routes bypass the generic request sanitizer and use explicit allowlists. Import row/workbook content and client filenames are omitted; import filenames are generated from resource/run UUID. Export free-text/name/email/mobile/identity filters, unsupported/nested keys, arbitrary query parameters and signed URL signatures are omitted. Only supported categorical filters, valid date bounds, safe locale and supported sort keys are retained. Export row count is captured from the generated worksheet, excluding its heading, without reading the download body. Thrown route failures are rendered by the configured exception handler and audited once; the fallback operational log contains only route and actor ID. Audit persistence failures do not alter operation responses or committed state.

### EnsureAdminNumericIdsMiddleware (`app/Http/Middleware/EnsureAdminNumericIdsMiddleware.php`)
- **Purpose:** Prevents non-numeric IDs on admin routes from triggering DB queries with invalid primary keys
- **Mechanism:** For `api/v1/admin/*` routes, inspects each model type-hinted route parameter; if the parameter binds to the primary key of an integer-keyed model and the value is non-numeric, aborts with 404 before any database query runs

### ProfileCheckMiddleware (`app/Http/Middleware/ProfileCheckMiddleware.php`)
- **Purpose:** Enforces customer profile completion for protected actions
- **Mechanism:** When an authenticated customer has an incomplete profile (`! User::profileCompleted()` — requires `is_profile_completed` flag AND civil ID), returns 403 with localized message and `error_code: PROFILE_INCOMPLETE`; unauthenticated users pass through

## Traits & Utilities

### FakeMediaTrait (`tests/Support/Traits/FakeMediaTrait.php`)
- **Purpose:** Reusable test trait that seeds real uploaded media files from `resources/seed-media/` into the database
- **Behavior:** Copies seed media files to `public/fake-media/`, imports via `MediaUploader::importPath()`, creates 8 media entries (3 video, 5 image variants) for use in feature tests
- **Usage:** Applied in test classes that need real media attachments rather than mock IDs

### ProvisionEnrollmentProviderJob (`app/Jobs/Provisioning/ProvisionEnrollmentProviderJob.php`)
- **Purpose:** Generic canonical provisioning worker — starts a `ProvisioningAttempt`, resolves the provider adapter via `ProvisioningProviderRegistry`, runs `provision()` or `reconcileAccess()`, then records success/failure through `ProvisioningAttemptService`.

### HasMedia Trait — `getAllMedia()` 
- **Method:** `getAllMedia(bool $urlOnly = false, array $onlyTags = []): array` — optional `$onlyTags` parameter filters media by specific tags (e.g., BlogPostCardData uses cover only).
### Bundle availability and review
- `BundleAvailabilityService` evaluates the parent Product/Term and every component Product/PDO/Term, date window, review flag, and component capacity. Temporary publication/date/capacity constraints recover automatically when cleared.
- `BundleAvailabilityPropagationService` invalidates containing Bundle Products after component changes and archives affected Bundle PDOs for material reasons (`base_price_changed`, `delivery_method_changed`, `provider_identifier_changed`, `access_duration_changed`, `product_association_changed`, `term_changed`, `component_archived`). A valid Bundle PDO composition edit is NOT material: `UpdateProductDeliveryOptionAction` only increments `composition_version` and invalidates caches so carts require reconfirmation — it never archives or demands review.
- `ReviewBundleAction` is only valid for Bundle PDOs (guard `bundle_review_only_for_bundles`); it revalidates composition, allocations, publication, and eligibility before clearing review state and incrementing `composition_version`. Because review was demanded by hard-archiving the Bundle PDO, a successful review restores its status to `PUBLISHED`, returning the Bundle to sale. Cart items capture the composition version and checkout rejects stale Bundle references.

## Legacy Data Import (`app/Services/LegacyImport/`)

The `legacy:import` command delegates to `LegacyImportManager` through `LegacyPhaseImporter` and processes phases in dependency order: users, catalog, media, orders, enrollments, content. Users, catalog, and media are implemented; remaining phases report `not implemented` and do not fail the command. `--only=` selects named phases, `--chunk=` controls the source batch size (default 500), and `--dry-run` reads and classifies source rows without writing target rows or files. The media phase accepts `--images-source=` (default `.tmp/legacy-live`) for the staged legacy public-disk tree.

The `legacy` MySQL connection is separate from the target connection. `LegacyUserImporter` reads customers by ID in bounded chunks, writes target rows through the query builder inside chunk and per-row transactions, and explicitly supplies UUIDv7 plus the zero-balance active wallet row normally created by the User observer. No Eloquent events or downstream provisioning run. A row error is captured and processing continues; failed rows are counted and cause a non-zero command exit.

`LegacyCrosswalk` stores the source `customers.id` to target `users.id` mapping in `legacy_import_map`; a mapped source row is skipped on later runs. Phone normalization strips punctuation, recognizes an optional `00` and `98` country prefix only for a 10-digit mobile starting with 9, and converts leading-zero variants to `09xxxxxxxxx`. Invalid non-empty digit strings are retained unchanged and counted in the report. A normalized phone collision maps to the existing target user and records `meta.merged_by_phone=true`. Synthetic `<national_code>@jedu.ir` and empty emails are removed; real emails are lower-cased, and a target email collision is dropped. Only `$2y$` and `$2a$` password hashes are copied. Civil IDs are retained only for 8–10 digits, with duplicates nulled. Timestamps pass a 1900-to-now-plus-one-year guard; birth dates pass a 1900-to-today guard. `phone_verified_at` follows the legacy verified flag; email verification stays null.

`LegacyCatalogImporter` first crosswalks or creates the default vendor and active 1404 term, then imports Persian category translations in parent order. It selects `simple`/`configurable` products whose Persian flat row is published or which occur in legacy order items. Each selected row creates a Course, Product shell with `productable_type=course`, and UUIDv7 ProductDeliveryOption, preserving guarded source timestamps and the complete EAV string map in `products.details_json`. Child rows retain their own identity and inherit only missing descriptive EAV fields from their configurable parent. The source selection returned 347 rows in the verified live DB (the source has 418 rows of these two types total).

Catalog category and product IDs use separate crosswalk entities; PDOs use `product_delivery_options`. Categories are attached to Product morph alias `product`. Teacher records are deduplicated by trimmed name, crosswalked by a stable name hash, and attached through `product_delivery_option_teacher`; because `teachers.user_id` is required and legacy teacher attributes contain no user ID, each new teacher is linked to the first existing target user. Delivery metadata is method-specific: Moodle and Spotplayer use online service fulfillment; otherwise the importer creates an in-person option with the source location or the Qazvin default. After each product row, `ProductPriceService::updatePriceIndex()` writes the price cache/index and `UpdateProductAvailabilityJob::dispatchSync()` refreshes availability. Product row failures roll back to a row savepoint and are reported while the chunk continues. Re-running skips all crosswalked records.

`LegacyMediaImporter` reads `product_images` only for legacy Product IDs present in the catalog crosswalk and whose target Product is backed by a Course. Image rows for products outside that boundary are counted as unmapped skips. It orders each product's rows by `position,id`, rejects absolute/traversal paths and files outside the configured source root, and copies only real `image/*` files no larger than 10 MiB. Files live under `legacy/products/{legacy_product_id}/`; the first usable file attaches to the Course as `cover`, later files as ordered `gallery`, and the cover URL is copied to `courses.thumbnail_url`. Teacher image EAV paths attach as `avatar` media to the deduplicated Teacher and populate `teachers.avatar_url`; customer avatars are not imported. Each successfully imported source path is crosswalked as entity `media`, so reruns skip it. Missing and invalid source files are counted separately from row failures. The EAV teacher image source has no standalone teacher row; the storage directory uses the stable teacher crosswalk legacy key (name hash).

`LegacyStatusMapper` maps legacy order states to `OrderStatusEnum`, genders to `GenderEnum`, national codes to `CivilIdTypeEnum::NATIONAL_CODE`, and known payment names to the closest existing payment case (`mellat` → Mellat gateway, `digipay` → Digipay, `acecr` → bank transfer). Orders, enrollments, and content are not yet imported.

## Spreadsheet Import/Export Engine (`app/Services/ImportExport/`)

Central engine shared by every importable/exportable resource. Resource names resolve only through the fixed registry; no request value is ever turned into a class name.

- **SpreadsheetResourceRegistry** (`app/Services/ImportExport/SpreadsheetResourceRegistry.php`): fixed map of registered handlers. `import($resource)` returns the registered contract or throws `UnknownImportResourceException` (mapped to 404). `users` is registered; the export handler lands with the User export ticket.
- **Contracts** (`app/Contracts/ImportExport/`): `ImportResourceContract` (`resource()`, `columns()`, `exampleRow()`, `providerCapabilities()`, `validateRow()`, `importRow()`, `errorReportFieldLabel()`, `errorReportCode()`, `errorReportMessage()`). `importRow()` returns a safe `ImportRowCommitResult` with the committed resource ID and resource-owned data; the error-report methods expose safe labels, stable codes and value-free localized messages. `validateRow()` accepts a nullable identity key, and `ImportRowResult::create()`/`update()` take required row data first, followed by an optional identity defaulting to null; `invalid()` takes required data and errors before optional identity. Imports without matching omit the key, require only resource-declared headings, and skip engine duplicate-identity checks; request validation and `UserImportResource` still require phone/email for users. Runs persist and return `identity_key=null` for imports without matching. All resource-specific fields, rules, identity decisions, provider flags and report wording stay behind this contract — the engine only knows resource names, columns and row results.
- **SpreadsheetColumnDefinition** (`app/Data/ImportExport/SpreadsheetColumnDefinition.php`): one column = machine `key`, localized `headingKey`, locale-independent `aliases` (English + Persian), `required`, `example` and `guidanceKey`. `headings()` accepts the key, the localized heading and every alias, so the generated template always round-trips.
- **ImportPreviewEngine** (`app/Services/ImportExport/ImportPreviewEngine.php`): reads the first worksheet, requires a heading row plus at least one data row, resolves normalized headings, maps cells to column keys, delegates each row to the resource contract, rejects more than 2000 data rows and when an identity key is selected, rejects duplicate identities inside the file by marking every involved row invalid (`code` = `duplicate_identity`). Errors raised here are `ValidationException` messages under the `file` key. The engine deliberately does not inspect worksheets beyond the first, merged cells or cell formatting: the downloadable template defines the shape and the uploader owns it.
- **HeadingNormalizer** (`app/Services/ImportExport/HeadingNormalizer.php`): folds Persian/Arabic letter variants (`ي`/`ى`/`ك`/alef forms), the zero-width non-joiner (kept as a word boundary), zero-width and bidi control characters, diacritics, Persian/Arabic digits and punctuation before comparison.
- **SpreadsheetImportReader** (`app/Services/ImportExport/SpreadsheetImportReader.php`): the maatwebsite/excel 4.x importable itself (`Import`, `ToArray`, `WithLimit`); `read()` returns the raw rows of the first worksheet with a read limit of `MAX_DATA_ROWS + 2`, so an oversized file is rejected without being read fully.
- **ImportTemplateExport** (`app/Services/ImportExport/ImportTemplateExport.php`): builds the official XLSX template from the same column contract used by validation; enum example values follow the application locale (Persian or English labels); guidance per column explains that either language and raw enum keys are accepted and is written as cell comments (heading row) plus one example row, marked by a comment on `A2`. The example row uses an intentionally invalid civil ID so an unedited template cannot silently create a user.
- **UserImportResource** (`app/Services/ImportExport/Resources/UserImportResource.php`): the User vertical slice — 18 columns (required User fields, optional password, additive `provision_moodle`/`provision_ims`/`provision_niliroom`/`provision_skyroom`), create/update rules, enum values accepted as raw keys or Persian/English labels independently of the application locale (including normalized Arabic letter variants and whitespace), Jalali dates normalized to Gregorian, canonical identity values (phones through `PhoneNumberHelper`, emails lowercased) and phone/email identity matching that never falls back to the other key. Row errors carry stable codes: `required`, `identity_conflict` (`Rule::unique` / `UniqueCivilIdRule`) and `invalid` for everything else. `providerCapabilities()` declares Moodle, IMS, Niliroom and Skyroom through `UserProvisioningProviderEnum`, separate from enrollment providers. SpotPlayer has no standalone account operation and its import heading is rejected.
- **CreateImportPreviewAction** (`app/Actions/Admin/ImportExport/CreateImportPreviewAction.php`): validates the upload, stores it privately under `imports/{run_uuid}/`, persists the Import Run, row snapshots and absolute `artifacts_expires_at` in one transaction (deleting the file if persistence fails) and returns the stable preview envelope. `can_approve` also becomes false at expiry.
- **ApproveImportRunAction** (`app/Actions/Admin/ImportExport/ApproveImportRunAction.php`): serializes approval with a row lock on the Import Run, rejects an expired unapproved preview within that lock, requires `include_valid_rows=true` for partial previews, verifies the private upload checksum, revalidates it against the immutable stored snapshot and target resource IDs, then creates/updates every valid local User in one database transaction. Passwords are recovered only from the private upload and remain in memory; invalid rows are skipped. Approval preserves the preview `data` and `target_resource_id`, stores safe `local_result_data` (including the User ID) and `local_resource_id` separately, and registers one post-commit job for each true provider flag. Rollback dispatches nothing. The approval response has the local counts and queued-operation count; no provider outcomes. Runs with queued work are `processing`; local-only runs are immediately `completed`. Terminal approval starts a fresh configured retention window. Repeated approval returns persisted local counts and the current run status without repeating mutation or dispatch, including after expiry.
- **UserProvisioningProvider / UserProviderRegistry** (`app/Contracts/ImportExport/UserProvisioningProvider.php`, `app/Services/ImportExport/UserProviderRegistry.php`): separate standalone-account capability (`ensureUser(User)`, `canReplay()`), resolved through an explicit server-side map. Moodle/Skyroom reuse find-or-create by provider identity; Niliroom uses its stable `eshop/user-{id}` identity upsert. IMS sends the User profile to `storeStudent` with `update_student=false` and the IMS integer gender (1 male / 2 female); it sends no external UUID because IMS matches students by phone/civil_id. These adapters do not enroll, issue licences, or issue login/join grants. Disabled/unconfigured providers become independent failures.
- **ProvisionImportUserProviderJob / ProvisionImportUserAction** (`app/Jobs/Provisioning/ProvisionImportUserProviderJob.php`, `app/Actions/Admin/ImportExport/ProvisionImportUserAction.php`): processes only approved, valid, requested rows. Serializes one User/provider with an atomic 75-second cache lock; a unique durable account record and stable local `import-user:{localUserId}:{provider}` idempotency/lock key deduplicate successful work across runs. Success is stored before completing the row so queue redelivery cannot create another account. Moodle/Skyroom reconcile on replay; Niliroom upserts. IMS cannot reconcile an uncertain create: connection/server failures or a leftover `processing` account marker require manual verification and are not replayed. Safe transient errors return the row/provider to `queued` and rethrow for automatic retry; three failed attempts end as `retryable_failed`. Permanent failures end as `failed`. Worker failure/timeout finalizes unfinished outcomes with a safe message. Job tries=3, backoff=[60,180] seconds, timeout=60 seconds. Only IMS terminates on its first worker timeout; replay-safe providers recover a leftover processing marker and retry up to the persisted/worker attempt bound. Final retryable worker exhaustion is `retryable_failed`. No raw exception messages or credentials enter the result. `ProviderOutcomeStatusEnum` centralizes pending/failure classification while keeping the persisted and API string values unchanged. A run stays `processing` while any provider is queued/running, then becomes `completed` or `completed_with_provider_failures`; provider failure never rolls back local users.
- **GetImportRunAction / BuildImportErrorReportAction / DownloadImportErrorsAction** (`app/Actions/Admin/ImportExport/`): polling returns preview or committed resource data, independently safe provider outcomes and counters; after expiry it keeps original summary/status/provider counts but returns empty row data/errors and null report metadata. Validation errors are converted to value-free localized messages behind the resource contract. It builds/reuses a private XLSX from persisted validation/provider outcomes under the Import Run row lock and refuses expired runs. Invalid rows qualify immediately; provider failures qualify only after processing ends. Workbook cells use only safe field labels, stable error codes and generic localized messages, never stored raw messages or resource values. Its fingerprint changes with report content; metadata is published only after a successful file write, and polling treats generation failure as unavailable. Replacement or removal deletes the previous report under the run lock before changing its stored reference; deletion failure preserves that reference and fingerprint for a later polling or expiry-cleanup retry. The authenticated download uses the same `imports.results` permission. See [API interfaces](DIGEST_API_INTERFACES.md#importexport-controllers-apphttpcontrollersapiadminimportexport) and [data models](DIGEST_DATA_MODELS.md#importexportartifact-appmodelsimportexportartifact).
- **BuildImportTemplateAction** (`app/Actions/Admin/ImportExport/BuildImportTemplateAction.php`): streams the generated template as `{resource}-import-template.xlsx`.
- **UserQueryDefinition** (`app/Services/ImportExport/UserQueryDefinition.php`): shared User list/export query. Allowed filters: combined first/last `name`, partial `email`, `phone`, `civil_id`, exact `civil_id_type`, related `wallet_status`, inclusive Jalali `date_of_birth_from`/`date_of_birth_to`. Allowed sorts: `first_name`, `last_name`, `email`, `phone`, `civil_id`, `civil_id_type`, `date_of_birth` (prefix `-` for descending). Eager-loads wallet and appends ascending `users.id` for deterministic ties/default order. List alone paginates; export uses all matching rows.
- **ExportResourceContract / UserExportResource / ResourceSpreadsheetExport**: the fixed registry separately resolves export handlers; User owns authorization, query and a safe explicit ordered column allowlist: `id`, `first_name`, `last_name`, `phone`, `email`, `phone2`, `civil_id`, `civil_id_type`, `date_of_birth`, `father_name`, `gender`, `education_level`, `field_of_study`, `education_status`, `created_at`, `updated_at`. No passwords, reset/access tokens, credentials or provider internals are selected or emitted. Civil ID type, gender and education enums use requested `fa`/`en` translations; Verta formats birth dates as `Y-m-d`, timestamps as `Y-m-d H:i:s`, all Jalali. Null values remain blank. The generic Excel 4.x `FromQuery` adapter chunks the query and binds cells as strings, preserving leading-zero identifiers and literal formula-like profile text. Headings are localized display labels resolved by the resource contract through `headings($locale)`; User reuses `imports.columns` translations, including ID and creation/update timestamps. Headings and enum labels use the same requested locale (`fa`/`en`), defaulting to the application locale.
- **CreateExportAction / DownloadExportAction / CleanupImportExportArtifactsCommand** (`app/Actions/Admin/ImportExport/`, `app/Console/Commands/ImportExport/`): exports are private XLSX files at `exports/{resource}/{uuid}.xlsx`, inventoried with an absolute expiry. The signed URL lifetime matches the stored configured deadline (default 24 hours); download rechecks permission, inventory expiry and exact path. Expired exports are rejected immediately, then physically deleted in bounded batches. Hourly cleanup has scheduler overlap protection and locks each run while deleting upload/report files and scrubbing the original filename, row identity/data/errors/local result/provider messages. Successful cleanup sets `artifacts_redacted_at` so completed runs leave later batches. Failed storage deletion preserves references and sets a retry deadline, allowing untouched expired artifacts to be processed first. Jobs and report publication share the run lock. Active provider runs are skipped; when they become terminal, retention starts fresh. See [API interfaces](DIGEST_API_INTERFACES.md#importexport-controllers-apphttpcontrollersapiadminimportexport) and [schema](DIGEST_SCHEMA.md#import_export_artifacts).

Permissions: `imports.preview` (validate an upload), `imports.template` (download a template), `imports.approve` (atomically commit valid local rows), and `imports.results` (poll a run) via `ImportRunPolicy`. Preview, approval, export generation and export download are audited by the existing `AdminAuditMiddleware` under the spreadsheet-specific allowlist above. Other GET requests retain the middleware's existing skip behavior. Export permission is `users.export` via `UserPolicy`, independent of list and import permissions.
