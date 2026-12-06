# JeduShop

Wallet balance management, campaign-driven gift allocation, referral bonuses, and the commerce and account-security domains of the Jedu e-commerce platform.

## Language

### Wallet & Promotions

**Wallet Campaign**:
A configured promotion that credits users' gift balance. Has a type, amount, usage limits, a schedule, and an explicit threshold scope. Admin-created; triggered manually, by a domain event, or by a scheduled sweep.
_Avoid_: Offer

**Campaign Allocation**:
The act of crediting a user's gift balance from a wallet campaign. Recorded as an append-only ledger entry with an idempotency key and an `expires_at`.
_Avoid_: Grant, award

**Normal Balance**:
The customer's own topped-up funds. Spent *after* gift balance.
_Avoid_: Main balance, cash balance

**Gift Balance**:
The wallet sub-balance credited only by campaigns and promotions. Spent *before* normal balance, oldest gift first (FIFO), and expirable.
_Avoid_: Bonus balance (bonus is a transaction type, not a balance)

**Campaign Trigger**:
What fires a campaign: a domain event (`profile_completed`, `payment_completed`, `referral_completed`), a scheduled sweep (`birthday`, `seasonal`), or manual admin action.

**Campaign Reconciliation**:
Re-evaluating one customer's eligibility for active campaigns from source data (profile completion, paid orders, date of birth) and allocating through the same idempotency key the original trigger would have used. A replay of a missed trigger, not a new grant.
_Avoid_: Trigger, manual allocation

**Profile Completion**:
When a customer has filled `first_name`, `last_name`, `email`, `civil_id`, `civil_id_type`, `date_of_birth`, and `father_name`. The moment that triggers `registration_bonus` campaigns, and the checkout gate that guarantees the type-prefixed learner username can be derived.
_Avoid_: Registration (registration is the OTP login; completion is the reward point)

**Threshold Scope**:
For `loyalty_reward` and `milestone_reward`: `lifetime` (cumulative across all history) or `windowed` (within `starts_at`..`ends_at`). Explicitly flagged so staff never create a lifetime campaign by accidentally leaving dates empty.

**Gift Expiry**:
The reclaim of unspent gift balance once a gift's `expires_at` passes, recorded as an `EXPIRY` transaction. Deadline is absolute (`ends_at`) or relative (receipt + N days).

**Referral**:
A customer invites another; when the invite completes, the referrer earns a `referral_bonus` campaign allocation. Blocked until a referral system exists.
_Avoid_: Invite, affiliate

### Commerce

**Bundle**:
A fixed, non-customizable package of exact Product Delivery Options offered together through the three-layer catalog. The Bundle is the Productable definition, distinct from its purchasable Bundle Product Delivery Options.
_Avoid_: Learning Path, customizable package

**Bundle Product Delivery Option**:
The purchasable Bundle SKU whose `BUNDLE` delivery method delegates fulfillment to its component Product Delivery Options. It has no independent learning entitlement or provider delivery.
_Avoid_: Bundle Delivery Method, Bundle definition

**Bundle Purchase**:
The immutable commercial record of a customer's purchase of one Bundle Product Delivery Option. It groups the component fulfillment and accounting lines and is the only customer-facing unit for Bundle history, cancellation, and refund.
_Avoid_: Component Order Item, Enrollment

**Bundle Component Order Item**:
An internal fulfillment and accounting line created for one component of a Bundle Purchase. It supports the component's Enrollment, allocation, provisioning, and refund audit but is never independently purchased, presented, cancelled, or refunded.
_Avoid_: Bundle Purchase, standalone Order Item

**Learning Path**:
A long-lived, goal-oriented ordered guide composed of existing Productable identities, with editorial content that introduces and concludes the guide. A Learning Path is not a Product, Product Delivery Option, Enrollment, or purchasable package. Its steps resolve to current Products for catalog information; Product archival or replacement does not change the path's stable Productable references.
_Avoid_: Route, journey, bundle, curriculum enrollment

**Path Introduction**:
The required opening editorial content that explains the purpose or starting point of a Learning Path. It is part of the guide, not a path step and not a customer-progress state.
_Avoid_: Step zero, enrollment start

**Path Conclusion**:
The required closing editorial content that explains the intended outcome or direction after the ordered steps. It is part of the guide, not a path step and not evidence that a customer completed anything.
_Avoid_: Completion record, final enrollment

**Purchase Eligibility**:
A customer is eligible to purchase an offering only when they have not previously acquired its educational content, directly or through a Bundle. Owning any Bundle component makes that Bundle ineligible.
_Avoid_: SKU-only ownership

**Purchase Price**:
The cheapest currently-buyable price across a product's published Product Delivery Options, after any featured or promotion discount; persisted as `product_prices.min_price`. It is the number a product card shows as `price`, the number `sortBy=price` orders by, and the basis of the price filter and the Price Bound.
_Avoid_: product price range, listed price

**Delivery Option Price**:
The price of one published Product Delivery Option, after any featured or promotion discount on that option (a Bundle Product Delivery Option prices at its plain selling price). A product's Purchase Price is the cheapest of its Delivery Option Prices, not the price of every option.
_Avoid_: bundle price, product price, option original price

**Price Bound**:
The lowest and highest Purchase Price in a scope — an endpoint's default catalogue with the request's filters ignored, reported as `metadata.filters.price`. Null members mean the scope has no priced product. It is a catalogue constant, unlike a card's per-product `price_range`, which spans that one product's published Product Delivery Options.
_Avoid_: price slider range, result-set price range

**Component Allocation**:
The portion of a Bundle's selling price assigned to one component, representing the amount actually paid for that component.
_Avoid_: Component base price

**Vendor**:
The school department that owns and presents catalog offerings, including its departmental landing page. It is not an external marketplace seller or a financial-settlement boundary.
_Avoid_: Marketplace seller

**Organization Landing Page**:
A dedicated public page presenting the shop's organization-management and educational-needs service. It is associated with one Vendor for its department-owned course offerings, but it is not the universal landing-page format for Vendors.
_Avoid_: Vendor Landing Page, generic landing-page template

**Organization Training Request**:
A public request from an organization for educational services. It records the contact person's identity and role, the organization name, manually entered requested course names, optional notes, and an optional supporting PDF. It is separate from a Collaboration Request and does not select existing shop courses.
_Avoid_: Course selection, Collaboration Request


**Customer**:
The shop account (`User`) that places orders. Orders snapshot customer identity (`customer_*` fields). Per-customer limits are keyed on this.
_Avoid_: buyer, client, shopper, user

**Coupon**:
A redemption code (`discount_coupons.code`) that activates a Promotion. Has its own total usage cap.
_Avoid_: voucher, promo code, discount code

**Promotion**:
A discount rule set (`discount_promotions`) — conditions ("if") and actions ("then") evaluated against an order context. One Promotion can be activated by many Coupons. Carries total and per-customer usage caps.
_Avoid_: discount, offer, deal

**Digital Asset**:
A standalone digital product (e.g. PDF, video) sold as a Product. Each asset has one downloadable file (the main media). Sold via a `DIRECT_DOWNLOAD` delivery option.
_Avoid_: File, attachment, download

**Enrollment**:
A customer's purchased access to a specific product delivery option, bounded by an access window and enrollment status. Links customer, order item, and delivery option.
_Avoid_: Order item, registration, subscription

**Access Window**:
The period an Enrollment grants access at its provisioning provider. It starts at the Enrollment's `access_start_date` (start of day, Tehran) and ends at the staff-set `access_end_date`, otherwise at the start plus the delivery option's `access_days`, otherwise runs unlimited. A null end means unlimited, not expired. Boundaries are day-granular in `Asia/Tehran` and reach providers as UTC instants; an end before the start is rejected before any provider call. The student panel shows the same window, preferring the stored granted window when the provider recorded one.
_Avoid_: validity period, expiry date, enrollment date

**Enrollment Survey**:
A feedback survey for the delivery experience of a Course or Seminar's Product Delivery Option, answered in the context of an individual Enrollment.
_Avoid_: Review

**Course Results**:
The outcomes presented to a student for an Enrollment, including course grades, quiz scores, and certificate information or access. Learning content is separate from Course Results.

**Teacher**:
An instructor profile record linked to at most one customer account. Existence of the link grants the teacher dashboard. A Teacher may exist unlinked (public course-page profile) without granting any account access.
_Avoid_: instructor, professor

**Seminar**:
A live-session product delivered via a LIVE_SESSION delivery option (BBB/Niliroom or Skyroom). Teachers are attached through the delivery-option pivot, not through an IMS course code.
_Avoid_: online course, webinar

**Session Login URL**:
A single-use, short-lived URL that authenticates the current teacher into the live-session provider's panel/room without credentials. Generated per delivery method: Skyroom `createLoginUrl` (room entry as presenter) or Niliroom login grant (panel login + room redirect). Teachers get login URLs; students get join URLs.
_Avoid_: join URL, access link

**Niliroom room**:
The provider-side meeting room for a BBB seminar, created manually by staff in the Niliroom panel and referenced by its opaque public ID stored in the delivery option's details (`nili_room_id`). Never created via API. The panel alone decides whether a meeting runs in the room — the platform stores no meeting reference and, when it issues a student join grant, asks the panel for the room's meeting (the panel returns the running one or starts it).
_Avoid_: meeting, BBB room

**Meeting Join Grant**:
The Niliroom grant a student redeems to attend a live meeting (`POST /meetings/{meeting}/join-grants`), issued for the student's enrolled identity and carrying no expiry. It returns the meeting's own join URL, so the student never lands in the panel UI — unlike a **Session Login URL**, which authenticates a teacher into the panel.
_Avoid_: login URL, panel link

**Skyroom room**:
The provider-side conference room for a Skyroom seminar, created manually in the Skyroom panel and referenced by its numeric ID stored in the delivery option's details (`room_id`). Never created via API.
_Avoid_: session, conference

### Providers & Integrations

**Provisioning Provider**:
An external system that a customer's or teacher's access is delivered through: IMS, Moodle, Moodle Quiz, LMS Eight, SpotPlayer, and the live-session panels Skyroom and Niliroom. `live_session_niliroom` is a delivery method, not a provider: it is served by Niliroom alone, and the legacy BigBlueButton integration is retired (ADR 0013). Moodle Quiz has no credentials of its own: it runs on the Moodle configuration.
_Avoid_: enrollment provider, integration, gateway, BBB as a provider

**Provider Capabilities**:
What a Provisioning Provider declares it can do, as data on its adapter: whether it accepts an Access Window, whether it can revoke access, whether it can reconcile an existing grant, and whether re-granting is idempotent. Shared code branches on these declarations instead of on the provider's name or adapter type.
_Avoid_: provider type, supported features

**Provisioning Reference**:
The typed record of what a Provisioning Provider granted — one class per provider, carrying the provider's identifiers plus its optional display fields. It is stored as its own complete array beside the granted Access Window, so a reference field can never be dropped by a storage allow-list, and it is rebuilt from storage only when its required identifiers are present.
_Avoid_: safe references, provider payload, provisioning data

**Provider Identity**:
The shop's durable record of who one learner is at one Provisioning Provider: the username (key) the shop addresses them by, the provider's own learner id where one exists, and when each was first and last seen. One row per learner per provider; a purchase and an import write the same row. The key is either derived by the shop (the Learner Key, Skyroom's `user-{id}`, Niliroom's `eshop/user-{id}`) or assigned by the provider (IMS's student id). For a derived provider the derivation always wins — a recorded key that disagrees with today's derivation is manual action, never a second account; for an assigned provider the recorded id is a reusable cache that is re-created once if the provider no longer knows it. SpotPlayer has no Provider Identity because it issues licences, not learner accounts.
_Avoid_: user provider account, import ledger, provider account, mapping record

**SMS Gateway**:
The external provider that delivers transactional SMS (IPPanel today). One gateway serves every SMS Notification Option, and switching it off stops all sending.
_Avoid_: SMS provider, SMS service

**SMS Notification Option**:
One transactional SMS the platform can send — a login code, a refund confirmation, an order-paid notice, an enrollment-ready notice, a wallet-credit notice — each with its own enabled switch and pattern code.
_Avoid_: SMS template, SMS type

**Moodle Login Token**:
A Moodle web-service token whose only permission is to request a customer's login URL. Never interchangeable with the Moodle Service Token.
_Avoid_: SSO token, auth token

**Moodle Service Token**:
The Moodle web-service token used for administrative calls (users, courses, enrolments). It carries far wider access than the Moodle Login Token and must not be used to log customers in.
_Avoid_: admin token, API token

### Account Security

**Ban**:
Hard account suspension: revokes active tokens and blocks login. Stronger than a soft block/deactivation.
_Avoid_: suspend, block, deactivate, disable

**Device fingerprint**:
Server-side hash of IP address + User-Agent, used to correlate anonymous activity across requests. Not a persistent hardware ID.
_Avoid_: device ID, hardware fingerprint

### Administrative Data Operations

**Import Run**:
The tracked administrative operation created from an uploaded spreadsheet, including its preview, approval decision, local commit result, provider outcomes, and downloadable error report.
_Avoid_: import job, upload session

**Import Preview**:
The validation result for an uploaded spreadsheet before any local user or provider data is changed. It identifies valid rows, invalid rows, identity conflicts, and requested provider provisioning.
_Avoid_: dry run, validation-only import

**Provider Provisioning Request**:
An explicit row-level request to ensure that a user's account exists in a named external learning provider. It is additive: an absent or false request does not remove or disable an external account.
_Avoid_: provider enablement, provider sync

**Spreadsheet Template**:
The XLSX example file generated from an import contract, containing the supported headings, localized aliases, optional fields, provider request columns, and example values.
_Avoid_: sample upload, import example

### Inbound Requests

**Contact Request**:
A message submitted through the public contact form for staff follow-up.
_Avoid_: Contact Us entry, contact message

**Collaboration Request**:
A proposal submitted through the public collaboration form for staff review, optionally including a supporting attachment.
_Avoid_: Collaboration entry, application

**Inbound Request Status**:
The follow-up state shared by Contact Requests, Collaboration Requests, and Advice Requests: pending, contacted, resolved, or no response.
_Avoid_: State, stage

**Assigned Staff Member**:
The staff member currently responsible for following up an inbound request.
_Avoid_: Handler, last handled by

### Cart

**Cart**:
The mutable, pre-purchase selection of offerings owned by one Customer or one guest token. It holds Cart Items and is priced on read; it is not an Order, it reserves nothing, and its totals are a preview that checkout recomputes.
_Avoid_: basket (in backend prose), pending order

**Cart Item**:
One line in a Cart, naming exactly one Product Delivery Option, its quantity, and its Payment Intent. A Cart may hold at most one Cart Item per Product Delivery Option — the `unique_cart_product` constraint — so a repeated add is a duplicate, not a second line.
_Avoid_: cart line, basket entry, cart product

**Payment Intent**:
A Cart Item's choice to settle in full or place a deposit: `payment_type`, either `full_payment` or `pre_payment`. It is a property of the line, not of the Cart, the Customer, or the eventual Order, and it is set when the line is added and changed by updating the line.
_Avoid_: payment method, payment plan, installment

**Quantity Rule**:
The per-Delivery-Option limit on how many units one Cart Item may hold. It reads the Productable type, and every Productable currently refuses multiple quantity, so the permitted quantity is exactly one; the option's own `allow_multiple_quantity` flag is not part of this rule. A request exceeding it is a `quantity` error, distinct from the add-path duplicate refusal.
_Avoid_: stock limit, capacity, max per order

> Distinction to keep sharp: a **Campaign** credits wallet gift balance; a **Promotion** (`DiscountPromotion`) discounts product prices. They are unrelated.
