# Digest: Data Models & Relationships

Reference for uploaded-doc chat: model purpose, relationships, casts, and helpers. Read affected model sections. Column/index/constraint details in `DIGEST_SCHEMA.md` when uploaded. Code paths identify locations; repo access optional. Missing details → flag gap. Reading guide: `CODEBASE_DIGEST.md` when uploaded.

### User (`app/Models/User.php`)
- **Purpose:** Customer accounts for the e-commerce platform
- **Key Fields:** `uuid`, `first_name`, `last_name`, `email`, `phone`, `password`, `civil_id`, `civil_id_type`, `date_of_birth`, `gender`, `education_level`, `avatar_url`
- **Relationships:** 
  - `hasOne(Teacher::class)` - teacherData
  - `hasMany(Enrollment::class, 'customer_id')` - enrollments
  - `hasOne(Wallet::class)` - wallet
  - `hasMany(Review::class)` - reviews
  - `hasOne(Cart::class)` - cart
  - `hasMany(Order::class, 'customer_id')` - orders
  - `hasMany(UserDevice::class)` - devices
  - `hasMany(ProviderIdentity::class)` - providerIdentities (one row per provider; see [ProviderIdentity](#provideridentity-appmodelsprovideridentityphp))
- **Helper Methods:** `hasSetPassword(): bool`, `profileCompleted(): bool` (requires non-null first name, last name, email, civil ID, civil ID type, date of birth and father's name; no persisted completion flag), `routeNotificationForSms($notification): string` (returns phone)
- **Casts:** `civil_id_type` cast to `CivilIdTypeEnum`
- **Civil ID storage:** the `civil_id` setter trims surrounding whitespace and uppercases ASCII letters; passport numbers are case-insensitive, so storage is canonical regardless of the submitted casing. On PostgreSQL, uniqueness is enforced on `(civil_id_type, jedu_canonical_civil_id(civil_id))` (see `DIGEST_SCHEMA.md`), which also folds digits, dashes and whitespace; on MySQL/SQLite the application rule performs the same comparison and the raw unique constraint remains.
- **Guard:** `user` (Sanctum authentication)

### Staff (`app/Models/Staff.php`)
- **Purpose:** Admin users with role-based permissions
- **Key Fields:** `name`, `email`, `password`, permission-related fields
- **Relationships:** 
  - Uses Spatie Permission package for roles/permissions
  - `hasMany(AdminActionLog::class, 'admin_id')` - actionLogs
- **Guard:** `staff` (Sanctum authentication)

### PersonalAccessToken (`app/Models/PersonalAccessToken.php`)
- **Purpose:** Sanctum token model override with lookup caching
- **Key Fields:** inherits Sanctum `personal_access_tokens` columns; token stored hashed
- **Special Features:** `findToken()` caches token lookups through the `CacheStore` gateway under `CacheKey::AccessToken` (`{sha256(plainToken)}`, 360s, `_null_` sentinel for misses); `getTokenableAttribute()` caches the polymorphic User/Staff resolution per environment under `CacheKey::Tokenable` (`{id}`, `{env}`, 360s); `save()` skips the database write when the only dirty attributes are `last_used_at`/`updated_at` (activity heartbeat does not hit storage). User and Staff profile/avatar write paths forget the affected token lookup and tokenable snapshots after their transactions commit.
- **Invalidation:** `forgetCache()` drops both entries for one token and runs from the `deleted` event (logout). `forgetCacheFor(User|Staff $tokenable)` drops them for every token a model owns; account profile/avatar writes call it after commit, while `BanUserAction`, `BanStaffAction`, `DeleteUserAction` and `DeleteStaffAction` snapshot identifiers before their bulk token delete and forget them after commit because bulk deletes fire no model events.
- **Registration:** Bound in `AuthServiceProvider` so Sanctum resolves this class instead of the default token model.

### AdminActionLog (`app/Models/AdminActionLog.php`)
- **Purpose:** Audit trail for admin actions and compliance monitoring
- **Key Fields:** `admin_id`, `action_type`, `resource_type`, `resource_id`, `route_name`, `http_method`, `request_data`, `response_status`, `ip_address`, `user_agent`, `session_id`, `risk_level`, `metadata`
- **Relationships:**
  - `belongsTo(Staff::class, 'admin_id')` - admin
  - `morphTo()` - resource (polymorphic to any audited model)
- **Special Features:** Risk level categorization, wallet action detection, compliance reporting. `admin_id` nullable — system-triggered actions (automated provisioning) have no staff actor.

### Order (`app/Models/Order.php`)
- **Purpose:** Sales transaction records implementing WalletTransactionSourceableContract
- **Key Fields:** `increment_id`, `status`, `cancelled_at` (nullable timestamp), `cancelled_reason` (nullable `OrderCancellationReasonEnum`: `customer | admin | abandoned | system`), `customer_id`, `total_item_count`, `subtotal`, `discount_amount`, `grand_total`, `total_refunded`, `applied_coupon_code`
- **Relationships:**
  - `hasMany(OrderItem::class)` - items
  - `hasMany(OrderItem::class)->whereNull('bundle_purchase_id')` - standaloneItems, the only commercial lines shown in Customer history and the only lines the admin next-payment final-balance panel lists (internal Bundle components never surface)
  - `hasMany(BundlePurchase::class)` - bundlePurchases
  - `hasMany(Payment::class)` - payments
  - `hasMany(Refund::class, 'order_id')` - refunds (every refund row, newest first in the admin payload)
  - `hasMany(Enrollment::class, 'order_id')` - enrollments
  - `belongsTo(User::class, 'customer_id')` - customer
- **Computed Accessors:**
  - `totalProductDiscount()` — sums `product_discount_amount` from all order items via accessor; represents product-level discounts (featured prices, auto-promotions)
  - `totalCartDiscount()` — alias for `discount_amount`; represents cart-level discount (coupon)
  - `totalDiscount()` — sum of `total_product_discount` + `total_cart_discount`
  - `balanceDue()` — `max(grand_total − total_paid, 0)` for an open order and `0` for every closed order (`OrderStatusEnum::closesPaymentAttempts()`: `cancelled`, `failed`, `completed`, `refunded`, `partially_refunded`); the pre-discount catalogue value is never used
  - `totalDeduction()` — sum of `deduction_amount` over the order's COMPLETED refunds, i.e. the fee the shop retained (not money owed back)
  - `unrefundedAmount()` — `max(0, total_paid − total_refunded − total_deduction)`, the only part of the payment genuinely still outstanding; so `total_refunded + total_deduction + unrefunded_amount == total_paid` on a settled order
  - `prepayment_remainder` — persisted at order creation as the sum over standalone `PRE_PAYMENT` lines of `price × qty_ordered − total`; the course value settled outside the e-shop, not a payable balance. Stored so order list/detail payloads never lazy-load items for it.
- **Special Features:** Auto-incrementing order numbers generated via `OrderIncrementIdService` (transaction-safe), payment status calculations, two-layer discount tracking (product-level vs cart-level) with separate exposure via accessors. **Money contract:** `subtotal` is the catalogue value before any discount (standalone base price plus Bundle `base_value`), so `subtotal − total_discount − prepayment_remainder + tax_amount == grand_total`. **Pre-payment model:** a deposit line is billed only its deposit; once paid the order is settled (`balance_due = 0`, `payment_status = paid`) and the rest is `prepayment_remainder`, collected outside the e-shop. `payment_status` derives from refund completeness, not from how much money came back: `refunded` when every commercial line is refunded (`status = refunded`, so a retained deduction does not downgrade it), `partially_refunded` when some lines are; a `cancelled`/`failed` order with no completed payment reports `cancelled` and a `completed` one with none reports `paid` (an admin-settled comp order); `cancelled` for a `cancelled`/`failed` order with no completed payment, and `paid` for a `completed` order with none (an admin-settled comp order); it never stays `pending` on a closed order. There is no separate `overall_payment_status` accessor. **Cancellation metadata:** every transition to CANCELLED goes through `markCancelled(reason)` (or writes the same two fields before save in `OrderStatusService`), recording `cancelled_at` and the internal `cancelled_reason`; a cancelled order is terminal and cannot be reopened. `CancelOrderAction` (through `AbandonOrderLinesAction`, which an admin flip to `failed` and an order created directly as `cancelled`/`failed` also use) closes its still-pending lines only when the order never collected its bill (completed payments below `grand_total`, or a zero bill): when the bill was collected, a pending line is a paid deposit and stays `pending` so the refund actions can reach it. The backfill migration `2026_12_07_164222_backfill_order_receipt_totals` applies the identical predicate to historical `cancelled`/`failed` rows, partially paid ones included. Completed and refunded lines are never rewritten. Rows that predate these columns have both fields null.

### Product (`app/Models/Product.php`)
- **Purpose:** Sellable instances of educational content with polymorphic relationships
- **Key Fields:** `vendor_id`, `productable_id`, `productable_type`, `term_id`, `status`, `is_visible`, `short_name`, `name`, `slug`, `short_description`, `is_featured`, `price_data_cache`, `details_json`, `event_start_at`, `event_ended_at`, denormalized availability snapshot columns: `has_published_delivery_option`, `productable_status`, `is_term_active`, `earliest_registration_start`, `latest_registration_end`, `earliest_availability_start`, `latest_availability_end`, `near_capacity`, `max_capacity_utilization`
- **Relationships:**
  - `morphTo()` - productable (Course, Seminar, DigitalAsset, Bundle)
  - `belongsTo(Vendor::class)` - vendor
  - `belongsTo(Term::class)` - term
  - `hasMany(ProductDeliveryOption::class)` - productDeliveryOptions
  - `hasManyThrough(OrderItem::class, ProductDeliveryOption::class)` - orderItems
  - `belongsToMany(self::class, 'related_products', 'product_id', 'related_product_id')` - relatedProducts (all types)
  - `relatedProductsOfType()` - related products filtered by RELATED type
  - `crossSellProducts()` - related products filtered by CROSS_SELL type
  - `upsellProducts()` - related products filtered by UPSELL type
- **Traits:** Uses `HasCategories`, `HasFactory`, `HasProductListingPresets`, and `Searchable` (aliased `search as scoutSearch`) for taxonomy tagging, database seeding, listing presets, and Scout/Typesense indexing
- **Attribute Scopes (Laravel `#[Scope]`):**
  - `publishedAndVisible()` — published + visible (+ productable/term checks; denormalized when `config('products.availability.use_denormalized')` is on)
  - `hasPublishedDeliveryOption()`, `publishedProductable()`, `activeTerm()` — component availability gates backed by denormalized columns or join-based fallbacks
  - `availabilityStatus(AvailabilityStatusEnum)` — PAST/UPCOMING/ONGOING temporal filter
  - `sortByCapacityUtilization(float $threshold = 0.8)` — orders by near-capacity flag then utilization ratio
  - `forProductables(SupportCollection)` — restricts products to typed `{productable_type, productable_id}` references without allowing IDs from different morph types to collide
  - `ofType(ProductableEnum)`, `inCategory(int)`, `search(?string)` — catalog query helpers
- **Special Features:** Publication-aware scopes combine status, visibility, and availability checks; persisted price snapshots in `price_data_cache`; enum-backed casting for `status` with JSON casting on cached fields; supports product relationships (related, cross-sell, upsell) via pivot table with `relation_type` column. **Denormalized availability snapshot** (`has_published_delivery_option`, `productable_status`, `is_term_active`, `near_capacity`, `max_capacity_utilization`, window boundaries) is maintained by `UpdateProductAvailabilityJob` and used as an optional fast path via `config('products.availability.use_denormalized')` (default true) for `shouldBeSearchable()`, scopes, and search payloads. Search index payload captures availability windows (`earliest_registration_start_ts`, `latest_registration_end_ts`, `earliest_availability_start_ts`, `latest_availability_end_ts`), discount flags, scores, and event timestamps (`earliest_event_start_ts`, `latest_event_ended_ts`) for Typesense and PGroonga powered relevance ordering. **Event date scopes** (`eventEnded()`, `eventNotStarted()`, `eventOngoing()`, `eventNotEnded()`) filter products by temporal event state; `event_start_at`/`event_ended_at` datetime fields with indexes enable efficient querying for event-based products (seminars, workshops). `shouldBeSearchable()` returns true only when product is published, visible, productable published, has published delivery option, and term active (when denormalized mode enabled).

### Course (`app/Models/Course.php`)
- **Purpose:** Educational course definitions and blueprints
- **Key Fields:** `slug`, `thumbnail_url`, `full_name`, `short_name`, `description`, `duration`, `difficulty_level`, `career_prospects_text`, structured `curriculum` (nullable JSON chapter/lesson array), `prerequisites` (nullable rich text), canonical nullable `outcomes` (list of strings), `provides_certificate`, `faq`, `additional_info`, `properties`, review aggregates (`review_count`, `average_rating`), `meta_title`, `meta_description`, `meta_keywords`, `status`
- **Relationships:** 
  - Polymorphic relationship as `productable` to Product
  - `hasMany(Review::class, 'reviewable_id')` - reviews (polymorphic)
  - `morphToMany(DigitalAsset::class, 'assetable')` - digitalAssets
  - `morphToMany(BlogPost::class, 'productable', 'blog_post_productables')` - blogPosts
  - `morphToMany(Category::class, 'categorizable', 'categorizables')` - categories
- **Traits:** Uses `HasMedia`, `HasReview`, `IsProductable`, and `Mediable` to centralize media handling, review aggregation (auto-maintained `review_count`/`average_rating`), and polymorphic product binding
- **Special Features:** Implements `ProductableContract` and `ReviewableContract`; participates in review aggregation events to keep cached review metrics synchronized; enum-backed casting for publication status and difficulty level; exposes course FAQs and certificate availability for storefront detail payloads

### Seminar (`app/Models/Seminar.php`)
- **Purpose:** One-off educational events
- **Key Fields:** `full_name`, `short_name`, `subtitle`, `slug`, `thumbnail_url`, `description`, structured `curriculum` (nullable JSON chapter/lesson array), canonical nullable `outcomes` (list of strings), `target_audience`, `prerequisites`, `promo_video_external_url`, `estimated_duration_desc`, `difficulty_level`, `provides_certificate`, `faq`, `keywords`, review aggregates (`review_count`, `average_rating`), `meta_title`, `meta_description`, `meta_keywords`, `status`
- **Relationships:** 
  - Polymorphic relationship as `productable` to Product
  - `hasMany(Review::class, 'reviewable_id')` - reviews (polymorphic)
  - `morphToMany(BlogPost::class, 'productable', 'blog_post_productables')` - blogPosts
- **Traits:** Combines `HasAssets`, `HasAuditor`, `HasCategories`, `HasMedia`, `HasReview`, `IsProductable`, and `Mediable` to manage attached resources, audit data, categories, and review aggregates
- **Special Features:** Curriculum structure uses canonical `curriculum` (chapters with lessons) and `outcomes` (list of strings); difficulty level aligns with `CourseDifficultyLevelEnum` for catalog-wide filtering

### DigitalAsset (`app/Models/DigitalAsset.php`)
- **Purpose:** Standalone digital products (PDFs, videos, etc.)
- **Key Fields:** `short_name`, `full_name`, `slug`, `thumbnail_url`, `description`, `version`, `page_count`, `duration_seconds`, `is_attachable_to_course`, `difficulty_level`, structured `curriculum` (nullable JSON chapter/lesson array), `provides_certificate`, `faq`, review aggregates (`review_count`, `average_rating`), `keywords`, `meta_title`, `meta_description`, `meta_keywords`, `published_at`, canonical nullable `outcomes` (list of strings, no legacy outcomes column), `status`
- **Relationships:** 
  - Polymorphic relationship as `productable` to Product
  - `morphToMany(Category::class, 'categorizable', 'categorizables')` - categories
  - `morphedByMany(Course::class, 'assetable')` - courses
- **Traits:** Uses `HasMedia`, `HasReview`, `IsProductable`, and `Mediable` for media, review aggregation, and polymorphic bindings
- **Special Features:** Name split into `short_name` (max 100 chars) and `full_name` (max 191 chars) for display flexibility; difficulty level, FAQs, and certificate availability mirror course semantics for unified storefront filtering

### ProductDeliveryOption (`app/Models/ProductDeliveryOption.php`)
- **Purpose:** Specific purchase/delivery methods per product with pricing
- **Key Fields:** `uuid` (UUID v7 auto-generated), `sku` (optional, auto-generated if not provided), `name`, nullable `short_label`, `sort_order` (integer, default 0), `is_recommended` (boolean, default false), `price`, `capacity`, `enrolled_count`, `reserved_count`, `status`, `fulfillment_type`, `delivery_method`, `is_prepayment_available`, `prepayment_amount`, `is_featured`, `featured_price`, `featured_price_start_date`, `featured_price_end_date`, `registration_start_date`, `registration_end_date`, `available_from`, `available_to`, `access_days` (access duration in days from the Enrollment's access start — the source of a duration-derived access end when staff set no `access_end_date`; null means unlimited; the **only** catalog-level access rule — `details_json` carries no absolute enrollment dates), `survey_required`, nullable `survey_url`, `details_json`
- **Relationships:**
  - `belongsTo(Product::class)` - product
  - `hasMany(ProductDeliveryOptionDiscountPrice::class)` - discountPrices
  - `belongsToMany(Teacher::class, 'product_delivery_option_teacher')` - teachers
  - `hasMany(Enrollment::class, 'product_delivery_option_id')` - enrollments
  - `hasMany(OrderItem::class)` - orderItems
  - `belongsToMany(ProductDeliveryOption::class, 'bundle_components')` - bundleComponents (pivot: allocation)
  - `belongsToMany(ProductDeliveryOption::class, 'bundle_components')` - bundleParents (inverse pivot)
- **Special Features:** UUID for external references, SKU auto-generation via `SkuGeneratorService` when not provided, and monotonic `composition_version` for Bundle PDO composition changes. Bundle PDOs use `fulfillment_type=composite`, `delivery_method=bundle`, empty details, `is_prepayment_available=false`, and `prepayment_amount=null`; create/update normalizes these structural invariants server-side. They atomically persist component allocations. Capacity tracking is backed by the persisted `enrolled_count` column (no more runtime `withCount`), and `discountPrice` evaluates active discount windows. **Capacity reservations:** `reserved_count` holds seats held by PENDING orders; committed seats = `enrolled_count + reserved_count`, and capacity validity checks compare `capacity > (enrolled_count + reserved_count)`. Reservations are managed by `ProductReservationService` (`reserve`/`consume`/`release`).
  Course/Seminar PDOs default to required surveys through the administrative create flow; pre-existing rows migrate as optional. Requirement and URL are independent per PDO. Bundle and Digital Asset survey gating are unsupported; explicit settings are rejected with validation errors, while omitted fields remain compatible.
  Bundle PDOs also carry `bundle_review_required_at` and stable `bundle_review_reasons`. Material component changes archive containing Bundle PDOs and require the explicit staff review action before the review flag can be cleared. Bundle availability uses the least remaining finite component capacity; unlimited components do not cap the offer. Reservations for Bundle purchases are stored on component PDOs, never on the parent.

### Bundle (`app/Models/Bundle.php`)
- **Purpose:** Productable bundle definition whose Product PDO orchestrates fulfillment through component PDOs.
- **Key Fields:** `slug`, `full_name`, `short_name`, `description`, `thumbnail_url`, `properties`, `additional_info`, `faq`, `status`, `created_by`
- **Relationships:** `morphToMany(Category::class, 'categorizable')` - categories; polymorphic `productable` relation from Product
- **Traits:** Uses `IsProductable`, `HasCategories`, `HasMedia`, and `Mediable`
- **Special Features:** Bundle publication requires every component Product and PDO to be published; bundles do not expose difficulty or virtuality and are excluded from delivery-method promotion selectors.

### LearningPath (`app/Models/LearningPath.php`)
- **Purpose:** Non-commercial, staff-authored aggregate that sequences existing Course, Seminar, and DigitalAsset productable references for a guided learning experience.
- **Key Fields:** `title`, unique editable `slug`, `description`, required `introduction_title`/`introduction_description`, required `conclusion_title`/`conclusion_description`, denormalized nullable `thumbnail_url` (the first submitted `cover` media URL used by shop cards), optional `meta_title`/`meta_description`/`meta_keywords`, `display_order`, and lifecycle `status` (`draft`, `published`, `archived`).
- **Relationships:**
  - `hasMany(LearningPathStep::class)` - ordered `steps` (position ascending)
  - Mediable media relation through `HasMedia`/`Mediable`; the admin contract requires `cover` and `gallery` media ID arrays and returns those groups, while shop detail returns their URL-only projection
- **Special Features:** The aggregate is not a `Productable`, does not own Products or ProductDeliveryOptions, and has no cart, checkout, purchase, or enrollment behavior. Drafts may have zero steps; publication requires at least one ordered step but does not require the referenced offerings to be published or purchasable. Lifecycle transitions are `draft -> published -> archived`; a non-draft path cannot return to draft, a draft cannot be archived directly, and an archived path cannot be reopened. A never-published draft can be deleted; published and archived deletion is rejected. Referenced Course, Seminar, and DigitalAsset records cannot be deleted until their path references are removed.

### LearningPathStep (`app/Models/LearningPathStep.php`)
- **Purpose:** Ordered editorial node owned by a LearningPath.
- **Key Fields:** `learning_path_id`, contiguous `position` starting at 1, `productable_type`, `productable_id`, required editorial `title` and `description`.
- **Relationships:**
  - `belongsTo(LearningPath::class)` - learningPath
  - `morphTo()` - productable reference restricted by validation to Course, Seminar, or DigitalAsset
- **Special Features:** The reference stores only the stable polymorphic type/id; the same productable may be reused by different paths but may occur only once within one path. DB unique constraints enforce per-path positions and references, and the indexed reference columns support deletion guards on the referenced productables.

### BundleComponent (`app/Models/BundleComponent.php`)
- **Purpose:** Pivot model linking a parent Bundle PDO to each component PDO and storing the component's price allocation.
- **Key Fields:** `bundle_product_delivery_option_id`, `component_product_delivery_option_id`, `allocation`
- **Relationships:** Belongs to both the parent and component `ProductDeliveryOption` models; exact duplicate component PDO references are prevented by a unique constraint.

### Cart (`app/Models/Cart.php`)
- **Purpose:** Persistent shopping carts for both authenticated customers and guest sessions
- **Key Fields:** `user_id` (nullable), `guest_token` (UUID), `applied_coupon_code`
- **Relationships:**
  - `belongsTo(User::class)` - user
  - `hasMany(CartItem::class)` - items
- **Special Features:** Supports guest checkout via `guest_token`, enables post-login cart merges, and stores coupon context at the cart level

### CartItem (`app/Models/CartItem.php`)
- **Purpose:** Itemized cart entries representing specific `ProductDeliveryOption` selections
- **Key Fields:** `cart_id`, `product_delivery_option_id`, `payment_type`, `quantity`
- **Relationships:**
  - `belongsTo(Cart::class)` - cart
  - `belongsTo(ProductDeliveryOption::class)` - productDeliveryOption
- **Special Features:** Casts `payment_type` to `OrderItemPaymentTypeEnum`, enforces uniqueness per cart/delivery option, and tracks multi-seat `quantity`

### ProductDeliveryOptionDiscountPrice (`app/Models/ProductDeliveryOptionDiscountPrice.php`)
 - **Key Fields:** `product_delivery_option_id`, `discount_promotion_id`, `discounted_price`, `starts_at`, `ends_at`, discount metadata
  - `belongsTo(ProductDeliveryOption::class)` - productDeliveryOption
  - `belongsTo(DiscountPromotion::class)` - discountPromotion

### OrderItem (`app/Models/OrderItem.php`)
- **Purpose:** Individual line items within orders
- **Key Fields:** `order_id`, nullable `product_delivery_option_id`, `product_data_snapshot_json`, `qty_ordered`, `status`, `price`, `total`, `discount_amount`, `pricing_metadata`
- **Relationships:**
  - `belongsTo(Order::class)` - order
  - `belongsTo(BundlePurchase::class)` - bundlePurchase (nullable; populated only for internal Bundle component lines)
  - `belongsTo(ProductDeliveryOption::class)` - productDeliveryOption
  - `hasOne(Enrollment::class)` - enrollment
  - `hasMany(Refund::class)` - refunds
- **Computed Accessors:**
  - `originalPrice()` — base price from `pricing_metadata['original_price']`, falls back to `price` column
  - `productDiscountAmount()` — product-level discount from `pricing_metadata['discount_amount']` multiplied by `qty_ordered`; zero for pre-payment items
  - `totalDiscountAmount()` — sum of `product_discount_amount` + `discount_amount` (cart-level coupon)
- **Special Features:** Immutable checkout pricing snapshot: `pricing_metadata` stores `{original_price, base_price_amount, paid_amount, product_discount_amount, cart_discount_amount, total_discount_amount, discount_type, discount_amount, discount_percentage}`. IMS provisioning and refunds use `base_price_amount`, `paid_amount`, and `total_discount_amount`; the parent completed payment is only an existence gate. The `price` column always stores the base price from `product_delivery_option.price` with no discounts applied. Pre-payment items receive zero discount values in `pricing_metadata`; a **gift** line also stores `discount_amount = 0` (and no product discount type/percentage) because its 100 % markdown is the cart-level `discount_amount` column, and `productDiscountAmount()` reads the metadata key `discount_amount`, not `product_discount_amount`. Rows that predate the snapshot have neither key: `base_price_amount` falls back to `price × qty_ordered` and `paid_amount` falls back to the line's `total`, while an explicit `0` in the snapshot stays `0` (nothing was paid for that line).
- **Historical course line:** Historical enrollment rows still require a real Order and OrderItem. The OrderItem has a null PDO and its `product_data_snapshot_json.historical_course` is the frozen course identity/access snapshot (`name`, `short_name`, `delivery_method`, `fulfillment_type`, `price`, `details_json`, `legacy_product_id`, UUID). It is nested inside the existing immutable purchase snapshot; no Course, Product, or PDO is fabricated. For historical SpotPlayer, `details_json.spot_id` remains snapshot metadata while `provisioning_data.providers.spotplayer` is normalized to successful `data.license_id` and absolute `data.player_url`; no license key or root `spot_license` payload is imported. See [Enrollment](#enrollment-appmodelsenrollmentphp) and the [schema](DIGEST_SCHEMA.md#table-order_items).

### BundlePurchase (`app/Models/BundlePurchase.php`)
- **Purpose:** Immutable Customer-facing commercial record for one purchased Bundle PDO.
- **Key Fields:** `order_id`, `product_delivery_option_id`, parent Bundle/Product names, PDO name/SKU, `base_value`, `selling_price`, `composition_version`, `checkout_status`, `product_data_snapshot_json`.
- **Relationships:** `belongsTo(Order::class)`, `belongsTo(ProductDeliveryOption::class)`, and `hasMany(OrderItem::class)` as component lines.
- **Special Features:** Its derived `status` (accessor, `BundlePurchaseStatusEnum`) is a deterministic function of the owning Order payment state and every component OrderItem status, its Enrollment lifecycle status, the Enrollment's aggregate provisioning health, and — once refunded — the per-component revocation state. Reachable values: `pending_payment`, `provisioning`, `active`, `partially_failed`, `failed`, `revocation_pending` (a refunded component's external provider access is not yet fully revoked), `refunded` (every required component revocation succeeded), and `cancelled` (unpaid order cancelled before payment). A Bundle Purchase owns no parent Order Item or Enrollment; internal components snapshot their base price, paid allocation, and Bundle discount in `pricing_metadata`. Component Enrollments are created at checkout (`awaiting_payment`) by `CreateBundlePurchaseAction`, then activated and provisioned through the ordinary payment/provider pipeline exactly like standalone Enrollments.

### Enrollment (`app/Models/Enrollment.php`)
- **Purpose:** Student access records linking customers to purchased delivery options
- **Historical course:** `EnrollmentCourseResolver` resolves every enrollment to one `ResolvedEnrollmentCourse` from exactly one source: its live `productDeliveryOption` (selected by `product_delivery_option_id`) or, when that key is null, the required `orderItem` array at `product_data_snapshot_json.historical_course`. A missing source or both sources raise `InvalidEnrollmentCourseSourceException`; the resolver exposes uniform course facts and capabilities without leaking the raw snapshot. The normal live-option relations remain null for historical rows. `EnrollmentManagementPolicy` derives managed-provisioning eligibility from the resolved source; historical rows keep required Order, OrderItem, and customer links and do not point at catalog rows.
- **Key Fields:** `uuid`, `order_id`, `order_item_id`, `customer_id`, nullable `product_delivery_option_id`, `enrollment_status` (`awaiting_payment | active | suspended | expired | cancelled`), `access_start_date`, `access_end_date`, `survey_completed_at` (nullable timestamp, set once by an authenticated Porsline submission for an exact eligible Enrollment), `survey_token` (nullable Laravel-encrypted bearer token, hidden from serialization), `survey_token_digest` (nullable unique SHA-256 lookup digest), `provisioning_data` (JSONB per-provider execution data), `provisioning_plan` (non-null versioned JSONB provider applicability/readiness snapshot), `provisioning_status` (aggregate provisioning health), `revocation_status` (`pending | failed | manual_action_required | revoked`, nullable — set by the refund/revocation flow for any refunded Enrollment)
- **Survey Token Lifecycle:** New Eloquent-created Enrollments receive a 256-bit random token. Existing records and DemoSeeder's raw inserts initialize lazily through `GenerateEnrollmentSurveyUrlAction`; it serializes first creation with a row lock. The token ciphertext and digest are hidden from ordinary model serialization.
- **Relationships:**
  - `belongsTo(User::class, 'customer_id')` - customer
  - `belongsTo(Order::class)` - order
  - `belongsTo(OrderItem::class)` - orderItem
  - `belongsTo(ProductDeliveryOption::class, 'product_delivery_option_id')` - productDeliveryOption
  - `hasOneThrough(Product::class, ProductDeliveryOption::class)` - product
- Historical rows deliberately do not dispatch occupancy recounts, run provisioning/reconciliation, or act as catalog capacity. Their access behavior and manual revocation boundary are documented in [Enrollment Access State](DIGEST_CORE_LOGIC.md#historical-course-enrollments) and [student/admin contracts](DIGEST_API_INTERFACES.md#student-dashboard-shopstudent).
- **Special Features:** UUID (`uuid7`) generation on create for external references; `ProvisioningPlanResolver` creates the canonical versioned provider matrix; enum-backed `enrollment_status` and `provisioning_status`; date casting for the access dates. `AccessWindowResolver` turns `access_start_date`, `access_end_date`, and the delivery option's `access_days` into one effective `AccessWindow` (start of day to end of day, Tehran; `access_end_date` null with a duration set still yields an end; all three absent means unlimited), which is both granted at the provisioning provider and shown to the student; JSON provisioning payloads and plan snapshots. Payment grants the local entitlement (`ACTIVE`) immediately; occupying statuses are `ACTIVE` and `SUSPENDED`, so a paid Customer's seat stays reserved even while provisioning is pending or degraded. Dispatches `EnrollmentStatusChanged` on save/delete to keep projections synchronized. Dispatch is narrowed to occupancy-relevant changes only — the event fires when the enrollment is newly created or when `enrollment_status`/`product_delivery_option_id` change; access-date, notes, and provisioning metadata updates do not dispatch (they do not affect `enrolled_count`/availability). `provisioning_data` carries a per-provider outcome status (`success | failed | manual_action_required | waived`, via `ProvisioningOutcomeStatusEnum`), the provider's typed `ProvisioningReference` stored as its complete `toArray()` under `providers.<provider>.data`, the granted `providers.<provider>.window` (`{start, end}`, ISO-8601 UTC or null; null end = unlimited), a `reconciliation` block (`{status: in_progress|succeeded|failed|manual_action_required|not_applicable}`) written by access-reconciliation attempts, and a top-level `revocation.providers.<provider>` audit block (`{status: revoked, attempt_sequence, data, revoked_at}`) written by the revocation flow for any refunded Enrollment — kept outside `providers.<provider>` so provisioning/reconciliation writes cannot clobber it. Global external enrollment identifiers are removed — identifiers are provider-scoped. Helpers `isRevocationComplete()` / `hasIncompleteRevocation()` expose the revocation lifecycle. `dispatchableProviderKeys()` / `canRetryProvisioning()` expose the sorted retry contract set: every planned provider when `provisioning_data` is null (never attempted), otherwise planned providers whose snapshot outcome is `failed`/`manual_action_required`; an empty set means retry is not offered and the endpoint rejects it. The `provisioning_summary` accessor embeds that same set as `retryable` / `retryable_providers`.

### ProvisioningAttempt (`app/Models/ProvisioningAttempt.php`)
- **Purpose:** Durable lifecycle record for one queued provider execution.
- **Key Fields:** `uuid`, `enrollment_id`, `provider`, `trigger`, `status`, `sequence`, `retryable`, safe failure fields/metadata, `correlation_id`, optional `staff_id`, and lifecycle timestamps.
- **Relationships:** `belongsTo(Enrollment)` and optional `belongsTo(Staff)`.
- **Special Features:** Attempts use the provider adapter boundary and generic queued job (`ProvisionEnrollmentProviderJob`); attempt and enrollment updates are serialized with row locks, while provider HTTP calls execute outside those locks. The adapter's typed `ProvisioningReference::toArray()` and the granted `AccessWindow` are written to enrollment provisioning data; no reference key allow-list exists. Access-reconciliation attempts are identified by `failure_metadata.kind = access_reconciliation` and never degrade the local lifecycle status — they only update `reconciliation.status`.

### Payment (`app/Models/Payment.php`)
- **Purpose:** Financial transaction handling with multi-attempt transaction tracking
- **Key Fields:** `uuid`, `order_id` (nullable), `customer_id`, `amount`, `method`, `purpose` (PaymentPurposeEnum: ORDER, WALLET_TOPUP), `status`, `admin_notes`, `data`, `created_by`, `last_gateway_reference` (latest gateway ref), `attempt_count` (sequential attempt counter), `last_attempted_at`, `ip_address`, `user_agent`
- **Relationships:** 
  - `belongsTo(Order::class)` - order
  - `belongsTo(User::class, 'customer_id')` - customer
  - `hasMany(Refund::class)` - refunds
  - `hasMany(PaymentTransaction::class)` - transactions (per-attempt gateway tracking)
- **Special Features:** Uses `HasUuids` for globally unique references, enum-casts `method` to `PaymentMethodEnum` for processor routing, tracks payment attempts with `attempt_count`/`last_attempted_at`, stores last successful gateway reference for reconciliation, captures client IP/user agent for audit

### PaymentTransaction (`app/Models/PaymentTransaction.php`)
- **Purpose:** Per-attempt gateway transaction records for payment audit trail
- **Key Fields:** `payment_id`, `transaction_reference` (unique random positive signed-64-bit numeric string), `attempt_number` (sequential per payment), `status` (PaymentTransactionStatusEnum: initiated/completed/failed), `gateway_request` (JSON — full request to gateway), `gateway_response` (JSON — full response from gateway), `initiated_at`, `completed_at`, `error_code`, `error_message`, `ip_address`, `user_agent`
- **Relationships:**
  - `belongsTo(Payment::class)` - payment
- **Special Features:** Secure random references via `PaymentTransactionReferenceService`, reserved under a database unique constraint with bounded local collision retries; full gateway request/response capture for debugging; lifecycle tracking with `initiated_at`/`completed_at` timestamps; error codes and messages for failure analysis

### Refund (`app/Models/Refund.php`)
- **Purpose:** Refund transaction records implementing `WalletTransactionSourceableContract` for wallet credit reversals
- **Key Fields:** `order_id`, `order_item_id`, `payment_id` (nullable — tracks which payment was refunded), `customer_id`, `created_by` (staff ID), `amount`, `deduction_amount`, `status` (`RefundStatusEnum: PENDING/COMPLETED/FAILED`), `transaction_details` (JSON — gateway-specific refund metadata), `note` (nullable text), `admin_notes`, `refunded_at`
- **Relationships:** 
  - `belongsTo(Order::class)` - order
  - `belongsTo(OrderItem::class)` - orderItem
  - `belongsTo(Payment::class)` - payment
  - `belongsTo(User::class, 'customer_id')` - customer
- **Special Features:** Native `Cache::lock()` locking prevents concurrent refund processing; amount validation caps cumulative refunds against payment amount; gateway-specific refund processors via `RefundProcessorFactory` (Digipay, Manual, Wallet). Uses `HasAuditor` trait for staff attribution, `HasFactory` for test seeding.

### Review (`app/Models/Review.php`)
- **Purpose:** Customer review system for products and courses
- **Key Fields:** `user_id`, `reviewable_type`, `reviewable_id`, `rating`, `title`, `comment`, `status`, `is_featured`
- **Relationships:**
  - `belongsTo(User::class)` - user
  - `morphTo()` - reviewable (Product, Course, Seminar, DigitalAsset)
- **Special Features:** Rating system, featured reviews, approval workflow

### Category (`app/Models/Category.php`)
- **Purpose:** Hierarchical product organization with parent-child nesting
- **Key Fields:** `name`, `slug`, `parent_id`, `status`, `description`, `image_url`, `icon_url`, `educational_calendar_url`, `color_scheme`, `meta_title`, `meta_description`, `meta_keywords`, `properties`, `additional_info`, `is_good_for_start`
- **Relationships:** 
  - `belongsTo(self::class, 'parent_id')` - parent (self-referencing hierarchy)
  - `hasMany(self::class, 'parent_id')` - children (self-referencing hierarchy)
  - `morphToMany(Course::class, 'categorizable')` - courses
  - `morphToMany(DigitalAsset::class, 'categorizable')` - digitalAssets
  - `morphToMany(Seminar::class, 'categorizable')` - seminars
  - `morphToMany(Product::class, 'categorizable')` - products
  - `hasMany(Categorizable::class)` - categorizable pivot
- **Special Features:** "Good for Start" flagging, media management, parent-child relationship exposed in shop API via `CategoryCardData::$children`

### Categorizable (`app/Models/Categorizable.php`)
- **Purpose:** Pivot model for polymorphic category relationships
- **Key Fields:** `category_id`, `categorizable_type`, `categorizable_id`
- **Relationships:** Connects categories to various models

### RelatedProducts (Pivot Table: `related_products`)
- **Purpose:** Many-to-many self-referential relationships between products for merchandising (related, cross-sell, upsell)
- **Key Fields:** `id`, `product_id`, `related_product_id`, `relation_type`, `created_at`, `updated_at`
- **Relationship Types:** Uses `RelationTypeEnum` with values: `related` (similar/alternative products), `cross_sell` (frequently bought together), `upsell` (premium alternatives)
- **Relationships:** 
  - `product_id` FK to `products(id)` CASCADE
  - `related_product_id` FK to `products(id)` CASCADE
- **Special Features:** Unique constraint on (`product_id`, `related_product_id`, `relation_type`) prevents duplicates; indexed on `product_id` and `relation_type` for efficient queries; supports bulk attach/sync operations through `CreateRelatedProductAction`

### Teacher (`app/Models/Teacher.php`)
- **Purpose:** Instructor profiles with rich metadata and portfolio
- **Key Fields:** `uuid` (UUID v7 auto-generated), `first_name`, `last_name`, `title` (nullable, max 100 characters), `bio`, `avatar_url`, `rate`, `email`, `phone`, `gender`, `social_links` (JSON)
- **Relationships:**
  - `belongsToMany(ProductDeliveryOption::class)` - productDeliveryOptions (pivot: product_delivery_option_teacher; includes integer `sort_order`, default 0)
  - `belongsTo(User::class)` - user
- **Special Features:** UUID auto-generation on create via boot method, avatar support for profile images, structured social media links in JSON format, float rate cast, enum-backed gender casting.

### Vendor (`app/Models/Vendor.php`)
- **Purpose:** Internal departments/external entities
- **Key Fields:** Vendor information and business details
- **Relationships:** `hasMany(Product::class)` - products; `hasOne(OrganizationPage::class)` - organizationPage

### OrganizationPage (`app/Models/OrganizationPage.php`)
- **Purpose:** Dedicated singleton configuration for the one-off Organization landing-page feature; a Vendor remains the school department that owns the recent Course catalog, not a marketplace seller.
- **Singleton invariant:** The database unique sentinel is fixed at 1, and the model singleton scope targets that row for all page reads and updates.
- **Key Fields:** Nullable `vendor_id`, `hero_title`, `hero_description`, `ims_portal_url`, `request_section_title`, `request_section_explanation`, ordered `faqs` JSON, `hero_image_url`, and `educational_calendar_url`.
- **Relationships:** `belongsTo(Vendor::class)` - vendor; Mediable attachments tagged `hero` and `educational_calendar`.
- **Special Features:** The initial singleton row is created by migration with no Vendor or optional content. Admin replacement requires a Vendor, while public retrieval remains available without one. FAQ entries are ordered `{question, answer, is_visible}` objects. Admin media remains Mediable, while update denormalizes the `hero` and `educational_calendar` URLs into `hero_image_url` and `educational_calendar_url` for the shop read path. Partners are intentionally not duplicated because the existing dedicated partners link remains canonical; no `hero_image_id` column exists.

### OrganizationTrainingRequest (`app/Models/OrganizationTrainingRequest.php`)
- **Purpose:** Public, unauthenticated organization training enquiries, separate from CollaborationRequest and course selection.
- **Key Fields:** `tracking_code` (unique public reference, `TRN-XXXX-XXXX`), representative `first_name`, `last_name`, `phone`, `position`, `organization_name`, normalized `requested_course_names` JSON array, optional `notes`, `status`, nullable `assigned_to_id`.
- **Relationships:** `belongsTo(Staff::class, 'assigned_to_id')` - assignee; private Mediable `attachment` tag.
- **Special Features:** New records use `InboundRequestStatusEnum::PENDING`, are unassigned, and accept at most one private PDF attachment up to 2 MB. The model's `creating` hook assigns `tracking_code` via `generateTrackingCode()` — `TRN-` plus two groups of four characters from a confusables-free 30-character alphabet (no 0/O, 1/I/L, U) — and that code, not a UUID, is the stable public request reference. Dedicated `organization_training_requests.view_any`, `.view`, `.update`, and `.update_own` permissions protect staff access. Intake is independent of the OrganizationPage content singleton and keeps no Vendor reference: the form is single-scope, so there is no department to attribute.

### Term (`app/Models/Term.php`)
- **Purpose:** Academic terms and scheduling periods
- **Key Fields:** Term dates, names, academic periods
- **Relationships:** `hasMany(Product::class)` - products

### DiscountPromotion (`app/Models/DiscountPromotion.php`)
- **Purpose:** Advanced discount/coupon system
- **Key Fields:** `name`, `description`, `type`, `is_active`, `starts_at`, `ends_at`, `priority` (higher runs first), `stop_processing_subsequent_rules` (blocks stacking), `requires_coupon`, `usage_limit_total`, `usage_limit_per_customer`, `total_usage_count`
- **Relationships:** 
  - `hasMany(DiscountPromotionRule::class)` - rules
  - `hasMany(DiscountCoupon::class)` - coupons
  - `hasMany(DiscountPromotionUsage::class)` - usages
  - `hasMany(DiscountPromotionUsage::class)` - heldUsages (the `usages()` relation with the `held()` scope applied; the source of `reserved_usage_count`, loaded only through the model's `withReservedUsage()` query scope or `loadReservedUsage()` so the reported scope is chosen once)
- **Special Features:** Complex rule-based discount system with conditions and actions; index on `(is_active, starts_at, ends_at)` and `(type, priority)`; usage caps (`usage_limit_total`, and the coupon's `usage_limit`) are decided by the count of `active()` reservation rows, while `total_usage_count` is the completion/reporting counter and increments only on successful checkout; `reserved_usage_count` on `DiscountPromotionData` instead counts `heldUsages`, so settled completions are never reported twice; coupon gating via `requires_coupon` with `findPromotionByCoupon()` on `PromotionService`.

### DiscountPromotionRule (`app/Models/DiscountPromotionRule.php`)
- **Purpose:** Individual rules within discount promotions
- **Key Fields:** Rule conditions, operators, values, rule types
- **Relationships:** `belongsTo(DiscountPromotion::class)` - discountPromotion
- **Special Features:** Condition/action structure resolved through `DiscountHandlerRegistry` auto-discovery against the `DiscountConditionContract`/`DiscountActionContract` (cart) and `ProductDiscountConditionContract`/`ProductDiscountActionContract` (product) handler contracts; rule configuration schema (operators, parameter types) exposed via `DiscountMetadataService`.

### DiscountCoupon (`app/Models/DiscountCoupon.php`)
- **Purpose:** Coupon code management for discount promotions
- **Key Fields:** `code`, `usage_limit`, `used_count`, coupon metadata
- **Relationships:** `belongsTo(DiscountPromotion::class)` - discountPromotion

### DiscountPromotionUsage (`app/Models/DiscountPromotionUsage.php`)
- **Purpose:** One row per applied Promotion per order; holds the reserved capacity that the per-customer allowance, the promotion's `usage_limit_total` and the coupon's `usage_limit` are counted from while the order exists
- **Key Fields:** `discount_promotion_id`, `discount_coupon_id` (nullable — the coupon used, counted for that coupon's `usage_limit`; coupon deletion never frees a slot), `customer_id` (required), `order_id`, `created_at` (the hold time the expiry window measures)
- **Relationships:** `belongsTo(DiscountPromotion::class)` (`promotion`), `belongsTo(DiscountCoupon::class)` (`coupon`), `belongsTo(User::class)` (`customer`), `belongsTo(Order::class)` (`order`)
- **Special Features:** `active()` is the single "still counts against a cap" scope: rows whose order is not cancelled/failed AND either settled (`completed`/`refunded`/`partially_refunded` — consumed permanently) or younger than `config('discounts.reservation_hold_minutes')` (env `DISCOUNT_RESERVATION_HOLD_MINUTES`, default 30 minutes); a stale pending/processing hold stops counting without deleting the row or cancelling the order. `held()` is `active()` restricted to rows whose order has not settled — fresh pending/processing holds only — and is what admin `reserved_usage_count` reports, so completed/refunded rows are not counted as capacity on top of `total_usage_count`. `unique(discount_promotion_id, order_id)` and index `(discount_promotion_id, customer_id)`; the per-customer allowance and `usage_limit_total` pool all rows of a promotion, while a coupon's `usage_limit` counts only rows carrying that `discount_coupon_id`. No casts are declared (timestamps are Eloquent-managed).

### Wallet (`app/Models/Wallet.php`)
- **Purpose:** User wallet system for credits and transactions
- **Key Fields:** `user_id` (unique — one wallet per user), `balance` (available in rials), `gift_balance` (non-withdrawable gift amounts), `status` (`WalletStatusEnum`: active/suspended/closed), `created_by` (nullable staff)
- **Relationships:**
  - `belongsTo(User::class)` - user
  - `hasMany(WalletTransaction::class)` - transactions
- **Special Features:** Balance/gift_balance snapshots captured on every transaction (`balance_after`, `gift_balance_after`); immutability enforced via `RecordWalletTransactionAction` using row locking (`lockForUpdate`) inside a DB transaction, idempotency-key dedup, and status enforcement (inactive wallets reject transactions with `WalletNotActive`).

### WalletTransaction (`app/Models/WalletTransaction.php`)
- **Purpose:** Individual wallet transaction records (immutable ledger entries)
- **Key Fields:** `wallet_id`, `user_id`, `type` (deposit/withdrawal/payment/refund/gift/bonus/adjustment/expiry), `amount` (positive=credit, negative=debit), `remaining_amount` (unspent slice of a gift/bonus credit, null for non-gift), `balance_after`, `gift_balance_after`, `source_type` (order/admin/promotion/refund/manual/system), `source_id`, `description`, `metadata` (JSONB), `expires_at` (promotional credits), `idempotency_key`, `created_by`
- **Relationships:** 
  - `belongsTo(Wallet::class)` - wallet
  - Polymorphic source tracking via `source_type`/`source_id`
- **Special Features:** Immutable audit trail; debit split between regular and gift balance tracked in metadata for ORDER/PAYMENT transactions; idempotency_key prevents duplicate recordings.

### ProductPrice (`app/Models/ProductPrice.php`)
- **Purpose:** Precomputed pricing index for fast product price lookups across the storefront
- **Key Fields:** `product_id`, `min_price`, `max_price`, `min_original_price`, `max_original_price`, `has_discount`, `has_featured_price`, `has_prepayment`, `discount_percentage`, `highest_discount_amount`. Every money field is BIGINT, not integer: prices are IRR and routinely exceed the 32-bit ceiling (see [DIGEST_SCHEMA](DIGEST_SCHEMA.md#table-product_prices)).
- **Relationships:**
  - `belongsTo(Product::class)` - product
- **Special Features:** Index table populated by `UpdateProductPricingJob` and maintained by `prices:index-all` command; provides efficient price range queries via `priceRange()`, discount filtering via `withDiscount()` and `withFeaturedPrice()` scopes; enables fast "products with discounts" queries without joins
- **Scopes:** `withDiscount()`, `withFeaturedPrice()`, `priceRange($min, $max)`
- **Methods:** `hasActiveDiscount()`, `isSinglePrice()`, `getDiscountAmount()`, `getPriceRange()`, `getEffectiveMinPrice()`

### WalletCampaign (`app/Models/WalletCampaign.php`)
- **Purpose:** Bulk wallet credit campaigns and promotions
- **Key Fields:** `threshold_scope` (ThresholdScopeEnum: lifetime|windowed), campaign details, allocation rules, eligibility criteria
- **Relationships:** Campaign management for bulk wallet operations
- **Special Features:** `threshold_scope` decides whether the threshold is measured across all history (lifetime, no dates) or within campaign dates (windowed, requires both starts_at/ends_at); validation rejects windowed without dates and lifetime with dates. Threshold values for event-driven reward campaigns live in `metadata`: `metadata.threshold_amount` (rials) for `loyalty_reward` (cumulative paid order total), `metadata.threshold_order_count` for `milestone_reward` (paid order count); evaluated by `EvaluateThresholdRewardAction` on payment completion.

### Setting (`app/Models/Setting.php`)
- **Purpose:** Application configuration registry powering CMS, storefront content, and integration credentials
- **Key Fields:** `key`, `value` (JSON payload — includes encrypted secrets for integration configs), `type`, `group`
- **Relationships:** Self-contained configuration system with media attachments via Mediable
- **Special Features:** `witImages()` helper resolves stored media IDs into `MediaData` DTOs; integrates with SettingsService, which caches the collection through the gateway and forgets it explicitly on every write path (no model observer); `SettingKeyEnum::secretFields()` is the single registry of canonical secret paths (dot paths allowed), driving encryption on write and decryption on read, while `legacySecretFields()` adds flat aliases for read/masking, and `readableSecretFields()` feeds `SettingSecretRedactor`. Registered secrets are preserved by `SettingsService::set()` when omitted, `null`, or masked. The `INTEGRATION_KEYS` media-skip still lists IMS, Moodle, SpotPlayer, Skyroom, Niliroom, SMS IPPanel, SMS Navaphone and SMS notifications; payment gateways keep media hydration. Mellat, Digipay and ACECR REST register nested `config.*` paths. Caveat: its replacer skips non-string (numeric) keys, so media ids nested inside a list — e.g. `footer.certifications[].image` — are **not** hydrated; `UpdateFooterSettingAction` stores an `image_url` sibling for those instead.
- **Setting Key Values:** Integration and provider keys: `IMS` (`ims`, secret `api_key`, group `integrations`, defaults from `config/provisioning.php`), `MOODLE`, `SPOT_PLAYER`, `SKYROOM` (`skyroom`, secrets `api_key`/`secret`), `NILIROOM` (`niliroom`, secret `api_token`), `SMS_IPPANEL` (`sms.ippanel`, secret `api_key`, group `sms`, defaults from `config/sms.php`), `SMS_NAVAPHONE` (`sms.navaphone`, secret `api_key`, group `sms`, defaults from `config/sms.php`), `SMS_NOTIFICATIONS` (`sms_notifications`, group `sms`, no secret fields, per-option defaults from `config/sms.php`). Payment keys: `MELLAT` (`payment.mellat`), `WALLET` (`payment.wallet`), `BANK_TRANSFER` (`payment.bank_transfer`), `DIGIPAY` (`payment.digipay`). Each key declaring secret fields exposes them through `secretFields()`. There is no `BIG_BLUE_BUTTON` key: the BigBlueButton integration is retired (ADR 0013).
- **Payment Gateway Setting Shape:** Every `payments.*` payload carries three independent context flags — `enabled` (master switch), `shop_enabled` (offered at checkout), and `wallet_topup_enabled` (may fund a wallet). `config/payments.php` seeds the defaults: `mellat`/`digipay` true for top-up, `wallet`/`bank_transfer` false. `GatewaySettingCreateData` treats `wallet_topup_enabled` as an optional boolean defaulting to `false`, and exposes it as a `boolean` field in the `general` schema group so admins toggle it per gateway; `GatewayData` carries it back to the shop-facing list. No schema change is involved — the flag lives inside the existing JSON `value`.

### HomePageBlock (`app/Models/HomePageBlock.php`)
- **Purpose:** Dynamic homepage block definitions rendered on the shop front
- **Key Fields:** `type` (enum), `title`, `location`, `content` (JSON), `order`, `is_active`
- **Relationships:** Media attachments for block imagery via Mediable
- **Special Features:** Enum-backed block type with boolean activation flag and ordering casts for precise layout control

### Slider (`app/Models/Slider.php`)
- **Purpose:** Homepage and promotional slider management with publication workflow
- **Key Fields:** `title`, `caption`, `image_id`, `image_url`, `image_alt`, `status`, `link`, `order`, `show_text` (title is the required admin-list label; `show_text=false` hides the text/gradient overlay on the storefront and makes the whole slide link when `link` is present)
- **Relationships:** Media attachments for slider images, `getImage()` helper returns hydrated `MediaData`
- **Special Features:** `active()` scope filters to published sliders via `PublicationStatusEnum`; leverages Mediable for tagged image retrieval

### Partner (`app/Models/Partner.php`)
- **Purpose:** Strategic partner logos and showcases for marketing sections
- **Key Fields:** `title`, `caption`, `image_id`, `image_url`, `image_alt`, `url`, `show_in`, `order`, `is_active`
- **Relationships:** Media attachments for partner imagery with `getImage()` helper returning `MediaData`
- **Special Features:** `active()` scope limits to visible partners; `show_in` enum targets specific storefront regions

### StudentStory (`app/Models/StudentStory.php`)
- **Purpose:** Success stories and testimonials showcased on the storefront
- **Key Fields:** `student_name`, `course_name`, `course_url` (validated as string, accepts relative paths like `/course-url`), `story_text`, `avatar_url`, `is_visible`, `is_featured`, `display_order`
- **Relationships:**
  - Media attachments (avatar) via Mediable; `avatar_url` persisted (not computed on the fly)
  - `belongsToMany(Category::class)` via `HasCategories`
  - `belongsToMany(Course::class, 'course_student_story')` - courses featured in the testimonial
- **Special Features:** `visible()` and `featured()` scopes drive storefront filtering; ordered display via `display_order`; category/course pivots enable admin/shop filtering; seeded demo data ships via `database/demo/student_stories.json`.

### course_student_story (Pivot)
- **Purpose:** Associates curated StudentStory testimonials with one or more Courses for filtering in admin/shop surfaces
- **Key Fields:** `course_id`, `student_story_id`
- **Constraints:** Composite primary key with cascading deletes to keep links in sync when either side is removed
- **Usage:** Powers admin filters (`filter[course_id]`) and shop queries (`course_slug`) when retrieving relevant testimonials.

### CollaborationRequest (`app/Models/CollaborationRequest.php`)
- **Purpose:** Incoming collaboration and partnership requests submitted from the shop
- **Key Fields:** `full_name`, `phone`, `email`, `department`, `message`
- **Relationships:** Media attachments for supporting documents via Mediable
- **Special Features:** Factory-backed model used by public collaboration form endpoints

### AdviceRequest (`app/Models/AdviceRequest.php`)
- **Purpose:** Callback requests for educational counseling follow-up
- **Key Fields:** `phone`, `status`, `note`, `handled_by_id`
- **Relationships:** `belongsTo(Staff::class, 'handled_by_id')` - handler
- **Special Features:** Enum-backed `status` with timestamps for handling workflow

---

### New Product-Related Enums

#### AvailabilityStatusEnum (`app/Enums/Product/AvailabilityStatusEnum.php`)
- **Values:** `PAST`, `UPCOMING`, `ONGOING`
- **Purpose:** Temporal state filter for product availability windows, used in `ProductQueryService::availabilityStatus()` for efficient filtering

#### ProductRegistrationStatusEnum (`app/Enums/Product/ProductRegistrationStatusEnum.php`)
- **Values:** `IN_PROGRESS`, `FINISHED`
- **Purpose:** Derived status in `ProductCardData` indicating whether registration is open for a product based on registration/availability dates aggregation

#### ProductDeliveryStatusEnum (`app/Enums/Product/ProductDeliveryStatusEnum.php`)
- **Values:** `ONLINE`, `IN_PERSON`, `DIGITAL`, `COMBINED`
- **Purpose:** Derived delivery type in `ProductCardData` based on fulfillment types across delivery options. `DIGITAL` covers `FulfillmentTypeEnum::DIGITAL` (direct-download assets); any mix of distinct fulfillment types collapses to `COMBINED`.

#### PaymentMethodEnum (`app/Enums/Payment/PaymentMethodEnum.php`)
- **`defaultConfig(): array`** — returns the default configuration array from `config/payments.php` for each gateway, used as fallback when no stored settings exist in the database. Includes `wallet_topup_enabled`, so top-up eligibility has a default even before an admin saves the gateway.
- **`settingKey(): ?SettingKeyEnum`** — maps each gateway to its `SettingKeyEnum` for persisted configuration.

#### SmsGatewayEnum (`app/Enums/Sms/SmsGatewayEnum.php`)
- **Values:** `IPPANEL` (`ippanel`), `NAVAPHONE` (`navaphone`)
- **Purpose:** Drives the admin SMS gateway settings area (`GET/PUT /api/v1/admin/settings/sms-gateways`). Each gateway maps to a persisted setting key and config block; both share `SmsGatewaySettingData` for schema and request rules.
- **`settingKey(): SettingKeyEnum`** — maps `ippanel` to `SMS_IPPANEL` (`sms.ippanel`) and `navaphone` to `SMS_NAVAPHONE` (`sms.navaphone`), both in group `sms`.
- **`settingDataClass(): class-string`** — both gateways use `SmsGatewaySettingData`, which owns their `schema()` and validation `rules()`.
- **`defaultConfig(): array`** — `config/sms.php` defaults used until a gateway is saved; the `label` entry is a translation key resolved at response build time.
- **`resolvedSettings(mixed $stored): array`** — shared precedence for the admin read path and both runtime adapters (`IpPanelSmsService` and `NavaphoneSmsService`): the stored row wins field-by-field over config defaults, stored keys the config does not declare are dropped, and `label` is returned raw (translation is the caller's decision).
- **`label(): string`** — localized display label from `sms.gateways.<value>.label`.

#### SmsNotificationOptionEnum (`app/Enums/Sms/SmsNotificationOptionEnum.php`)
- **Values (declaration order = panel order):** `OTP` (`otp`), `ORDER_REGISTERED` (`order_registered`), `ORDER_PAID` (`order_paid`), `ORDER_COMPLETED` (`order_completed`), `REFUND_COMPLETED` (`refund_completed`), `ENROLLMENT_READY` (`enrollment_ready`), `PROVISIONING_DELAYED` (`provisioning_delayed`), `ACCESS_EXPIRING` (`access_expiring`), `WALLET_TOPUP` (`wallet_topup`), `WALLET_CAMPAIGN_CREDITED` (`wallet_campaign_credited`)
- **Purpose:** Drives the admin SMS notification option area (`GET/PUT /api/v1/admin/settings/sms-notifications`). The read endpoint returns the cases in declaration order, so adding an option is a backend-only change: a new case plus its `config/sms.php` block, its `sms.notifications.<value>.label` / `.description` translations and the `sms.variables.<name>.label` entry of any new placeholder.
- **`defaultConfig(): array`** — `config/sms.php` `notifications.<value>` defaults (`enabled`, `pattern_code`) used until the option is saved.
- **`resolve(mixed $storedOption): array{enabled: bool, pattern_code: string}`** — merges one stored option over its config defaults field-by-field, dropping stored keys the config does not declare and normalizing `pattern_code` to a string.
- **`label(): string`** — localized display label from `sms.notifications.<value>.label`.
- **`logType(): string`** — the outgoing `SmsMessage` type this option governs (`OTP`, `REFUND`, `ORDER`, `ENROLLMENT`, `WALLET`), matching the contract's `log_type` column.
- **`fromLogType(string $logType): ?self`** — finds the option for an outgoing message type, or `null` when the type is not configurable (an ad-hoc send stays ungated).
- **`isConfigured(array{enabled: bool, pattern_code: string} $settings): bool`** — `false` when the pattern code is empty. Every option is informational and pattern-only, so there is no free-text exception; shared by the admin `state.configured` badge and the runtime option gate so the two cannot disagree.
- **`defaultVariables(): list<string>`** — the semantic placeholder names the option's pattern may reference, in authoring order; it is the contract the runtime `parameters()` must satisfy.
- **`sampleValues(): array<string, int|string>`** — one sample per declared variable (`code=123456`, `name=مشتری نمونه`, `course=دوره نمونه`, `order_id=1`, `amount=100000`, `days=7`). Single source for the panel's variable examples and the admin test send, so the two cannot drift.
- **`variables(): list<array{key: string, label: string, example: int|string}>`** — `defaultVariables()` enriched with the translated label (`sms.variables.<name>.label`) and `sampleValues()`, as the admin payload lists them.
- **`description(): string`** — localized "when this SMS is actually sent" copy from `sms.notifications.<value>.description`; the read payload serves it so the panel keeps no trigger copy.

#### SmsSkipReasonEnum (`app/Enums/Sms/SmsSkipReasonEnum.php`)
- **Values:** `GATEWAY_DISABLED` (`gateway_disabled`), `NOT_CONFIGURED` (`not_configured`), `OPTION_DISABLED` (`option_disabled`), `PATTERN_MISSING` (`pattern_missing`), `INVALID_PATTERN` (`invalid_pattern`), `EMPTY_MESSAGE` (`empty_message`), `ACTIVE_GATEWAY_MISSING` (`active_gateway_missing`), `PROVIDER_UNSUPPORTED` (`provider_unsupported`), `NO_PHONE` (`no_phone`)
- **Purpose:** The `data.reason` vocabulary for `SmsLog::STATUS_SKIPPED` rows, shared by provider adapters and the notification-option gate (`SmsChannel`) so skip causes are distinguishable in the delivery log.

#### ProvisioningProviderSettingsEnum (`app/Enums/Provisioning/ProvisioningProviderSettingsEnum.php`)
- **Values:** `IMS` (`ims`), `MOODLE` (`moodle`), `SPOTPLAYER` (`spotplayer`), `SKYROOM` (`skyroom`), `NILIROOM` (`niliroom`), `LMS_EIGHT` (`lms_eight`, appended last so the panel order of the older providers is unchanged)
- **Purpose:** Drives the admin provisioning provider area (`GET/PUT /api/v1/admin/settings/provisioning-providers`). This is the settings-facing list, separate from the persisted `App\Enums\ProvisioningProviderEnum`: `bbb` is absent because the BigBlueButton integration is retired outright (ADR 0013), and `moodle_quiz` because it has no credentials of its own, so their detail routes are `404` through route binding. Adding a provider is a backend-only change: a new case with its setting key, data class, config block and translated label.
- **`settingKey(): SettingKeyEnum`** — the persisted setting key (`IMS`, `MOODLE`, `SPOT_PLAYER`, `SKYROOM`, `NILIROOM`, `LMS_EIGHT`, group `integrations`).
- **`settingDataClass(): class-string<ProvisioningProviderSettingData>`** — the data class owning that provider's `schema()` and request `rules()`.
- **`serviceClass(): class-string<AbstractIntegrationService>`** — the integration service that consumes the configuration; the seam the adapter-agreement test iterates. Every case names an adapter — Niliroom included, since its adapter landed — so the test compares each provider's computed state with its `isEnabled()`/`assertConfigured()`/`isReady()` and never skips a provider.
- **`defaultConfig(): array`** — `config/provisioning.php` `providers.<value>` defaults used until the provider is saved; each adapter resolves this same block as its configuration fallback, so it is the single source of a provider's defaults.
- **`label(): string`** — localized display label from `provisioning.providers.<value>.label`.

#### ProvisioningProviderSettingData (`app/Data/Admin/Settings/Provisioning/ProvisioningProviderSettingData.php`)
- **Purpose:** Abstract base for the per-provider flat setting DTOs (`ImsProviderSettingData`, `MoodleProviderSettingData`, `SpotPlayerProviderSettingData`, `SkyroomProviderSettingData`, `NiliroomProviderSettingData` extend it). Owns the schema-derived readiness rules and the empty-string normalization the flat save needs. Moodle's schema marks both its service token and its login token required and sensitive (ADR 0011); SpotPlayer's connection key is `endpoint`, not `base_url`; Skyroom's `base_url` is optional because only its key decides readiness; Niliroom's credential field is `api_token` and both it and the URL are required.
- **`schema(): array`** — abstract; each provider declares its grouped field list.
- **`fields(): list<array<string, mixed>>`** — the declared fields flattened out of their groups; the single walk the other helpers share.
- **`requiredFields(): array<string, string>`** — required fields that carry a connection value (boolean switches such as `enabled` are excluded), keyed to their translated label.
- **`isConfigured(array $settings): bool`** — true when every required connection field is filled; the panel's computed `state.configured`.
- **`normalizePayload(array $payload): array`** — maps the empty string a form sends for a cleared non-sensitive input to `null`, while leaving a sensitive field's empty string intact so it can clear the stored secret.

#### DeliveryMethodEnum (`app/Enums/Product/DeliveryMethodEnum.php`)
- **Values:** `LMS_MOODLE`, `VIDEO_PLATFORM_SPOTPLAYER`, `LIVE_SESSION_NILIROOM`, `LIVE_SESSION_SKYROOM`, `DIRECT_DOWNLOAD`, `IN_PERSON`
- **Purpose:** Maps product delivery methods to external integration providers for provisioning routing

#### FulfillmentTypeEnum (`app/Enums/Product/FulfillmentTypeEnum.php`)
- **Values:** `ONLINE_SERVICE`, `OFFLINE_SERVICE`, `DIGITAL`, etc.
- **Purpose:** Groups delivery methods into fulfillment categories for filtering and provisioning

## Model Behavior Notes

### PaymentPurposeEnum (`app/Enums/Payment/PaymentPurposeEnum.php`)
- **Values:** `ORDER`, `WALLET_TOPUP`
- **Purpose:** Classifies payment records by business intent — order payments vs wallet top-ups. Used by `UpdateStatusesAfterPaymentListener` to route to appropriate handler (`OrderStatusService::handlePaymentCompletion()` for orders, `TopupWalletAction` for wallet top-ups).

### TransactionSourceEnum (`app/Enums/Wallet/TransactionSourceEnum.php`)
- **Additional Value:** `DEPOSIT`
- **Purpose:** Tracks wallet transactions originating from deposit/top-up payments.

### Order Provisioning Configuration
- `config/order.php` controls increment ID pattern (simple/dated/prefixed) and provisioning trigger (`any_payment`/`full_payment`/`manual_approval`).
- `config/discounts.php` sets the discount handler discovery paths and the promotion reservation hold window `reservation_hold_minutes` (env `DISCOUNT_RESERVATION_HOLD_MINUTES`, default 30 minutes, matching the abandoned-order canceller window). Held slots older than it stop counting; settled usage never expires.
- `config/payments.php` centralizes Mellat, bank transfer, and wallet gateway configurations. Shared random transaction reference generation is documented in [PaymentTransactionReferenceService](DIGEST_CORE_LOGIC.md#paymenttransactionreferenceservice-appservicespaymenttransactionreferenceservicephp).

### Payment Transaction Tracking
- All payment processors create `PaymentTransaction` records for every gateway interaction.
- Transaction references are random positive numeric strings shared across processors; allocation, collision handling, and database-reset behavior are documented in [PaymentTransactionReferenceService](DIGEST_CORE_LOGIC.md#paymenttransactionreferenceservice-appservicespaymenttransactionreferenceservicephp).
- Direct Mellat and both ACECR integrations use the transaction reference as `orderId`; Digipay sends it as a string `providerId`. None uses the shop order identifier.
- Wallet payments create immediate COMPLETED transaction records with wallet metadata.

### ProductDeliveryOption Capacity
- Capacity is enforced at checkout time; `enrolled_count` is used against `capacity` when creating orders.

### DiscountPromotion & DiscountCoupon Counters
- `DiscountPromotion.total_usage_count` and `DiscountCoupon.usage_count` increment only on successful checkout when the promotion/coupon is applied, and are never decremented. They are the completion/reporting metric; eligibility for `usage_limit_total`/`usage_limit` is counted from `active()` reservation rows instead.

### Payment Verification State
- Payment verification starts with a gatekeeper check: if the payment is already `COMPLETED`, returns early; if the order has any other completed payment, throws `RuntimeException` preventing double-verification.
- Only `PENDING` payments transition to `COMPLETED`. Duplicate callback attempts against non-pending payments are blocked by the gatekeeper.
- Verification tracks full lifecycle via `PaymentTransaction` (INITIATED → COMPLETED/FAILED) with complete gateway request/response capture.

### Order & Enrollment Provisioning Triggers
- `config('order.provisioning.trigger')` controls auto-provisioning: `any_payment` (default), `full_payment`, or `manual_approval`.
- `manual_approval` requires staff to call `POST /api/v1/admin/order/{order}/approve` via `ApproveOrderAction`.

### Order & OrderItem Discount Snapshots
- `Order.applied_cart_discounts_json` captures cart-level discounts at checkout.
- `Order.reward_intents_json` (array cast) captures the promotion rewards this order intends to grant: promotion id/name, ledger credit type (`bonus` for `add_wallet_credit`, `gift` for `add_gift_credit`), amount, resolved description, rule configuration snapshot, and `expires_days`. It is written in the same transaction as the order and executed once when the order reaches `completed`.
- `OrderItem.applied_discount_details_json` captures item-level discount details at checkout.

### ContactUsRequest (`app/Models/ContactUsRequest.php`)
- **Purpose:** Customer contact form submissions captured from the shop CMS
- **Key Fields:** `full_name`, `phone`, `subject`, `email`, `message`
- **Relationships:** Self-contained request records for support follow-up

### UserDevice (`app/Models/UserDevice.php`)
- **Purpose:** Device fingerprint records for registration velocity limiting
- **Key Fields:** `user_id`, `device_hash` (sha256 hex of ip+user_agent), `ip_address`, `user_agent`
- **Relationships:**
  - `belongsTo(User::class)` - user
- **Special Features:** One row per registration event; used by `RegistrationVelocityService` to enforce per-IP and per-device-hash daily caps

### SmsLog (`app/Models/SmsLog.php`)
- **Purpose:** SMS delivery tracking and logging
- **Key Fields:** `status`, `data`, `content`, `type`, `to` (recipients), `from` (sender), `sent_at`, `provider`, `mechanism`, `provider_message_id`, `delivery_status`, `delivered_at`
- **Constants:** `STATUS_SKIPPED` (`0`) — recorded when no provider call was made (gateway switched off or unconfigured, notification option disabled, a required pattern missing, or an enabled option with nothing to send); the `data.reason` field names the cause with an `SmsSkipReasonEnum` value and `sent_at` holds the attempt time.
- **Relationships:** Self-contained audit records for outbound SMS
- **Special Features:** `provider` identifies `ippanel` or `navaphone`; `mechanism` is `pattern`, `service_text`, or `bulk_text`. Casts payload and recipient metadata to arrays for structured logging. `to` holds a list for free-text sends and a single phone string for pattern sends, matching provider adapter call paths.

### NotificationDelivery (`app/Models/NotificationDelivery.php`)
- **Purpose:** Per-channel dedupe ledger for customer notifications (`database`, `sms`, `mail`).
- **Key Fields:** `user_id`, `type`, `resource_type`, `resource_id`, `channel`, `dedupe_key` (unique), `status`, `attempts`, `last_error`, `claimed_at`, `completed_at`
- **Constants:** `STATUS_PENDING`, `STATUS_SENT`, `STATUS_SKIPPED`, `STATUS_FAILED`, `STALE_AFTER_SECONDS` (`120`)
- **Relationships:** `user_id` points at `users`; no Eloquent relation is declared.
- **Special Features:** `isTerminal()` treats `sent` and `skipped` as final; a `pending` claim older than two minutes may be re-claimed by a retry.

### BlogCategory (`app/Models/Blog/BlogCategory.php`)
- **Purpose:** Hierarchical blog content organization
- **Key Fields:** `name`, `slug`, `description`, `parent_id`, `icon`, `meta_title`, `meta_description`, `meta_keywords`
- **Relationships:**
  - `belongsTo(self::class, 'parent_id')` - parent (self-referencing hierarchy)
  - `hasMany(self::class, 'parent_id')` - children (self-referencing hierarchy)
  - `belongsToMany(BlogPost::class, 'blog_post_category')` - posts
- **Special Features:** Media attachments for icons, SEO metadata fields for shop detail payloads, hierarchical structure similar to Category model, and published post counts sourced from the pivot.

### BlogPost (`app/Models/Blog/BlogPost.php`)
- **Purpose:** Blog content management with publication workflow and content relationships
- **Key Fields:** `title`, `slug`, `body`, `excerpt`, `author_id`, `status`, `published_at`, `read_time_minutes`, `is_featured`, `thumbnail_url`, `main_productable_id`, `main_productable_type`, `meta_title`, `meta_description`, `meta_keywords`
- **Relationships:**
  - `belongsTo(Staff::class, 'author_id')` - author
  - `belongsToMany(BlogCategory::class, 'blog_post_category')` - categories
  - `morphToMany(Course::class, 'productable', 'blog_post_productables')` - courses
  - `morphToMany(Seminar::class, 'productable', 'blog_post_productables')` - seminars
  - `morphToMany(DigitalAsset::class, 'productable', 'blog_post_productables')` - digitalAssets
  - `morphTo()` - mainProductable (single featured productable)
  - `morphMany(Review::class, 'reviewable')` - reviews
- **Traits:** Uses `HasMedia`, `HasReview`, and `Searchable` traits for standardized media management, review aggregation, and Scout/Typesense indexing
- **Special Features:** Publication workflow with DRAFT/PUBLISHED/SCHEDULED/ARCHIVED statuses, automated read time calculation, featured content system, polymorphic relationships to educational content, automatic cover image URL generation from media, and enriched storefront payloads supplying author data, active categories, SEO metadata, and media collections.

### ImportRun (`app/Models/ImportRun.php`)
- **Purpose:** Immutable record of one uploaded spreadsheet, its preview result and the private upload it came from
- **Key Fields:** `uuid`, `resource` (SpreadsheetResourceEnum, currently `users`), `identity_key` (nullable ImportIdentityKeyEnum: `phone`/`email`, required for users; null for imports without identity matching), `status` (ImportRunStatusEnum), `staff_id`, `original_filename`, nullable `file_path` (private `local` disk), `file_size`, `file_checksum`, `artifacts_expires_at` (required absolute retention deadline), `artifacts_redacted_at` (nullable; records successful cleanup), `artifacts_cleanup_retry_after` (nullable; defers failed cleanup attempts), `rows_total`, `rows_valid`, `rows_invalid`, `created_count`, `updated_count`, `provider_queued_count`, `approved_at`, `error_report_path`, `error_report_fingerprint` (private report reference and sanitized content revision; nullable until a report is generated)
- **Relationships:**
  - `hasMany(ImportRunRow::class)` - rows
  - `belongsTo(Staff::class)` - staff
- **Special Features:** UUID (`uuid7`) generated on create. Approval moves `status` from `preview_ready` to `processing` when providers are queued, or `completed` for a local-only run, and persists the local result counters exactly once; repeated approval returns those counters. Provider processing terminates as `completed` or `completed_with_provider_failures`; details live in row outcomes. The stored file is checksum-protected and remains the source of truth for values that must not be persisted in the run (imported passwords). Preview sets an absolute expiry; terminal approval/provider completion starts a fresh configured deadline. Expired runs retain safe history while private files and row values are removed by cleanup.

### ImportRunRow (`app/Models/ImportRunRow.php`)
- **Purpose:** One validated spreadsheet row of an import run, including its preview outcome
- **Key Fields:** `import_run_id`, `row_number` (spreadsheet row), nullable `identity_value` (normalized), nullable `target_resource_id` (internal target identity for safe updates), `action` (ImportRowActionEnum: `create`/`update`, null when invalid), `is_valid`, nullable `errors` (`[{field, code, message}]`), nullable `data` (normalized preview), `local_resource_id` (committed target), nullable `local_result_data` (safe resource-owned committed payload, including User `id`), `providers` (per-provider `{status, message, attempts}`; `queued`/`processing`/`succeeded`/`failed`/`retryable_failed`)
- **Relationships:**
  - `belongsTo(ImportRun::class)` - importRun
- **Special Features:** Unique `(import_run_id, row_number)`. Row `data` follows the resource contract: create rows carry every field (nulls included), update rows carry only supplied cells so empty cells never erase stored values. Enum columns store raw values, Jalali dates store Gregorian `Y-m-d`, and passwords are never written here. `providers` and `local_result_data` cast to arrays; polling chooses committed data after approval without overwriting the preview.

### ImportExportArtifact (`app/Models/ImportExportArtifact.php`)
- **Purpose:** Retryable inventory for private spreadsheet exports.
- **Key Fields:** `resource`, `artifact_uuid`, `path`, `expires_at` (absolute signed-link and cleanup deadline), `cleanup_retry_after` (nullable; defers failed deletion attempts).
- **Special Features:** An inventory row remains until private file deletion succeeds; downloads reject missing or expired inventory even if the file remains.

### ProviderIdentity (`app/Models/ProviderIdentity.php`)
- **Purpose:** The durable record of who one learner is at one provider. A provisioning attempt and an import run both write the same row, so a learner has exactly one provider record.
- **Key Fields:** `user_id`, `provider` (string: provisioning `moodle`/`ims`/`skyroom`/`lms_eight` plus import-only `niliroom`; a `moodle_quiz` grant lands on the shared `moodle` row), `idempotency_key` (unique; `provision-user:{userId}:{provider}` for a purchase-created row, `import-user:{localUserId}:{provider}` for an import-created one), `status` (`pending`/`processing`/`succeeded`/`ambiguous`/`failed`), nullable `key` (the username the shop addresses the learner by), nullable `external_id` (the provider's own learner id, a cache for assigned providers), nullable `key_source` (`ProviderKeySourceEnum`: `derived`/`assigned`), `first_seen_at`/`last_seen_at`, timestamps.
- **Relationships:** `belongsTo(User::class)` - user; inverse `User::providerIdentities()`.
- **Invariants:** Unique User/provider pair and unique idempotency key. `App\Services\Provisioning\ProviderIdentityService` is the only writer: it upserts by User/provider, sets `first_seen_at` on create and moves `last_seen_at` on every write, never nulls a known key/external id on a later status-only write, and retries once when two writers race the unique pair. Derived identities always re-derive the key; a recorded derived key that disagrees raises manual action instead of granting a second account. SpotPlayer records no identity (it issues licences, not learner accounts). The former `user_provider_accounts` import ledger is gone; imports write this row. Workflow and retry details: [Core logic](DIGEST_CORE_LOGIC.md#spreadsheet-importexport-engine-appservicesimportexport).
