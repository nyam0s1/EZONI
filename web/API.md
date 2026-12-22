# EZONI Farm JSON API v1

Versioned, stateless JSON API for the native Android client. It uses the same
Neon PostgreSQL database and the same business rules as the web application.

- **Base path:** `/api/v1`
- **Production origin:** `https://ezoni-farm.vercel.app`
- **Authentication:** opaque bearer token in `Authorization: Bearer <token>`
- **Stateless:** no cookies, no PHP sessions, no CSRF tokens and no permissive
  CORS headers. Only the SHA-256 hash of each token is stored in `api_tokens`.
- **Content type:** request bodies may be JSON (`application/json`, preferred)
  or form-encoded. Every response is JSON except `204 No Content`.
- **Size limit:** request bodies must be smaller than 1 MB (`413`).

## Response envelope

Success:

```json
{ "ok": true, "data": { } }
```

Error:

```json
{
  "ok": false,
  "error": {
    "code": "validation_failed",
    "message": "Quantity is required.",
    "fields": { "quantity": "Quantity is required." }
  }
}
```

`fields` is only present for field-specific validation or conflict errors.
HTTP status codes used: `200`, `201`, `204`, `400`, `401`, `403`, `404`, `405`,
`409`, `413`, `422`, `500`, `503`.

## Data conventions

- Timestamps are ISO-8601 strings with the farm's `+03:00` offset, for example
  `2026-12-21T13:14:48+03:00`. Database timestamps are stored in
  `Africa/Nairobi` local time.
- Dates (DOB, report filters) are `YYYY-MM-DD`.
- Identifiers are JSON integers.
- Quantities, prices, costs and totals are JSON numbers (never formatted
  strings). Money is in KES.
- `unit_price` is the per-unit selling price for produce; animal sales use
  `total_revenue` only (`unit_price` is `0`).
- Species is stored as a text snapshot on animals, so deleting a species does
  not delete animals or their recorded species.
- Deleting a stock item, produce type, animal or user keeps the financial and
  activity ledgers intact.

## Pagination and filters

List endpoints accept `limit` (clamped to a maximum) and `offset` and return:

```json
{ "items": [], "total": 0, "limit": 100, "offset": 0 }
```

`limit` must be numeric; `offset` must be numeric and non-negative. Filters are
documented per endpoint. Text searches (`q`) are case-insensitive.

## Idempotent retries

Every mutation (`POST`, `PATCH`, `PUT`, `DELETE`) accepts an optional
`Idempotency-Key` header. The native client sends one unique key per queued
offline action.

- Keys must be 8–100 URL-safe characters (`A-Z a-z 0-9 . _ : -`).
- A retry with the same key and the same request body returns the original
  response instead of applying the change again.
- Reusing a key with a different body returns `409 idempotency_conflict`.
- A request still in flight returns `409 idempotency_in_progress`; retry later.
- Keys are scoped to the signed-in user and are cleaned up after 7 days.

This makes the offline outbox safe to retry after a timeout or lost connection,
where the client cannot tell whether the write reached the server.

## Authentication

| Method | Path | Auth | Description |
| --- | --- | --- | --- |
| `POST` | `/auth/login` | none | Sign in and issue one token for this device. |
| `GET` | `/auth/me` | bearer | Current signed-in account. |
| `POST` | `/auth/logout` | bearer | Revoke the current device token. |
| `POST` | `/auth/password` | bearer | Change password; revokes the account's other device tokens. |

### `POST /auth/login`

```json
{
  "username": "farmer",
  "password": "secret",
  "device_name": "Pixel 8"
}
```

`username` accepts either the username or the email address. `device_name` is
optional and defaults to the User-Agent (max 100 characters). On success
`200`:

```json
{
  "token": "ez1_<64 hex characters>",
  "token_type": "Bearer",
  "expires_at": "2027-03-21T13:14:48+03:00",
  "user": { "id": 2, "username": "farmer", "email": "farmer@example.com", "role": "user", "status": "active", "created_at": "..." }
}
```

Tokens live for 90 days. Store the raw token only on the device (for example
in EncryptedSharedPreferences / DataStore) and send it on every request. It is
never returned again by any other endpoint.

Login errors:

- `401 invalid_credentials` – wrong username/email or password.
- `403 account_pending` – registration is awaiting admin approval.
- `403 account_suspended` – suspended by an administrator (the attempt is
  recorded in the account history).
- `403 account_inactive` – any other non-active status.

### `POST /auth/password`

```json
{ "current_password": "old", "new_password": "new-secret" }
```

Returns `204`. Passwords must be 8 to 72 characters. The token used for the
request stays valid; other tokens for the account are revoked.

## Dashboard

| Method | Path | Description |
| --- | --- | --- |
| `GET` | `/overview` | Dashboard metrics and recent activity. |
| `GET` | `/alerts` | Items at or below their warning levels. |

`GET /overview` returns `date`, `metrics` and `recent_activity`:

```json
{
  "date": "2026-12-21",
  "metrics": {
    "revenue_today": 270080.0,
    "production_today": 12.0,
    "active_animals": 0,
    "total_users": 4,
    "pending_users": 1,
    "alerts": { "total": 5, "stock": 0, "produce": 0, "livestock": 5 }
  },
  "recent_activity": [
    { "id": 5, "product_name": "Kale", "action_type": "Sold", "quantity": 5.0, "unit": "bunch",
      "unit_price": 0.0, "total_revenue": 0.0, "customer_name": "Walk-in", "performed_by": "farmer",
      "log_date": "2026-12-21T13:20:00+03:00", "produce_id": 1 }
  ]
}
```

`recent_activity` contains the latest 8 ledger rows (sales, harvests and
livestock sales). `produce_id` is `null` for livestock and deleted produce.

`GET /alerts` groups low-stock records:

```json
{
  "stock":   [{ "id": 1, "name": "Mineral Salt", "category": "Meds", "quantity": 2.0, "unit": "kg", "min_threshold": 5.0, "type": "stock" }],
  "produce": [{ "id": 1, "name": "Kale", "category": "Crops", "quantity": 3.0, "unit": "bunch", "min_threshold": 5.0, "type": "produce" }],
  "livestock": [{ "id": null, "name": "Cattle", "category": "Livestock", "quantity": 0.0, "unit": "Heads", "min_threshold": 5.0, "type": "livestock" }],
  "total": 3
}
```

An item is "low" when `quantity <= min_threshold`. Livestock alerts count only
`status = 'Active'` animals grouped by species and compare that count with
`species_limits.min_threshold`.

## Livestock (`/animals`)

| Method | Path | Permission | Description |
| --- | --- | --- | --- |
| `GET` | `/animals` | any signed-in | List with optional `status`, `species`, `q`, `limit`, `offset`. |
| `POST` | `/animals` | any signed-in | Register an animal or batch. |
| `GET` | `/animals/{id}` | any signed-in | Show one animal. |
| `PATCH` / `PUT` | `/animals/{id}` | admin | Update editable details. |
| `DELETE` | `/animals/{id}` | any signed-in | Delete animal; children keep records with `mother_id = null`. |
| `POST` | `/animals/{id}/status` | any signed-in | Set `status` to `Active`, `Sick` or `Deceased`. |
| `POST` | `/animals/{id}/sale` | any signed-in | Sell one or more heads. |
| `GET` | `/animals/{id}/history` | any signed-in | Livestock history for the animal's tag. |

### Animal shape

```json
{
  "id": 1, "tag_id": "COW-001", "name": "Bessie", "species": "Cattle", "gender": "Female",
  "breed": "Friesian", "buying_price": 50000.0, "dob": "2024-01-15", "mother_id": null,
  "mother_name": null, "quantity": 3, "status": "Active", "created_at": "2026-12-21T13:15:00+03:00"
}
```

### Create (`POST /animals`)

Required: `tag_id` (max 100, unique, case-insensitive), `name` (max 100),
`species` (max 100).
Optional: `gender` (`Female` default, `Male`, `Mixed`), `breed` (max 255),
`buying_price` (default `0`, min `0`), `dob` (`YYYY-MM-DD`, nullable),
`mother_id` (must be an existing animal, nullable), `quantity` (whole number
`>= 1`, default `1`).

Returns `201 { "animal": {...} }`. Duplicate tag returns
`409 tag_in_use`. Missing mother returns `422` on `mother_id`.

### Update (`PATCH /animals/{id}`)

Admin only (`403 forbidden` otherwise). Send only the fields to change:
`tag_id`, `name`, `species`, `breed`, `buying_price`, `dob`, `mother_id`,
`quantity` (whole number `>= 0`). `gender` is not editable here. `mother_id`
set to the animal's own id is cleared to `null`; an unknown mother is `422`.
Returns `200 { "animal": {...} }`.

### Status (`POST /animals/{id}/status`)

```json
{ "status": "Sick" }
```

Allowed values: `Active`, `Sick`, `Deceased`. Returns `200 { "animal": {...} }`.
A status change is recorded in `animal_logs` as `Status Change`.

### Sale (`POST /animals/{id}/sale`)

```json
{ "quantity": 2, "sale_price": 120000, "customer_name": "Ali" }
```

- `quantity`: whole number `>= 1`.
- `sale_price`: total sale price (KES), `>= 0`.
- `customer_name`: optional, max 255; defaults to `Walk-in`.

Atomically decrements `animals.quantity`, sets `status = 'Sold'` when the
remaining quantity reaches `0`, inserts a `sales_logs` row
(`product_name = "<tag> (Livestock)"`, `unit = "Heads"`, `action_type = "Sold"`,
`unit_price = 0`, `total_revenue = sale_price`) and an `animal_logs` row
(`Sold`). Selling more than available returns `409 insufficient_quantity` and
changes nothing. Returns `201 { "animal": {...}, "sale": {...} }`.

`GET /animals/{id}/history` returns `{ "animal": {...}, "items": [ ... ] }`
newest first, each item:

```json
{ "id": 4, "animal_tag": "COW-001", "action_type": "Sold", "details": "Sold 3 for KES 150000",
  "performed_by": "farmer", "log_date": "2026-12-21T13:18:00+03:00" }
```

## Inventory (`/stock`)

| Method | Path | Permission | Description |
| --- | --- | --- | --- |
| `GET` | `/stock` | any signed-in | List with optional `low=1`, `category`, `q`, `limit`, `offset`. |
| `GET` | `/stock/low` | any signed-in | Items with `quantity <= min_threshold`, lowest quantity first. |
| `GET` | `/stock/report` | any signed-in | Activity for `?date=YYYY-MM-DD` (default today). |
| `POST` | `/stock` | any signed-in | Create an item with opening stock. |
| `GET` | `/stock/{id}` | any signed-in | Show one item. |
| `PATCH` / `PUT` | `/stock/{id}` | admin | Update `name`, `unit`, `category`, `min_threshold`. |
| `DELETE` | `/stock/{id}` | any signed-in | Delete the item; `stock_logs` keeps history with `item_id = null`. |
| `POST` | `/stock/{id}/restock` | any signed-in | Add quantity as a purchase or harvest. |
| `POST` | `/stock/{id}/use` | any signed-in | Remove used quantity. |
| `GET` | `/stock/{id}/history` | any signed-in | Full ledger for the item. |

### Stock item shape

```json
{ "id": 1, "name": "Dairy Meal", "quantity": 20.0, "unit": "kg", "category": "Feeds",
  "min_threshold": 10.0, "is_low": false, "created_at": "2026-12-21T13:15:00+03:00" }
```

### Create (`POST /stock`)

Required: `name` (max 100), `unit` (max 50), `category` (max 100),
`quantity` (`> 0`). Optional: `unit_cost` (default `0`, `>= 0`),
`min_threshold` (whole number `>= 0`, default `10`).
Records a `Created` ledger row with `total_cost = quantity * unit_cost`.
Returns `201 { "item": {...} }`.

### Restock (`POST /stock/{id}/restock`)

```json
{ "quantity": 10, "source_type": "purchase", "unit_cost": 60 }
```

- `source_type`: `purchase` (default) or `harvest`.
- `purchase`: `unit_cost` is per unit (`>= 0`, default `0`);
  `total_cost = quantity * unit_cost`; log `action_type = "Restocked"`.
- `harvest`: `total_cost` is the full harvest cost (`>= 0`, default `0`);
  `unit_cost = total_cost / quantity`; log `action_type = "Harvested"`.

Restocked purchases count as expenses in reports. Returns
`201 { "item": {...} }`.

### Use (`POST /stock/{id}/use`)

```json
{ "quantity": 4.5 }
```

Quantity must be `> 0` and no more than available; otherwise
`409 insufficient_quantity`. Decrements stock atomically and records a `Used`
ledger row. Returns `201 { "item": {...} }`.

### Daily report (`GET /stock/report?date=YYYY-MM-DD`)

```json
{
  "date": "2026-12-21",
  "items": [ { "id": 5, "item_id": 1, "item_name": "Dairy Meal Premium", "action_type": "Used",
               "quantity": 4.5, "unit": "bags", "unit_cost": 0.0, "total_cost": 0.0,
               "performed_by": "farmer", "log_date": "2026-12-21T13:17:00+03:00" } ],
  "totals": { "created": 22.0, "restocked": 10.0, "harvested": 4.0, "used": 4.5, "expense": 600.0 }
}
```

`expense` is the sum of `total_cost` for `Restocked` entries that day.

`GET /stock/{id}/history` returns `{ "item": {...}, "items": [...] }` newest
first with the same ledger row shape.

## Produce (`/produce`)

| Method | Path | Permission | Description |
| --- | --- | --- | --- |
| `GET` | `/produce` | any signed-in | List with optional `low=1`, `category`, `q`, `limit`, `offset`. |
| `GET` | `/produce/low` | any signed-in | Items with `quantity <= min_threshold`. |
| `POST` | `/produce` | any signed-in | Create a produce type with `quantity = 0`. |
| `GET` | `/produce/{id}` | any signed-in | Show one produce type. |
| `DELETE` | `/produce/{id}` | any signed-in | Delete the produce type; sales history stays in the ledger. |
| `POST` | `/produce/{id}/harvest` | any signed-in | Add harvested quantity. |
| `POST` | `/produce/{id}/sell` | any signed-in | Sell quantity and record revenue. |
| `GET` | `/produce/{id}/history` | any signed-in | Harvest and sale ledger rows for this produce name. |

### Produce shape

```json
{ "id": 1, "name": "Kale", "quantity": 12.0, "unit": "bunch", "category": "Crops",
  "min_threshold": 5.0, "is_low": false, "created_at": "2026-12-21T13:15:00+03:00" }
```

### Create (`POST /produce`)

Required: `name` (max 100, unique case-insensitive), `unit` (max 50),
`category` (max 100). Optional: `min_threshold` (whole number `>= 0`, default
`10`). New produce starts at `0` and is therefore `is_low: true`.
Duplicate name returns `409 name_in_use`. Returns `201 { "item": {...} }`.

### Harvest (`POST /produce/{id}/harvest`)

```json
{ "quantity": 12 }
```

`quantity > 0`. Adds to `produce.quantity` and records
`sales_logs.action_type = "Harvest"` with `total_revenue = 0`. Returns
`201 { "item": {...} }`.

### Sell (`POST /produce/{id}/sell`)

```json
{ "quantity": 4, "price": 20, "customer_name": "Shop" }
```

`price` is the per-unit price (`>= 0`); `customer_name` defaults to `Walk-in`.
Atomically checks and decrements stock (`409 insufficient_quantity` if not
enough), and records a `Sold` row with `total_revenue = quantity * price`.
Returns `201 { "item": {...}, "sale": {...} }`.

`GET /produce/{id}/history` returns `{ "item": {...}, "items": [...] }` using
sales-ledger rows (sold and harvest entries), newest first.

## Sales ledger (`/sales`)

| Method | Path | Description |
| --- | --- | --- |
| `GET` | `/sales` | List combined sales and harvest rows. |
| `GET` | `/sales/{id}` | Show one ledger row. |

Query filters: `type` (`Sold` or `Harvest`), `from` / `to` (`YYYY-MM-DD`,
inclusive; `to` must not be before `from`), `q` (matches product name or
customer name), `limit` (default `100`, max `500`), `offset`.

Ledger row shape:

```json
{
  "id": 5, "product_name": "Kale", "action_type": "Sold", "quantity": 4.0, "unit": "bunch",
  "unit_price": 20.0, "total_revenue": 80.0, "customer_name": "Shop",
  "performed_by": "farmer", "log_date": "2026-12-21T13:20:00+03:00"
}
```

## Reports (`/reports`)

All reports accept `start` and `end` (`YYYY-MM-DD`, inclusive). Defaults are
the last 30 days ending today. `start` must not be after `end`.

| Method | Path | Description |
| --- | --- | --- |
| `GET` | `/reports/summary` | Income, restocking expenses, net profit, production units and daily income chart. |
| `GET` | `/reports/production` | Harvest totals and harvest ledger rows. |
| `GET` | `/reports/transactions` | Income and restocking expense ledger rows. |

### Summary

```json
{
  "start": "2026-12-21", "end": "2026-12-21",
  "income": 270080.0, "expenses": 600.0, "net_profit": 269480.0,
  "production_units": 12.0,
  "chart": [ { "date": "2026-12-21", "income": 270080.0 } ]
}
```

- `income`: sum of `sales_logs.total_revenue` where `action_type = 'Sold'`.
- `expenses`: sum of `stock_logs.total_cost` where `action_type = 'Restocked'`.
  Created stock, produce harvests and inventory harvests are not expenses.
- `production_units`: sum of `sales_logs.quantity` where
  `action_type = 'Harvest'` (produce harvests).
- `chart`: one entry per day with `Sold` revenue, ascending by date.

### Production

```json
{ "start": "2026-12-21", "end": "2026-12-21", "total_units": 12.0, "items": [ /* sales rows */ ] }
```

### Transactions

```json
{
  "start": "2026-12-21", "end": "2026-12-21", "limit": 50,
  "items": [
    { "log_date": "2026-12-21T13:20:00+03:00", "type": "Income", "item": "Kale",
      "customer_name": "Shop", "detail": "Qty: 4.000", "amount": 80.0 },
    { "log_date": "2026-12-21T13:17:00+03:00", "type": "Expense", "item": "Dairy Meal Premium",
      "customer_name": null, "detail": "Restock Qty: 10.000", "amount": 600.0 }
  ]
}
```

`limit` defaults to `50` (max `200`), newest first. Income rows come from
`Sold` sales; expense rows come from `Restocked` stock logs.

## Settings (`/settings`)

Reads are available to every signed-in user so mobile forms can populate
species, category and unit pickers. All writes are admin-only.

| Method | Path | Permission | Description |
| --- | --- | --- | --- |
| `GET` | `/settings` | any signed-in | Species, stock categories, produce categories and known stock units. |
| `POST` | `/settings/species` | admin | Add a species and warning level. |
| `PATCH` / `PUT` | `/settings/species/{oldName}` | admin | Rename species and/or change threshold. |
| `DELETE` | `/settings/species/{oldName}` | admin | Delete species and its option; animals keep their species text. |
| `POST` | `/settings/categories` | admin | Add a stock or produce category. |
| `DELETE` | `/settings/categories/{id}` | admin | Delete a stock/produce category option by id. |

`GET /settings`:

```json
{
  "species": [ { "name": "Cattle", "min_threshold": 5 } ],
  "stock_categories": [ { "id": 1, "value": "Feeds" } ],
  "produce_categories": [ { "id": 4, "value": "Dairy" } ],
  "units": ["bags", "kg"]
}
```

- `POST /settings/species`: `{ "name": "Camel", "min_threshold": 3 }`
  (`name` 1–100 chars; `min_threshold` whole number `>= 0`, default `5`).
  Returns `201 { "species": { "name": "Camel", "min_threshold": 3 } }`.
  Duplicate returns `409 species_exists`. Also adds an `animal_species` option.
- `PATCH /settings/species/{oldName}`: send `name` and/or `min_threshold`.
  Renaming updates `species_limits`, the `animal_species` option and all
  `animals.species` values atomically. Returns `200` with the updated species.
  Unknown species is `404`; conflicting name is `409 species_exists`.
- `POST /settings/categories`: `{ "type": "stock" | "produce",
  "value": "Feeds" }` (`type` also accepts `stock_category` /
  `produce_category`). Returns `201`:

  ```json
  { "category": { "id": 12, "type": "stock", "value": "Feeds" } }
  ```

  Duplicates return `409 category_exists`.
- `DELETE` endpoints return `204`; deleting a missing species/category is
  `404`.

## Users (`/users`, admin only)

Every endpoint in this section requires an administrator token
(`403 forbidden` otherwise). Password hashes are never returned.

| Method | Path | Description |
| --- | --- | --- |
| `GET` | `/users` | List accounts with optional `filter=all\|active\|suspended\|pending`, `q`, `limit`, `offset`. |
| `POST` | `/users` | Create an already-active account. |
| `GET` | `/users/{id}` | Show one account. |
| `GET` | `/users/{id}/history` | Account audit trail. |
| `POST` | `/users/{id}/approve` | Activate/approve an account. |
| `POST` | `/users/{id}/suspend` | Suspend a non-admin account and revoke its device tokens. |
| `DELETE` | `/users/{id}` | Permanently delete a non-admin account. |

User shape:

```json
{ "id": 2, "username": "farmer", "email": "farmer@example.com", "role": "user",
  "status": "active", "created_at": "2026-12-21T13:15:00+03:00" }
```

### List (`GET /users`)

Returns `items`, `total`, `filter`, `limit`, `offset` and account-wide `stats`:

```json
{ "total": 4, "active": 3, "suspended": 0, "pending": 1 }
```

`limit` defaults to `200`, max `1000`.

### Create (`POST /users`)

```json
{ "username": "newbie", "email": "newbie@example.com", "password": "NewbiePass123!", "role": "user" }
```

`role` is `user` (default) or `admin`. Email must be valid, password 8–72
characters. Creates the account with `status = "active"`. Duplicate username
or email returns `409 account_exists`.

### Approve, suspend, delete

All three require the signed-in administrator's current password in the JSON
body under `admin_password` (missing/empty is `422`; wrong password is
`403 invalid_admin_password`).

- `POST /users/{id}/approve` with `{ "admin_password": "..." }` sets
  `status = "active"` and logs `Account Activated`. Returns
  `200 { "user": {...} }`.
- `POST /users/{id}/suspend` sets `status = "suspended"`, revokes all the
  account's API tokens and logs `Account Suspended`. Returns
  `200 { "user": {...} }`. Cannot target yourself (`409 cannot_modify_self`)
  or another administrator (`403 admin_protected`).
- `DELETE /users/{id}` deletes the account (its tokens and logs cascade) and
  returns `204`. Cannot target yourself (`409 cannot_modify_self`) or another
  administrator (`403 admin_protected`).

`GET /users/{id}/history` returns `{ "user": {...}, "items": [...] }` newest
first. Items include `id`, `user_id`, `action_type`, `performed_by` and
`log_date`. Typical action types: `Account Created`, `Account Activated`,
`Account Suspended`, `Blocked Login Attempt`.

## Profile (`/profile`)

| Method | Path | Description |
| --- | --- | --- |
| `GET` | `/profile` | Current account. |
| `PATCH` / `PUT` | `/profile` | Update own `username` and/or `email`. |
| `POST` | `/profile/password` | Change own password; revokes other device tokens. |

- `PATCH /profile` with `{ "username": "newname", "email": "new@example.com" }`.
  Both fields are validated when present; omitted fields keep their current
  value. Conflicts return `409 account_exists`; invalid email is `422`.
  Returns `200 { "user": {...} }`.
- `POST /profile/password` with
  `{ "current_password": "...", "new_password": "..." }`. Wrong current
  password returns `403 invalid_password`; weak new password returns `422` on
  `new_password`. Returns `204`. The token used for the request remains valid;
  other tokens are revoked.

## Health and discovery

| Method | Path | Auth | Description |
| --- | --- | --- | --- |
| `GET` | `/api/v1/health` | none | `{ "status": "ok", "version": "v1", "time": "..." }`. |
| `GET` | `/api/v1` | none | API name, version, auth hint and resource summary. |

`OPTIONS` on API routes returns `204` with an `Allow` header. Unsupported
methods return `405` with an `Allow` header. Unknown paths return
`404 not_found`.

## Example requests

```bash
# Sign in
curl -sS -X POST https://ezoni-farm.vercel.app/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"username":"farmer","password":"secret","device_name":"Pixel 8"}'

# List low-stock inventory
curl -sS https://ezoni-farm.vercel.app/api/v1/stock/low \
  -H "Authorization: Bearer $EZONI_TOKEN"

# Record a produce sale
curl -sS -X POST https://ezoni-farm.vercel.app/api/v1/produce/1/sell \
  -H "Authorization: Bearer $EZONI_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"quantity":4,"price":20,"customer_name":"Shop"}'

# Sign out this device
curl -sS -o /dev/null -w "%{http_code}\n" -X POST https://ezoni-farm.vercel.app/api/v1/auth/logout \
  -H "Authorization: Bearer $EZONI_TOKEN"
```

## Database migration

`api_tokens` is included in `database/schema_postgres.sql` and
`database/schema.sql`. For an existing PostgreSQL database, apply
`database/migrations/002_api_tokens.sql`; it is safe to run more than once.

The optional idempotency store is `api_idempotency`. It is included in both
schema files and in `database/migrations/003_api_idempotency.sql` (also safe to
run more than once). Without the table the API still works, but requests that
send an `Idempotency-Key` are not replay-protected.

```sql
CREATE TABLE IF NOT EXISTS api_idempotency (
    id BIGSERIAL NOT NULL,
    user_id INTEGER NOT NULL,
    idempotency_key VARCHAR(100) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    response_status INTEGER NULL DEFAULT NULL,
    response_body TEXT NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT (CURRENT_TIMESTAMP AT TIME ZONE 'Africa/Nairobi'),
    completed_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    CONSTRAINT uq_api_idempotency_user_key UNIQUE (user_id, idempotency_key),
    CONSTRAINT fk_api_idempotency_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_api_idempotency_created ON api_idempotency (created_at);
```

```sql
CREATE TABLE IF NOT EXISTS api_tokens (
    id BIGSERIAL NOT NULL,
    user_id INTEGER NOT NULL,
    token_hash CHAR(64) NOT NULL,
    device_name VARCHAR(100) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT (CURRENT_TIMESTAMP AT TIME ZONE 'Africa/Nairobi'),
    last_used_at TIMESTAMP NULL DEFAULT NULL,
    expires_at TIMESTAMP NOT NULL,
    revoked_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    CONSTRAINT uq_api_tokens_hash UNIQUE (token_hash),
    CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_api_tokens_user ON api_tokens (user_id);
CREATE INDEX IF NOT EXISTS idx_api_tokens_expires ON api_tokens (expires_at);
```

## Android client notes

- On a `401`, clear the stored token and show the sign-in screen. A `403`
  `account_pending` / `account_suspended` is not a token problem and should be
  shown as an account-status message.
- Match on `error.code` rather than message text; show `fields` inline next to
  form inputs.
- Send `Authorization: Bearer <token>` on every protected call. Do not rely on
  cookies, redirects or CORS; the API is not a browser API.
- Tokens expire after 90 days. Logout revokes only the current device; a
  password change revokes the account's other devices. A suspended account has
  all tokens revoked immediately.
- Timestamps arrive with `+03:00`; parse them as offset date-times and display
  in the device's local timezone as needed.
- Prices, quantities and totals are numbers, not strings; keep money as
  decimal strings/BigDecimal on the client to avoid floating-point rounding.
- The API does not provide delta sync or conflict tokens yet; each mutation
  returns the updated record so the client can refresh its local Room cache
  from the response and refetch lists on pull-to-refresh.
