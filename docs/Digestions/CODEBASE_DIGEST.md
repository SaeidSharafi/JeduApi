# Codebase Digest: Overview & Reference Guide

## Architecture

Headless Laravel API for educational commerce. Admin and shop interfaces share Actions/Services. Controllers delegate business logic; `app/Data/` uses `spatie/laravel-data` DTOs for request/response contracts. API responses use `apiResponse()`. Admin authenticates staff; shop authenticates customers through separate guards.

Admin spreadsheet imports and private User exports enter through `app/Actions/Admin/ImportExport/`: preview, explicit atomic local approval, post-commit standalone provider-account jobs, run polling, and synchronous filtered export generation/authenticated download. Configured retention and the hourly cleanup command expire private artifacts and redact row snapshots while preserving safe run history. `UserQueryDefinition` shares list/export filters and deterministic ordering. Account capabilities are separate from Enrollment provisioning. The [core logic digest](DIGEST_CORE_LOGIC.md#spreadsheet-importexport-engine-appservicesimportexport) owns this workflow; [API interfaces](DIGEST_API_INTERFACES.md#importexport-controllers-apphttpcontrollersapiadminimportexport) owns request/result contracts.

Catalog separates content (`Course`, `Seminar`, `DigitalAsset`, `Bundle`), commercial `Product`, and buyable `ProductDeliveryOption`. Checkout creates orders with purchase snapshots; payment and enrollment provisioning have separate lifecycles. `EnrollmentCourseResolver` returns one `ResolvedEnrollmentCourse` whether the enrollment reads a live delivery option or its immutable historical purchase snapshot, and rejects records with neither or both sources. `EnrollmentManagementPolicy` uses that source boundary to decide whether managed provisioning, recovery, retries, plan rebuilding, backfill, and provider jobs are supported. Historical course enrollments keep required order/item links and resolve their course without creating catalog rows. Filterable listings and global search report a per-scope **Price Bound** in response metadata; the bound is a catalogue constant of the endpoint's scope, not derived from the request's filters ([ADR 0018](../adr/0018-price-bounds-are-per-scope-catalogue-constants.md)).

`EnrollmentAccessState` owns effective Enrollment entry; windowed providers retain a separate confirmed grant for entry and operator reconciliation (`provisioning:reconcile-access`). Purchase and import flows share the `ProviderIdentity` ledger but keep separate provider capabilities. Course and Seminar result gating uses the Enrollment's exact Product Delivery Option. `ProductableEnum` owns survey product-type capability, while `EnrollmentSurveyPolicyAction` owns survey and result eligibility; student detail/list/live quiz reads redact grades in response assembly while preserving stored and cached provider scores. `/api/v1/shop/webhooks/porsline-surveys` authenticates Porsline separately from enrollment-token correlation and records completion once. See [API contracts](DIGEST_API_INTERFACES.md#porslinesurveywebhookcontroller-apphttpcontrollersapishopwebhooksporslinesurveywebhookcontrollerphp) and [workflow details](DIGEST_CORE_LOGIC.md#student-dashboard-actions-appactionsshopstudent).

Full-text search has one deployment-level **search engine** — `pgroonga` or `typesense` — stored as a setting and owned by `SearchEngineService` (`app/Services/SearchEngineService.php`), which is the single answer both the PGroonga query path and the Typesense availability checks consult. The five PGroonga indexes exist exactly when that engine is `pgroonga`, because an index makes the planner load the library on every connection (~200 ms) whether or not the deployment searches; `pgroonga:engine` moves the setting and the indexes together. Entry points: `SearchEngineService` and the two operator commands in [core logic digest](DIGEST_CORE_LOGIC.md#searchengineservice-appservicessearchengineservicephp), table-level detail in the [schema digest](DIGEST_SCHEMA.md).

Publishing content must also clear the **storefront's** cache, which is a separate system from this application's cache. A write path dispatches `StorefrontCacheInvalidated`, a listener queues `RevalidateStorefrontCacheJob`, and `StorefrontRevalidationService` posts the affected storefront tags to `{storefront}/api/revalidate` with a shared secret; the tag vocabulary lives in `StorefrontTag` and stays out of `CacheTag`/`CacheKey`. The dispatch always follows the last backend invalidation for that change, which is why price and availability notify from inside the recalculation jobs rather than from the actions ([ADR 0019](../adr/0019-storefront-revalidation-is-an-explicit-outbound-side-effect.md)); [core logic digest](DIGEST_CORE_LOGIC.md#storefront-cache-revalidation-appeventsstorefrontcacheinvalidatedphp) owns the workflow and failure behaviour.

The **admin home dashboard** is five read-only report blocks (`/api/v1/admin/dashboard/{summary,money,live,wallet,rankings}`) split by freshness, query cost, permission and failure domain so the SPA can render and retry them independently. They are a deliberate exception to the write-path Actions convention: each block delegates its calculations to its own `Dashboard*Report` service, a shared `DashboardPeriod` owns all Jalali/Tehran window math, and a shared `DashboardBlockCache` owns per-block caching and response metadata. `dashboard.view` exposes the live block; `dashboard.financials` gates the other four. Entry points: [API interfaces](DIGEST_API_INTERFACES.md#dashboard-report-controllers-apphttpcontrollersapiadmindashboard) for routes/permissions/response shapes and [core logic digest](DIGEST_CORE_LOGIC.md#dashboard-reports-appservicesdashboard-apphttpcontrollersapiadmindashboard) for the metric rules, period semantics and cache behaviour.

### Production deployment

`deploy/production/install.sh` configures the Compose stack and host nginx. All persistent production files use bind mounts under `JEDU_DATA_DIR` (default `./data` beside the compose files): PostgreSQL, Redis, Typesense, Laravel uploads/logs, and Caddy state. Back up that directory with `.env`; the deployment guide documents cleanup and the one-time transition from the old test volumes.

## Using uploaded digests in chat

These files support questions about codebase without repository access. Use uploaded content as reference; code paths and class names identify implementation locations, not files chatbot can open. No `AGENTS.md`, README, or other repository documents required to follow this guide.

Select relevant sections by question. Use cross-references only when target file also uploaded. Missing field definitions, validation rules, response shapes, or external decision context → state what supplied docs establish and flag missing detail. DTO/class names alone do not establish contracts. Code and generated API docs can verify details only when actually available.

| Question | Reference file | Contents |
| --- | --- | --- |
| What is entity for? How does it relate to others? | [Data models](DIGEST_DATA_MODELS.md) | Model purpose, relationships, casts, helpers |
| How does operation work? What else does it affect? | [Core logic](DIGEST_CORE_LOGIC.md) | Actions/Services, events/jobs, workflows, side effects, failures |
| Which endpoint? Which auth/input/output? | [API interfaces](DIGEST_API_INTERFACES.md) | Routes, guards, documented request/response contracts, controller/action pointers |
| Which columns, keys, constraints? | [Schema](DIGEST_SCHEMA.md) | Tables, columns, indexes, foreign keys |
| How do major domain concepts fit together? | [Architectural blueprint](Jedu_E-Commerce_Architectural_Blueprint.md) | Cross-domain narrative and examples |

Upload relevant files for narrow questions; upload all digests for broad or cross-domain questions. Overview optional when detailed reference already matches question. Some entries name DTOs without full field definitions; those entries are navigation references, not complete payload specifications.

## Reading with repository access

Locate affected code through Graphify/search; read scoped code/tests first. This overview is optional orientation for unfamiliar domains. Consult matching digest sections only for unresolved domain meaning, workflow boundaries, cross-module effects, or explicit path-rule requirements. Reuse facts already read; no mandatory digest preload. For exact details, use models, DTOs, routes, migrations, or Boost schema tools directly. Current implementation decides conflicts; flag mismatches.

Understanding and maintenance are separate: before finishing code changes, inspect affected digest sections and update changed reference facts, including new coverage. Reuse sections already read; leave unrelated digests unloaded. Preserve detailed references for chatbot uploads.

Use Graphify for code navigation when graph available. For digest navigation:

```bash
rg -n '^#{1,4} ' docs/Digestions/DIGEST_CORE_LOGIC.md
rg -n 'Order|Payment|Checkout' docs/Digestions/DIGEST_CORE_LOGIC.md
sed -n 'START,ENDp' docs/Digestions/DIGEST_CORE_LOGIC.md
```

Replace `START,END` with section bounds. Stop expanding once affected entry points, contracts, invariants, and dependencies understood.

## Reference organization

Preserve detail needed for chatbot questions without code access. Each fact has primary home: relationships/casts in models, columns/indexes/constraints in schema, workflows in core logic, endpoint auth and request/response contracts in API interfaces. Cross-link repeated details; retain brief local context. Useful technical detail remains valuable even when easy to find in code.
