# Routing — Guard by File
Glob: `routes/Api/**`

- `routes/Api/V1/admin/admin.php` → `auth:staff`
- `routes/Api/V1/customer.php` → `auth:user`
- `routes/Api/V1/shop/shop.php` → no guard

Guards applied automatically per file. Never add `middleware('auth:...')` manually. Never mix guard types across files.

New admin endpoint → `admin.php`. New customer endpoint → `customer.php`. New public endpoint → `shop.php`.

## Public shop routes and the request ceiling
Every route under `shop.php` inherits `throttle:shop-api` from the group in `bootstrap/app.php`
(limits in `config('services.shop_api')`). A new machine caller under the shop prefix (webhook,
gateway callback) must be added to the callback branch of the `shop-api` limiter in
`AppServiceProvider`; otherwise it is counted against the 120/min browsing ceiling and loses
un-replayable deliveries to 429.
