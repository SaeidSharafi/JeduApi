# Digest: API Interfaces & Endpoints

## Validation error responses
- API `ValidationException` responses use HTTP 422 and the standard `{message, errors, metadata}` envelope. When callers do not provide a message and the flattened `errors` payload contains exactly one non-empty message, `message` uses that detail. Empty or multiple validation messages use the localized generic validation message. The full field-keyed `errors` payload remains unchanged. Clients should display `message` in a toast and may additionally map `errors` to individual fields.

## Success response metadata
- `apiResponse()->success($data, $message, $code, $metadata)` takes `metadata` as its fourth argument for facts that describe the payload rather than belong to it. It defaults to `[]`, so every success response that has nothing to report keeps `metadata` as an opaque empty array; only the Price Bound endpoints below pass it. `ApiSuccessResponse` renders the standard success envelope as `{message, data, metadata}`.
- **Price Bound listings** report the scope's catalogue **Price Bound** in that slot as `metadata.filters.price = {min: int|null, max: int|null}` — the lowest and highest Purchase Price of the endpoint's **default** scope. The endpoints are `GET /api/v1/shop/courses`, `GET /api/v1/shop/seminars`, `GET /api/v1/shop/digital-assets`, `GET /api/v1/shop/category/{slug}/courses`, `GET /api/v1/shop/category/{slug}/seminars`, `GET /api/v1/shop/category/{slug}/digital-assets` and `GET /api/v1/shop/search` (which follows its own rule below). A type listing bounds its own productable type's whole catalogue; each category listing bounds **that category's** catalogue for the endpoint's productable type only, so two categories report their own ranges and a category with no available product of that type reports `{min: null, max: null}`. Both members are null together when the scope is empty, never `0` (a free product legitimately reports `0`). The bound ignores every request filter and the paginated `data` payload is unchanged; the category endpoints accept only `page`/`per_page` today, so there is no request filter to ignore there. `/bundles`, `/good-for-start/category/{slug}/courses` and `/category/{slug}` carry no bound. See the [CataloguePriceBoundService workflow](DIGEST_CORE_LOGIC.md#cataloguepriceboundservice-appservicescataloguepriceboundservice).
- `GET /api/v1/shop/search` reports the same slot over what the search can actually return: the requested `productable_type`'s bound, or — when the request names none — the bound across every shopped type (courses, seminars, digital assets; never bundles). A search whose `result_types` excludes `product`, or that names a `productable_type` outside the shopped catalogue (e.g. `bundle`, which has no price range to describe), can never return a priced product, so it omits the bound and leaves `metadata` an empty array. The bound is the catalogue constant of that scope: the request's `filter.*` and `q` never move it, and search product cards keep `price_data: null` because the bound is envelope-level.

Reference for uploaded-doc chat: routes, auth, documented request/response contracts, and implementation pointers. DTO names without field definitions are not complete payload specifications; flag missing fields/shapes. Code and generated API docs usable only when available. Reading guide: `CODEBASE_DIGEST.md` when uploaded.

## E2E Control Interface (`/api/v1/e2e/*`)
**Environment:** Routes are registered only when `APP_ENV=e2e`.
**Authentication:** Destructive control requests require the `X-E2E-Key` header matching `E2E_CONTROL_KEY` using constant-time comparison.

### TestingDatabaseResetController (`app/Http/Controllers/Testing/TestingDatabaseResetController.php`)
- `reset()`: **Route:** `POST /api/v1/e2e/reset` - Requires `X-E2E-Key`, takes a distributed reset lock, blocks application work, drains and terminates E2E workers, flushes the dedicated E2E Redis queue/cache databases, clears the dedicated E2E media disk, rebuilds the isolated E2E database, synchronizes staff/user permissions, and waits for worker readiness. The standard success envelope contains a unique `reset_id`, `readiness: ready`, and fresh bootstrap staff/customer credentials, passwords, and Sanctum tokens. Requests outside E2E or with a missing/invalid control key are rejected without touching data; infrastructure failures return `E2E_RESET_FAILED` with a correlation ID.

### Simulator payment method
- **Availability:** `simulator` is included by `GET /api/v1/shop/payment/gateways` and accepted by checkout/retry only in E2E when `PAYMENT_SIMULATOR_ENABLED=true`.
- **Initiation contract:** The backend sends `order_reference`, `payment_reference`, `amount`, `callback_url`, optional bounded `delay_seconds`, and an HMAC signature to the standalone gateway simulator, which returns a browser redirect URL.
- **Callback contract:** The normal `POST|GET /api/v1/shop/payment/gateway/callback/{payment:uuid}` validates the simulator signature and exact Order, Payment, amount, and terminal outcome. Failure leaves the Order retryable; a retry creates another Payment for the same Order.

### Black-box E2E operating contract
- **Runbook:** `docs/e2e/BLACK_BOX_STACK.md` version 1 is the source-independent contract for stack variables, image overrides, service health, startup/shutdown, reset authentication, bootstrap identities, caller-owned API arrangement, browser actions, and Mailpit/gateway reset.
- **Reset response:** Successful reset data contains `reset_id`, `readiness`, and fresh `staff`/`customer` records with IDs, email, phone, password, and Sanctum token. Invalid control keys and non-E2E requests return 403 without state mutation; infrastructure failures return 503 with `E2E_RESET_FAILED` and `reset_id`.
- **Safety verification:** Provider fakes, production configuration rejection, reset authorization/isolation, and signed simulator lifecycle/idempotency are covered by automated tests; the external browser scenario consumes these interfaces through the assembled stack.

## Admin API Interface (`/api/v1/admin/*`)
**Authentication:** `auth:staff` guard with `admin.audit` middleware  
**Response Pattern:** All responses use `spatie/laravel-data` DTOs via `ResponseService`.
**Scribe Response Files:** Stored in `resources/responses/` (version-controlled). All `@responseFile` paths reference this directory. `App\Scribe\OpenApi\AddResponseExamples` exports same-status JSON scenarios as named OpenAPI media-type examples so the Scalar viewer can select each example; generated schemas are preserved.

### StaffController (`app/Http/Controllers/Api/Admin/StaffController.php`)
- `index()`: **Route:** `GET /api/v1/admin/staff` - **Delegates to:** Staff listing action - **Response DTO:** StaffData collection
- `store(StaffCreateData $request)`: **Route:** `POST /api/v1/admin/staff` - **Request DTO:** StaffCreateData - **Delegates to:** CreateStaffAction - **Response DTO:** StaffData
- `show(Staff $staff)`: **Route:** `GET /api/v1/admin/staff/{staff}` - **Delegates to:** Staff retrieval - **Response DTO:** StaffData
- `update(StaffUpdateData $request, Staff $staff)`: **Route:** `PUT /api/v1/admin/staff/{staff}` - **Request DTO:** StaffUpdateData - **Response DTO:** StaffData
- `destroy(Staff $staff)`: **Route:** `DELETE /api/v1/admin/staff/{staff}` - **Delegates to:** Staff deletion action

### RoleController (`app/Http/Controllers/Api/Admin/RoleController.php`)
- `index()`: **Route:** `GET /api/v1/admin/roles` - **Delegates to:** Role listing - **Response DTO:** RoleData collection
- `store(RoleCreateData $request)`: **Route:** `POST /api/v1/admin/roles` - **Request DTO:** RoleCreateData - **Response DTO:** RoleData
- `show(Role $role)`: **Route:** `GET /api/v1/admin/roles/{role}` - **Response DTO:** RoleData
- `update(RoleUpdateData $request, Role $role)`: **Route:** `PUT /api/v1/admin/roles/{role}` - **Request DTO:** RoleUpdateData - **Response DTO:** RoleData
- `destroy(Role $role)`: **Route:** `DELETE /api/v1/admin/roles/{role}` - **Delegates to:** Role deletion

### PermissionController (`app/Http/Controllers/Api/Admin/PermissionController.php`)
- `index()`: **Route:** `GET /api/v1/admin/permissions` - **Delegates to:** Permission listing - **Response DTO:** PermissionData collection

### VendorController (`app/Http/Controllers/Api/Admin/VendorController.php`)
- `index()`: **Route:** `GET /api/v1/admin/vendors` - **Delegates to:** Vendor listing - **Response DTO:** VendorData collection
- `store(VendorCreateData $request)`: **Route:** `POST /api/v1/admin/vendors` - **Request DTO:** VendorCreateData - **Response DTO:** VendorData
- `show(Vendor $vendor)`: **Route:** `GET /api/v1/admin/vendors/{vendor}` - **Response DTO:** VendorData
- `update(VendorUpdateData $request, Vendor $vendor)`: **Route:** `PUT /api/v1/admin/vendors/{vendor}` - **Request DTO:** VendorUpdateData - **Response DTO:** VendorData
- `destroy(Vendor $vendor)`: **Route:** `DELETE /api/v1/admin/vendors/{vendor}` - **Delegates to:** Vendor deletion

### OrganizationPageController (`app/Http/Controllers/Api/Admin/LandingPage/OrganizationPageController.php`)
- `show()`: **Route:** `GET /api/v1/admin/landing-pages/organization` - **Response DTO:** OrganizationPageData for the database-enforced singleton page, including the selected Vendor ID, page content, FAQ JSON, denormalized public media URLs, and Mediable media
- `update(OrganizationPageUpdateData $request)`: **Route:** `PUT /api/v1/admin/landing-pages/organization` - **Request DTO:** OrganizationPageUpdateData - **Response DTO:** OrganizationPageData - Requires one Vendor, replaces the page content, FAQ items, and `hero`/`educational_calendar` media associations, and stores their URLs in `hero_image_url`/`educational_calendar_url`. Partner data is intentionally not accepted because the existing dedicated partners link remains canonical.

### OrganizationTrainingRequestController (`app/Http/Controllers/Api/Admin/OrganizationTrainingRequest/OrganizationTrainingRequestController.php`)
- `index(OrganizationTrainingRequestListQueryData $query)`: **Route:** `GET /api/v1/admin/organization-training-requests` - Requires `organization_training_requests.view_any`; returns paginated OrganizationTrainingRequestListItemData with the tracking-code `reference`, status, assignment, and attachment presence. `filter[search]` matches the tracking code along with representative name, phone, position, and organization name.
- `show(OrganizationTrainingRequest $organizationTrainingRequest)`: **Route:** `GET /api/v1/admin/organization-training-requests/{organization_training_request}` - Requires `organization_training_requests.view`; returns OrganizationTrainingRequestData including the shared PrivateFileData attachment metadata and its protected request-scoped download URL.
- `status(ContactRequestStatusData $data, OrganizationTrainingRequest $organizationTrainingRequest)`: **Route:** `PATCH /api/v1/admin/organization-training-requests/{organizationTrainingRequest}/status` - Requires update permission, uses the shared InboundRequestStatusEnum values, and returns only the standard updated response metadata so update-only staff cannot read request details.
- `assignment(ContactRequestAssignmentData $data, OrganizationTrainingRequest $organizationTrainingRequest)`: **Route:** `PATCH /api/v1/admin/organization-training-requests/{organizationTrainingRequest}/assignment` - Requires update permission, validates non-banned assignees, supports unassignment, and returns only standard updated response metadata so assignment-only staff cannot read request details.
- Attachment downloads use the request-scoped `OrganizationTrainingRequestAttachmentDownloadController` route `GET /api/v1/admin/organization-training-requests/{organizationTrainingRequest}/attachment/download`, authorized against the request's `view` policy. The response contains no public storage URL.

### TeacherController (`app/Http/Controllers/Api/Admin/TeacherController.php`)
- `index()`: **Route:** `GET /api/v1/admin/teachers` - **Delegates to:** Teacher listing - **Response DTO:** TeacherData collection
- `store(TeacherCreateData $request)`: **Route:** `POST /api/v1/admin/teachers` - **Request DTO:** TeacherCreateData - **Response DTO:** TeacherData
- `show(Teacher $teacher)`: **Route:** `GET /api/v1/admin/teachers/{teacher}` - **Response DTO:** TeacherData
- `update(TeacherUpdateData $request, Teacher $teacher)`: **Route:** `PUT /api/v1/admin/teachers/{teacher}` - **Request DTO:** TeacherUpdateData - **Response DTO:** TeacherData
- `destroy(Teacher $teacher)`: **Route:** `DELETE /api/v1/admin/teachers/{teacher}` - **Delegates to:** Teacher deletion

### TermController (`app/Http/Controllers/Api/Admin/TermController.php`)
- `index()`: **Route:** `GET /api/v1/admin/terms` - **Delegates to:** Term listing - **Response DTO:** TermData collection
- `store(TermCreateData $request)`: **Route:** `POST /api/v1/admin/terms` - **Request DTO:** TermCreateData - **Response DTO:** TermData
- `show(Term $term)`: **Route:** `GET /api/v1/admin/terms/{term}` - **Response DTO:** TermData
- `update(TermUpdateData $request, Term $term)`: **Route:** `PUT /api/v1/admin/terms/{term}` - **Request DTO:** TermUpdateData - **Response DTO:** TermData
- `destroy(Term $term)`: **Route:** `DELETE /api/v1/admin/terms/{term}` - **Delegates to:** Term deletion

### UserController (`app/Http/Controllers/Api/Admin/User/UserController.php`)
- `index(UserQueryDefinition $query)`: **Route:** `GET /api/v1/admin/users` — **Permission:** `users.viewAny`; paginated `UserListItemData` collection. Shares allowed filters, sorts, wallet loading and ascending ID tie-breaking with export; see the [export query contract](DIGEST_CORE_LOGIC.md#spreadsheet-importexport-engine-appservicesimportexport).
- `store(UserCreateData $request)`: **Route:** `POST /api/v1/admin/users` - **Request DTO:** UserCreateData - **Response DTO:** UserData
- `show(User $user)`: **Route:** `GET /api/v1/admin/users/{user}` - **Response DTO:** UserData
- `update(UserUpdateData $request, User $user)`: **Route:** `PUT /api/v1/admin/users/{user}` - **Request DTO:** UserUpdateData - **Response DTO:** UserData
- `destroy(User $user)`: **Route:** `DELETE /api/v1/admin/users/{user}` - **Delegates to:** User deletion

### ImportExport controllers (`app/Http/Controllers/Api/Admin/ImportExport/`)
- `CreateExportController`: **Route:** `GET /api/v1/admin/{resource}/export` (currently `users`) — staff authentication and separate **Permission:** `users.export`; accepts resource-specific `filter[...]` and `sort` matching the selected resource list, ignores pagination. Generic export API documentation describes these resource-dependent parameters without listing User fields; currently `users` uses the User list query contract. **Request DTO:** `ExportRequestData`, optional `locale=fa|en` for spreadsheet headings and enum labels (defaults to application locale; unsupported locale -> 422). **Response DTO:** `ExportArtifactData` through `apiResponse()->success()`: `{resource, filename, download_url, expires_at}`. Generation is synchronous; `filename=users-export.xlsx`, `download_url` is a relative signed authenticated download reference valid for 24 hours; `expires_at` is an ISO timestamp. Unknown resource -> 404, unsupported filter/sort -> 400. Safe columns and formatting are specified in the [core logic digest](DIGEST_CORE_LOGIC.md#spreadsheet-importexport-engine-appservicesimportexport).
- `DownloadExportController`: **Route:** `GET /api/v1/admin/{resource}/export/{artifact}` (artifact UUID) — downloads the stored private XLSX with `Cache-Control: private, no-store`. Requires staff authentication (401 otherwise), `users.export` permission (403 otherwise), and an unmodified unexpired signed reference (403 otherwise). Missing file/unregistered resource -> 404. Download never regenerates the export. Any staff member holding the export permission and valid reference may download it. Link expiry blocks access; an hourly bounded cleanup removes expired inventoried exports.
- `DownloadImportTemplateController` (`DownloadImportTemplateController.php`): **Route:** `GET /api/v1/admin/{resource}/import/template` (`/api/v1/admin/users/import/template`) — streams the generated XLSX template (`{resource}-import-template.xlsx`) built from the resource column contract. Enum examples and guidance follow the application locale; Persian and English enum labels and raw keys are accepted on upload in either locale. **Permission:** `imports.template`. Unregistered resource -> 404.
- `PreviewImportController` (`PreviewImportController.php`): **Route:** `POST /api/v1/admin/{resource}/import?identity_key=phone` (`/api/v1/admin/users/import`, multipart) — **Request DTO:** `ImportPreviewRequestData` (`file` XLSX up to 5 MB in the body, `identity_key` = `phone` | `email` in the query string, required only for `users`; resources without identity matching may omit it) — **Response DTO:** `ImportPreviewData`; the stable `identity_key` field is null when omitted for an import without identity matching. **Permission:** `imports.preview`.
  - The route segment is constrained to the registered resources, so an unregistered resource returns 404 without reaching the controller.
  - Envelope keys are resource agnostic: `run_id`, `resource`, `status` (`preview_ready`), `identity_key`, `summary` (`total_rows`/`valid_rows`/`invalid_rows`/`create_count`/`update_count`/`provider_provisioning_request_count`), `rows[]` (`row_number`, `status` = `valid`|`invalid`, `operation` = `create`|`update`|null, `errors[]` of `{field, code, message}`, `data` owned by the resource contract), `can_approve` and `approval_warning`.
  - Structural spreadsheet problems (no data rows, more than 2000 data rows, missing required headings, unknown headings) return 422 with messages under `errors.file`. The first worksheet is read as it is: extra worksheets, merged cells, alignment and formatting are ignored rather than repaired, because the downloadable template defines the expected shape.
  - Preview never mutates stored resources and never calls a provider; it stores the private upload plus the immutable Import Run.
- `ApproveImportController` (`ApproveImportController.php`): **Route:** `POST /api/v1/admin/{resource}/import/{run}/approve` (`/api/v1/admin/users/import/{run}/approve`) — **Request DTO:** `ImportApprovalRequestData` (`include_valid_rows=true` is required only when invalid preview rows exist) — **Response DTO:** `ImportApprovalData`. **Permission:** `imports.approve`.
  - Approval atomically creates/updates every valid local User, skips invalid rows, preserves omitted optional update values, and returns `status=processing` when provider work is queued (`completed` for local-only imports), with `created_count`, `updated_count`, and `provider_queued_count`.
  - Repeated approval is idempotent and returns the stored local result without repeating User mutations, even after expiry. An unapproved expired preview returns 422 with a safe expiry message; approval checks the absolute run deadline under the same lock as mutation. Identity or stored-file drift returns 422 before mutation. Passwords are never returned.

- `ShowImportRunController` (`ShowImportRunController.php`): **Route:** `GET /api/v1/admin/{resource}/import/{run}` (run UUID; currently `users`) — staff authentication, separate **Permission:** `imports.results`; missing run/unregistered resource -> 404, missing auth -> 401, missing permission -> 403. **Response DTO:** `ImportRunData` through `apiResponse()`; `identity_key` remains present and is nullable for imports without identity matching.
  - Envelope: `run_id`, `resource`, `status`, `identity_key`, `summary`, `rows[]`, `error_report`. Summary: `total_rows`, `valid_rows`, `invalid_rows`, `created_count`, `updated_count`, `local_failure_count` (0, since local failures roll back), `provider_success_count`, `provider_failure_count`, `retryable_provider_failure_count`.
  - Row: `row_number`, `status` (`valid` before approval, `completed` for imported local rows, `invalid` for skipped rows), `operation` (`create`/`update` before approval, `created`/`updated` after approval, null for invalid rows), resource-owned `data` (safe committed User payload includes `id`), `providers` keyed by provider with `{status, message}`, and `errors` (`{field, code, message}`). Attempt counts/idempotency keys/raw exceptions are internal and omitted; passwords never appear.
  - Provider flags: `provision_moodle`, `provision_ims`, `provision_niliroom`, `provision_skyroom`; absent/blank/false means no operation, true requests an account only. `provision_spotplayer` is no longer accepted because SpotPlayer cannot create standalone accounts. Room/course enrollment and access grants are outside this workflow.
  - Run remains `processing` while any provider is queued/running, then becomes `completed` or `completed_with_provider_failures`. Independent statuses: `queued`, `processing`, `succeeded`, `failed`, `retryable_failed` (automatic retry exhausted); messages are safe localized text. Safe transient failures retry up to three attempts; ambiguous IMS creation requires manual verification. Polling refreshes `error_report` from persisted outcomes and returns the authenticated download URL only when validation errors or final provider failures qualify. Polling error messages are value-free localized text while preserving each row error's field/code/message shape.
  - `GET /api/v1/admin/{resource}/import/{run}/errors`: private XLSX attachment (`row_number`, `field`, `code`, `message`, `provider`) with `Cache-Control: private, no-store`; same staff authentication and `imports.results` permission as polling. Resource and UUID are both scoped. Missing run/file or no qualifying errors -> 404. Reports use sanitized persisted outcomes, a revision fingerprint and the run lifecycle lock; unchanged reports reuse the artifact. No signed/public URL.
  - Retention: `IMPORT_EXPORT_RETENTION_HOURS` defaults to 24. Preview creation stores an absolute deadline; terminal approval/provider completion starts a fresh window. At expiry polling remains available with unchanged run status/summary/provider counts, empty row data/errors and unavailable report metadata. Cleanup retains row shells while clearing identity, row data/errors, local result payloads and provider messages. Successful cleanup sets `artifacts_redacted_at` so completed rows leave later batches; failed file deletion remains retryable after `artifacts_cleanup_retry_after`. Export downloads require a matching unexpired artifact inventory record in addition to the signed URL. `imports:cleanup-artifacts` runs hourly in bounded batches with overlap protection; active provider runs are deferred.

- **Spreadsheet audit side effect:** Authenticated preview, approval, export generation and export download each write exactly one `AdminActionLog` record. POST operations use `action_type=create`; GET export operations use `view`. Audit metadata uses operation names `import_preview`, `import_approve`, `export_create`, `export_download`, registered resource and applicable run/artifact UUID. It contains outcome/failure code, safe preview/approval counts, generated filenames, allowlisted export categorical/date filters and supported sort keys. Workbooks, row data, client filenames, free-text/personal filters, arbitrary query keys and signed URL signatures are omitted. The API response envelopes and route contracts above are unchanged; see the [audit workflow](DIGEST_CORE_LOGIC.md#middleware-apphttpmiddleware) for details.

### CategoryController (`app/Http/Controllers/Api/Admin/Category/CategoryController.php`)
- `index()`: **Route:** `GET /api/v1/admin/category` - **Delegates to:** Category listing with hierarchy - **Response DTO:** CategoryData collection
- `store(CategoryCreateData $request)`: **Route:** `POST /api/v1/admin/category` - **Request DTO:** CategoryCreateData - **Response DTO:** CategoryData
- `show(Category $category)`: **Route:** `GET /api/v1/admin/category/{category}` - **Response DTO:** CategoryData
- `update(CategoryUpdateData $request, Category $category)`: **Route:** `PUT /api/v1/admin/category/{category}` - **Request DTO:** CategoryUpdateData - **Response DTO:** CategoryData
- `destroy(Category $category)`: **Route:** `DELETE /api/v1/admin/category/{category}` - **Delegates to:** Category deletion

### CategoryItemsController (`app/Http/Controllers/Api/Admin/Category/CategoryItemsController.php`)
- `__invoke(Category $category)`: **Route:** `GET /api/v1/admin/category/{category}/items` - **Delegates to:** Category product listing - **Response DTO:** ProductData collection

### GoodForStartController (`app/Http/Controllers/Api/Admin/Content/GoodForStartController.php`)
- `__invoke(SetGoodForStartData $request, Category $category, SetGoodForStartAction $action)`: **Route:** `POST /api/v1/admin/category/{category}/good-for-start` - **Request DTO:** SetGoodForStartData - **Delegates to:** SetGoodForStartAction - **Response:** success message with updated item count

### CourseController (`app/Http/Controllers/Api/Admin/Product/CourseController.php`)
- `index()`: **Route:** `GET /api/v1/admin/course` - **Delegates to:** Course listing - **Response DTO:** CourseData collection
- `store(CourseCreateData $request)`: **Route:** `POST /api/v1/admin/course` - **Request DTO:** CourseCreateData - **Response DTO:** CourseData
- `show(Course $course)`: **Route:** `GET /api/v1/admin/course/{course}` - **Response DTO:** CourseData
- `update(CourseUpdateData $request, Course $course)`: **Route:** `PUT /api/v1/admin/course/{course}` - **Request DTO:** CourseUpdateData - **Response DTO:** CourseData
- `destroy(Course $course)`: **Route:** `DELETE /api/v1/admin/course/{course}` - **Delegates to:** Course deletion

### DigitalAssetController (`app/Http/Controllers/Api/Admin/Product/DigitalAssetController.php`)
- `index()`: **Route:** `GET /api/v1/admin/digital-asset` - **Delegates to:** Digital asset listing - **Response DTO:** DigitalAssetData collection
- `store(DigitalAssetCreateData $request)`: **Route:** `POST /api/v1/admin/digital-asset` - **Request DTO:** DigitalAssetCreateData (short_name, full_name) - **Response DTO:** DigitalAssetData
- `show(DigitalAsset $digitalAsset)`: **Route:** `GET /api/v1/admin/digital-asset/{digital_asset}` - **Response DTO:** DigitalAssetData (includes short_name, full_name)
- `update(DigitalAssetUpdateData $request, DigitalAsset $digitalAsset)`: **Route:** `PUT /api/v1/admin/digital-asset/{digital_asset}` - **Request DTO:** DigitalAssetUpdateData (includes short_name, full_name) - **Response DTO:** DigitalAssetData
- `destroy(DigitalAsset $digitalAsset)`: **Route:** `DELETE /api/v1/admin/digital-asset/{digital_asset}` - **Delegates to:** Digital asset deletion
- **DTO Fields:** DigitalAsset DTOs use `short_name` (max 100 chars) and `full_name` (max 191 chars)

### DownloadFileIndexController (`app/Http/Controllers/Api/Admin/Product/DownloadFileIndexController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/digital-assets/download-files` - **Auth:** `FILE_VIEW_ANY` (`view-any` on `DigitalAsset`) - **Query:** `folder` (path relative to the library root; omitted = root), `search` (recursive filename match from the current folder), `cursor` (opaque `metadata.next_cursor`), `per_page` (1-100, default 20) - **Response:** `DownloadFileData` list for that folder with `path`, `name`, `size`, `size_label`, Jalali `modified_at`; `metadata` carries `folder`, `breadcrumbs`, `folders` (`DownloadFolderData`: `name`, `path`, empty while searching), `next_cursor`, `total`, `truncated`. Paths are root-relative and never include storage URLs.

### SelectDownloadFileController (`app/Http/Controllers/Api/Admin/Product/SelectDownloadFileController.php`)
- `__invoke(SelectDownloadFileData $request)`: **Route:** `POST /api/v1/admin/digital-assets/download-files/select` - **Auth:** `FILE_VIEW_ANY` - **Request DTO:** `SelectDownloadFileData` (`path`, root-relative) - **Response DTO:** `DownloadFileSelectionData` (`id`, `path`, `name`, `size`, `mime_type`, `extension`, `created`). Reuses the `media` row for the same disk/folder/filename; the returned `id` feeds the existing `attachments.main` field. Invalid, out-of-root, blocked-extension, oversized or missing files return 422.

### SeminarController (`app/Http/Controllers/Api/Admin/Product/SeminarController.php`)
- `index()`: **Route:** `GET /api/v1/admin/seminar` - **Delegates to:** Seminar listing - **Response DTO:** SeminarData collection
- `store(SeminarCreateData $request)`: **Route:** `POST /api/v1/admin/seminar` - **Request DTO:** SeminarCreateData (curriculum_summary_text, outcomes_json array) - **Response DTO:** SeminarData
- `show(Seminar $seminar)`: **Route:** `GET /api/v1/admin/seminar/{seminar}` - **Response DTO:** SeminarData (includes curriculum_summary_text, outcomes_json)
- `update(SeminarUpdateData $request, Seminar $seminar)`: **Route:** `PUT /api/v1/admin/seminar/{seminar}` - **Request DTO:** SeminarUpdateData (includes curriculum_summary_text, outcomes_json) - **Response DTO:** SeminarData
- `destroy(Seminar $seminar)`: **Route:** `DELETE /api/v1/admin/seminar/{seminar}` - **Delegates to:** Seminar deletion
- **DTO Fields:** Seminar DTOs use `curriculum_summary_text` (nullable text) and `outcomes_json` (required array) for curriculum data

### ProductController (`app/Http/Controllers/Api/Admin/Product/ProductController.php`)
- `index()`: **Route:** `GET /api/v1/admin/product` - **Delegates to:** Product listing with filtering - **Response DTO:** ProductData collection
- `store(ProductCreateData $request)`: **Route:** `POST /api/v1/admin/product` - **Request DTO:** ProductCreateData - **Response DTO:** ProductData
- `show(Product $product)`: **Route:** `GET /api/v1/admin/product/{product}` - **Response DTO:** ProductData
- `update(ProductUpdateData $request, Product $product)`: **Route:** `PUT /api/v1/admin/product/{product}` - **Request DTO:** ProductUpdateData - **Response DTO:** ProductData
- `destroy(Product $product)`: **Route:** `DELETE /api/v1/admin/product/{product}` - **Delegates to:** Product deletion

### BundleController (`app/Http/Controllers/Api/Admin/Product/BundleController.php`)
- `index()`: **Route:** `GET /api/v1/admin/bundles` - Returns Bundle administration records ordered newest first.
- `store(BundleCreateData $data)`: **Route:** `POST /api/v1/admin/bundles` - Creates a Bundle definition.
- `show(Bundle $bundle)`: **Route:** `GET /api/v1/admin/bundles/{bundle}` - Returns Bundle metadata.
- `update(BundleUpdateData $data, Bundle $bundle)`: **Route:** `PUT /api/v1/admin/bundles/{bundle}` - **Request DTO:** BundleUpdateData - Updates Bundle metadata. `slug` is optional (`sometimes|nullable|alpha_dash|max:255`, unique ignoring itself): when it is omitted **or empty** the Bundle keeps its current slug, and either way the resolved slug is written to the Bundle **and propagated to its Products' `slug`** — the shop resolves `/bundles/{product:slug}` against `products.slug`, and that column is `NOT NULL`, so the fallback also prevents nulling it. Course, Seminar and DigitalAsset updates behave the same way.
- `destroy(Bundle $bundle)`: **Route:** `DELETE /api/v1/admin/bundles/{bundle}` - Deletes or archives the Bundle according to order/enrollment usage.
- Bundle Product PDO creation/update remains under `POST|PUT /api/v1/admin/product/{product}/delivery-option`; Bundle requests provide `components` entries containing `product_delivery_option_id` and `allocation`, omit `teachers`, `fulfillment_type`, `delivery_method`, and the featured-price quartet (`is_featured`, `featured_price`, `featured_price_start_date`, `featured_price_end_date`) — all prohibited for Bundle PDOs — and the server derives `fulfillment_type=composite`, `delivery_method=bundle`, and empty details. Prepayment is disabled for Bundle/composite PDOs.

### LearningPathController (`app/Http/Controllers/Api/Admin/LearningPath/LearningPathController.php`)
- `index()`: **Route:** `GET /api/v1/admin/learning-paths` - Lists staff-visible LearningPath aggregates with title/slug/status filters, latest-update default ordering, explicit display-order sorting, `steps_count`, and created/updated timestamps; requires `learning_paths.view_any`.
- `store(LearningPathCreateData $data)`: **Route:** `POST /api/v1/admin/learning-paths` - Creates a draft or valid non-empty published aggregate with required introduction/conclusion content, optional SEO fields, required `media.cover` and `media.gallery` ID arrays, and ordered steps; the first cover URL is stored as `thumbnail_url`; archived creation is rejected because archival is a published-path transition; requires `learning_paths.create`.
- `show(LearningPath $learningPath)`: **Route:** `GET /api/v1/admin/learning-paths/{learning_path}` - Returns `LearningPathData` with media grouped under `cover` and `gallery`, and ordered `LearningPathStepData` references; requires `learning_paths.view`.
- `update(LearningPathUpdateData $data, LearningPath $learningPath)`: **Route:** `PUT /api/v1/admin/learning-paths/{learning_path}` - Replaces editable metadata, SEO, required `cover`/`gallery` media arrays, and ordered steps for draft, published, or archived paths while permitting an editable unique slug; published edits are immediate, submitted media arrays replace the complete attachment state, and the first cover URL becomes `thumbnail_url`; draft publication requires at least one step, a draft cannot be archived directly, and a non-draft path cannot transition back to draft or an archived path be reopened; requires `learning_paths.update`.
- `ArchiveLearningPathController`: **Route:** `POST /api/v1/admin/learning-paths/{learning_path}/archive` - Delegates to `ArchiveLearningPathAction`, changing only a published path to archived and returning `LearningPathData` through the standard updated response; archived paths remain staff-visible and are excluded from public discovery; requires `learning_paths.update`.
- `destroy(LearningPath $learningPath)`: **Route:** `DELETE /api/v1/admin/learning-paths/{learning_path}` - Deletes only a never-published draft and returns the standard 204 response; requires `learning_paths.delete`.
- **Request DTO validation:** `steps` may be empty only for a draft; publishing requires at least one step, and non-empty steps require contiguous positions starting at 1, unique per-path Course/Seminar/DigitalAsset references, and editorial title/description. Productable existence is checked, but publication/purchasability is intentionally not; `bundle` is not an allowed reference type.
- **Commercial boundary:** The API persists only LearningPath/LearningPathStep rows and media attachments. It does not create or update Products, ProductDeliveryOptions, carts, orders, or enrollments. Responses use `apiResponse()` and spatie/laravel-data DTOs.
- **Reference integrity:** Course, Seminar, and DigitalAsset deletion actions reject deletion while a LearningPathStep references the record; references are never copied into commercial entities. The 422 response keeps the standard relationship error message and returns `errors.learning_paths[]` with each affected path's `id`, `title`, `slug`, and lifecycle `status`, covering draft, published, and archived paths.

### Shop Learning Path catalog endpoints (`/api/v1/shop/learning-paths`)
**Authentication:** Unauthenticated public access

#### LearningPathController (`app/Http/Controllers/Api/Shop/LearningPath/LearningPathController.php`)
- `index(PaginationRequestData $request)`: **Route:** `GET /api/v1/shop/learning-paths` - Queries only published paths ordered by explicit `display_order ASC, id ASC`, and maps each result to `LearningPathCardData` (`title`, `slug`, `description`, nullable `thumbnail_url`, `step_count`). Supports the shared bounded `page`/`per_page` query contract.
- `show(string $slug, LearningPathStepResolverService $resolver)`: **Route:** `GET /api/v1/shop/learning-paths/{slug}` - Resolves only published paths and returns `LearningPathDetailData` with required Path Introduction and Path Conclusion fields, SEO metadata, URL-only `cover`/`gallery` media, and contiguous ordered steps. Each `LearningPathStepData` contains its editorial title/description, stable productable identity, required merged `product` object, and typed action state.
- **Catalog-aware step projection:** `LearningPathStepResolverService` resolves one eligible Product per typed productable reference through the existing Product visibility, published-delivery-option, published-Productable, and active-term gates. The merged `product` uses Product name/short description/slug when populated and falls back to productable full name/description/slug/thumbnail; `price` and `price_data` are null when no current Product resolves. `action.type` is `view_product` or `coming_soon`, while `action.state` is a `{value, label}` enum projection and `action.enabled` reflects current delivery-option date/capacity availability.
- **Commercial boundary:** These read-only endpoints do not create or mutate Products, Product Delivery Options, carts, orders, reservations, enrollments, or any Learning Path state. Responses use `apiResponse()` and the Shop spatie/laravel-data DTOs; draft/archived paths and missing slugs resolve as not found.

### ArchiveProductController (`app/Http/Controllers/Api/Admin/Product/ArchiveProductController.php`)
- `__invoke(Product $product)`: **Route:** `POST /api/v1/admin/product/{product}/archive` - **Delegates to:** Product archival - **Response DTO:** ProductData

### ProductDeliveryOptionController (`app/Http/Controllers/Api/Admin/Product/ProductDeliveryOptionController.php`)
- `index(Product $product)`: **Route:** `GET /api/v1/admin/products/{product}/delivery-options` - **Response DTO:** ProductDeliveryOptionShowData collection
- `store(ProductDeliveryOptionCreateData $request, Product $product)`: **Route:** `POST /api/v1/admin/products/{product}/delivery-options` - **Request DTO:** ProductDeliveryOptionCreateData - **Response DTO:** ProductDeliveryOptionShowData (201). Bundle Product requests are server-normalized to `composite + bundle` with prepayment disabled and no prepayment amount, and send `components[]` (`product_delivery_option_id`, `allocation`, `quantity`) instead of provider fields.
- `show(Product $product, ProductDeliveryOption $deliveryOption)`: **Route:** `GET /api/v1/admin/products/{product}/delivery-options/{delivery_option}` - **Response DTO:** ProductDeliveryOptionShowData
- `update(ProductDeliveryOptionUpdateData $request, Product $product, ProductDeliveryOption $deliveryOption)`: **Route:** `PUT|PATCH /api/v1/admin/products/{product}/delivery-options/{delivery_option}` - **Response DTO:** ProductDeliveryOptionShowData. Bundle Product updates reassert the structural classification and clear any submitted prepayment configuration. Non-bundle updates may change `delivery_method` and `fulfillment_type` only together, with a consistent pair; the change is rejected with 422 on `delivery_method` while the option has any order item or enrollment, and `details` is then validated against the requested method and fully replaces the stored details. Omitting both fields keeps the stored method.
- Create/update/show responses also expose PDO-owned `survey_required` and nullable `survey_url`. New Course/Seminar PDOs default to requiring a survey; staff can independently disable the requirement or set/remove that PDO's URL. Existing PDOs migrate as optional. Bundle and Digital Asset PDOs remain survey-disabled; explicitly sending either survey field receives 422, and omitting both does not change their stored configuration.
- Create/update accept nullable `short_label` (max 20 characters), non-negative `sort_order` (default 0 on create), and boolean `is_recommended` (default false on create). Marking an option recommended demotes its sibling within the action transaction; the database enforces at most one recommended option per product.
- `destroy(Product $product, ProductDeliveryOption $deliveryOption)`: **Route:** `DELETE /api/v1/admin/products/{product}/delivery-options/{delivery_option}` - **Delegates to:** Delivery option deletion
- `fulfillment_type` must be one that lists the chosen `delivery_method` (`FulfillmentTypeEnum::getDeliveryMethods()`): `digital` → `direct_download`; `online_service` → `lms_moodle`, `lms_eight`, `live_session_niliroom`, `live_session_skyroom`; `offline_service` → `video_platform_spotplayer`, `lms_eight`; `in_person_service` → `in_person`. `lms_eight` is the one method sold under **two** fulfillment types, so the same LMS course is reachable from both the Online and Offline catalog tabs. This list is the only delivery-method → fulfillment mapping; `DeliveryMethodEnum` deliberately has no reverse table (the removed `getFulfillmentType()` drifted, reporting SpotPlayer as `online_service`). SpotPlayer is offline-only because the licence plays without a connection.
- `details` is a per-`delivery_method` object validated from that method's detail Data class. `BaseDeliveryOptionDetailData` contributes the shared keys accepted by every method — `ims_course_code`, `start_date`, `schedule_days`, `duration` — and each method adds its own keys: `moodle_course_id`, `activity_id`, `enrollment_start_date`, `enrollment_end_date` (`lms_moodle`); `lms_course_id`, `activity_id`, `enrollment_start_date`, `enrollment_end_date` (`lms_eight`); `max_downloads` (`direct_download`); `address`, `map_url`, `additional_info` (`in_person`); `spot_id`, `updated_at` (`video_platform_spotplayer`); `room_id`, `planned_duration_minutes`, `admin_notes` (`live_session_skyroom`); `nili_room_id`, `admin_notes` (`live_session_niliroom`); `moodle_quiz_course_id` (all except `lms_moodle`, `lms_eight` and `direct_download`). Responses serialise the same keys under `details`, so the shared base keys are always present.

### RelatedProductController (`app/Http/Controllers/Api/Admin/Product/RelatedProductController.php`)
- `index(Product $product)`: **Route:** `GET /api/v1/admin/product/{product}/related-products` - **Query Param:** `relation_type` (optional, filters by: related, cross_sell, upsell) - **Response DTO:** RelatedProductData collection with nested ProductListItemData for each related product - **Delegates to:** Product policy authorization
- `store(Product $product, RelatedProductSyncData $data, CreateRelatedProductAction $action)`: **Route:** `POST /api/v1/admin/product/{product}/related-products` - **Request DTO:** RelatedProductSyncData (product_ids array, relation_type enum) - **Response DTO:** RelatedProductData collection (201 Created) - **Delegates to:** CreateRelatedProductAction for transactional sync - **Special Features:** Replaces all existing relations of the specified type; validates product cannot be related to itself
- `destroy(Product $product, Product $relatedProduct, DeleteRelatedProductAction $action)`: **Route:** `DELETE /api/v1/admin/product/{product}/related-products/{relatedProduct}` - **Query Param:** `relation_type` (required) - **Response:** 204 No Content - **Delegates to:** DeleteRelatedProductAction - **Validation:** Returns 422 if relation_type is invalid or missing

### BlogCategoryController (`app/Http/Controllers/Api/Admin/Blog/BlogCategoryController.php`)
- `index()`: **Route:** `GET /api/v1/admin/blog/category` - **Delegates to:** Blog category listing with hierarchy - **Response DTO:** BlogCategoryData collection
- `store(BlogCategoryCreateData $data)`: **Route:** `POST /api/v1/admin/blog/category` - **Request DTO:** BlogCategoryCreateData - **Delegates to:** CreateBlogCategoryAction - **Response DTO:** BlogCategoryData
- `show(BlogCategory $category)`: **Route:** `GET /api/v1/admin/blog/category/{category}` - **Response DTO:** BlogCategoryData
- `update(BlogCategory $category, BlogCategoryUpdateData $data)`: **Route:** `PUT /api/v1/admin/blog/category/{category}` - **Request DTO:** BlogCategoryUpdateData - **Response DTO:** BlogCategoryData
- `destroy(BlogCategory $category)`: **Route:** `DELETE /api/v1/admin/blog/category/{category}` - **Delegates to:** DeleteBlogCategoryAction

### BlogPostController (`app/Http/Controllers/Api/Admin/Blog/BlogPostController.php`)
- `index()`: **Route:** `GET /api/v1/admin/blog-post` - **Delegates to:** Blog post listing with filtering - **Response DTO:** BlogPostListItemData collection
- `store(BlogPostCreateData $request)`: **Route:** `POST /api/v1/admin/blog-post` - **Request DTO:** BlogPostCreateData - **Delegates to:** CreateBlogPostAction - **Response DTO:** BlogPostData
- `show(BlogPost $blogPost)`: **Route:** `GET /api/v1/admin/blog-post/{blog_post}` - **Response DTO:** BlogPostData
- `update(BlogPostUpdateData $request, BlogPost $blogPost)`: **Route:** `PUT /api/v1/admin/blog-post/{blog_post}` - **Request DTO:** BlogPostUpdateData - **Response DTO:** BlogPostData
- `destroy(BlogPost $blogPost)`: **Route:** `DELETE /api/v1/admin/blog-post/{blog_post}` - **Delegates to:** Blog post deletion
- **Special Features:** Enhanced filtering with main_productable_type/id support, uses BlogPostListItemData for listing efficiency

### OrderController (`app/Http/Controllers/Api/Admin/Order/OrderController.php`)
- `index()`: **Route:** `GET /api/v1/admin/orders` - **Delegates to:** Order listing with filtering - **Response DTO:** OrderListItemData collection
- `store(OrderCreateData $request)`: **Route:** `POST /api/v1/admin/orders` - **Request DTO:** OrderCreateData - **Delegates to:** CreateOrderAction::handle() — validates registration window and availability window on each item. An explicitly supplied `applied_coupon_code` whose per-customer allowance is exhausted returns `422` on the `coupon` key; automatic promotions are only filtered, never errors. Creating the order directly with `status = completed` settles the discount usage counters and grants the order's snapshotted promotion rewards in the same transaction. - **Response DTO:** OrderData
- `show(Order $order)`: **Route:** `GET /api/v1/admin/orders/{order}` - **Delegates to:** Order retrieval with relationships - **Response DTO:** OrderData (detail returns one ordered `items` list of purchased lines: standalone lines with `type: product`, plus one Bundle entry per Bundle Purchase with `type: bundle` carrying the aggregate `status` and its component lines nested with immutable price snapshot and `enrollment` (`id`, `uuid`, `enrollment_status`, `provisioning_status`, nullable `revocation_status`))
- `update(OrderUpdateData $request, Order $order)`: **Route:** `PUT /api/v1/admin/orders/{order}` - **Request DTO:** OrderUpdateData - **Response DTO:** OrderData. Setting the status to `cancelled`/`failed` releases the order's discount usage slots; setting it to `completed` settles the promotion/coupon usage counters once (guarded by `orders.discount_usage_incremented_at`) and grants the order's snapshotted promotion rewards once (idempotent per intent). A cancelled order is terminal: any other status returns `422` with a `status` error (`messages.order.cancelled_orders_cannot_be_reopened`) and changes nothing.
- `destroy(Order $order)`: **Route:** `DELETE /api/v1/admin/orders/{order}` - **Delegates to:** Order deletion

### OrderData DTO (`app/Data/Admin/Order/OrderData.php`)
- **Fields:** `id`, `increment_id`, `status`, `customer_id`, `customer_email`, `customer_phone`, `customer_first_name`, `customer_last_name`, `total_qty_ordered`, `total_item_count`, `subtotal`, `discount_amount`, `tax_amount`, `grand_total`, `total_paid`, `total_refunded`, `balance_due`, `full_value_grand_total`, `total_product_discount`, `total_cart_discount`, `total_discount`, `currency_code`, `customer`, `payment_status`, `applied_coupon_code`, `admin_notes`, `created_at`, `updated_at`, `customer_snapshot`, `items` (ordered list of purchased lines: `OrderItemData` product lines and `BundlePurchaseData` bundle entries, discriminated by `type`)
- **Discount Layering:** `full_value_grand_total` represents the sum of all items at their base prices (no discounts applied) and is the reference for `balance_due`. `total_product_discount` aggregates product-level discounts from all items (sourced from `Order::totalProductDiscount()` accessor which sums `product_discount_amount` across items). `total_cart_discount` reflects cart-level coupon discounts (alias for `discount_amount`). `total_discount` is the combined sum of product-level and cart-level discounts.

### OrderItemData DTO (`app/Data/Admin/Order/OrderItemData.php`)
- **Fields:** `id`, `Order_id`, `product_delivery_option_id`, `discount_amount`, `qty_ordered`, `tax_amount`, `name`, `sku`, `price`, `total`, `original_price`, `base_price_amount`, `paid_amount`, `product_discount_amount`, `total_discount_amount`, `payment_type`, `prepayment_amount`, `qty_refunded`, `total_refunded`, `status`, `vendor`, `product_snapshot`, `bundle_purchase_id`, `type` (`product`)
- **Price Layering:** `price` is the unit base price (never includes discounts). `base_price_amount` is the immutable line base value (`price × qty_ordered`) and `paid_amount` is the immutable paid value used as the refund ceiling. `original_price` is read from `pricing_metadata['original_price']` (sourced from `OrderItem::originalPrice()` accessor). `product_discount_amount` is the product-level discount from `pricing_metadata['discount_amount']` multiplied by `qty_ordered` (sourced from `OrderItem::productDiscountAmount()` accessor). `total_discount_amount` combines product-level + cart-level discounts.

### OrderListItemData DTO (`app/Data/Admin/Order/OrderListItemData.php`)
- **Fields:** `id`, `increment_id`, `customer_first_name`, `customer_last_name`, `customer_email`, `customer_phone`, `subtotal`, `discount_amount`, `tax_amount`, `grand_total`, `total_paid`, `balance_due`, `admin_notes`, `status`, `payment_status`, `created_at`, `updated_at`, `payments` (collection of `PaymentData`), `items` (collection of `OrderItemListItemData`)

### OrderItemListItemData DTO (`app/Data/Admin/Order/OrderItemListItemData.php`)
- **Fields:** `id`, `product_delivery_option_id`, `discount_amount`, `qty_ordered`, `tax_amount`, `name`, `sku`, `price`, `total`, `payment_type`, `prepayment_amount`, `qty_refunded`, `total_refunded`, `bundle_purchase_id`

### ApproveOrderController (`app/Http/Controllers/Api/Admin/Order/ApproveOrderController.php`)
- `__invoke(Order $order, ApproveOrderAction $action)`: **Route:** `POST /api/v1/admin/orders/{order}/approve` - **Authorization:** `Gate::authorize('approve', $order)` via `PermissionEnum::ORDER_APPROVE` - **Delegates to:** ApproveOrderAction::handle() - **Response DTO:** OrderData - **Response File:** `resources/responses/admin/order/approve.json`

#### Validation Error Keys (Clarifications)
- Checkout validation errors for cart items use literal keys like `items.0`.
- Registration window errors use key `items.0` with messages like "Registration for '...' has not started yet." / "Registration period for '...' has ended."
- Availability window errors use key `items.0` with messages like "'...' is not yet available for purchase." / "'...' is no longer available for purchase."
- Wallet insufficient balance error key is `wallet_balance`.
- Gateway verify on non-pending payments returns a validation error keyed `payment`.

### OrderCalculationController (`app/Http/Controllers/Api/Admin/OrderCalculationController.php`)
- `__invoke(OrderCreateData $request)`: **Route:** `POST /api/v1/admin/orders/preview` - **Request DTO:** OrderCreateData - **Delegates to:** OrderCalculationService::calculate() - **Response DTO:** OrderContextData

### OrderItemController (`app/Http/Controllers/Api/Admin/OrderItemController.php`)
- `index(Order $order)`: **Route:** `GET /api/v1/admin/orders/{order}/order-items` - **Response DTO:** OrderItemData collection
- `show(Order $order, OrderItem $orderItem)`: **Route:** `GET /api/v1/admin/orders/{order}/order-items/{order_item}` - **Response DTO:** OrderItemData

### PaymentController (`app/Http/Controllers/Api/Admin/Order/PaymentController.php`)
- `index(Order $order)`: **Route:** `GET /api/v1/admin/orders/{order}/payment` - **Delegates to:** Payment listing for order - **Response DTO:** PaymentData collection
- `store(PaymentCreateData $request, Order $order)`: **Route:** `POST /api/v1/admin/orders/{order}/payment` - **Request DTO:** PaymentCreateData - **Delegates to:** CreatePaymentAction - **Response DTO:** envelope with `payment` (PaymentData), `requires_redirect`, `redirect_url`, `redirect_data`, `redirect_method`
- `show(Order $order, Payment $payment)`: **Route:** `GET /api/v1/admin/orders/{order}/payment/{payment}` - **Response DTO:** PaymentData
- `update(PaymentUpdateData $request, Order $order, Payment $payment)`: **Route:** `PUT /api/v1/admin/orders/{order}/payment/{payment}` - **Response DTO:** PaymentData
- `destroy(Order $order, Payment $payment)`: **Route:** `DELETE /api/v1/admin/orders/{order}/payment/{payment}` - **Delegates to:** Payment deletion
- **Nested ownership guard:** `show`/`update`/`destroy` call `ensurePaymentBelongsToOrder()` which throws 404 when `$payment->order_id !== $order->id`, preventing cross-order access to payments via nested routes

### NextPaymentDetailsController (`app/Http/Controllers/Api/Admin/Order/NextPaymentDetailsController.php`)
- `__invoke(Order $order)`: **Route:** `GET /api/v1/admin/orders/{order}/next-payment-details` - **Response DTO:** NextPaymentData. Throws `OrderFullyPaidException` (returns 422) if order is already fully paid.

### DiscountPromotionController (`app/Http/Controllers/Api/Admin/DiscountPromotionController.php`)
- `index()`: **Route:** `GET /api/v1/admin/discount-promotion` - **Delegates to:** Discount promotion listing - **Response DTO:** DiscountPromotionData collection
- `store(DiscountPromotionCreateData $request)`: **Route:** `POST /api/v1/admin/discount-promotion` - **Request DTO:** DiscountPromotionCreateData - **Response DTO:** DiscountPromotionData
- `show(DiscountPromotion $discountPromotion)`: **Route:** `GET /api/v1/admin/discount-promotion/{discount_promotion}` - **Response DTO:** DiscountPromotionData
- `update(DiscountPromotionUpdateData $request, DiscountPromotion $discountPromotion)`: **Route:** `PUT /api/v1/admin/discount-promotion/{discount_promotion}` - **Response DTO:** DiscountPromotionData
- `destroy(DiscountPromotion $discountPromotion)`: **Route:** `DELETE /api/v1/admin/discount-promotion/{discount_promotion}` - **Delegates to:** Discount promotion deletion
- **`DiscountPromotionData` usage fields:** `total_usage_count` is the completed-usage reporting counter; `reserved_usage_count` counts `heldUsages` — the `held()` rows whose orders are pending/processing and still inside the reservation window — populated by every endpoint returning the DTO (`DiscountPromotion::withReservedUsage()` on the list query, `loadReservedUsage()` on a single model) so an admin sees unsettled holds only, never capacity a settled order already consumed. `active()` (which also includes settled rows) stays the predicate that decides the caps. `DiscountPromotionCreateData` documents `usage_limit_total` and `coupons.*.usage_limit` as budget targets counted from those reservations, which genuinely simultaneous checkouts can exceed by their own number.

### DiscountPromotionStatusUpdateController (`app/Http/Controllers/Api/Admin/Promotion/DiscountPromotionStatusUpdateController.php`)
- `__invoke(DiscountPromotion $discountPromotion, UpdateDiscountPromotionStatusAction $action)`: **Route:** `PUT /api/v1/admin/discount-promotions/{discountPromotion}/status` - Toggles the promotion's active flag through `UpdateDiscountPromotionStatusAction` (which reindexes product-specific prices and bumps `CacheTag::Catalog`, `CacheTag::Search` and `CacheTag::Discounts`) - **Response DTO:** DiscountPromotionData

### DiscountPromotionStatisticsController (`app/Http/Controllers/Api/Admin/DiscountPromotionStatisticsController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/discount-promotion-statistics` - **Response DTO:** DiscountPromotionStatisticsData

### DiscountInfoController (`app/Http/Controllers/Api/Admin/DiscountInfoController.php`)
- `index()`: **Route:** `GET /api/v1/admin/discount-info` - **Response DTO:** DiscountInfoData
- `conditions()`: **Route:** `GET /api/v1/admin/discount-info/conditions` - **Response DTO:** DiscountConditionsData
- `actions()`: **Route:** `GET /api/v1/admin/discount-info/actions` - **Response DTO:** DiscountActionsData
- `operators()`: **Route:** `GET /api/v1/admin/discount-info/operators` - **Response DTO:** DiscountOperatorsData
- `types()`: **Route:** `GET /api/v1/admin/discount-info/types` - **Response DTO:** DiscountTypesData

### AdminWalletController (`app/Http/Controllers/Api/Admin/Wallet/AdminWalletController.php`)
- `show(User $user)`: **Route:** `GET /api/v1/admin/users/{user}/wallet` - **Delegates to:** Wallet retrieval for user - **Response DTO:** WalletData (loaded with user)
- `store(CreateWalletData $data, User $user)`: **Route:** `POST /api/v1/admin/users/{user}/wallet` - **Request DTO:** CreateWalletData - **Delegates to:** CreateWalletAction - **Response DTO:** WalletData (201)
- **Authorization:** `Gate::authorize('view', $wallet)` / `Gate::authorize('create', Wallet::class)`

### DepositToWalletController (`app/Http/Controllers/Api/Admin/Wallet/DepositToWalletController.php`)
- `__invoke(DepositToWalletData $data, User $user, DepositToWalletAction $action)`: **Route:** `POST /api/v1/admin/users/{user}/wallet/deposit` - **Request DTO:** DepositToWalletData - **Response DTO:** WalletTransactionData (201, loaded with wallet/user/source)
- **Authorization:** `Gate::authorize('deposit', $wallet)` via `WalletPolicy::deposit()`

### WithdrawFromWalletController (`app/Http/Controllers/Api/Admin/Wallet/WithdrawFromWalletController.php`)
- `__invoke(WalletWithdrawalData $data, User $user, WithdrawFromWalletAction $action)`: **Route:** `POST /api/v1/admin/users/{user}/wallet/withdrawal` - **Request DTO:** WalletWithdrawalData - **Response DTO:** WalletTransactionData

### AdjustWalletController (`app/Http/Controllers/Api/Admin/Wallet/AdjustWalletController.php`)
- `__invoke(WalletAdjustmentData $data, User $user, AdjustWalletAction $action)`: **Route:** `POST /api/v1/admin/users/{user}/wallet/adjustment` - **Request DTO:** WalletAdjustmentData - **Response DTO:** WalletTransactionData

### AdminWalletCampaignController (`app/Http/Controllers/Api/Admin/WalletCampaign/AdminWalletCampaignController.php`)
- `index()`: **Route:** `GET /api/v1/admin/wallet-campaigns` - **Response DTO:** WalletCampaignData collection (allowed include: `transactions`)
- `store(WalletCampaignCreateData $request)`: **Route:** `POST /api/v1/admin/wallet-campaigns` - **Request DTO:** WalletCampaignCreateData (required `threshold_scope`: lifetime|windowed; windowed requires both dates, lifetime forbids dates; `starts_at`/`ends_at` accept Jalali `Y-m-d` or `Y-m-d H:i:s`, a date-only end normalizes to `23:59:59`; create requires `starts_at >= today` and `ends_at > now`; `type` limited to registration_bonus, birthday_gift, loyalty_reward, milestone_reward, manual_allocation; loyalty_reward requires `metadata.threshold_amount`, milestone_reward requires `metadata.threshold_order_count`) - **Response DTO:** WalletCampaignData
- `show(WalletCampaign $walletCampaign)`: **Route:** `GET /api/v1/admin/wallet-campaigns/{wallet_campaign}` - **Response DTO:** WalletCampaignData
- `update(WalletCampaignUpdateData $request, WalletCampaign $walletCampaign)`: **Route:** `PUT /api/v1/admin/wallet-campaigns/{wallet_campaign}` - **Request DTO:** WalletCampaignUpdateData (same rules minus the create-only date constraints: a historical `starts_at` is allowed and `ends_at` only has to be after `starts_at`; `type` cannot change once `total_usage_count > 0`) - **Response DTO:** WalletCampaignData
- `destroy(WalletCampaign $walletCampaign)`: **Route:** `DELETE /api/v1/admin/wallet-campaigns/{wallet_campaign}` - **Delegates to:** Campaign deletion

### ManualCampaignAllocationController (`app/Http/Controllers/Api/Admin/WalletCampaign/ManualCampaignAllocationController.php`)
- `__invoke(ManualCampaignAllocationData $data, WalletCampaign $walletCampaign)`: **Route:** `POST /api/v1/admin/wallet-campaigns/{wallet_campaign}/allocations` - **Request DTO:** ManualCampaignAllocationData (`user_ids` 1..100, required `reason` max 255, optional `metadata`; optional `Idempotency-Key` header ≤200, derived per user as `{key}:c:{campaign}:u:{user}`) - **Response:** `{success_count, failure_count, results[]}` (200 all-success, 207 partial) - **Guard:** `wallet_campaigns.allocate`, and the campaign must be `manual_allocation` (422 otherwise). Manual grants are repeatable and bounded by the campaign's usage limits.

### Dashboard report controllers (`app/Http/Controllers/Api/Admin/Dashboard/`)

Five read-only blocks for the admin home, each its own endpoint, cache entry, permission check and failure domain; every controller delegates its calculations to a `Dashboard*Report` service (the SPA calls them in parallel; one failed block shows a block-level retry instead of blanking the page). Shared contract: standard `{message, data, metadata}` envelope; `data` is the block itself (no wrapper); `metadata` carries `generated_at` (Jalali `Y-m-d H:i:s`, `Asia/Tehran`), `cached`, `cache_ttl`, `timezone` (`Asia/Tehran`) and `currency` (`IRR`). Money is integer IRR; every date sent or returned is Jalali. Routes live in `routes/Api/V1/admin/dashboard.php` (required by `admin.php`; `auth:staff` + `admin.audit` are applied by the admin route group in `bootstrap/app.php`), name prefix `api.v1.admin.dashboard.`.
- **Parameters:** period-scoped blocks accept `period=today|7d|30d|mtd` (default `30d`; invalid → 422) and `fresh=1` (recompute this block and refresh its cache). `live` and `wallet` are snapshots of now: they ignore `period` and accept only `fresh`. Every window is resolved by `App\Services\Dashboard\DashboardPeriod`; no endpoint does its own date math.
- **Caching:** one entry per block + period through `DashboardBlockCache` and the `CacheStore` gateway (`CacheKey::AdminDashboard*`, `CacheTag::Dashboard`). TTLs: summary 60 s, money 60 s, live 30 s, wallet 300 s, rankings 300 s. The tag has no invalidation writer by design (keys are TTL-only; `fresh=1` forces one block).
- `WalletController::__invoke(DashboardRefreshQueryData)`: **Route:** `GET /api/v1/admin/dashboard/wallet` - **Permission:** `dashboard.financials` - **Response DTO:** `DashboardWalletData` - `normal_balance`, `gift_balance`, `total_liability`, `active_wallets` over ACTIVE wallets only; snapshot, ignores period.
- `LiveController::__invoke(DashboardRefreshQueryData)`: **Route:** `GET /api/v1/admin/dashboard/live` - **Permission:** `dashboard.view` (works without `dashboard.financials`) - **Response DTO:** `DashboardLiveData` - `ops` (`gateway_errors{count,rate_pct}`, `provisioning_failures{count}`, `pending_refunds{count,amount,oldest_created_at}`, `stuck_processing{count,oldest_updated_at}`; no support-ticket key) and `health` (`gateway{rate_pct,sample}`, `provisioning{healthy_count,active_count,healthy_share_pct,open_failures}`, `sms{rate_pct,sample,skipped}`, `imports{running}`); last 24 h / now. Rates are `null` with no sample.
- `SummaryController::__invoke(DashboardPeriodQueryData)`: **Route:** `GET /api/v1/admin/dashboard/summary` - **Permission:** `dashboard.financials` - **Response DTO:** `DashboardSummaryData` - `period{key,start,end,previous_start,previous_end}`, `kpis{net_revenue,paid_orders,aov,new_learners,unfinished_payments}` (each `value`/`previous`/one-decimal `change_pct`, `null` when previous is 0; unfinished adds `amount`/`previous_amount`) and `trend{start,end,previous_start,previous_end,points,previous_points}` (zero-filled Jalali days). Net revenue = completed order payments − completed refunds (refund `amount` is already net of deduction); top-ups excluded; paid orders exclude free orders; AOV = net revenue ÷ paid orders; new learners = first Enrollment; unfinished = still-pending payments created in the window (all purposes, including pending wallet top-ups). For `mtd`, `previous_points` mirrors the clamped previous Jalali month and can be shorter than `points`; equal length holds for the rolling periods.
- `MoneyController::__invoke(DashboardPeriodQueryData)`: **Route:** `GET /api/v1/admin/dashboard/money` - **Permission:** `dashboard.financials` - **Response DTO:** `DashboardMoneyData` - `payment_mix{full,deposit}`, `product_type_mix{course,bundle,seminar,digital_asset,unknown}`, `free_orders`, `offline_balance`. Cohort = in-period orders with a completed order payment and positive `grand_total` (free orders only counted); `deposit` = has a `pre_payment` line; product type through the delivery option's product morph alias, a Bundle Purchase at `selling_price` as `bundle`; product-type amounts allocate each order's `grand_total` across its lines by line value, so the blocks reconcile (per-bucket rounding is to the nearest rial); `offline_balance = price × qty − total` over Prepayment lines. Bucket shares are one decimal of the cohort amount.
- `RankingsController::__invoke(DashboardPeriodQueryData)`: **Route:** `GET /api/v1/admin/dashboard/rankings` - **Permission:** `dashboard.financials` - **Response DTO:** `DashboardRankingsData` (rows `DashboardRankingRowData{name,orders,revenue,share_pct}`) - `top_products` (≤6), `categories` (≤6), `vendors` (≤4). Line value = `total × (order paid ÷ grand total) − total_refunded`; Bundle Component Order Items excluded and a Bundle Purchase counted once at `selling_price` as the Bundle product; vendors group by the order item's vendor, with a Bundle Purchase attributed to the Bundle's vendor. Categories come from both the product's productable and the Product row, and overlap by design: `share_pct` is of the cohort's total line revenue, so category shares may sum above 100 % and category revenue must not be summed into a period total. Empty cohort → empty arrays.

### AdminAuditLogController (`app/Http/Controllers/Api/Admin/Audit/AdminAuditLogController.php`)
- `index()`: **Route:** `GET /api/v1/admin/audit/admin-actions` - **Response DTO:** AdminActionLogData collection
- `show(AdminActionLog $adminActionLog)`: **Route:** `GET /api/v1/admin/audit/admin-actions/{admin_action_log}` - **Response DTO:** AdminActionLogData

### ComplianceReportController (`app/Http/Controllers/Api/Admin/Audit/ComplianceReportController.php`)
- `__invoke(ComplianceReportRequestData $request)`: **Route:** `POST /api/v1/admin/audit/compliance-report` - **Request DTO:** ComplianceReportRequestData - **Response DTO:** ComplianceReportData

### SuspiciousActivityController (`app/Http/Controllers/Api/Admin/Audit/SuspiciousActivityController.php`)
- `__invoke(SuspiciousActivityRequestData $request)`: **Route:** `POST /api/v1/admin/audit/suspicious-activity` - **Request DTO:** SuspiciousActivityRequestData - **Response DTO:** SuspiciousActivityData

### Settings & Content Management Controllers

#### SettingController (`app/Http/Controllers/Api/Admin/Settings/SettingController.php`)
- `index()`: **Route:** `GET /api/v1/admin/settings` - **Response DTO:** SettingData collection assembled from cached CMS payloads via `SettingData::fromModel()`. Secrets (integration keys, tokens, passwords) are auto-redacted via `SettingSecretRedactor`.
- `update(SettingUpdateData $request)`: **Route:** `PUT /api/v1/admin/settings` - **Request DTO:** SettingUpdateData (array of `{key, value}` pairs) - **Delegates to:** SettingsService::set() for each key — encrypted secrets written at rest, **REDACTED** placeholders preserve existing secret values, audit-logged with redacted payloads. Cache busted after write.
- **Response DTO:** `SettingData` collection post-update (with secrets redacted).

#### ContactInfoController (`app/Http/Controllers/Api/Admin/Content/ContactInfoController.php`)
- `show()`: **Route:** `GET /api/v1/admin/settings/contact-info` - **Response DTO:** ContactInfoData sourced from the cache-gateway-backed SettingsService
- `update(ContactInfoData $request)`: **Route:** `PUT /api/v1/admin/settings/contact-info` - **Request DTO:** ContactInfoData, including optional string `title` (max 255) and `subtitle` (inline HTML sanitized on save), addresses, working hours, support email and social links. Omitted title defaults to an empty string; subtitle defaults to `برای مشاوره دوره‌ها، پیگیری سفارش یا پرسش‌های آموزشی با ما در تماس باشید.` **Response DTO:** ContactInfoData after cache invalidation.

#### FAQ settings
- `GET /api/v1/admin/settings/faq` requires the settings view permission; `PUT /api/v1/admin/settings/faq` requires the update permission. The request and response contain `categories`, an ordered list of `{title, items}` objects; `items` is an ordered list of `{question, answer}`. PUT replaces the entire list and accepts empty category and item lists. Titles and questions are required strings of at most 255 characters; answers are required strings with inline HTML sanitized on save. When no setting exists, the initial eight storefront FAQ entries are grouped into categories. Older flat settings are not migrated and return an empty category list until replaced. Updates dispatch `cms:faq` storefront cache invalidation; the storefront must accept and use this tag before integration.

#### AboutUsInfoController (`app/Http/Controllers/Api/Admin/Content/AboutUsInfoController.php`)
- `show()`: **Route:** `GET /api/v1/admin/settings/about-us` - **Response DTO:** AboutUsInfoData
- `update(AboutUsInfoUpdateData $request)`: **Route:** `PUT /api/v1/admin/settings/about-us` - **Request DTO:** AboutUsInfoUpdateData - **Response DTO:** AboutUsInfoData

#### CollaborationInfoController (`app/Http/Controllers/Api/Admin/Content/CollaborationInfoController.php`)
- `show()`: **Route:** `GET /api/v1/admin/settings/collaboration` - **Response DTO:** CollaborationInfoData
- `update(CollaborationInfoUpdateData $request)`: **Route:** `PUT /api/v1/admin/settings/collaboration` - **Request DTO:** CollaborationInfoUpdateData - **Response DTO:** CollaborationInfoData

#### FooterController (`app/Http/Controllers/Api/Admin/Content/FooterController.php`)
- `show()`: **Route:** `GET /api/v1/admin/settings/footer` - **Response DTO:** FooterData with logo, caption, support_email, addresses, categories (array of category IDs), social_media_links, certifications
- `update(FooterUpdateData $request)`: **Route:** `PUT /api/v1/admin/settings/footer` - **Request DTO:** FooterUpdateData (categories as array of integer IDs) - **Response DTO:** FooterData post-update

#### HeaderController (`app/Http/Controllers/Api/Admin/Content/HeaderController.php`)
- `show()`: **Route:** `GET /api/v1/admin/settings/header` - **Response DTO:** HeaderData with logo, contact_phone, contact_email
- `update(HeaderUpdateData $request)`: **Route:** `PUT /api/v1/admin/settings/header` - **Request DTO:** HeaderUpdateData - **Response DTO:** HeaderData

#### SiteIdentityController (`app/Http/Controllers/Api/Admin/Settings/SiteIdentityController.php`)
- `show()`: **Route:** `GET /api/v1/admin/settings/site-identity` - **Guard:** `settings.view_any` - **Response DTO:** `SiteIdentityData` `{site_title, favicon (MediaData|null), favicon_url, home_h1, home_description, home_meta_title, home_meta_description}`; homepage fields are nullable and default to null, including for legacy settings.
- `update(SiteIdentityUpdateData $request)`: **Route:** `PUT /api/v1/admin/settings/site-identity` - **Guard:** `settings.update` - **Request DTO:** `SiteIdentityUpdateData` (`site_title` required ≤100; `favicon` nullable media id; nullable plain text `home_h1` ≤255, `home_description` ≤5000, `home_meta_title` ≤255 and `home_meta_description` ≤1000). Omitted homepage fields retain their values; explicit null clears them. **Response DTO:** `SiteIdentityData`; **Delegates to:** `UpdateSiteIdentityAction` — trims the title, rejects non-image media with a `422` on `favicon`, resolves `favicon_url`, persists group `site` and syncs the media under the `favicon` tag. Writing it clears the storefront's `settings:site` tag.

#### SliderController (`app/Http/Controllers/Api/Admin/Content/Slider/SliderController.php`)
- `index()`: **Route:** `GET /api/v1/admin/settings/slider` - **Response DTO:** SliderData collection
- `store(SliderCreateData $request)`: **Route:** `POST /api/v1/admin/settings/slider` - **Request DTO:** SliderCreateData - **Response DTO:** SliderData
- `show(Slider $slider)`: **Route:** `GET /api/v1/admin/settings/slider/{slider}` - **Response DTO:** SliderData
- `update(SliderUpdateData $request, Slider $slider)`: **Route:** `PUT /api/v1/admin/settings/slider/{slider}` - **Response DTO:** SliderData
- `destroy(Slider $slider)`: **Route:** `DELETE /api/v1/admin/settings/slider/{slider}` - **Delegates to:** Slider deletion

#### UpdateSliderStatusController (`app/Http/Controllers/Api/Admin/Content/Slider/UpdateSliderStatusController.php`)
- `__invoke(SliderStatusUpdateData $request, Slider $slider)`: **Route:** `PATCH /api/v1/admin/settings/slider/{slider}/status` - **Request DTO:** SliderStatusUpdateData - **Response DTO:** SliderData with updated publication flag

#### PartnerController (`app/Http/Controllers/Api/Admin/Content/PartnerController.php`)
- `index()`: **Route:** `GET /api/v1/admin/settings/partner` - **Response DTO:** PartnerData collection
- `store(PartnerCreateData $request)`: **Route:** `POST /api/v1/admin/settings/partner` - **Request DTO:** PartnerCreateData - **Response DTO:** PartnerData
- `show(Partner $partner)`: **Route:** `GET /api/v1/admin/settings/partner/{partner}` - **Response DTO:** PartnerData
- `update(PartnerUpdateData $request, Partner $partner)`: **Route:** `PUT /api/v1/admin/settings/partner/{partner}` - **Response DTO:** PartnerData
- `destroy(Partner $partner)`: **Route:** `DELETE /api/v1/admin/settings/partner/{partner}` - **Delegates to:** Partner removal

#### HomePageBlockController (`app/Http/Controllers/Api/Admin/Content/HomePageBlockController.php`)
- `index()`: **Route:** `GET /api/v1/admin/settings/home-page-block` - **Response DTO:** HomePageBlockData collection with block ordering
- `store(HomePageBlockCreateData $request)`: **Route:** `POST /api/v1/admin/settings/home-page-block` - **Request DTO:** HomePageBlockCreateData - **Response DTO:** HomePageBlockData
- `show(HomePageBlock $homePageBlock)`: **Route:** `GET /api/v1/admin/settings/home-page-block/{home_page_block}` - **Response DTO:** HomePageBlockData
- `update(HomePageBlockUpdateData $request, HomePageBlock $homePageBlock)`: **Route:** `PUT /api/v1/admin/settings/home-page-block/{home_page_block}` - **Response DTO:** HomePageBlockData
- `destroy(HomePageBlock $homePageBlock)`: **Route:** `DELETE /api/v1/admin/settings/home-page-block/{home_page_block}` - **Delegates to:** Home page block deletion

#### StudentStoryController (`app/Http/Controllers/Api/Admin/Content/StudentStoryController.php`)
- `index()`: **Route:** `GET /api/v1/admin/settings/student-stories` - **Filters:** `filter[student_name]`, `filter[course_name]`, exact `filter[is_visible]`, `filter[is_featured]`, callback filters `filter[course_id]`/`filter[category_id]` via course + category pivots. Sortable by `student_name`, `course_name`, `display_order`, `created_at`. **Response DTO:** Paginated `StudentStoryListItemData`.
- `store(StudentStoryCreateData $request)`: **Route:** `POST /api/v1/admin/settings/student-stories` - **Request DTO:** StudentStoryCreateData (`is_featured`, `categories[]`, `courses[]`, optional `avatar` media id) - **Response DTO:** `StudentStoryData` including attached categories/courses collections.
- `show(StudentStory $studentStory)`: **Route:** `GET /api/v1/admin/settings/student-stories/{student_story}` - Loads media + relationships before returning `StudentStoryData` with avatar, categories, courses and feature flag.
- `update(StudentStoryUpdateData $request, StudentStory $studentStory)`: **Route:** `PUT /api/v1/admin/settings/student-stories/{student_story}` - Mirrors `store()` contract for updating associations and feature status - **Response DTO:** `StudentStoryData`.
- `destroy(StudentStory $studentStory)`: **Route:** `DELETE /api/v1/admin/settings/student-stories/{student_story}` - **Response:** 204 No Content.

### Order Endpoints
Order routes use plural form: `/api/v1/admin/orders`, `/api/v1/admin/orders/preview`, `/api/v1/admin/orders/{order}/approve`, `/api/v1/admin/orders/{order}/order-items`, `/api/v1/admin/orders/{order}/payment`, `/api/v1/admin/orders/{order}/next-payment-details`.`

### Refund & Order Refund Endpoints
- **Notes contract:** `RefundCreateData`, `RefundUpdateData`, `RefundOrderData`, and `RefundBundlePurchaseData` accept optional nullable string `note` independently of `admin_notes`. Whole-order and Bundle Purchase refunds copy both values to every generated component refund. `RefundData` includes both fields in create/update/show/list and status responses; existing refunds return `note: null`. Pending-refund edits replace `note` (omitted or explicit null clears it). Status transitions preserve `note`; gateway audit and failure messages remain in `admin_notes`. All endpoints below require the staff guard; notes use the existing refund permissions.
- **RefundController** (`app/Http/Controllers/Api/Admin/Order/RefundController.php`):
  - `index()`: **Route:** `GET /api/v1/admin/refunds` - **Response DTO:** RefundData collection
  - `store(RefundCreateData $request)`: **Route:** `POST /api/v1/admin/refunds` - **Request DTO:** RefundCreateData - **Response DTO:** RefundData
  - `show(Refund $refund)`: **Route:** `GET /api/v1/admin/refunds/{refund}` - **Response DTO:** RefundData
  - `update(RefundUpdateData $request, Refund $refund)`: **Route:** `PUT /api/v1/admin/refunds/{refund}` - **Response DTO:** RefundData
  - `destroy(Refund $refund)`: **Route:** `DELETE /api/v1/admin/refunds/{refund}` - **Delegates to:** Refund deletion
- **OrderRefundController** (`app/Http/Controllers/Api/Admin/Order/OrderRefundController.php`):
  - `store(RefundOrderData $request, Order $order)`: **Route:** `POST /api/v1/admin/orders/{order}/refund` - **Request DTO:** RefundOrderData - **Response DTO:** RefundData collection - Refunds the whole order atomically, treating standalone Order Items and Bundle Purchases as commercial units with one combined gateway refund.
- **RefundUpdateStatusController** (`app/Http/Controllers/Api/Admin/Order/RefundUpdateStatusController.php`):
  - `__invoke(RefundStatusUpdateData $request, Refund $refund)`: **Route:** `PUT /api/v1/admin/refunds/{refund}/status` - **Request DTO:** RefundStatusUpdateData - **Response DTO:** RefundData
- **BundlePurchaseRefundController** (`app/Http/Controllers/Api/Admin/Order/BundlePurchaseRefundController.php`):
  - `store(RefundBundlePurchaseData $request, BundlePurchase $bundlePurchase)`: **Route:** `POST /api/v1/admin/bundle-purchases/{bundlePurchase}/refund` - **Request DTO:** RefundBundlePurchaseData - **Response DTO:** BundleRefundData - Refunds one whole Bundle Purchase as an indivisible operation. The response exposes the Bundle financial summary plus every component's policy share, effective deduction, redistribution, refund amount, and revocation status. Requires `refunds.create`, plus `refunds.skip_gateway` when `skip_gateway` is set.
- **RetryBundlePurchaseRevocationController** (`app/Http/Controllers/Api/Admin/Order/RetryBundlePurchaseRevocationController.php`):
  - `__invoke(BundlePurchase $bundlePurchase)`: **Route:** `POST /api/v1/admin/bundle-purchases/{bundlePurchase}/retry-revocation` - **Response DTO:** EnrollmentRevocationData collection - Retries every outstanding component revocation; providers that already succeeded are never contacted again. Requires `refunds.create`.
- **RetryEnrollmentRevocationController** (`app/Http/Controllers/Api/Admin/Enrollment/RetryEnrollmentRevocationController.php`):
  - `__invoke(Enrollment $enrollment)`: **Route:** `POST /api/v1/admin/enrollments/{enrollment}/retry-revocation` - **Response DTO:** EnrollmentRevocationData - Requires `enrollments.retry_provision`.
- **ConfirmEnrollmentRevocationController** (`app/Http/Controllers/Api/Admin/Enrollment/ConfirmEnrollmentRevocationController.php`):
  - `__invoke(ConfirmEnrollmentRevocationData $request, Enrollment $enrollment)`: **Route:** `POST /api/v1/admin/enrollments/{enrollment}/confirm-revocation` - **Request DTO:** ConfirmEnrollmentRevocationData - **Response DTO:** EnrollmentRevocationData - Records staff confirmation that an externally unsupported revocation was performed; releases Purchase Eligibility. Requires `enrollments.waive_provision`.
- Ordinary item refunds still reject internal Bundle components: `POST /api/v1/admin/refunds` returns a validation error for a component Order Item. `POST /api/v1/admin/orders/{order}/refund` now refunds mixed orders atomically: standalone Order Items individually and each Bundle Purchase as one indivisible unit, with exactly one combined gateway refund. Every refund that completes — a single-item refund, a status-driven completion, a full-order refund, or a Bundle Purchase refund — puts the refunded Enrollment into the external revocation flow, dispatched after financial success.

### Digipay Admin Endpoints
- **DigipayAdminController** (`app/Http/Controllers/Api/Admin/Payment/DigipayAdminController.php`):
  - `refund(Payment $payment)`: **Route:** `POST /api/v1/admin/payments/{payment}/digipay/refund` - Initiates refund via Digipay gateway
  - `deliver(Payment $payment)`: **Route:** `POST /api/v1/admin/payments/{payment}/digipay/deliver` - Confirms digital goods delivery
  - `reverse(Payment $payment)`: **Route:** `POST /api/v1/admin/payments/{payment}/digipay/reverse` - Voids unsettled transaction
  - `inquireRefund(Request $request)`: **Route:** `POST /api/v1/admin/payments/digipay/inquire-refund` - Checks refund status by tracking code

### Payment Gateway Settings Controller
- **PaymentGatewaySettingsController** (`app/Http/Controllers/Api/Admin/Settings/PaymentGatewaySettingsController.php`):
  - `index()`: **Route:** `GET /api/v1/admin/settings/payment-gateways` - Returns `{key, label, schema, settings}` for every gateway with a setting key. `show()` returns only the `settings` object. All three responses are built by `BuildPaymentGatewaySettingAction`, which masks every registered credential path (`***REDACTED***`), including values inherited from `config/payments.php` fallbacks.
  - `update()`: **Route:** `PUT /api/v1/admin/settings/payment-gateways/{gateway}` - Updates the selected gateway’s credentials and settings, then returns the masked settings. An omitted, `null`, or `***REDACTED***` credential keeps the saved value; an explicit `""` on routes that preserve empty strings clears it. Legacy flat Mellat/Digipay credentials are read and masked, and are migrated to the nested `config.*` shape on the next save. Validation errors stay keyed by the request path (`config.webhook_secret`, `config.username`, …) while the message uses the translated label from `validation.attributes.payment_gateway.*`.

- `acecr_gateway` is disabled by default; its checkout and wallet top-up availability follow the existing settings flags. Admin can set `config.api_key`, `config.api_secret`, and `config.webhook_secret`; they are encrypted and returned only as masks. Omission, `null`, or a mask keeps the saved value. `ACECR_REST_*` credentials remain deployment fallbacks. Enabling requires all three effective credentials. Optional `config.gateway` overrides the center default. `ACECR_REST_API_URL` is the HTTPS API base ending in `/api/v1`. The public HTTPS callback host must be approved by ACECR. Initiation returns a GET redirect to the hosted payment page; the existing public GET/POST callback requires an ACECR signature and checks provider status before completing.

- `acecr_legacy_gateway` is independently disabled by default. Its `config.terminal_id` is the ACECR integrated merchant identifier without `Integrated:` (not the direct Mellat terminal ID). `config.additional_data` is an optional free-form `additionaldata` override (nullable string, max 255); blank sends the provider's own `ResNumber : <reference>` value. Uses the normal payment callback route on a provider-approved HTTPS host and returns a Mellat POST redirect with `RefId`. Direct `mellat_gateway` settings (including `payer_id`) are unchanged.

### SMS Gateway Settings Controller
- **SmsGatewaySettingsController** (`app/Http/Controllers/Api/Admin/Settings/SmsGatewaySettingsController.php`):
  - `index()`: **Route:** `GET /api/v1/admin/settings/sms-gateways` - Lists every configurable SMS gateway from `SmsGatewayEnum` (`ippanel`, `navaphone`) as `{key, label, schema, settings}`: translated item label, grouped `SmsGatewaySettingData::schema()` (`general` — including `pattern_from` and `text_from`/`credentials`/`testing`) and effective settings — the matching `SMS_IPPANEL` or `SMS_NAVAPHONE` stored row first, `config/sms.php` defaults otherwise, so a never-saved gateway is never an empty object. `api_key` is always masked (`***REDACTED***`).
  - `show(SmsGatewayEnum $gateway)`: **Route:** `GET /api/v1/admin/settings/sms-gateways/{gateway}` - Returns one item shaped exactly like a list element (schema included) for deep links; an unknown key is `404` via enum route binding.
  - `update(SmsGatewaySettingData $request, SmsGatewayEnum $gateway)`: **Route:** `PUT /api/v1/admin/settings/sms-gateways/{gateway}` - Flat body using the same keys as `schema`; **Delegates to:** `UpdateSmsGatewaySettingAction`, which keeps the stored key when `api_key` is omitted/`null`/`***REDACTED***`, clears it on `""`, and rejects enabling without a sender number or stored key with a `422` on the offending field. Enabling one gateway disables every other gateway in the same save (including one enabled only by its config default) while preserving that gateway's sender fields and credential. Every handler authorises with `Gate::authorize('viewAny'|'update', Setting::class)`.

### SMS Notification Settings Controller
- **SmsNotificationSettingsController** (`app/Http/Controllers/Api/Admin/Settings/SmsNotificationSettingsController.php`):
  - `index()`: **Route:** `GET /api/v1/admin/settings/sms-notifications` - Returns the shared `SmsNotificationOptionData::schema()` (`general`: `enabled`, `pattern_code`) plus all nine `SmsNotificationOptionEnum` options in declaration order (`otp`, `refund_completed`, `order_paid`, `order_completed`, `enrollment_ready`, `wallet_topup`, `wallet_campaign_credited`, `provisioning_delayed`, `access_expiring`) as `{key, label, state, settings}`. Each option's settings merge the stored `SettingKeyEnum::SMS_NOTIFICATIONS` entry field-by-field over its `config/sms.php` default, so a never-saved option still returns both fields; `pattern_code` is `""` (never `null`) when unset. `delivery` is not yet exposed in the schema.
  - `test(SendTestSmsData $request, string $option)`: **Route:** `POST /api/v1/admin/settings/sms-notifications/{option}/test` - Sends one test message for the option, bypassing its `enabled` flag (the sandbox switch still applies) and writing a `TEST` `sms_logs` row. Body: `phone` (`09xxxxxxxxx`), optional `variables`. Returns `{ok, mechanism, provider_message_id, http_status, error}`; an option that needs a pattern but has none is `422` on `pattern_code`, and free-text fallback is also `422` on `pattern_code` when the active provider lacks `BULK_TEXT`. A Navatel 401/403 comes back as `ok: false` with the translated credential/access error and the HTTP status in `http_status`, not as a 500. Unknown option: `404`; authorises with `Gate::authorize('update', Setting::class)`.
  - `index()` (SMS logs): **Route:** `GET /api/v1/admin/settings/sms-logs` - Read-only delivery log: paginated `{id, status, type, to, from, content, provider, mechanism, provider_message_id, delivery_status, data, sent_at}`. Filters: `type`, `status`, `provider` (`ippanel` or `navaphone`), `mechanism` (`pattern`, `service_text`, `bulk_text`), `to`, `from_date`, `to_date`, `per_page`; `status=0` means skipped with the cause in `data.reason`. Authorises with `Gate::authorize('viewAny', Setting::class)`.
  - `update(UpdateSmsNotificationsData $request)`: **Route:** `PUT /api/v1/admin/settings/sms-notifications` - Body carries an `options` map keyed by option key; **Delegates to:** `UpdateSmsNotificationsAction`. An omitted option is left untouched, a provided option must carry both `enabled` and `pattern_code`, and an unknown option key is a `422`. Every handler authorises with `Gate::authorize('viewAny'|'update', Setting::class)`.
- Each option's read `state` is `{enabled, configured, ready}`: `configured` is true when the option requires no pattern or its `pattern_code` is non-empty, and `ready` is `enabled && configured` — so an enabled option without its pattern code is visibly not ready.

### Provisioning Provider Settings Controller
- **ProvisioningProviderSettingsController** (`app/Http/Controllers/Api/Admin/Settings/ProvisioningProviderSettingsController.php`):
  - `index()`: **Route:** `GET /api/v1/admin/settings/provisioning-providers` - Lists every configurable provider from `ProvisioningProviderSettingsEnum` (`ims`, `moodle`, `spotplayer`, `skyroom`, `niliroom`) in declaration order as `{key, label, state, schema, settings}`: translated label, the provider's grouped schema (`general` for the switch and behaviour defaults, `connection` for the service URL and credentials) and effective settings — the provider's stored setting row first, `config/provisioning.php` defaults otherwise, so a never-saved provider is never an empty object. Sensitive fields (`api_key`, `token`, `auth_userkey_token`, `api_token`) are always masked (`***REDACTED***`). Skyroom's `base_url` is optional and falls back to the shipped Skyroom API endpoint; Niliroom's credential field is `api_token`. No storage key is exposed.
  - `show(ProvisioningProviderSettingsEnum $provider)`: **Route:** `GET /api/v1/admin/settings/provisioning-providers/{provider}` - Returns one item shaped exactly like a list element (schema included) for deep links; `moodle_quiz` and any unknown key are `404` via enum route binding.
  - `update(Request $request, ProvisioningProviderSettingsEnum $provider)`: **Route:** `PUT /api/v1/admin/settings/provisioning-providers/{provider}` - Flat body using the same keys as `schema`. The controller resolves the provider's own data class from the enum and validates it against that class's rules (the body is flat, so no single bound DTO fits every provider). **Delegates to:** `UpdateProvisioningProviderSettingAction`, which applies full-replace semantics to non-secret fields, keeps each stored secret when it is omitted/`null`/`***REDACTED***`, clears it on `""`, and rejects enabling a provider whose schema is not configured with a `422` naming every offending field. Moodle carries two separate credentials — the service token (`token`) for administrative calls and the login token (`auth_userkey_token`) for `auth_userkey_request_login_url` — and both are required before it is configured (ADR 0011). Every handler authorises with `Gate::authorize('viewAny'|'update', Setting::class)`.
- Provider `state` is `{enabled, configured, ready}`: `configured` is derived from the provider's schema (every required non-boolean field filled), never from the adapter, and `ready` is `enabled && configured` — a disabled-but-complete provider is configured, an enabled-but-incomplete one is not ready. `tests/Integration/Services/Provisioning/ProvisioningProviderSettingsAgreementTest.php` asserts the computed values equal the adapter's own `isEnabled()`/`assertConfigured()`/`isReady()` for complete, incomplete and disabled configurations; every case maps to an adapter, Niliroom's `NiliroomService` included, so no provider is skipped (ADR 0013 keeps Niliroom as the only panel behind BBB live sessions).
- Runtime note: each provider adapter resolves `config/provisioning.php` `providers.<key>` as its configuration fallback — the same block the panel reads — while a stored setting row still wins. A stored `timeout` is honoured by `ImsService` and `SpotPlayerService`; `MoodleService` still uses its hardcoded timeout, which remains part of the deferred runtime seam of spec #98.

### Enrollment Management Endpoints
- **EnrollmentController** (`app/Http/Controllers/Api/Admin/Enrollment/EnrollmentController.php`):
  - `index()`: **Route:** `GET /api/v1/admin/enrollments` - **Query Filters:** `filter[customer_id]`, `filter[enrollment_status]`, `filter[revocation_status]` (pending/failed/manual_action_required/revoked — lets the panel build a revocation work queue), `filter[order_id]`, `filter[product_delivery_option_id]`, `filter[productable_type]` - **Response DTO:** `EnrollmentListItemData` paginated collection
  - `show(Enrollment $enrollment)`: **Route:** `GET /api/v1/admin/enrollments/{enrollment}` - **Response DTO:** `EnrollmentData` with nested order, customer, delivery option, and typed `provisioning_summary` (aggregate status, versioned provider plan/readiness, separate access reconciliation status, and additive `retryable` boolean plus sorted plain-key `retryable_providers` array derived from the exact dispatchable set). Both list and detail expose the nullable `revocation_status` (`EnrollmentRevocationStatusEnum` as a `{value, label}` object, null when the enrollment was never refunded), and the order-detail nesting on a Bundle line's `items[type=bundle].components[].enrollment` (`BundleEnrollmentStatusData`) exposes it too.
  - `update(EnrollmentUpdateData $request, Enrollment $enrollment)`: **Route:** `PUT /api/v1/admin/enrollments/{enrollment}` - **Request DTO:** EnrollmentUpdateData (access_start_date, access_end_date, notes, reason) - **Response DTO:** EnrollmentData
  - `destroy(Enrollment $enrollment)`: **Route:** `DELETE /api/v1/admin/enrollments/{enrollment}` - **Authorization:** `Gate::authorize('delete', $enrollment)` via `PermissionEnum::ENROLLMENT_DELETE` - **Delegates to:** DeleteEnrollmentAction
- `index()` also includes the same typed `provisioning_summary` on each `EnrollmentListItemData` item. The summary is safe operational data; raw provider payloads are never part of this typed summary. Provisioning diagnostics likewise expose `reconciliation_status` separately from initial provisioning `status`.
- **ProvisioningSummaryData** (nested in every admin enrollment response): `status` (aggregate `ProvisioningStatusEnum`: ready/in_progress/healthy/degraded/manual_action_required), `plan` (`ProvisioningPlanData`: `version`, `providers[]` each with `provider`, `applicable`, `readiness` (`ProvisioningReadinessEnum`: ready/disabled/invalid), `configuration_issue`; plus `status`, `resolved_at`), and `reconciliation_status` (null or in_progress/succeeded/failed/manual_action_required/not_applicable), `retryable` (boolean), and `retryable_providers` (sorted provider-key array; empty when no planned provider can be dispatched).
- **ChangeEnrollmentStatusController** (`app/Http/Controllers/Api/Admin/Enrollment/ChangeEnrollmentStatusController.php`):
  - `__invoke(Enrollment $enrollment, EnrollmentStatusChangeData $data, ChangeEnrollmentStatusAction $action)`: **Route:** `POST /api/v1/admin/enrollments/{enrollment}/change-status` - **Request DTO:** EnrollmentStatusChangeData (new_status, reason) - **Response DTO:** EnrollmentData - Valid transitions: `awaiting_payment → cancelled`, `active → suspended|expired|cancelled`, `suspended → active|cancelled`. Every transition records access-reconciliation attempts; providers without reconciliation support become manual-action-required.
- **RetryProvisioningController** (`app/Http/Controllers/Api/Admin/Enrollment/RetryProvisioningController.php`):
  - `__invoke(Enrollment $enrollment, RetryProvisioningAction $action)`: **Route:** `POST /api/v1/admin/enrollments/{enrollment}/retry-provisioning` - **Authorization:** `Gate::authorize('retryProvisioning', $enrollment)` via `PermissionEnum::ENROLLMENT_RETRY_PROVISION` - **Response:** `{message, providers[]}` - Delegates to RetryProvisioningAction
  - The same controller accepts an optional provider route segment at `POST /api/v1/admin/enrollments/{enrollment}/retry-provisioning/{provider}` for provider-specific retries; duplicate active attempts are deduplicated transactionally and at the queue boundary. Retry eligibility is owned by provisioning state (failed/manual-action providers, or never-attempted enrollments), not the lifecycle status.
- **ResolveProvisioningController** (`app/Http/Controllers/Api/Admin/Enrollment/ResolveProvisioningController.php`):
  - `__invoke(ManualProvisioningResolutionData $data, Enrollment $enrollment, ManualProvisioningRecoveryAction $action)`: **Route:** `POST /api/v1/admin/enrollments/{enrollment}/provisioning/resolve` - **Authorization:** `resolveProvisioning` - **Request DTO:** ManualProvisioningResolutionData (provider, provider-specific safe references, reason) - **Response DTO:** EnrollmentData - Records a staff-attributed manual resolution attempt.
- **WaiveProvisioningController** (`app/Http/Controllers/Api/Admin/Enrollment/WaiveProvisioningController.php`):
  - `__invoke(ManualProvisioningWaiverData $data, Enrollment $enrollment, ManualProvisioningRecoveryAction $action)`: **Route:** `POST /api/v1/admin/enrollments/{enrollment}/provisioning/waive` - **Authorization:** `waiveProvisioning` via `PermissionEnum::ENROLLMENT_WAIVE_PROVISION` - **Request DTO:** ManualProvisioningWaiverData (provider, reason) - **Response DTO:** EnrollmentData - Exceptional waiver with mandatory reason.
- **ProvisioningDiagnosticsController** (`app/Http/Controllers/Api/Admin/Enrollment/ProvisioningDiagnosticsController.php`):
  - `__invoke(Enrollment $enrollment, ProvisioningDiagnosticsService $diagnostics)`: **Route:** `GET /api/v1/admin/enrollments/{enrollment}/provisioning/diagnostics` - **Authorization:** `viewProvisioningDiagnostics` - **Response DTO:** `ProvisioningDiagnosticsData` — `status` (aggregate), `providers[]` (`ProvisioningDiagnosticData`: `provider`, `status` (pending/succeeded/failed/manual_action_required/waived), `retryable`, `recommended_action`, `safe_error` (the failure message truncated to 1000 chars — no PII scrubbing, see below; flattened validation field details take precedence when the attempt carries non-empty `validation_errors`), `references` (allow-listed safe refs only), `updated_at`), `reconciliation_status`.
- **AdvancedProvisioningDiagnosticsController** (`app/Http/Controllers/Api/Admin/Enrollment/AdvancedProvisioningDiagnosticsController.php`):
  - `__invoke(Enrollment $enrollment, ProvisioningDiagnosticsService $diagnostics)`: **Route:** `GET /api/v1/admin/enrollments/{enrollment}/provisioning/diagnostics/advanced` - **Authorization:** `viewDiagnostics` - **Response DTO:** `AdvancedProvisioningDiagnosticsData` wrapping the summary plus chronological attempt history (`ProvisioningAttemptDiagnosticData`: provider, status, retryable, sequence, trigger, failure_code, classification, `safe_error` (the PII-scrubbed `failure_message`, or sanitized validation field details when the attempt carries non-empty `validation_errors`), correlation_id, `context`, created_at). `context` is the attempt's `failure_metadata` passed through `ProvisioningErrorContext::redactSecrets()` both when the row is written and again on read. This is a deny-list, not an allow-list: every key survives except secret-bearing ones (`license_key`, `player_url`, `wstoken`, `token`, `api_token`, `api_key`, `password`, `secret`, bare `key`, plus any key whose name contains `token`, `secret`, `password`, `passwd`, `credential`, `authorization`, `api_key`, `apikey`, `api-key`, `license` or `licence`), which become `[REDACTED]`. Unrecognised keys are kept on purpose so a provider field added later is visible instead of silently dropped. Learner PII is deliberately **not** scrubbed on this path — the same administrators already see the learner's name, email, phone and national id on the enrollment page, and the PII rules would additionally redact unrelated 10-digit identifiers such as course ids. `endpoint` is reduced to its path with the query string dropped. Only the `provisioning` log channel and the `app.debug` payload PII-scrub as well, via `ProvisioningErrorContext::sanitize()`.
- **ProvisioningPlanController** (`app/Http/Controllers/Api/Admin/Enrollment/ProvisioningPlanController.php`):
  - `preview(Enrollment $enrollment, ManualProvisioningRecoveryAction $action)`: **Route:** `GET /api/v1/admin/enrollments/{enrollment}/provisioning-plan/preview` - **Authorization:** `resolveProvisioning` - **Response DTO:** `ProvisioningPlanPreviewData` (current_version, next_version, added[], removed[], changed[]) — explicit provider diff before rebuilding.
  - `apply(ProvisioningPlanApplyData $data, Enrollment $enrollment, ManualProvisioningRecoveryAction $action)`: **Route:** `POST /api/v1/admin/enrollments/{enrollment}/provisioning-plan/apply` - **Authorization:** `resolveProvisioning` - **Request DTO:** ProvisioningPlanApplyData (confirm) - **Response DTO:** EnrollmentData - Rebuilds the plan, increments version, preserves prior snapshot in `plan_history`.

### Review Management Controllers

#### ReviewController (`app/Http/Controllers/Api/Admin/Review/ReviewController.php`)
- `index()`: **Route:** `GET /api/v1/admin/reviews` - **Response DTO:** ReviewData collection
- `show(Review $review)`: **Route:** `GET /api/v1/admin/reviews/{review}` - **Response DTO:** ReviewData
- `destroy(Review $review)`: **Route:** `DELETE /api/v1/admin/reviews/{review}` - **Delegates to:** Review deletion

#### ApproveReviewController (`app/Http/Controllers/Api/Admin/Review/ApproveReviewController.php`)
- `__invoke(Review $review)`: **Route:** `POST /api/v1/admin/reviews/{review}/approve` - **Response DTO:** ReviewData

#### RejectReviewController (`app/Http/Controllers/Api/Admin/Review/RejectReviewController.php`)
- `__invoke(Review $review)`: **Route:** `POST /api/v1/admin/reviews/{review}/reject` - **Response DTO:** ReviewData

#### UpdateReviewFeaturedStatusController (`app/Http/Controllers/Api/Admin/Review/UpdateReviewFeaturedStatusController.php`)
- `__invoke(ReviewFeaturedStatusData $request, Review $review)`: **Route:** `PATCH /api/v1/admin/reviews/{review}/featured` - **Request DTO:** ReviewFeaturedStatusData - **Response DTO:** ReviewData

### Forms Management Controllers

#### AdviceRequestController (`app/Http/Controllers/Api/Admin/Forms/AdviceRequest/AdviceRequestController.php`)
- `index()`: **Route:** `GET /api/v1/admin/advice-requests` - **Response DTO:** AdviceRequestData paginated collection with handler relation
- `show(AdviceRequest $adviceRequest)`: **Route:** `GET /api/v1/admin/advice-requests/{advice_request}` - **Response DTO:** AdviceRequestData
- `update(AdviceRequestUpdateData $data, AdviceRequest $adviceRequest, UpdateAdviceRequestAction $action)`: **Route:** `PUT /api/v1/admin/advice-requests/{advice_request}` - **Request DTO:** AdviceRequestUpdateData - **Response DTO:** AdviceRequestData
- `destroy(AdviceRequest $adviceRequest)`: **Route:** `DELETE /api/v1/admin/advice-requests/{advice_request}` - **Delegates to:** Advice request deletion

#### AdviceRequestUpdateStatusController (`app/Http/Controllers/Api/Admin/Forms/AdviceRequest/AdviceRequestUpdateStatusController.php`)
- `__invoke(AdviceRequestUpdateData $data, AdviceRequest $adviceRequest, UpdateAdviceRequestStatusAction $action)`: **Route:** `PATCH /api/v1/admin/advice-requests/{advice_request}/status` - **Request DTO:** AdviceRequestUpdateData - **Response DTO:** AdviceRequestData with updated status

### File Management Controllers

#### UploadMediaController (`app/Http/Controllers/Api/Admin/FileManagement/UploadMediaController.php`)
- `__invoke(MediaUploadData $request)`: **Route:** `POST /api/v1/admin/media/upload` - **Request DTO:** MediaUploadData - **Response DTO:** MediaData

#### ViewMediaController (`app/Http/Controllers/Api/Admin/FileManagement/ViewMediaController.php`)
- `__invoke(Media $media)`: **Route:** `GET /api/v1/admin/media/{media}` - **Response:** `MediaData` metadata. Private-disk media returns 404 on this route.

#### UploadPrivateController (`app/Http/Controllers/Api/Admin/FileManagement/UploadPrivateController.php`)
- `__invoke(PrivateFileUploadData $request)`: **Route:** `POST /api/v1/admin/private-file/upload` - **Request:** multipart `file` and optional `alt` - **Response DTO:** `MediaData` with the authenticated admin download URL; no storage URL.

#### ViewPrivateFileController (`app/Http/Controllers/Api/Admin/FileManagement/ViewPrivateFileController.php`)
- `__invoke(PrivateFile $file)`: **Route:** `GET /api/v1/admin/private-file/{file}` - **Response:** `PrivateFileData` metadata with the authenticated admin download URL.

#### PrivateFileDownloadController (`app/Http/Controllers/Api/Admin/PrivateFileDownloadController.php`)
- `__invoke(PrivateFile $file)`: **Route:** `GET /api/v1/admin/private-file/{file}/download` - **Response:** File download

### Select Option Controllers

Every DB-backed select-option endpoint is paginated with Laravel's `paginate()`: it accepts `page` and `per_page` (default `config('app.page_size')`, 15) and returns the standard paginator envelope inside `data` (`data.data` holds the items, plus `current_page`, `last_page`, `per_page`, `total`, `next_page_url`, ...). Every DB-backed endpoint also accepts `ids[]` to narrow the result to those rows; the admin panel uses it to resolve a preselected value that is outside the current page. `WalletCampaignTypeSelectOptionController` and `FulfillmentDeliveryOptionsSelectOptionController` are the exception — they serve a fixed set of enum cases with no query, so they stay unpaginated with a flat `data` array.

#### CategorySelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/CategorySelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/categories` - **Query Params:** `q` (name/slug), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated CategorySelectOptionData collection

#### BlogCategorySelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/BlogCategorySelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/blog-categories` - **Query Params:** `q` (name/slug), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated BlogCategorySelectOptionData collection (id, title=name, subtitle=slug, icon_url)

#### TermSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/TermSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/terms` - **Query Params:** `q` (name/academic_year), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated TermSelectOptionData collection

#### VendorSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/VendorSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/vendors` - **Query Params:** `q` (name), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated VendorSelectOptionData collection

#### TeacherSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/TeacherSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/teachers` - **Query Params:** `q` (name/email/phone), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated TeacherSelectOptionData collection (media eager-loaded for the avatar)

#### ProductableSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/ProductableSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/productables` - **Query Params:** `q` (full/short name), `types[]` (course, seminar, digital_asset, bundle), `type` (singular alias for one type), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated ProductableSelectOptionData collection - **Special Features:** The four per-type queries are combined with `UNION ALL` and paginated as a `fromSub()` derived table so the paginator count spans every branch; when no type matches, an empty `LengthAwarePaginator` keeps the envelope shape

#### DigitalAssetSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/DigitalAssetSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/digital-assets` - **Query Params:** `q` (search term matching full_name and short_name), `ids[]`, `page`, `per_page`, `is_attachable_to_course` (optional boolean exact filter) - **Response DTO:** Paginated DigitalAssetSelectOptionData collection (id, title=full_name, subtitle="<FILE TYPE> · <FILE SIZE>" from the main media, image_url=thumbnail_url) - **Special Features:** Only PUBLISHED assets are returned; the file summary is derived from the single `main` media (ADR 0006)

#### StaffSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/StaffSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/staff` - **Query Params:** `q` (name/email/phone), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated StaffSelectOptionData collection (banned staff excluded)

#### CustomerSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/CustomerSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/customers` - **Query Params:** `q` (name/civil_id/email/phone), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated UserSelectOptionData collection (id, title="first_name last_name", subtitle="email (phone)" or just phone when the nullable `users.email` is unset, avatar_url). `email` is nullable because phone/OTP sign-ups have no email.

#### ProductSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/ProductSelectOptionController.php`)
- `__invoke(?ProductableEnum $productableType = null)`: **Route:** `GET /api/v1/admin/select-option/products/{productableType?}` - **Path Param:** `productableType` (optional: course, seminar, digital_asset) - **Query Params:** `q` (search term for name/SKU matching), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated ProductSelectOptionData collection (id, title=short_name, subtitle=slug, type=productable_type) - **Delegates to:** ProductQueryService for filtering and search with `whereLike()` matching - **Special Features:** Supports type filtering, search across product names, and pagination; sorted by short_name ascending

#### ProductDeliveryOptionsSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/ProductDeliveryOptionsSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/product-delivery-options` - **Query Params:** `q` (name/sku), `ids[]`, `page`, `per_page` - **Response DTO:** Paginated ProductDeliveryOptionSelectOptionData collection (id, title=name, subtitle=sku) - **Special Features:** Browsing returns only PUBLISHED options, because the select picks a giftable item; an explicit `ids[]` lookup skips the status filter so a value saved before the option was archived still resolves to a label. This is the endpoint for `product_delivery_options` rows — not `select-option/delivery-options`, which serves the fulfillment enums.

#### WalletCampaignTypeSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/WalletCampaignTypeSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/wallet-campaign-types` - **Response DTO:** WalletCampaignTypeSelectOptionData collection (flat, unpaginated — built from `CampaignTypeEnum` cases; each option carries `creatable`, false for `referral_bonus` and `seasonal_bonus`)

#### FulfillmentDeliveryOptionsSelectOptionController (`app/Http/Controllers/Api/Admin/SelectOptions/FulfillmentDeliveryOptionsSelectOptionController.php`)
- `__invoke()`: **Route:** `GET /api/v1/admin/select-option/delivery-options` - **Response DTO:** FulfillmentDeliveryOptionsSelectOptionData collection (flat, unpaginated — built from `FulfillmentTypeEnum` cases) - **Special Features:** Enum reader only: returns each `FulfillmentTypeEnum` case with its compatible `DeliveryMethodEnum` cases. It reads no table, so it cannot resolve a saved `product_delivery_option_id`; use `select-option/product-delivery-options` for that.

## Customer API Interface (`/api/v1/*`)
**Authentication:** `auth:user` guard for protected endpoints  
**Public Endpoints:** Available without authentication for browsing

### Auth Endpoints (`/api/v1/auth/*`)

#### InitiateAuthController (`app/Http/Controllers/Api/Shop/Auth/InitiateAuthController.php`)
- `__invoke(AuthInitiateData $request)`: **Route:** `POST /api/v1/auth/initiate` - **Request DTO:** AuthInitiateData - **Delegates to:** OTP generation - **Response DTO:** AuthResponseData
- **Registration velocity caps:** New customer phone registrations are capped at `config('registration_velocity.max_per_day', 3)` per IP and per device hash (sha256 of ip + user-agent). Returns 429 with `messages.auth.register.throttled` when either cap is reached. Device fingerprint recorded on successful creation. Existing-user logins, staff auth, and email identifiers are unaffected. ADR: `docs/adr/0004-server-side-device-fingerprint.md`

#### PasswordLoginController (`app/Http/Controllers/Api/Shop/Auth/PasswordLoginController.php`)
- `__invoke(PasswordLoginData $request)`: **Route:** `POST /api/v1/auth/login/password` - **Request DTO:** PasswordLoginData - **Delegates to:** Password authentication - **Response DTO:** AuthTokenData

#### OtpAuthenticationController (`app/Http/Controllers/Api/Shop/Auth/OtpAuthenticationController.php`)
- `__invoke(OtpVerifyData $request)`: **Route:** `POST /api/v1/auth/otp/verify` - **Request DTO:** OtpVerifyData - **Delegates to:** OTP validation - **Response DTO:** AuthTokenData

#### ResendOtpController (`app/Http/Controllers/Api/Shop/Auth/ResendOtpController.php`)
- `__invoke(ResendOtpData $request)`: **Route:** `POST /api/v1/auth/otp/resend` - **Request DTO:** ResendOtpData - **Response DTO:** OtpResendData

#### ForgotPasswordController (`app/Http/Controllers/Api/Shop/Auth/ForgotPasswordController.php`)
- `__invoke(ForgotPasswordData $request)`: **Route:** `POST /api/v1/auth/password/reset` - **Request DTO:** ForgotPasswordData - **Response DTO:** PasswordResetResponseData

#### ResetPasswordController (`app/Http/Controllers/Api/Shop/Auth/ResetPasswordController.php`)
- `__invoke(ResetPasswordData $request)`: **Route:** `POST /api/v1/auth/password/reset/otp` - **Request DTO:** ResetPasswordData - **Response DTO:** PasswordResetCompleteData

#### LogoutController (`app/Http/Controllers/Api/Shop/Auth/LogoutController.php`)
- `__invoke()`: **Route:** `POST /api/v1/auth/logout` - **Middleware:** `auth:user` - **Delegates to:** Token revocation - **Response DTO:** LogoutResponseData

### Shop Protected Endpoints (`/api/v1/shop/*`)
**Middleware:** `auth:user`

#### ProfileController (`app/Http/Controllers/Api/Shop/Profile/ProfileController.php`)
- `show()`: **Route:** `GET /api/v1/shop/profile` (singleton) - **Delegates to:** User profile retrieval - **Response DTO:** UserProfileData
- `update(ProfileUpdateData $request)`: **Route:** `PUT /api/v1/shop/profile` (singleton) - **Request DTO:** ProfileUpdateData - **Response DTO:** UserProfileData

#### CustomerChangePasswordController (`app/Http/Controllers/Api/Shop/Profile/CustomerChangePasswordController.php`)
- `__invoke(ChangePasswordRequest $request)`: **Route:** `PUT /api/v1/shop/change-password` - **Request DTO:** ChangePasswordRequest (current_password, new_password) - **Delegates to:** ChangePasswordAction - Validates current password when the account has one set; mismatches surface `validation.password.current_password_does_not_match`

#### AvatarController (`app/Http/Controllers/Api/Shop/AvatarController.php`)
- `update(Request $request)`: **Route:** `POST /api/v1/shop/customer/avatar` - Uploads/replaces the customer's avatar media
- `destroy(Request $request)`: **Route:** `DELETE /api/v1/shop/customer/avatar` - Removes the customer's avatar

#### GatewayListController (`app/Http/Controllers/Api/Shop/Sale/GatewayListController.php`)
- `__invoke(GatewayListRequestData $data, GatewayService $service)`: **Route:** `GET /api/v1/shop/payment/gateways` - Returns available payment gateway options with labels and icons for the UI. **Query DTO:** `GatewayListRequestData` (`purpose`, optional, enum `order`|`wallet_topup`, invalid values rejected with 422). Default/`order` returns the checkout list (`enabled && shop_enabled`); `wallet_topup` returns the wallet top-up list (`enabled && wallet_topup_enabled`). The two lists are independent, so the frontend must request the list matching the flow it is rendering. Delegates to `GatewayService::getShopActiveGatewaysDetails($purpose)`, which resolves gateway settings via `SettingsService` with `config/payments.php` defaults as fallback. Each entry exposes `wallet_topup_enabled` alongside the existing flags.

#### WalletInfoController (`app/Http/Controllers/Api/Shop/Wallet/WalletInfoController.php`)
- `__invoke()`: **Route:** `GET /api/v1/shop/wallet` - Returns the authenticated customer's wallet info (balance, gift balance, status)

#### WalletTopupController (`app/Http/Controllers/Api/Shop/Wallet/WalletTopupController.php`)
- `topup(WalletTopupRequestData $data)`: **Route:** `POST /api/v1/shop/wallet/topup` (throttled: 5/1min, requires `auth:user`) - Allows authenticated user to add funds to their wallet. `WalletTopupRequestData` restricts `payment_method` to `GatewayService::getShopActiveGateways(PaymentPurposeEnum::WALLET_TOPUP)` (active gateways with `wallet_topup_enabled`), so the wallet itself, bank transfer, and any admin-disabled gateway fail validation (`messages.wallet.gateway_not_allowed_for_topup`) before a `Payment` row is created — no gateway allow-list is hard-coded. Creates PENDING payment via `PreparePendingPaymentAction` with `WALLET_TOPUP` purpose, then processes via gateway. **Request DTO:** WalletTopupRequestData (amount min 10000, payment_method: see above). **Success DTO:** `PaymentInitiationResponseData` in `data` (PaymentSummaryData plus gateway redirect fields). Errors use `PaymentResponseData` (see Shared Shop Payment Outcome below); top-up errors have null `order_id` and recover via `payment_id`. Successful initiation returns 201.

#### CustomerNotificationController (`app/Http/Controllers/Api/Shop/Notification/CustomerNotificationController.php`)
- `index(NotificationListQueryData $query)`: **Route:** `GET /api/v1/shop/notifications` (`auth:user`) - Lists only the authenticated customer's `notifications` rows, newest first, paginated by `per_page` (1..100, default `config('app.page_size')`). `filter[unread]` narrows the list to unread rows when truthy and to read rows when falsy; an absent filter returns both. **Query DTO:** `NotificationListQueryData`. **Response DTO:** paginated `CustomerNotificationData` — `id`, `type`, `title`, `message`, `resource_type`, `resource_id`, `read_at`, `created_at` (Jalali `Y-m-d H:i:s`); `type` is the public kind the writer stored in the payload (`wallet_gift_allocated`), never the notification class name — a row without that key returns `null`, so the PHP namespace never reaches the response. `title`/`message` come from the stored payload and fall back to empty strings.
- `unreadCount()`: **Route:** `GET /api/v1/shop/notifications/unread-count` - **Response DTO:** `UnreadNotificationCountData` (`count`), scoped to the authenticated customer.
- `read(string $notification)`: **Route:** `PATCH /api/v1/shop/notifications/{notification}/read` - Marks one owned notification read; another customer's notification id is a `404`. Returns `204`.
- `readAll()`: **Route:** `PATCH /api/v1/shop/notifications/read-all` - Marks every unread notification of the authenticated customer read. Returns `204`.
- Rows are written by `SendWalletGiftAllocatedNotification` when a wallet campaign gift is allocated: `resource_type` is `wallet_transaction` and `resource_id` is the ledger row. The feed is the customer-side counterpart of the staff feed (`GET /api/v1/admin/notifications`), sharing the same stored payload shape.

#### Student Dashboard (`/api/v1/shop/student/*`)

##### ProductAccessController (`app/Http/Controllers/Api/Shop/Student/ProductAccessController.php`)
- `__invoke(ProductAccessLookupRequestData $requestData, LookupProductAccessAction $action)`: **Route:** `POST /api/v1/shop/student/product-access` (**Authenticated:** `auth:user`) - Accepts 1–30 distinct product delivery option UUIDs and returns only exact-option enrollments belonging to the current user with `active` or `suspended` status. Structural Bundle PDOs are excluded; component enrollments from Bundle purchases are included when their exact component PDO UUID is requested. Each result contains `option_uuid`, `enrollment_uuid`, raw `status`, raw `product_type` (`course|seminar|digital_asset`), and nullable `asset_uuid` (set only for DigitalAsset). This lookup does not mutate enrollment state or expose download URLs. **Response DTO:** `ProductAccessData` collection.

##### CourseController (`app/Http/Controllers/Api/Shop/Student/CourseController.php`)
- `index()`: **Route:** `GET /api/v1/shop/student/courses` - Lists the authenticated user's enrolled course delivery options. Scoped to `products.productable_type = course`; seminars and digital assets are excluded (they have their own listings), and a Bundle never carries its own enrollment. Shares its query, filters (`filter[fulfillment_type]`, `filter[name]`, `per_page`) and pagination with the seminar listing through `ListStudentEnrollmentsAction`. While a required survey is incomplete for the exact Course/Seminar PDO, student list responses redact Moodle course and activity grades; stored provider data is unchanged. **Response DTO:** Paginated collection of enrollment list DTOs with delivery method, dates, provisioning status.
- `show(Enrollment $enrollment)`: **Route:** `GET /api/v1/shop/student/courses/{enrollment:uuid}` - Returns enriched enrollment detail with typed block DTOs per delivery method, SSO URLs, certificate/review/survey info. The survey block exposes `state` (`not_required`, `awaiting_survey`, `pending`, `completed`), `results_locked`, and an exact-PDO link when a Course/Seminar URL is configured and access has started without revocation. State uses the configured PDO URL independently: a required survey with a configured URL is `pending` even when future, awaiting-payment, suspended, cancelled, or revoked access suppresses the link; `awaiting_survey` means the exact PDO has no configured URL. Link query variables are `enrollment_token`, `product_slug`, `product_name`, `course_name`, and `product_type`; unrelated query values/fragments survive and conflicting application-owned values are replaced. No numeric IDs or enrollment UUID are added. Locked responses redact course grades, activity scores, certificate availability/URL, and IMS grade reports while preserving `certificate_info.provides_certificate` and learning/access data. IMS course grade details appear in `grade_info: {state, report}` only for eligible, unlocked enrollments with recorded values; report items expose configured-field `name`, `label`, `value`, `pass_grade`, and `is_passed`, plus `status`/`status_translated`. Its state is `not_supported`, `locked`, `pending`, `available`, or `unavailable`; pending/unavailable/locked/not-supported states have `report: null`. The student-scoped IMS grade endpoint verifies civil identity and returns no student or enrollment identifiers; malformed or failed checks map to unavailable. Returns 404 (`messages.enrollments.not_found`) when the enrollment belongs to another customer **or** its productable is not a course; the two cases are indistinguishable to the caller. **Response DTO:** `EnrollmentDetailData` with nested block DTOs. `review_info` exposes the authenticated student's own review of the enrollment's productable: `has_reviewed` plus `review` (rating, title, comment, translated `status`, `created_at`) for `pending`/`approved` reviews, and `has_reviewed: false` with `review: null` when the student has no live review (including after a `rejected` one).
- `certificate_info.provides_certificate` reports whether the Course/Seminar productable supports certificates, independently of the student's eligibility. `certificate_info.is_available` requires a certificate-providing productable, a started active/expired enrollment with no revocation, and an unlocked result gate. Optional surveys do not require a completion timestamp; the certificate URL remains null because retrieval is not implemented.
- **DeliveryAccessData** (shop detail `delivery_access`): typed per-method access block — `type`, computed `is_ready` boolean, `session_label`, `join_url_path`, `course_url`, `completed`, `course_grade`, `license_key`, `player_url`, `address`, `map_url`. `is_ready` is derived from the canonical per-provider outcome status (`success`) — the frontend must render access availability from `is_ready`, never from `enrollment_status` (which is `active` from payment regardless of provisioning state). `live_session_niliroom` is the exception: it provisions nothing (ADR 0013), so its `is_ready` is the staff-entered `nili_room_id`'s presence. Provider-specific keys are null unless applicable (`live_session_niliroom`/Skyroom → `join_url_path`, the `api.v1.shop.student.seminars.join` route path `/api/v1/shop/student/seminars/{enrollment:uuid}/join`; Moodle → `course_url`/`completed`/`course_grade`; LMS Eight → `course_url`, both read from `provisioning_data.providers.lms_eight` and therefore `is_ready: false` until the provider provisions; SpotPlayer → `license_key`/`player_url`; in-person → `address`/`map_url`; direct download → always ready).

##### SeminarController (`app/Http/Controllers/Api/Shop/Student/SeminarController.php`)
- `index()`: **Route:** `GET /api/v1/shop/student/seminars` - Lists the authenticated user's enrolled seminar delivery options, scoped to `products.productable_type = seminar`. Reuses the course listing's query, filters and pagination through `ListStudentEnrollmentsAction`. **Response DTO:** the same paginated enrollment list DTOs as `CourseController::index()`.
- Course and seminar list DTOs redact course grades and activity `score`/`grade` keys from raw Moodle provisioning data while the exact PDO's required survey remains incomplete. The live student quiz endpoint applies the same redaction on each response after reading its per-user cache, matching Moodle course IDs from course URLs to PDO settings; an incomplete matching enrollment keeps that course locked even when another sibling enrollment is optional or completed.
- `show(Enrollment $enrollment)`: **Route:** `GET /api/v1/shop/student/seminars/{enrollment:uuid}` - Returns the identical `EnrollmentDetailData` contract as `CourseController::show()`, with the productable restricted to seminars and the same indistinguishable 404 for a non-owner or wrong-type enrollment. Does not trigger the Moodle progress sync, which is course-only.

##### PorslineSurveyWebhookController (`app/Http/Controllers/Api/Shop/Webhooks/PorslineSurveyWebhookController.php`)
- `__invoke(PorslineSurveySubmissionData $submission)`: **Route:** `POST /api/v1/shop/webhooks/porsline-surveys` (**Route name:** `api.v1.shop.webhooks.porsline-surveys`). No customer session is required. `AuthenticatePorslineSurveyWebhook` requires a configured `PORSLINE_WEBHOOK_SECRET` and constant-time-equal `X-Survey-Webhook-Secret` header; missing configuration/header or a mismatch returns standard 401. **Request DTO:** `PorslineSurveySubmissionData`, accepting `variables` as a list of `{name,value}` entries and optional `questions`, `computational_variables`, and `respondent_data`; exactly one `enrollment_token` must be a nonempty 64-character lowercase hexadecimal string. Metadata is ignored and not persisted. Missing, duplicate, malformed, unknown, future, awaiting-payment, suspended, refunded, or revoked correlation returns standard 422 without completion. **Response:** standard success envelope with `data: null`. First valid submission completes the exact active/expired Enrollment once; retry leaves its original timestamp unchanged and invalidates that student's cached quiz list. See [Porsline operator setup](../agents/porsline-survey-setup.md) for provider configuration.

##### SubmitReviewController (`app/Http/Controllers/Api/Shop/Student/SubmitReviewController.php`)
- `__invoke(Enrollment $enrollment, SubmitReviewData $data)`: **Route:** `POST /api/v1/shop/student/courses/{enrollment:uuid}/review` - Submits the authenticated student's review and rating for the productable behind an active enrollment. **Delegates to:** `SubmitReviewAction`. **Request DTO:** `SubmitReviewData` (`rating` integer 1–5, `title`, `comment` — all required). **Response DTO:** `ReviewData` (201). Errors: `404` when the enrollment belongs to another customer (`messages.enrollments.not_found`); `422` with an `enrollment` error for a non-active or non-reviewable enrollment, or a `review` error when the student already has a `pending`/`approved` review. New reviews are always `pending`; a `rejected` review may be resubmitted (a new row — there is no update endpoint).

##### StudentCourseMoodleSsoController (`app/Http/Controllers/Api/Shop/Student/StudentCourseMoodleSsoController.php`)
- `__invoke(Enrollment $enrollment)`: **Route:** `POST /api/v1/shop/student/courses/{enrollment:uuid}/moodle/sso` - Generates a Moodle login URL with a server-derived course destination. The enrollment must belong to the student, use Moodle delivery, have a provisioned Moodle username, and contain a positive `moodle_course_id`. Client `wantsurl` is ignored. **Response DTO:** `MoodleSsoUrlData`.

##### JoinUrlController (`app/Http/Controllers/Api/Shop/Student/JoinUrlController.php`)
- `__invoke(Enrollment $enrollment)`: **Route:** `GET /api/v1/shop/student/seminars/{enrollment:uuid}/join` - Lazy-generates and returns the join URL for the enrollment's delivery method, and 404s when the enrollment belongs to another customer. **Delegates to:** GetJoinUrlAction. **Response DTO:** `JoinUrlData` — `type: skyroom` (login URL built from the enrollment's `skyroom` provisioning data) or `type: niliroom` for a `live_session_niliroom` seminar, whose meeting join URL is issued by the panel per request and carries a null `expires_at`. A `live_session_niliroom` seminar returns 503 when `nili_room_id` is missing or not a non-empty string (`messages.provisioning.niliroom_room_id_missing`) or when the panel is disabled/unconfigured (`messages.enrollments.niliroom_not_configured`); there is no BBB fallback (ADR 0013). A delivery method with no join flow returns 422 (`messages.enrollment.delivery_no_join_url`).

##### QuizController (`app/Http/Controllers/Api/Shop/Student/QuizController.php`)
- `__invoke()`: **Route:** `GET /api/v1/shop/student/quizzes` - Returns list of user's quizzes with completion states, sourced from Moodle integration. Each quiz activity's `cid` is Moodle's course-module ID (`cmid`); pass that value as `{courseModuleId}` to `POST /api/v1/shop/student/quizzes/{courseModuleId}/moodle/sso`. Cached per user through the `CacheStore` gateway under `CacheKey::StudentQuizzes` (`CacheTag::Content`); the key is forgotten by Moodle progress sync and by provisioning/revocation for that user.

##### StudentQuizMoodleSsoController (`app/Http/Controllers/Api/Shop/Student/StudentQuizMoodleSsoController.php`)
- `__invoke(int $courseModuleId)`: **URL Param:** `courseModuleId` is the Moodle course-module ID (`cmid`) from the quiz activity's `cid` field in the quiz list response (for example, `cid: 841`). **Route:** `POST /api/v1/shop/student/quizzes/{courseModuleId}/moodle/sso` - Checks the authenticated student's current Moodle course and visible quiz access without relying on the cached list or a Shop enrollment. Returns 404 when access is absent. Derives `/mod/quiz/view.php?id={courseModuleId}` on the server and ignores client `wantsurl`. **Response DTO:** `MoodleSsoUrlData`.

##### DigitalAssetEnrollmentController (`app/Http/Controllers/Api/Shop/Student/DigitalAssetEnrollmentController.php`)
- `__invoke()`: **Route:** `GET /api/v1/shop/student/digital-assets` - Lists user's enrolled digital assets with download availability.

##### DigitalAssetDownloadController (`app/Http/Controllers/Api/Shop/Student/DigitalAssetDownloadController.php`)
- `__invoke(Enrollment $enrollment, DigitalAsset $digitalAsset)`: **Route:** `GET /api/v1/shop/student/digital-assets/{enrollment:uuid}/download/{digitalAsset}` - Checks ownership, active enrollment, asset association, and that the main file exists. Streams non-S3 files; redirects with HTTP 302 to a signed, expiring URL for files on any disk configured with the S3 driver.

##### OrderController (`app/Http/Controllers/Api/Shop/Student/OrderController.php`)
- `index()`: **Route:** `GET /api/v1/shop/student/orders` - Lists authenticated user orders as one ordered `items` list of purchased lines (standalone `type: product` lines and `type: bundle` Bundle entries nesting their physical components and Enrollment/status data), plus payments. **Response DTO:** `OrderData` paginator.
- `show(string $incrementId)`: **Route:** `GET /api/v1/shop/student/orders/{order:increment_id}` - Returns the same unified list. Internal component Order Items never appear as top-level lines; they are nested inside their Bundle entry. **Response DTO:** `OrderData`.
- A Bundle entry's `status` uses `BundlePurchaseStatusEnum`: `pending_payment | provisioning | active | partially_failed | failed | revocation_pending | refunded | cancelled`. Its component nodes expose `paid_amount`, `bundle_discount_amount`, `status`, `enrollment_id`, `enrollment_uuid`, `enrollment_status`, and `provisioning_status`.

##### CancelOrderController (`app/Http/Controllers/Api/Shop/Student/CancelOrderController.php`)
- `__invoke(Order $order)`: **Route:** `POST /api/v1/shop/student/orders/{order:increment_id}/cancel` - **Delegates to:** CancelOrderByCustomerAction::execute(). **Response DTO:** OrderData.

##### RetryPaymentController (`app/Http/Controllers/Api/Shop/Student/RetryPaymentController.php`)
- `__invoke(string $incrementId, RetryOrderPaymentData $request)`: **Route:** `POST /api/v1/shop/student/orders/{order:increment_id}/retry-payment` (throttled) - Revalidates eligibility and triggers `RetryOrderPaymentAction` using `PreparePendingPaymentAction` + processor. Returns HTTP 200 with `PaymentInitiationResponseData` (payment summary and gateway redirect fields). Payment-stage errors include `PaymentResponseData` recovery fields in `data` (see Shared Shop Payment Outcome below).

##### ShowPaymentController (`app/Http/Controllers/Api/Shop/Student/ShowPaymentController.php`)
- `index()`: **Route:** `GET /api/v1/shop/student/payments` - Lists authenticated user's payments. **Response DTO:** `PaymentData` collection.
- `show(string $uuid)`: **Route:** `GET /api/v1/shop/student/payments/{uuid}` - Returns single payment by UUID. **Response DTO:** `PaymentData`.

#### Teacher Dashboard (`/api/v1/shop/teacher/*`)
All teacher endpoints require a `auth:user` account linked to a `Teacher` profile (`Auth::user()->teacherData`); unlinked accounts receive 403. Most routes proxy requests to the external IMS system using the teacher's civil ID.

##### CourseController (`app/Http/Controllers/Api/Shop/Teacher/CourseController.php`)
- `index()`: **Route:** `GET /api/v1/shop/teacher/courses` - **Query Params:** `period` (current|past), `filter[name]`, `page`, `per_page` - Builds the union of the teacher's IMS courses (`GetTeacherImsCoursesAction`) and the course delivery options assigned to the teacher through `product_delivery_option_teacher` (productable type `course`). Rows join on IMS `code` / `details_json->ims_course_code`: a matched pair is one `source: shop_ims` row, an unmatched Shop delivery option is `shop` (its `code` may still be present if the IMS list does not contain it), and an unmatched IMS course is `ims`. Every row is an `InstructorCourseData` header (the same object returned by detail and by the grades/attendance pages): `id` (IMS code when present, else delivery option UUID), `title`, `status` (`draft|scheduled|active|completed|archived`), `code`, `term`, `start_date`/`end_date` (Jalali `YYYY-MM-DD`), `delivery_method` (`in_person|online|offline|hybrid`), `thumbnail_url` (Shop cover; never a placeholder), `source`, `public_url` (Shop `/courses/{slug}` on `FRONTEND_SHOP_DOMAIN`; null for IMS-only), `students_count` (null = unknown, 0 = zero), `instructors` (`[{name}]`), `capacity`, `capabilities`, and `product_delivery_option_uuid` (for the provider SSO endpoint). Filters are applied after the merge, then rows are ordered `is_current DESC, start_date DESC, id ASC` and sliced into a `LengthAwarePaginator` (in-memory because the union has no single SQL source). The IMS list is fetched unfiltered and cached per user (`CacheKey::TeacherImsCourses`, 60 s fresh + 300 s stale). When the IMS is unready or the request fails, the endpoint still returns the Shop rows with `metadata.ims_available = false`. **Response DTO:** `InstructorCourseData` collection.
- `show(string $deliveryOption)`: **Route:** `GET /api/v1/shop/teacher/courses/{deliveryOption}` (UUID-constrained) - Resolves a Shop delivery option assigned to the authenticated teacher by UUID, enriches it with the IMS row matching its `ims_course_code`, and returns `InstructorCourseDetailData` (`course` = the shared header, `description` = Shop short description or null). Anything not assigned to the teacher is 404.
- `showByCode(string $courseCode)`: **Route:** `GET /api/v1/shop/teacher/courses/by-code/{courseCode}` - Resolves a course code against the teacher's IMS list and their Shop delivery options (matched on `details_json->ims_course_code`). A code in both sources is `source: shop_ims`; a code outside both is 404. This is the route for every IMS row and for Shop rows carrying the code; rows without a code use the UUID route. **Response DTO:** `InstructorCourseDetailData`.
- **Capabilities** (`InstructorCourseCapabilitiesData`): `grades` and `attendance` (`{enabled, reason, reason_label}`) are enabled only when the course has an IMS code, the IMS row is present with `has_grade_enabled`/`has_attendance_enabled`, and the course is not archived. Disabled reasons: `not_linked_to_ims`, `ims_unavailable`, `grades_not_configured`, `attendance_not_available`, `course_archived`; labels live under `messages.teacher_courses.capabilities.*`. `sso` (`{enabled, provider, reason, reason_label}`) is enabled when the delivery option's delivery method is an SSO-capable provider (currently `lms_moodle`) and reports `provider: moodle`; it does not check whether the provider configuration actually works, and it is not disabled by the archived status. Disabled reason: `no_sso_provider`. Capabilities are computed in `BuildInstructorCourseCapabilitiesAction`; the header is built in `BuildInstructorCourseDataAction`.
- **SSO launch** remains a separate endpoint (`POST /api/v1/shop/teacher/courses/{deliveryOption:uuid}/moodle/sso`) and returns a short-lived URL; no login URL or token is embedded in the header.

##### TeacherCourseMoodleSsoController (`app/Http/Controllers/Api/Shop/Teacher/TeacherCourseMoodleSsoController.php`)
- `__invoke(ProductDeliveryOption $deliveryOption)`: **Route:** `POST /api/v1/shop/teacher/courses/{deliveryOption:uuid}/moodle/sso` - Requires a linked Teacher assigned to the Moodle delivery option and a positive `moodle_course_id`. Generates a login URL with a server-derived course destination; client `wantsurl` is ignored. **Response DTO:** `MoodleSsoUrlData`.

##### QuizController (`app/Http/Controllers/Api/Shop/Teacher/QuizController.php`)
- `__invoke()`: **Route:** `GET /api/v1/shop/teacher/quizzes` - Returns Moodle quizzes for courses where the authenticated teacher has teaching capability. Each quiz activity's `cid` is Moodle's course-module ID (`cmid`); pass that value as `{courseModuleId}` to `POST /api/v1/shop/teacher/quizzes/{courseModuleId}/moodle/sso`.

##### TeacherQuizMoodleSsoController (`app/Http/Controllers/Api/Shop/Teacher/TeacherQuizMoodleSsoController.php`)
- `__invoke(int $courseModuleId)`: **URL Param:** `courseModuleId` is the Moodle course-module ID (`cmid`) from the quiz activity's `cid` field in the quiz list response (for example, `cid: 841`). **Route:** `POST /api/v1/shop/teacher/quizzes/{courseModuleId}/moodle/sso` - Requires a linked Teacher profile and current Moodle course teaching capability for the quiz. Does not require a Shop delivery option. Returns 404 when Moodle access is absent. Derives the quiz destination on the server and ignores client `wantsurl`. **Response DTO:** `MoodleSsoUrlData`.

##### TeacherJoinUrlController (`app/Http/Controllers/Api/Shop/Teacher/TeacherJoinUrlController.php`)
- `__invoke(ProductDeliveryOption $deliveryOption)`: **Route:** `GET /api/v1/shop/teacher/courses/{deliveryOption:uuid}/join` - Returns the authenticated teacher's own session login URL for a live seminar. **Delegates to:** GetTeacherJoinUrlAction. Requires a linked `Teacher` profile (403) and assignment to the delivery option (403); a non-seminar delivery method is 422 (`messages.enrollments.not_seminar`). A Skyroom seminar without a usable `room_id` returns 503 (`messages.provisioning.skyroom_room_id_missing`). A `live_session_niliroom` seminar is served by Niliroom only (ADR 0013) and returns 503 when `nili_room_id` is missing or not a non-empty string (`messages.provisioning.niliroom_room_id_missing`) or when the panel is disabled/unconfigured (`messages.enrollments.niliroom_not_configured`); there is no BBB fallback. **Response DTO:** `JoinUrlData` — `type: skyroom` with an `expires_at` derived from the Skyroom TTL, or `type: niliroom` with the grant's own provider expiry; both are Jalali `Verta`.

##### AttendanceController (`app/Http/Controllers/Api/Shop/Teacher/AttendanceController.php`)
- `index(ShowAttendanceData $request, string $courseCode)`: **Route:** `GET /api/v1/shop/teacher/courses/{courseCode}/attendances` - Reads attendance records via `ImsService::getAttendance()` and replaces the IMS `course` object with the shared `InstructorCourseData` header (`BuildInstructorCourseHeaderAction`, built from the raw IMS course before date conversion). Gregorian date fields in the IMS response (including nested `date`, `*_date`, and `max`) are returned as Jalali `YYYY-MM-DD`.
- `store(StoreAttendanceData $data, string $courseCode)`: **Route:** `POST /api/v1/shop/teacher/courses/{courseCode}/attendances` - Accepts Jalali `attendance_date`, normalizes it to Gregorian for IMS, and returns response date fields as Jalali; `UnrecoverableProvisioningException` surfaces validation errors (422)
- `update(StoreAttendanceData $data, string $courseCode)`: **Route:** `PUT /api/v1/shop/teacher/courses/{courseCode}/attendances/{attendance}` - Updates attendance records using the same Jalali request and response date handling. The IMS has no PUT; `ImsService::updateAttendance()` posts to the IMS attendance upsert endpoint (same URL as `store`).
- `destroy(DeleteAttendanceData $attendanceData, string $courseCode)`: **Route:** `DELETE /api/v1/shop/teacher/courses/{courseCode}/attendances` - Removes attendance records (registered separately — the apiResource excludes `destroy`); response date fields are Jalali
- `storeEarlyLeave(StoreEarlyLeaveData $data, string $courseCode)`: **Route:** `POST /api/v1/shop/teacher/courses/{courseCode}/attendances/early-leave` - Sets the early-leave reason on an existing IMS attendance record via `ImsService::storeEarlyLeave()` (`POST /api/v2/teacher/course/{courseCode}/early-leave`). The IMS stamps `left_early_at` server-side and runs its notification/observability path. A missing/mismatched attendance is 404; the IMS redirect/validation failure is 422. **Request DTO:** `StoreEarlyLeaveData` (`attendance_date` Jalali, `attendance_id`, `left_early_reason`).

##### GradeController (`app/Http/Controllers/Api/Shop/Teacher/GradeController.php`)
- `index(Request $request, string $courseCode)`: **Route:** `GET /api/v1/shop/teacher/courses/{courseCode}/grades` - Lists grades via `ImsService::getGrades()` and replaces the IMS `course` object with the shared `InstructorCourseData` header (`BuildInstructorCourseHeaderAction`, built from the raw IMS course before date conversion). Gregorian response fields named `date`, `*_date`, or `max` are returned as Jalali `YYYY-MM-DD`; the payload is wrapped in the standard `apiResponse` envelope.
- `store(StoreGradeData $data, string $courseCode)`: **Route:** `POST /api/v1/shop/teacher/courses/{courseCode}/grades` - Stores a single grade and returns date fields as Jalali
- `destroy(string $courseCode, string $grade)`: **Route:** `DELETE /api/v1/shop/teacher/courses/{courseCode}/grades/{grade}` - Deletes the IMS grade record by its numeric ID (`grade_id` from `index`) via `ImsService::destroyGrade()` (`DELETE /api/v2/teacher/course/{courseCode}/grade/{gradeId}`). The IMS enforces course ownership, grade-delete permission and the archived-course guard. Returns `204`; a non-numeric grade ID is `404` before the IMS is called. The `apiResource` also registers `show`/`update`, but the controller has no such actions — only `index`, `store`, `storeBulk` and `destroy` are implemented.
- `storeBulk(StoreBulkGradeData $data, string $courseCode)`: **Route:** `POST /api/v1/shop/teacher/courses/{courseCode}/grades/bulk` - Stores multiple grades in one request and returns date fields as Jalali

##### SeminarController (`app/Http/Controllers/Api/Shop/Teacher/SeminarController.php`)
- `__invoke()`: **Route:** `GET /api/v1/shop/teacher/seminars` - **Query Param:** `per_page` - Lists seminars linked to the authenticated teacher (via teacher products with seminar delivery methods) from local data. **Response DTO:** `TeacherSeminarData` paginator.

#### CartController (`app/Http/Controllers/Api/Shop/Sale/CartController.php`)
- `index()`: **Route:** `GET /api/v1/shop/cart` - **Guards:** Supports authenticated users or guests (via `X-Guest-Token`) - **Response DTO:** `CartData`; each item includes effective `current_price`, `original_price`, product/cart/total discount amounts, `line_total`, `prepayment_amount`, `is_prepayment_available`, and discount metadata. `applied_coupon_code` carries the stored code and `applied_coupon_error` explains why that code is not being used on this cart (coupon deactivated, window closed, cap filled, or the cart no longer meets the conditions); the stale code stays on the cart and never blocks checkout.
- `store(AddCartItemData $request)`: **Route:** `POST /api/v1/shop/cart/items` - Adds a delivery option after validating capacity/payment type and Productable-level Purchase Eligibility. Accepts an available reviewed Bundle PDO as one ordinary SKU line (quantity exactly 1; no client-side components/substitution surface); snapshots its `composition_version`. Returns `422` with an `items` validation error for known ownership or Bundle/standalone/Bundle cart overlap. **Response DTO:** `CartData` with the same calculated item pricing fields (and the same `applied_coupon_code`/`applied_coupon_error` pair). Bundle lines price at the reviewed selling price and never receive featured/product-promotion/coupon markdowns.
- `update(UpdateCartItemData $request, CartItem $cartItem)`: **Route:** `PUT /api/v1/shop/cart/items/{cartItem}` - Applies the request's absolute `quantity` and `payment_type` to an existing line after revalidating Productable-level Purchase Eligibility for the cart. The add-time duplicate guard does not apply here, so changing a line's Payment Intent at its current quantity succeeds and returns `200`. An unsupported quantity (above one for every current Productable) returns `422` with a `quantity` error and `shop.cart.errors.multiple_quantity_not_allowed`; `product_delivery_option_uuid` with `shop.cart.errors.product_already_in_cart` remains add-only. A payment type the option does not permit returns `422` with a `payment_type` error. Bundle quantity above one is rejected (single-quantity guard); recomposition changes surface as stale selections rejected at checkout (`bundle_changed`) until the customer removes and re-adds the Bundle. **Response DTO:** `CartData` with the same calculated item pricing fields (and the same `applied_coupon_code`/`applied_coupon_error` pair).
- `destroy(CartItem $cartItem)`: **Route:** `DELETE /api/v1/shop/cart/items/{cartItem}` - Removes an item - **Response:** `204 No Content`. The service deletes the scoped row and computes no cart totals, so no pricing/discount pass runs on this path.
- `applyCoupon(ApplyCouponData $request)`: **Route:** `POST /api/v1/shop/cart/coupon` - Applies a coupon via `PromotionService::findPromotionByCoupon()` + condition checks. Returns `422` with a `coupon_code` error when the customer's per-customer allowance for that promotion is already used up (`messages.checkout.coupon_usage_limit_reached`, or `..._pending_order_blocked` naming the holding pending order). Exhausted automatic promotions are never applied and never error. **Response DTO:** `CartData`, whose `applied_coupon_error` is null when the code was accepted.
- `removeCoupon()`: **Route:** `DELETE /api/v1/shop/cart/coupon` - Clears any applied coupon - **Response DTO:** `CartData` (`applied_coupon_code` and `applied_coupon_error` both null)

#### CheckoutController (`app/Http/Controllers/Api/Shop/Sale/CheckoutController.php`)
- `__invoke(CheckoutData $request, CreateOrderFromCartAction $action)`: **Route:** `POST /api/v1/shop/checkout` (requires `auth:user`, `profile.check`) - Converts the current cart into an order, runs `CreateOrderFromCartAction`, and returns HTTP 201 with `CheckoutResponseData` in `data`: existing `OrderData` and redirect fields plus `requires_redirect`. Success payloads omit extra outcome fields; current payment/order state remains inside the order. Payment-stage failures retain the committed order/cart conversion and include the shared `PaymentResponseData` (see Shared Shop Payment Outcome below). Free orders auto-complete with `NO_PAYMENT`. Bundle selections are represented as `bundle_purchases`, never as parent Order Items or Enrollments; their components expose immutable base price, paid allocation, Bundle discount, Enrollment, and status data. **Request DTO:** CheckoutData includes optional `payment_data` array for gateway-specific parameters.

### Shop Public Endpoints (`/api/v1/shop/*`)
**Authentication:** Unauthenticated public access

#### HomePageContentController (`app/Http/Controllers/Api/Shop/HomePage/HomePageContentController.php`)
- `index(GetHomePageBlocksListAction $action)`: **Route:** `GET /api/v1/shop/home-page-blocks` - **Response DTO:** HomePageBlockListData collection summarising id, location, preset
- `show(HomePageBlock $homePageBlock, GetHomePageBlockAction $action)`: **Route:** `GET /api/v1/shop/home-page-blocks/{home_page_block}` - **Response DTO:** HomePageBlockData for the requested block, including curated and dynamic list payloads

#### SliderController (`app/Http/Controllers/Api/Shop/HomePage/SliderController.php`)
- `__invoke()`: **Route:** `GET /api/v1/shop/sliders` - **Response DTO:** SliderData collection cached through the `CacheStore` gateway under `CacheKey::Slider`

#### PartnerController (`app/Http/Controllers/Api/Shop/HomePage/PartnerController.php`)
- `__invoke(Request $request)`: **Route:** `GET /api/v1/shop/partners` - **Query Params:** `show_in=home|course` - **Response DTO:** PartnerData collection filtered by display location and cached per `PartnerShowInEnum`

#### StudentStoryController (`app/Http/Controllers/Api/Shop/HomePage/StudentStoryController.php`)
- `__invoke(StudentStoryRequestData $request)`: **Route:** `GET /api/v1/shop/student-stories` - **Query Params:** `course_slug`, `category_slug`, `featured_only`, optional `limit`. Filters visible stories by requested course/category (matching both direct course relations and linked products) and falls back to featured stories when a requested slug yields no records. **Response DTO:** `StudentStoryData` collection ordered by `display_order` and cached per parameter hash through `CacheStore::flexible()` under `CacheKey::StudentStory` (`CacheTag::HomePage`).

#### GatewayCallbackController (`app/Http/Controllers/Api/Shop/Payment/GatewayCallbackController.php`)
- `handle(Request $request, Payment $payment, GatewayCallbackData $data, VerifyPaymentAction $action)`: **Route:** `GET|POST /api/v1/shop/payment/gateway/callback/{payment}` - Accepts gateway callbacks via route-bound Payment UUID. Logs payloads, delegates to `VerifyPaymentAction` with Payment model + raw request data. Redirects customers to the shop details page for the payment purpose: `{payments.redirect.shopdomain}/{payments.redirect.order}/{order.increment_id}` for `ORDER`, `{payments.redirect.shopdomain}/{payments.redirect.topup}/{payment.uuid}` for `WALLET_TOPUP`. All handled outcomes redirect to that details page with `status` (`pending|successful|failed|unknown`) and `payment_id` query parameters. Failed/unknown outcomes also carry `error_code`; legacy `payment`/`error` aliases remain for compatibility. `RedirectPaymentResultAction` uses the same outcome mapping as initiation; COMPLETED maps to successful, returned FAILED maps to failed, and transport/unrecognized exceptions map to unknown. Query parameters are one-time notification hints, not proof of payment; clients reload authoritative state and remove the query parameters after display.

### Shared Shop Payment Outcome
- **Messages:** Localized text lives only in the top-level `message`; no payment response includes `data.message`.
- **Success DTOs:** Checkout uses existing `CheckoutResponseData` (`order`, `redirect_url`, `redirect_data`, `redirect_method`) plus `requires_redirect`. Retry/top-up use `PaymentInitiationResponseData` (`payment`, `requires_redirect`, `redirect_url`, `redirect_data`, `redirect_method`). Success responses omit `status`, `order_id`, `payment_id`, `error_code`, and `can_retry`; use the nested order/payment for current state and identity. `payment` is the explicit `PaymentSummaryData` (id, uuid, amount, method/status/purpose as plain enum strings, last_gateway_reference, attempt_count), omitting raw model internals.
- **Error DTO:** `app/Data/Shop/Payment/PaymentResponseData.php`, built by `BuildPaymentResponseAction`, appears inside `apiResponse()`'s `data`: only `status`, `order_id` (public increment ID string or null), `payment_id` (UUID or null), `error_code` (string or null), and `can_retry` (boolean). Errors contain no nested order/payment objects or gateway redirect fields. All processing error responses share this shape.
- **Outcome semantics:** `pending` means payment has not been confirmed; successful gateway initiation is pending even with a redirect URL. `successful` means the Payment is COMPLETED; it does not assert the entire order is fully paid. `failed` means a known rejected attempt. `unknown` means a transport, malformed gateway, or unrecognized failure prevented confirmation. The persisted Payment status enum remains `pending|completed|failed`; the response outcome is separate, so a transport failure may be unknown even when the processor recorded FAILED.
- **HTTP / navigation:** 201 for successful checkout/top-up initiation and 200 for successful retry; only `requires_redirect=true` sends the client to the gateway, respecting method/form fields. Otherwise navigate to order details by `data.order.increment_id` (checkout or the retry request's order ID), or top-up details by `data.payment.uuid`. 422 is pre-processing validation: stay on the current form/page, even if retry validation includes the existing order. After checkout has committed or a Payment exists, known non-gateway rejections (including wallet insufficient balance) return 409, gateway rejections return 502, and connection failures/timeouts return 504; open the saved order/top-up details. Unexpected processing exceptions return 500 with outcome data for recovery; unrelated infrastructure/auth/throttling errors retain their ordinary API responses. Proxy/server errors (including 503) without the payment outcome payload never trigger automatic details navigation: the client stays on the current page with an unknown-result notice, avoids blind resubmission, and may offer history as a customer-selected action.
- **Failure envelope:** `message`, existing `errors` and `metadata`, plus `data` containing the shared DTO. Wallet errors retain `errors.wallet_balance` and balance/shortfall metadata; duplicate error_code/order_id/payment_id keys are omitted from metadata. Validation before order creation uses null order/payment identifiers and `PAYMENT_VALIDATION_FAILED`; retry validation can include only the authenticated customer's existing order. No new order is created by retry. Free-order completion failure may retain the order while returning null payment identifiers because the completion transaction rolled back. Gateway/known payment errors retain their stable exception code; unrecognized errors use `UNKNOWN_ERROR`, returned FAILED callbacks use `PAYMENT_FAILED`. Internal exception text is not exposed for unknown errors.
- **Response examples:** Controllers attach 200/201 and 422/409/502/504/500 fixtures from `resources/responses/shop/payment/`; checkout/top-up initiation examples remain in their existing response files. Infrastructure errors without outcome data are not recoverable payment error fixtures.
- **Retry eligibility:** `can_retry=true` only for a known failed outcome on a PENDING order with positive balance. It is false for successful, pending, or unknown outcomes and for wallet top-ups (no top-up retry endpoint). Unknown outcomes require checking authoritative state before initiating another payment. This flag guides the UI; server-side retry validation remains authoritative.

### Shop Public Product & Search Endpoints (`/api/v1/shop/*`)
**Authentication:** Unauthenticated public access

#### CourseController (`app/Http/Controllers/Api/Shop/Product/CourseController.php`)
- `index(ProductListRequestData $request)`: **Route:** `GET /api/v1/shop/courses` - **Request DTO:** ProductListRequestData (supports `filter[category_slugs][]`, `filter[fulfillment_types][]`, `filter[difficulty_level]`, `filter[availability_status]` (past|upcoming|ongoing), `filter[capacity]`, price range, discount flag, availability windows, search `q`, sort (including `capacity_utilization`), pagination) - **Validation:** Date filter params (`registration_starts_after`, `registration_ends_before`, `available_from`, `available_to`) use `jdate:Y-m-d` and `jdate_after` rules for Jalali date validation. Price filter params accept `filter[max_price]` on its own (no `filter[min_price]` required) and accept equal bounds; a `filter[max_price]` below `filter[min_price]` fails with a 422 on `filter.max_price`. These price-bound rules live in the shared `ProductFilterData`, so they apply to every listing DTO endpoint (courses, seminars, digital assets) and to `GET /api/v1/shop/search` alike - **Delegates to:** `ProductQueryService::getCourseList()` with `ProductPriceService` hydration - **Response DTO:** Paginated `ProductCardData`, plus the envelope `metadata.filters.price` Price Bound (see [Success response metadata](#success-response-metadata))
- `show(Product $product)`: **Route:** `GET /api/v1/shop/course/{product:slug}` - **Delegates to:** `ProductQueryService` detail pipeline and `ProductPriceService` for pricing snapshot - **Response DTO:** `CourseDetailData`; detail responses include canonical `outcomes` as a list of strings (normalize legacy `outcomes_json` only while canonical `outcomes` is null) and retain `outcomes_json` unchanged. The DTO always includes `curriculum` as an array (empty when unset) and nullable rich-text `prerequisites`; curriculum contains ordered chapters and lessons (`title`, optional `duration_minutes`, optional `is_preview`).

#### SeminarController (`app/Http/Controllers/Api/Shop/Product/SeminarController.php`)
- `index(ProductListRequestData $request)`: **Route:** `GET /api/v1/shop/seminars` - **Request DTO:** ProductListRequestData (same filtering/sorting contract as courses) - **Delegates to:** `ProductQueryService::getSeminarList()` with price hydration - **Response DTO:** Paginated `ProductCardData`, plus the envelope `metadata.filters.price` Price Bound of the seminar catalogue (see [Success response metadata](#success-response-metadata))
- `show(Product $product)`: **Route:** `GET /api/v1/shop/seminars/{product:slug}` - Returns `SeminarDetailData` with canonical `outcomes` (a list of strings) and unchanged legacy `outcomes_json`; legacy JSON is normalized only while canonical `outcomes` is null. It also includes `curriculum` as an array, empty when unset; existing `prerequisites` and `target_audience` remain unchanged.

#### DigitalAssetController (`app/Http/Controllers/Api/Shop/Product/DigitalAssetController.php`)
- `index(ProductListRequestData $request)`: **Route:** `GET /api/v1/shop/digital-assets` - **Request DTO:** ProductListRequestData - **Delegates to:** `ProductQueryService::getDigitalAssetList()` with price hydration - **Response DTO:** Paginated `ProductCardData`, plus the envelope `metadata.filters.price` Price Bound of the digital-asset catalogue (see [Success response metadata](#success-response-metadata))
- `show(Product $product)`: **Route:** `GET /api/v1/shop/digital-asset/{product:slug}` - **Delegates to:** `ProductQueryService` detail pipeline + `ProductPriceService` - **Response DTO:** `DigitalAssetDetailData`; includes canonical `outcomes` (an empty list when unset; this type has no legacy outcomes column) and `curriculum` as an array, empty when unset.
- Course, Seminar and Digital Asset detail `delivery_options[]` use one shared builder and expose `short_label`, `sort_order`, `is_recommended`, `remaining_capacity`, derived `unavailable_reason` (`full`, `ended`, `not_started`, or null), and composed `details` (`starts_at`, `venue`, `capacity`, `access_duration_days`, `includes`). `starts_at` prefers the stored option detail `start_date` and falls back to `Product.event_start_at`. Capacity is null when unlimited and otherwise uses the bundle-aware remaining-capacity calculation; a full option is not purchasable. `venue` falls back to the in-person address. Ordering is buyable first (derived `unavailable_reason` is null), then `sort_order`, client-visible `price_data.current_price` ascending, then UUID.

#### BundleController (`app/Http/Controllers/Api/Shop/Product/BundleController.php`)
- `index(PaginationRequestData $request)`: **Route:** `GET /api/v1/shop/bundles` - Accepts only bounded `page` and `per_page` pagination and uses the default catalog ordering. Returns published, visible, reviewed, currently saleable Bundle Products with at least one available composite option as paginated `ProductCardData`.
- `show(Product $product)`: **Route:** `GET /api/v1/shop/bundles/{product:slug}` - Resolves the Product slug and returns only eligible Bundle Products. `BundleDetailData` exposes every available composite option, component Productable/Product/PDO identity, sanitized fulfillment presentation, allocations, availability, and server-calculated Bundle pricing. Bundles are intentionally absent from global search and category result contracts.

#### GoodForStartCoursesController (`app/Http/Controllers/Api/Shop/Product/GoodForStartCoursesController.php`)
- `__invoke(Category $category, ProductPriceService $priceService)`: **Route:** `GET /api/v1/shop/good-for-start/category/{category:slug}/courses` - **Query Param:** `limit` (default 10) - **Delegates to:** Cached `ProductQueryService::goodForStart()` lookup through the `CacheStore` gateway under `CacheKey::GoodForStart` (`CacheTag::Catalog`) - **Response DTO:** `ProductCardData` collection

#### ProductDeliveryOptionController (`app/Http/Controllers/Api/Shop/Product/ProductDeliveryOptionController.php`)
- `__invoke(ProductDeliveryOption $productDeliveryOption, ProductPriceService $priceService)`: **Route:** `GET /api/v1/shop/product-delivery-option/{productDeliveryOption:uuid}` - Loads the delivery option with its product/productable/media and returns its card DTO for direct SKU display (used by checkout confirmation and shared delivery-option links), including `price_data`, `prepayment_amount`, and `is_prepayment_available`. **Response DTO:** `ProductDeliveryOptionCardData` in the standard API envelope.

#### SearchController (`app/Http/Controllers/Api/Shop/SearchController.php`)
- `__invoke(SearchData $request, GlobalSearchService $service, ProductPriceService $priceService, BuildSearchMetadataAction $buildMetadata)`: **Route:** `GET /api/v1/shop/search` - **Request DTO:** SearchData (query, per_page, result_types, productable_type, filter.*) - **Delegates to:** `GlobalSearchService::search()` with Typesense/PGroonga fallback; maps products to `ProductCardData` and blog posts to `BlogPostCardData` (each tagged with `type`). A request carrying any product filter (`filter.*`) never returns blog posts, so `result_types[]=blog_post` combined with a product filter returns a successful page with `total: 0`; without a product filter it still returns published articles. `BuildSearchMetadataAction::handle()` supplies the envelope metadata: `metadata.filters.price` (the Price Bound of the searched productable type, or of every shopped type when the request names none) when the request can return products, and an empty `metadata` array when it cannot — when `result_types` excludes `product`, or when `productable_type` is not a shopped type (a bundle).

#### SuggestSearchController (`app/Http/Controllers/Api/Shop/SuggestSearchController.php`)
- `__invoke(SearchSuggestRequestData $request, GlobalSearchService $service)`: **Route:** `GET /api/v1/shop/search/suggest` - **Request DTO:** SearchSuggestRequestData (`q`, optional `limit`) - **Delegates to:** `GlobalSearchService::suggest()` caching through the `CacheStore` gateway under `CacheKey::SearchSuggest` with Typesense autocomplete - **Response:** Array of product suggestions with `name`, `slug`, and translated `product_type` (`value` and `label`)

#### BlogPostController (`app/Http/Controllers/Api/Shop/Blog/BlogPostController.php`)
- `index(BlogPostListRequestData $request)`: **Route:** `GET /api/v1/shop/blog/posts` - **Request DTO:** BlogPostListRequestData (supports `is_featured`, `category_slug`, `sortBy=published_at|created_at|popularity`, `sortOrder`, pagination controls) - **Response DTO:** Paginated `BlogPostCardData` containing author summary, rating aggregates, Jalali `published_at`, thumbnail URL (scoped to tag `cover` via `getAllMedia(urlOnly: true, onlyTags: ['cover'])`), featured flag, and attached categories. Only posts with `status=PUBLISHED` and `published_at <= now()` surface and the endpoint supports category slug filtering through `whereHas`. `sortBy=popularity` orders by `average_rating DESC` with nulls last.
- **Validation:** `category_slug` filter does not validate existence against `blog_categories` table — supports soft-deleted or temporary category references.
- `show(string $slug)`: **Route:** `GET /api/v1/shop/blog/post/{slug}` - **Response DTO:** `BlogPostDetailData` enriched with author data, media collections (cover/gallery/video tags via `getAllMedia()`), category cards, SEO metadata, review aggregates, and **related products** (up to 4 published products linked via `main_productable`). Returns 404 if the slug belongs to unpublished, scheduled, or missing posts.

#### BlogCategoryController (`app/Http/Controllers/Api/Shop/Blog/BlogCategoryController.php`)
- `index()`: **Route:** `GET /api/v1/shop/blog/categories` - **Response DTO:** `BlogCategoryCardData` collection ordered by name with `posts_count` reflecting currently published posts.
- `show(string $slug)`: **Route:** `GET /api/v1/shop/blog/category/{slug}` - **Response DTO:** `BlogCategoryDetailData` (extends card payload with SEO metadata) and 404s when slug is unknown.
- `posts(string $slug, BlogPostListRequestData $request)`: **Route:** `GET /api/v1/shop/blog/category/{slug}/posts` - **Request DTO:** BlogPostListRequestData (same sorting/filtering contract as the global blog post list plus optional featured-only filter) - **Response DTO:** Paginated `BlogPostCardData` for the requested category; respects `is_featured`, `sortBy`, `sortOrder`, and pagination inputs while excluding unpublished/future posts.

### Shop Public Category Endpoints (`/api/v1/shop/categories/*`)
**Authentication:** Unauthenticated public access

#### CategoryController (`app/Http/Controllers/Api/Shop/Product/CategoryController.php`)
- `index()`: **Route:** `GET /api/v1/shop/categories` - **Response DTO:** `CategoryCardData` collection with aggregated product counts computed via `ProductQueryService`. Each category includes `$children` array (recursive `CategoryCardData` for subcategories).
- `show(PaginationRequestData $request, Category $category, CategoryQueryService $service)`: **Route:** `GET /api/v1/shop/category/{category:slug}` - **Request DTO:** PaginationRequestData (`per_page`) - **Delegates to:** `CategoryQueryService::getProductsForCategory()` for each productable type - **Response DTO:** `CategoryDetailData` containing embedded course/seminar/digital asset collections

#### CategoryCourseController (`app/Http/Controllers/Api/Shop/Product/CategoryCourseController.php`)
- `__invoke(PaginationRequestData $request, Category $category, CategoryQueryService $service)`: **Route:** `GET /api/v1/shop/category/{category:slug}/courses` - **Delegates to:** `CategoryQueryService::getProductsForCategory()` with pagination flag - **Response DTO:** Paginated `ProductCardData`, plus the envelope `metadata.filters.price` Price Bound of that category's course catalogue (see [Success response metadata](#success-response-metadata))

#### CategorySeminarController (`app/Http/Controllers/Api/Shop/Product/CategorySeminarController.php`)
- `__invoke(PaginationRequestData $request, Category $category, CategoryQueryService $service)`: **Route:** `GET /api/v1/shop/category/{category:slug}/seminars` - **Delegates to:** `CategoryQueryService::getProductsForCategory()` - **Response DTO:** Paginated `ProductCardData`, plus the envelope `metadata.filters.price` Price Bound of that category's seminar catalogue (see [Success response metadata](#success-response-metadata))

#### CategoryDigitalAssetController (`app/Http/Controllers/Api/Shop/Product/CategoryDigitalAssetController.php`)
- `__invoke(PaginationRequestData $request, Category $category, CategoryQueryService $service)`: **Route:** `GET /api/v1/shop/category/{category:slug}/digital-assets` - **Delegates to:** `CategoryQueryService::getProductsForCategory()` - **Response DTO:** Paginated `ProductCardData`, plus the envelope `metadata.filters.price` Price Bound of that category's digital-asset catalogue (see [Success response metadata](#success-response-metadata))

### ProductCardData Enhancements

- Teachers on product cards use `TeacherListData`; `avatar_url` is nullable when a teacher has no avatar.
- **New fields:** `registration_status` (ProductRegistrationStatusEnum — derived from registration dates across all delivery options), `delivery_type` (ProductDeliveryStatusEnum — aggregated from fulfillment types as online, in-person, digital, or combined), `teachers` (array of TeacherBasicData — unique teachers across all delivery options)
- **Presentation fields:** `duration`, `duration_seconds`, `page_count`, `difficulty_level`, `version`, `file_type`, `file_size`, and `size_bytes` are nullable and filled only for matching loaded productable types. `difficulty_level` uses the translated enum `{value,label}` shape. Course `duration` is stored in minutes; DigitalAsset file metadata comes from its first `main` media item. `file_type` is the uppercase extension and `file_size` is the formatted byte count. Listing hydration batch-loads only `main` media through a tag-filtered `withMediaAndVariants` constraint on the `productable` morph relation, preserving the relation cache used by `ProductCardData`.
- Product cards add nullable Jalali `event_start_datetime` / `event_end_datetime` fields formatted as `Y-m-d H:i:s` from the Product event timestamps. Existing date-only `event_start_at` and `event_ended_at` fields are preserved.
- **All shop product listings** include these derived fields via `ProductQueryService` when building `ProductCardData`

### Shop detail presentation fields
- `CourseDetailData`, `SeminarDetailData`, and `DigitalAssetDetailData` expose a nullable `excerpt` sourced from the Product `short_description`, giving the storefront hero a summary distinct from the long `description`.
- All three detail DTOs expose `teachers` as an array (empty when none). Entries are unique across published delivery options and carry identity, full name, nullable title, bio, avatar, existing `rate` plus `rating` alias, and `delivery_options` references (`uuid`, `name`) in the canonical product delivery-option order. Teacher order follows pivot `sort_order`, then teacher identity; assignments remain on delivery options.
- Teacher admin create/update DTOs accept nullable `title` up to 100 characters; list and show DTOs return it. Existing `default_teacher_info` remains unchanged.
- `DigitalAssetDetailData` adds `thumbnail_url`, model review aggregates (`reviews_count`, `average_rating`), and nullable `file_type`, `file_size`, and `size_bytes` from the first `main` media item. Existing `media` is preserved, including its `main` URLs; `preview_media` contains only cover, gallery, video, and certificate URLs and excludes downloadable `main` links.
- `SeminarDetailData` preserves its existing `teachers` key and adds the normalized shared teacher fields, plus nullable Jalali `event_start_datetime` / `event_end_datetime` values formatted as `Y-m-d H:i:s`. Existing date-only `event_start_at` and `event_ended_at` keys are unchanged.
- Bundle component entries in `BundleComponentData` add nullable `thumbnail_url` from the referenced productable.

### ProductDetail Endpoint — `show()` sync trigger
- **CourseController::show()** (`GET /api/v1/shop/student/courses/{enrollment:uuid}`): Triggers `SyncMoodleProgressJob` after rendering response to sync Moodle course progress (throttled at 5-min per enrollment). The sync result is stored in `provisioning_data` for subsequent reads. Seminar enrollments served by `SeminarController::show()` do not trigger this sync.

#### TeacherController (`app/Http/Controllers/Api/Shop/TeacherController.php`)
- `show(Teacher $teacher)`: **Route:** `GET /api/v1/shop/teachers/{teacher:uuid}` - **URL Param:** `uuid` - **Response DTO:** `TeacherDetailData` with full instructor profile

#### ProductTeacherController (`app/Http/Controllers/Api/Shop/ProductTeacherController.php`)
- `__invoke(Product $product)`: **Route:** `GET /api/v1/shop/product/{product:slug}/teachers` - **URL Param:** `product:slug` - **Response DTO:** `TeacherDetailData` collection of unique teachers across all delivery options for the product

#### RelatedProductController (`app/Http/Controllers/Api/Shop/Product/RelatedProductController.php`)
- `__invoke(Product $product, RelationTypeEnum $relation_type)`: **Route:** `GET /api/v1/shop/product/{product:slug}/related/{relation_type}` - **URL Params:** `product:slug`, `relation_type` (`related|cross_sell|upsell`) - **Response DTO:** Array of `ProductCardData` items resolved via `ProductQueryService::availableProducts()->forListing()` plus `ProductPriceService` hydration. Returns an empty array when no relations match and automatically excludes unpublished/unavailable related products.

#### HeaderController (`app/Http/Controllers/Api/Shop/Settings/HeaderController.php`)
- `__invoke(SettingsService $service)`: **Route:** `GET /api/v1/shop/header` - **Response DTO:** HeaderData derived from SettingsService payload

#### SiteIdentityController (`app/Http/Controllers/Api/Shop/Settings/SiteIdentityController.php`)
- `__invoke(SettingsService $service)`: **Routes:** `GET /api/v1/shop/site-identity` and the unauthenticated `GET /api/v1/admin/site-identity` (the admin panel's shell needs the title/favicon before login; registered in `routes/Api/V1/api.php`, outside the staff group) - **Response DTO:** shop `SiteIdentityData` `{site_title, favicon_url, home_h1, home_description, home_meta_title, home_meta_description}` — homepage content is plain text, and the media object is never exposed publicly.

#### FooterController (`app/Http/Controllers/Api/Shop/Settings/FooterController.php`)
- `__invoke(SettingsService $service)`: **Route:** `GET /api/v1/shop/footer` - **Response DTO:** FooterData including addresses, social media entries, certifications (`CertificationData` `{name, image_url, html}`; the storefront renders `image_url`). Categories are resolved from stored IDs to `{name, slug}` pairs via `Category` model query. Badge `image_url` is computed by `UpdateFooterSettingAction` from the media id on save (same pattern as `logo_url`); the stored `image` id is never exposed publicly, and `Setting::witImages()` cannot resolve it because its walker skips numeric (list) keys. Footer payload excludes `support_link` and `main_links`; `navigation_links` excluded from header payload.

#### AboutUsController (`app/Http/Controllers/Api/Shop/CMS/AboutUsController.php`)
- `__invoke(SettingsService $service)`: **Route:** `GET /api/v1/shop/aboutus` - **Response DTO:** AboutUsData transformed from SettingsService

#### ContactPageController (`app/Http/Controllers/Api/Shop/CMS/ContactPageController.php`)
- `__invoke(SettingsService $service)`: **Route:** `GET /api/v1/shop/contact-page` - **Response DTO:** ContactPageData with `title`, `subtitle`, support and address details. Missing title and subtitle in older settings use the admin contact-info defaults described above.

#### FAQ page
- `GET /api/v1/shop/faq` is public and returns `data.categories`, the ordered categories and FAQ entries configured through admin FAQ settings; answers contain sanitized HTML. Missing settings return the initial FAQ entries grouped by category.

#### CollaborationPageController (`app/Http/Controllers/Api/Shop/CMS/CollaborationPageController.php`)
- `__invoke(SettingsService $service)`: **Route:** `GET /api/v1/shop/collaboration` - **Response DTO:** CollaborationPageData providing collaboration content sections

#### OrganizationPageController (`app/Http/Controllers/Api/Shop/OrganizationPageController.php`)
- `__invoke(OrganizationPageRequestData $request)`: **Route:** `GET /api/v1/shop/organization` - **Request DTO:** OrganizationPageRequestData (`limit`, default 6, maximum 20) - **Response DTO:** OrganizationPageData with the always-available page content, IMS URL, denormalized public media URLs, FAQ JSON, linked department name, and recent published Course records associated with the linked Vendor's Course Products. The query is rooted in Course records and ordered by Course `created_at`/`id` descending. Eligible Product shells follow the default CourseController listing gates, including event-not-ended and current content availability, and are loaded separately as optional price and commercial delivery overlays; a Course remains in the flat `ProductCardData` collection when no eligible Product resolves, with Course identity/presentation fields still populated and commercial fields absent. No nested course/product info objects are exposed. Availability windows and other Product eligibility filters do not exclude these recent Course cards; the card may present an unavailable state. The projection is cached per limit and invalidated when the page or linked Vendor is updated. An unlinked page returns an empty recent-course list; the endpoint does not load the media relation or expose the internal numeric Vendor ID.

#### OrganizationTrainingRequestController (`app/Http/Controllers/Api/Shop/OrganizationTrainingRequestController.php`)
- `__invoke(OrganizationTrainingRequestCreateData $data, CreateOrganizationTrainingRequestAction $action)`: **Route:** `POST /api/v1/shop/organization/training-requests` - Public, rate-limited multipart/JSON intake. Required fields are first name, last name, phone, position, and organization name. At least one normalized manual course name or one server-validated PDF attachment is required. The attachment is optional, private, limited to 2 MB, and never returned as a public URL. **Response DTO:** OrganizationTrainingRequestSubmittedData with the stable tracking-code `reference` (`TRN-XXXX-XXXX`); the request starts pending and unassigned, and carries no Vendor attribution. Successful storage creates database notifications for staff with `organization_training_requests.view_any`, using the `title`, `message`, `resource_type`, and `resource_id` payload with `organization_training_request` as the resource type. Intake does not read the Organization page, so it succeeds even when that singleton is missing.

### Moodle SSO Endpoints
- Course SSO retains the existing student and teacher route paths and derives the destination from the authorized Shop enrollment or delivery option. Quiz SSO uses the Moodle course-module ID (`cid`) and checks current Moodle access. All four routes return `MoodleSsoUrlData`; its `url` contains the encoded `wantsurl` login parameter for the server-selected course or quiz destination.

## CORS Configuration (`config/cors.php`)
- **Paths:** `api/*` + `sanctum/csrf-cookie`
- **Credentials:** `CORS_SUPPORTS_CREDENTIALS` (default `true`; the admin panel authenticates with cookies)
- **Allowed origins:** `CORS_ALLOWED_ORIGINS`, comma-separated. `*` wildcards are converted to patterns, and `https://*.jedu.ir` does not match `https://jedu.ir`. Unset falls back to the default hosted origins: `http://localhost:3000`, `https://*.jedu.ir`, `https://jedu.ir` and the `dev-`/`test-` `.encel.ir` hosts. An explicitly empty value denies every cross-origin browser request.
- **Patterns:** `CORS_ALLOWED_ORIGINS_PATTERNS` (default empty)
- **Max age:** `CORS_MAX_AGE` (default `0`)
- **Allows all:** headers, methods (`*`)
- **Usage:** browser-side credential support for the admin panel and storefront. `deploy/production` derives the list from the three public hostnames. CORS is browser policy, not authorization.
- **Related:** trusted proxies are configured through `config/trustedproxy.php` (`TRUSTED_PROXIES`); `Illuminate\Http\Middleware\TrustProxies` reads it per request when `bootstrap/app.php` sets no value, and `*` means the immediate peer only. It affects `$request->ip()` and scheme-aware URL generation, not CORS.

### Shop Form Submission Endpoints (`/api/v1/shop/*`)
**Rate Limiting:** `throttle:10,1` (10 requests per minute)

#### ContactUsRequestController (`app/Http/Controllers/Api/Shop/Forms/ContactUsRequestController.php`)
- `__invoke(ContactUsRequestData $data, StoreContactUsRequestAction $action)`: **Route:** `POST /api/v1/shop/contact-us` - **Request DTO:** ContactUsRequestData - **Response:** Success message on acceptance

#### CollaborationRequestController (`app/Http/Controllers/Api/Shop/Forms/CollaborationRequestController.php`)
- `__invoke(CreateCollaborationRequestData $data, CreateCollaborationRequestAction $action)`: **Route:** `POST /api/v1/shop/collaboration` - **Request DTO:** CreateCollaborationRequestData - **Response:** `201 Created` acknowledgement on submission (subject to throttle)

#### AdviceRequestController (`app/Http/Controllers/Api/Shop/AdviceRequestController.php`)
- `__invoke(AdviceRequestCreateData $data, StoreAdviceRequestAction $action)`: **Route:** `POST /api/v1/shop/advice-requests` - **Request DTO:** AdviceRequestCreateData (phone number required) - **Delegates to:** `StoreAdviceRequestAction` - **Response:** `201 Created` with success message (subject to throttle)

### Admin Auth Endpoints (`/api/v1/admin/auth/*`)

#### StaffInitiateAuthController (`app/Http/Controllers/Api/Admin/Auth/StaffInitiateAuthController.php`)
- `__invoke(StaffAuthInitiateData $request)`: **Route:** `POST /api/v1/admin/auth/initiate` - **Request DTO:** StaffAuthInitiateData - **Response DTO:** AuthResponseData

#### StaffPasswordLoginController (`app/Http/Controllers/Api/Admin/Auth/StaffPasswordLoginController.php`)
- `__invoke(StaffPasswordLoginData $request)`: **Route:** `POST /api/v1/admin/auth/login/password` - **Request DTO:** StaffPasswordLoginData - **Delegates to:** PasswordLoginAction + GetStaffAccessAction - **Response DTO:** StaffAuthTokenData. `data.user` carries the identity plus `is_admin`, `roles`, and the effective `permissions` list used by the admin panel's access checks; `data.permissions` remains the complete staff-guard permission list.

#### StaffOtpAuthenticationController (`app/Http/Controllers/Api/Admin/Auth/StaffOtpAuthenticationController.php`)
- `__invoke(StaffOtpVerifyData $request)`: **Route:** `POST /api/v1/admin/auth/otp/verify` - **Request DTO:** StaffOtpVerifyData - **Delegates to:** VerifyOtpAction + AuthenticateUserAction + GetStaffAccessAction - **Response DTO:** StaffAuthTokenData. Returns the same `data.user` access payload (`is_admin`, `roles`, effective `permissions`) and top-level permission list as the password path.

#### StaffResendOtpController (`app/Http/Controllers/Api/Admin/Auth/StaffResendOtpController.php`)
- `__invoke(StaffResendOtpData $request)`: **Route:** `POST /api/v1/admin/auth/otp/resend` - **Request DTO:** StaffResendOtpData - **Response DTO:** StaffOtpResendData

#### StaffForgotPasswordController (`app/Http/Controllers/Api/Admin/Auth/StaffForgotPasswordController.php`)
- `__invoke(StaffForgotPasswordData $request)`: **Route:** `POST /api/v1/admin/auth/password/reset` - **Request DTO:** StaffForgotPasswordData - **Response DTO:** StaffPasswordResetResponseData

#### StaffResetPasswordController (`app/Http/Controllers/Api/Admin/Auth/StaffResetPasswordController.php`)
- `__invoke(StaffResetPasswordData $request)`: **Route:** `POST /api/v1/admin/auth/password/reset/otp` - **Request DTO:** StaffResetPasswordData - **Response DTO:** StaffPasswordResetCompleteData

#### StaffLogoutController (`app/Http/Controllers/Api/Admin/Auth/StaffLogoutController.php`)
- `__invoke()`: **Route:** `POST /api/v1/admin/auth/logout` - **Middleware:** `auth:staff` - **Delegates to:** Staff token revocation - **Response DTO:** StaffLogoutResponseData

### Staff Profile Endpoints (`/api/v1/admin/*`)

#### StaffProfileController (`app/Http/Controllers/Api/Admin/Profile/StaffProfileController.php`)
- `show()`: **Route:** `GET /api/v1/admin/profile` (singleton) - Returns the authenticated staff member's own profile. **Delegates to:** GetStaffAccessAction - **Response DTO:** StaffProfileData. The response includes `is_admin`, `roles`, and the effective `permissions` list so the admin panel can rebuild access checks from a stored or refreshed session.
- `update(UpdateStaffProfileData $data)`: **Route:** `PUT /api/v1/admin/profile` (singleton) - **Request DTO:** UpdateStaffProfileData (name, email, avatar) - **Delegates to:** UpdateStaffProfileAction - Returns the same access fields as `show()`.

#### StaffChangePasswordController (`app/Http/Controllers/Api/Admin/Profile/StaffChangePasswordController.php`)
- `__invoke(ChangePasswordRequest $request)`: **Route:** `PUT /api/v1/admin/change-password` - **Request DTO:** ChangePasswordRequest (current_password, new_password) - **Delegates to:** ChangePasswordAction - Validates current password when the account has one set; mismatches surface `validation.password.current_password_does_not_match`

## Route Organization Pattern
- **Base Routes:** `/api/v1/api.php` includes all interface route files
- **Admin Routes:** `/api/v1/admin.php` - Complete platform management with `auth:staff` + `admin.audit`. All routes standardized to plural form. Individual route files: `admin/admin.php` (core CRUD + staff profile/wallet singleton), `admin/sale.php` (orders, payments, refunds, enrollments, Digipay admin), `admin/blog.php`, `admin/catalog.php`, `admin/file.php` (media upload/view/download), `admin/setting.php`, `admin/wallet.php` (wallet campaigns, audit, compliance), `admin/select_option.php`.
- **Customer Routes:** `/api/v1/customer.php` - Protected customer operations with `auth:user`. Student dashboard grouped under `/api/v1/shop/student/*`, teacher dashboard under `/api/v1/shop/teacher/*`.
- **Public Routes:** `/api/v1/shop/shop.php` - CMS-driven public endpoints (home page blocks, sliders, partners, header/footer, about/contact/collaboration pages, product listings, search)
- **Rate-Limited Shop Routes:** `/api/v1/shop/rate-limited.php` - Public form submissions (contact us, collaboration) protected by `throttle:10,1`
- **Auth Routes:** `/api/v1/auth.php` - Dual authentication system for both interfaces
- **Select Options:** `/api/v1/admin/select_option.php` - Dropdown/select data endpoints for admin interface
### Bundle review
- `POST /api/v1/admin/products/{product}/delivery-options/{delivery_option}/review` — explicit staff review/revalidation for a Bundle PDO (rejects non-Bundle PDOs with `bundle_review_only_for_bundles`); clears review state only after all components and allocations are valid and eligible, then restores the Bundle PDO to `PUBLISHED`. Response: `ProductDeliveryOptionShowData`.
- Bundle PDO responses expose `composition_version`, `bundle_review_required_at`, and `bundle_review_reasons`.
- Admin Product listing/show responses expose `review_required_count` and `review_required`, allowing the Product/PDO workflow to show a review badge without opening every PDO.
