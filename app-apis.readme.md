# SNG POS — Mobile App API Reference (v1)

This document describes the REST API the **SNG POS** Flutter mobile app talks to. It is the contract: field names, types, rules and error formats below are taken from the running backend. Build the app against it as written.

## MVP scope

| # | Feature | Endpoints used |
|---|---------|----------------|
| 1 | Login with email / username / phone + password / 4-digit PIN (bearer token) | `POST /auth/login`, `GET /auth/me`, `POST /auth/logout`, `POST /shops/{id}/select` |
| 2 | Dashboard: today, yesterday, this week, this month, this year, custom date range sales | `GET /dashboard/sales` |
| 3 | Product list with name, code, purchase price, minimum sales price, sales price, current stock + search | `GET /products`, `GET /products/{id}` |
| 4 | Add product: name, SKU code, size/volume/variant, purchase price, sales price, minimum sales price, unit, category | `POST /products`, `GET /lookups/units`, `GET /lookups/categories` |
| 4b | Quick add by scanning a barcode / QR code (details: `app-api-barcode-product.readme.md`) | `GET /products/by-barcode`, `POST /products/quick`, `GET /lookups/units` |
| 5 | Product purchase | `POST /purchases`, `GET /purchases`, `GET /purchases/{id}`, lookups |
| 6 | Product sale | `POST /sales`, `GET /sales`, `GET /sales/{id}`, lookups |

---

## 1. Conventions

### Base URL

```
{BASE_URL}/api/v1
```

`BASE_URL` is the server address (for example `https://pos.example.com`; local development: `http://sng-pos-v2.test`). Make it configurable per build flavour. All paths in this document are relative to `{BASE_URL}/api/v1`.

### Headers

Send on **every** request:

```
Accept: application/json
Content-Type: application/json        (multipart/form-data only when uploading a product image)
Authorization: Bearer <token>         (every endpoint except POST /auth/login)
```

### Data types

| Kind | Format | Example |
|------|--------|---------|
| Money, quantity, stock | JSON number. **Whole values arrive without a decimal point** (`1200`, not `1200.0`), so in Dart always parse with `(json['total'] as num).toDouble()`, never `as double`. | `600`, `550.5` |
| Date | `YYYY-MM-DD` string (send and receive) | `"2026-12-03"` |
| Date-time | ISO 8601 with offset | `"2026-12-03T15:53:01+06:00"` |
| IDs | integer | `12` |
| Nullable fields | may be `null`; model them as nullable in Dart | `"sku": null` |

Currency is Bangladeshi Taka (৳). Server messages are bilingual: Bangla, then ` / `, then English.

### Single resource response

```json
{ "data": { ... } }
```

### Paginated list response

```json
{
  "data": [ { ... }, { ... } ],
  "links": { "first": "...?page=1", "last": "...?page=3", "prev": null, "next": "...?page=2" },
  "meta": { "current_page": 1, "last_page": 3, "per_page": 20, "total": 57, "from": 1, "to": 20, "path": "...", "links": [ ... ] }
}
```

Use `page` (1-based) and `per_page` (1–100, default 20) query parameters. Load the next page while `meta.current_page < meta.last_page` (or while `links.next != null`). Ignore `meta.links` (it is for web paginators).

### Errors

| HTTP | When | Body |
|------|------|------|
| `401` | Missing, invalid, expired or revoked token | `{"message": "Unauthenticated."}` → clear the stored token and go to the login screen |
| `403` | Not allowed (see `code` below), feature not in the shop's plan, or missing permission | `{"message": "...", "code": "..."}` (`code` is absent for plan-feature and permission errors) |
| `404` | Record doesn't exist or belongs to another shop | `{"message": "..."}` |
| `422` | Validation / business rule failed | `{"message": "...", "errors": {"field": ["message", ...]}}` |
| `429` | Too many login attempts (limit: 10 per minute) | `{"message": "Too Many Attempts."}` |
| `5xx` | Server error | show a generic "something went wrong, try again" |

`403` `code` values:

| `code` | Meaning | What the app should do |
|--------|---------|------------------------|
| `shop_required` | User has no active shop selected | Show the shop picker (`user.shops`) and call `POST /shops/{id}/select` |
| `shop_forbidden` | Tried to select a shop the user doesn't belong to | Show the message |
| `email_unverified` | Shop owner hasn't verified their email | Tell the user to verify their email on the website |
| `subscription_inactive` | The shop's subscription is suspended/expired | Tell the user to renew on the website |
| `plan_limit_reached` | Product limit of the plan reached (on `POST /products`, `POST /products/quick`) | Show the message |
| `stock_forbidden` | `POST /products/quick` with stock, but the user may not add stock | Show the message; hide the stock field |
| `forbidden` | User may not see dashboard sales figures | Hide the dashboard figures |

**422 field keys** are dot paths into the request body, e.g. `items.0.unit_price` means the `unit_price` of the first line item. Show the message next to the matching field; when there is no matching field (e.g. `items`, `payments`), show `message` in a snackbar/dialog.

Example 422:

```json
{
  "message": "\"Rice 5kg\" সর্বনিম্ন বিক্রয় মূল্য ৳550.00-এর কমে বিক্রি করা যাবে না (বর্তমান: ৳500.00)। / \"Rice 5kg\" cannot be sold below its minimum sales price of ৳550.00 (current: ৳500.00).",
  "errors": {
    "items.0.unit_price": ["\"Rice 5kg\" ... cannot be sold below its minimum sales price of ৳550.00 (current: ৳500.00)."]
  }
}
```

---

## 2. Authentication

Tokens are opaque strings (a few hundred characters). Store the token in secure storage (`flutter_secure_storage`), never in plain shared preferences.

- A token is valid for **30 days** (`expires_at` in the login response). After that every call returns `401` → send the user to login.
- Logging out invalidates only that device's token.
- Changing the password or PIN (on the website) invalidates **all** tokens of that user.
- There is no refresh endpoint: when the token expires, the user signs in again.

### 2.1 `POST /auth/login`

No `Authorization` header.

Request:

```json
{
  "login": "admin@shop.com",
  "password": "secret-password",
  "device_name": "Pixel 9"
}
```

| Field | Type | Rules |
|-------|------|-------|
| `login` | string | required. Email **or** username **or** phone number |
| `password` | string | required. The account password **or** the 4-digit PIN |
| `device_name` | string | optional, max 100. Device model, for identification |

Response `200`:

```json
{
  "data": {
    "token": "eyJpdiI6IkU0RW1QSzFRYVV5dmRiZm9ubmZaTkE9...",
    "token_type": "Bearer",
    "expires_at": "2027-01-02T15:53:01+06:00",
    "user": {
      "id": 1,
      "name": "Mobile Admin",
      "username": "mobileadmin",
      "email": "admin@mobile.test",
      "phone": "01711000000",
      "avatar_url": null,
      "shop": { "id": 1, "name": "Mobile Shop" },
      "shops": [ { "id": 1, "name": "Mobile Shop" } ],
      "abilities": {
        "products": { "view": true, "create": true },
        "stock": { "adjust": true },
        "sales": { "view": true, "create": true },
        "purchase": { "view": true, "create": true },
        "dashboard": { "sales": true }
      }
    }
  }
}
```

Errors: `422` with `errors.login` (wrong credentials), `403` `email_unverified`, `429`.

**After login:**

1. Save `token`.
2. If `user.shop` is `null`: show a shop picker built from `user.shops` and call `POST /shops/{id}/select`. If `user.shops` is empty, show "No active shop is assigned to this account."
3. Use `user.abilities` to show/hide features:
   - `dashboard.sales` → dashboard figures
   - `products.view` → product list; `products.create` → "Add product" button
   - `sales.create` → "New sale"; `sales.view` → sales history
   - `purchase.create` → "New purchase"; `purchase.view` → purchase history

### 2.2 `GET /auth/me`

Returns the same `user` object as login (inside `data`). Call it on app start to validate a stored token and refresh `shop` / `abilities`. `401` → go to login.

### 2.3 `POST /auth/logout`

No body. Response `200`: `{"message": "সফলভাবে লগআউট হয়েছে / Signed out."}`. Delete the stored token whatever the result.

### 2.4 `POST /shops/{shopId}/select`

Switches the user's active shop (only needed for users with more than one shop). No body. Response `200`: the `user` object (inside `data`) with the new `shop` and recomputed `abilities`. `403` `shop_forbidden` if the user doesn't belong to that shop.

Every endpoint below works inside the active shop and may return `403 shop_required`, `email_unverified` or `subscription_inactive`.

---

## 3. Dashboard

### `GET /dashboard/sales`

Query parameters (optional, both together): `from=YYYY-MM-DD&to=YYYY-MM-DD` for the custom range (`to` ≥ `from`).

Response `200`:

```json
{
  "data": {
    "today":      { "from": "2026-12-03", "to": "2026-12-03", "total": 1200, "paid": 1000, "due": 200, "invoices": 1 },
    "yesterday":  { "from": "2026-12-02", "to": "2026-12-02", "total": 0,    "paid": 0,    "due": 0,   "invoices": 0 },
    "this_week":  { "from": "2026-11-30", "to": "2026-12-03", "total": 1200, "paid": 1000, "due": 200, "invoices": 1 },
    "this_month": { "from": "2026-12-01", "to": "2026-12-03", "total": 1200, "paid": 1000, "due": 200, "invoices": 1 },
    "this_year":  { "from": "2026-01-01", "to": "2026-12-03", "total": 1200, "paid": 1000, "due": 200, "invoices": 1 },
    "custom":     { "from": "2026-12-01", "to": "2026-12-31", "total": 1200, "paid": 1000, "due": 200, "invoices": 1 }
  }
}
```

- `total` = sales amount, `paid` = collected, `due` = outstanding, `invoices` = number of sales.
- `custom` is `null` when `from`/`to` are not sent.
- Weeks start on **Monday**; ranges end today. Dates are computed by the server (Asia/Dhaka), so don't compute them on the device.
- `403` `forbidden` when the user may not see sales figures (`abilities.dashboard.sales == false`).
- `422` when only one of `from`/`to` is sent, or `to` is before `from`.

UI suggestion: five summary cards plus a date-range picker that re-calls the endpoint with `from`/`to` and shows the `custom` card. Pull-to-refresh re-fetches.

---

## 4. Products

### 4.1 Product object

```json
{
  "id": 1,
  "name": "Rice 5kg",
  "sku": "RICE-5",
  "size": "5 kg",
  "barcode": null,
  "purchase_price": 500,
  "min_sale_price": 550,
  "sale_price": 600,
  "current_stock": 40,
  "status": "active",
  "image_url": null,
  "category": { "id": 1, "name": "Grocery" },
  "unit": { "id": 1, "name": "Piece", "short_code": "pcs" },
  "units": [
    { "id": 1, "name": "Piece", "short_code": "pcs", "is_base": true, "conversion_factor": 1, "is_smaller_unit": false }
  ]
}
```

| Field | Notes |
|-------|-------|
| `sku` | The product **code**. Nullable. |
| `size` | Size / volume / variant text. Nullable. |
| `purchase_price`, `sale_price` | Prices for this shop, per base unit. |
| `min_sale_price` | The lowest net price per base unit a sale may use. Nullable (no minimum). |
| `current_stock` | Total stock in this shop's warehouses, in the **base unit** (`unit`). Can be fractional. |
| `unit` | The base unit (nullable if none set). |
| `units` | All units the product can be sold/bought in. `conversion_factor`: 1 of this unit = `conversion_factor` base units, or the inverse when `is_smaller_unit` is true. |
| `status` | `active` or `inactive` |

### 4.2 `GET /products`

Query parameters (all optional):

| Param | Values | Default |
|-------|--------|---------|
| `search` | Matches name, SKU code or barcode (partial, case-insensitive) | — |
| `sort` | `name`, `sku`, `stock`, `latest`; prefix `-` for descending (`-stock`, `-latest`) | `name` |
| `category_id` | integer | — |
| `status` | `active`, `inactive` | both |
| `page`, `per_page` | see Conventions | 1, 20 |

Response: paginated list of product objects.

UI suggestion: search field with ~400 ms debounce, infinite scroll, each row showing name (+ size), code, sale price, minimum price, purchase price and stock with unit short code (e.g. `40 pcs`); highlight low/zero stock.

### 4.3 `GET /products/{id}`

Response: `{"data": <product object>}`. `404` if not found.

### 4.4 `POST /products`

Request (JSON):

```json
{
  "name": "Soybean Oil",
  "sku": "OIL-5L",
  "size": "5 Litre",
  "purchase_price": 800,
  "sale_price": 950,
  "min_sale_price": 900,
  "unit_id": 1,
  "category_id": 1
}
```

| Field | Type | Rules |
|-------|------|-------|
| `name` | string | **required**, max 255 |
| `sku` | string | optional, max 255, unique within the shop |
| `size` | string | optional, max 100 (size / volume / variant) |
| `purchase_price` | number | **required**, ≥ 0 |
| `sale_price` | number | **required**, ≥ 0 |
| `min_sale_price` | number | optional, ≥ 0, must be ≤ `sale_price`. If blank the server sets it to `purchase_price + 10%` |
| `unit_id` | integer | **required** (from `GET /lookups/units`). Becomes the base unit |
| `category_id` | integer | optional (required when `sub_category_id` is sent), a top-level category from `GET /lookups/categories` |
| `sub_category_id` | integer | optional (a `sub_categories[].id` of the chosen category) |
| `barcode` | string | optional, max 255, unique within the shop |
| `status` | string | optional, `active` (default) / `inactive` |
| `alert_qty` | integer | optional, low-stock alert level, default 1 |
| `image` | file | optional image ≤ 2 MB. Send the whole request as `multipart/form-data` when included |

Response `201`: `{"data": <product object>}` (new products have `current_stock: 0`; stock comes from purchases).

Errors: `422` (e.g. `min_sale_price` above `sale_price`, missing `unit_id` reported as `units`, duplicate `sku`), `403 plan_limit_reached`.

> Map a `422` error on key `units` to the unit picker.

### 4.5 Quick add by barcode

`GET /products/by-barcode?barcode=...` and `POST /products/quick`: see `app-api-barcode-product.readme.md`.

---

## 5. Lookups (form choices)

All return `{"data": [ ... ]}` (not paginated).

| Endpoint | Item shape | Used by |
|----------|-----------|---------|
| `GET /lookups/categories` | `{"id": 1, "name": "Grocery", "sub_categories": [{"id": 7, "name": "Rice"}]}` | Add product |
| `GET /lookups/units` | `{"id": 1, "name": "Piece", "short_code": "pcs"}` | Add product |
| `GET /lookups/warehouses` | `{"id": 1, "name": "Main Warehouse", "is_default": true}` (default first) | Sale, purchase (optional picker) |
| `GET /lookups/accounts` | `{"id": 1, "name": "Cash", "type": "cash", "account_number": null, "is_default": true}` — `type`: `cash`, `bank`, `mfs` (mobile banking) | Sale, purchase payments |
| `GET /lookups/payment-methods` | `{"key": "cash", "name": "Cash", "name_bn": "নগদ"}` — keys: `cash`, `bank`, `mobile_banking`, `card`, `other` | Sale, purchase payments |
| `GET /lookups/customers?search=` | `{"id": 1, "name": "Karim", "phone": "01811111111", "address": null}` (max 20, active only) | Sale |
| `GET /lookups/suppliers?search=` | `{"id": 1, "name": "Wholesaler", "phone": "01922222222", "address": null}` (max 20, active only) | Purchase |

Cache categories, units, warehouses, accounts and payment methods for the session; refresh them when a form opens if older than a few minutes. Customers/suppliers are searched as the user types.

Suggested pairing of account type → payment method: `cash` → `cash`, `bank` → `bank`, `mfs` → `mobile_banking`.

---

## 6. Sales

### 6.1 `POST /sales`: record a sale

Request:

```json
{
  "customer_id": 1,
  "sale_date": "2026-12-03",
  "warehouse_id": 1,
  "items": [
    { "product_id": 1, "unit_id": 1, "quantity": 2, "unit_price": 600, "discount": 0 }
  ],
  "discount": 0,
  "delivery_charge": 0,
  "payments": [
    { "account_id": 1, "method": "cash", "amount": 1000 }
  ],
  "received_amount": 1000,
  "note": "Paid partly"
}
```

Top-level fields:

| Field | Type | Rules |
|-------|------|-------|
| `items` | array | **required**, at least 1 line |
| `payments` | array | optional (see rules below) |
| `customer_id` | integer | optional; from `GET /lookups/customers`. Leave out for a walk-in customer |
| `customer_name`, `customer_phone`, `customer_address` | string | optional, used **instead of** `customer_id` to find (by phone) or quick-create a customer |
| `sale_date` | date | optional, default today |
| `warehouse_id` | integer | optional, default the shop's default warehouse. Stock is taken from this warehouse |
| `discount` | number | optional, ≥ 0, invoice-level discount amount (Taka) |
| `delivery_charge` | number | optional, ≥ 0 |
| `adjustment` | number | optional, may be negative (rounding etc.) |
| `received_amount` | number | optional, cash handed over by the customer; the server computes `change_amount` (cash payments only) |
| `collect_previous_due` | boolean | optional, default `true`: payments above this sale's total settle the customer's older dues |
| `loyalty_points` | integer | optional, loyalty points to redeem |
| `invoice_no` | string | optional, unique. Leave out: the server assigns `SL-0001`, `SL-0002`, … |
| `note` | string | optional |
| `employee_name`, `employee_phone` | string | optional, salesperson |

Each `items[]` line:

| Field | Type | Rules |
|-------|------|-------|
| `product_id` | integer | **required** |
| `quantity` | number | **required** (> 0), in the chosen unit |
| `unit_price` | number | **required**, ≥ 0, price per chosen unit (default to the product's `sale_price` × unit factor) |
| `unit_id` | integer | optional, one of the product's `units`; default base unit |
| `discount` | number | optional, ≥ 0, flat Taka discount for this line |
| `barcode` | string | optional |
| `entry_mode` | string | optional `quantity` (default) or `amount`: with `amount`, send `amount` (Taka) instead of `quantity` and the server works out the quantity |

Each `payments[]` entry:

| Field | Type | Rules |
|-------|------|-------|
| `method` | string | **required**: `cash`, `bank`, `mobile_banking`, `card`, `other` |
| `amount` | number | **required**, ≥ 0.01 |
| `account_id` | integer | optional (from `GET /lookups/accounts`); without it the shop's default account is used |

**Business rules (enforced by the server; validate in the app too for a good UX):**

- Line amount = `quantity × unit_price − discount`. Sale total = Σ line amounts − `discount` + VAT (from the product's VAT settings, computed by the server) + `delivery_charge` + `adjustment`. Show the server's returned `total` as final.
- **Minimum price:** each line's net price per base unit (`line amount ÷ (quantity × unit factor)`) must be ≥ the product's `min_sale_price`, otherwise `422` on `items.N.unit_price`.
- **Stock:** quantity (in base units) must be available in the warehouse, otherwise `422` on `items` ("not enough stock").
- **Walk-in customer** (no `customer_id` / name / phone): payments must equal the total (no due allowed) and must not exceed it.
- **With a customer:** paying less leaves a due (`payment_status` `partial` or `due`); paying more than the total (up to total + previous due) settles older dues.
- `payment_status` is `paid`, `partial` or `due`.

Response `201`: `{"data": <sale object with items and payments>}`.

### 6.2 Sale object

```json
{
  "id": 1,
  "invoice_no": "SL-0001",
  "sale_date": "2026-12-03",
  "customer": { "id": 1, "name": "Karim", "phone": "01811111111" },
  "warehouse": { "id": 1, "name": "Main Warehouse" },
  "subtotal": 1200,
  "product_discount": 0,
  "discount": 0,
  "loyalty_discount": 0,
  "tax": 0,
  "delivery_charge": 0,
  "adjustment": 0,
  "total": 1200,
  "paid_amount": 1000,
  "due_amount": 200,
  "received_amount": 1000,
  "change_amount": 0,
  "payment_status": "partial",
  "note": null,
  "invoice_url": "https://pos.example.com/invoice/OyISQMYV5rXm17bnF4FZcfkVJzYCDohg",
  "created_at": "2026-12-03T15:53:01+06:00",
  "items": [
    {
      "id": 1,
      "product": { "id": 1, "name": "Rice 5kg", "sku": "RICE-5" },
      "unit": { "id": 1, "name": "Piece", "short_code": "pcs" },
      "quantity": 2,
      "unit_price": 600,
      "discount": 0,
      "total": 1200
    }
  ],
  "payments": [
    { "id": 1, "method": "cash", "account": { "id": 1, "name": "Cash" }, "amount": 1000, "payment_date": "2026-12-03" }
  ]
}
```

- `customer` is `null` for walk-in sales.
- `invoice_url` is a public web page of the invoice (no login needed); open it in the browser or share it (WhatsApp/SMS) from the app.
- One cart line may come back as **several** `items` when the stock was taken from more than one batch; group by `product.id` + `unit.id` for display if needed.
- `items`, `payments` and `warehouse` are only included on create and `GET /sales/{id}`, **not** in the list.

### 6.3 `GET /sales`

Paginated, newest first. Query: `from`, `to` (`YYYY-MM-DD`), `payment_status` (`paid` | `partial` | `due`), `search` (invoice number or customer name/phone), `page`, `per_page`. Items: sale objects without `items`/`payments`/`warehouse`.

### 6.4 `GET /sales/{id}`

`{"data": <sale object with items and payments>}`; `404` if not found.

### Suggested sale flow (POS screen)

1. Product search (`GET /products?search=`) → tap to add to the cart (default `unit_price` = `sale_price`, quantity 1). Warn when quantity > `current_stock` or price < `min_sale_price`.
2. Optional customer search (`GET /lookups/customers?search=`) or "walk-in".
3. Checkout: invoice discount, payment method/account, amount received → show change.
4. `POST /sales` → success screen with invoice number, total, paid, due and a "Share invoice" button (`invoice_url`).
5. Disable the submit button while the request is in flight to avoid duplicate sales.

---

## 7. Purchases

### 7.1 `POST /purchases`: record a purchase (stock in)

Request:

```json
{
  "supplier_id": 1,
  "purchase_date": "2026-12-03",
  "warehouse_id": 1,
  "items": [
    { "product_id": 1, "unit_id": 1, "quantity": 10, "purchase_price": 520, "sale_price": 620 }
  ],
  "discount": 0,
  "payments": [
    { "account_id": 1, "method": "cash", "amount": 3000 }
  ],
  "note": null
}
```

Top-level fields:

| Field | Type | Rules |
|-------|------|-------|
| `items` | array | **required**, at least 1 line |
| `payments` | array | optional, same shape as sales payments |
| `supplier_id` | integer | optional; from `GET /lookups/suppliers` |
| `supplier_name`, `supplier_phone`, `supplier_address` | string | optional, used **instead of** `supplier_id` to find (by phone) or quick-create a supplier |
| `purchase_date` | date | optional, default today |
| `warehouse_id` | integer | optional, default the shop's default warehouse. Stock is added here |
| `discount` | number | optional, ≥ 0 |
| `delivery_charge`, `transportation_cost` | number | optional, ≥ 0 |
| `adjustment_cost` | number | optional, may be negative |
| `invoice_no` | string | optional, unique. Leave out: the server assigns `PU-0001`, … |
| `note` | string | optional |

Each `items[]` line:

| Field | Type | Rules |
|-------|------|-------|
| `product_id` | integer | **required** |
| `quantity` | number | **required**, ≥ 0.01, in the chosen unit |
| `purchase_price` | number | **required**, ≥ 0, cost per chosen unit |
| `sale_price` | number | **required**, ≥ 0, new selling price per chosen unit (updates the product's sale price) |
| `unit_id` | integer | optional, one of the product's `units`; default base unit |
| `received_qty` | number | optional, quantity actually received now (default = `quantity`) |
| `batch_no` | string | optional, generated if blank |
| `mfg_date`, `expiry_date` | date | optional (`expiry_date` ≥ `mfg_date`) |
| `barcode` | string | optional |

**Business rules:**

- Total = Σ (`quantity × purchase_price`) − `discount` + `delivery_charge` + `transportation_cost` + `adjustment_cost`.
- **Without a supplier** the purchase must be paid in full (`422` on `supplier_id` / `payments` otherwise).
- With a supplier, paying less leaves a due; paying more settles the supplier's older dues.
- Saving a purchase adds stock and updates the product's `purchase_price` (and `sale_price`) to the values of this purchase.

Response `201`: `{"data": <purchase object with items and payments>}`.

### 7.2 Purchase object

```json
{
  "id": 1,
  "invoice_no": "PU-0001",
  "purchase_date": "2026-12-03",
  "supplier": { "id": 1, "name": "Wholesaler", "phone": "01922222222" },
  "warehouse": { "id": 1, "name": "Main Warehouse" },
  "subtotal": 5200,
  "discount": 0,
  "delivery_charge": 0,
  "transportation_cost": 0,
  "adjustment_cost": 0,
  "total": 5200,
  "paid_amount": 3000,
  "due_amount": 2200,
  "payment_status": "partial",
  "note": null,
  "created_at": "2026-12-03T15:53:01+06:00",
  "items": [
    {
      "id": 1,
      "product": { "id": 1, "name": "Rice 5kg", "sku": "RICE-5" },
      "unit": { "id": 1, "name": "Piece", "short_code": "pcs" },
      "batch_no": "BT-261203-1-717",
      "quantity": 10,
      "received_quantity": 10,
      "purchase_price": 520,
      "total": 5200
    }
  ],
  "payments": [
    { "id": 1, "method": "cash", "account": { "id": 1, "name": "Cash" }, "amount": 3000, "payment_date": "2026-12-03" }
  ]
}
```

`supplier` may be `null`. `items`, `payments` and `warehouse` only on create and `GET /purchases/{id}`.

### 7.3 `GET /purchases`

Paginated, newest first. Query: `from`, `to`, `payment_status` (`paid` | `partial` | `due`), `search` (invoice number or supplier name/phone), `page`, `per_page`.

### 7.4 `GET /purchases/{id}`

`{"data": <purchase object with items and payments>}`; `404` if not found.

---

## 8. Endpoint summary

| Method | Path | Ability needed |
|--------|------|----------------|
| POST | `/auth/login` | — (public, 10/min) |
| GET | `/auth/me` | signed in |
| POST | `/auth/logout` | signed in |
| POST | `/shops/{id}/select` | signed in |
| GET | `/dashboard/sales` | `dashboard.sales` |
| GET | `/products` | `products.view` |
| GET | `/products/{id}` | `products.view` |
| POST | `/products` | `products.create` |
| GET | `/products/by-barcode` | `products.view` or `products.create` |
| POST | `/products/quick` | `products.create` (and `stock.adjust` when `stock` > 0) |
| GET | `/sales` | `sales.view` |
| GET | `/sales/{id}` | `sales.view` |
| POST | `/sales` | `sales.create` |
| GET | `/purchases` | `purchase.view` |
| GET | `/purchases/{id}` | `purchase.view` |
| POST | `/purchases` | `purchase.create` |
| GET | `/lookups/categories`, `/lookups/units` | `products.view` or `products.create` |
| GET | `/lookups/warehouses`, `/lookups/accounts`, `/lookups/payment-methods` | `sales.create` or `purchase.create` |
| GET | `/lookups/customers` | `sales.create` |
| GET | `/lookups/suppliers` | `purchase.create` |

---

## 9. Flutter implementation notes

- **App name:** SNG POS.
- **HTTP client:** `dio` with one interceptor that adds `Accept: application/json` and `Authorization: Bearer <token>`, and on `401` clears the token and navigates to login.
- **Token storage:** `flutter_secure_storage`.
- **Models:** one Dart class per object above (`User`, `Shop`, `Abilities`, `Product`, `Unit`, `Category`, `Sale`, `SaleItem`, `Purchase`, `PurchaseItem`, `Payment`, `DashboardPeriod`, `Paginated<T>`). Parse every number with `(v as num).toDouble()` (or `.toInt()` for ids/counts) and treat documented nullable fields as nullable.
- **Errors:** one `ApiException` holding `statusCode`, `message`, optional `code` and `Map<String, List<String>> errors` (from 422) so forms can show field errors.
- **Money display:** format as `৳ 1,200.00`; quantities with up to 3 decimals, trimmed (`2`, `1.5`).
- **Language:** server messages are already bilingual; UI labels can be Bangla + English.
- **Idempotency:** the API has no duplicate-request protection. Disable submit buttons while `POST /sales`, `POST /purchases` or `POST /products` is pending, and don't auto-retry POSTs on timeout; refresh the list instead.
- **Offline:** not supported in v1; show a clear "no connection" state and let the user retry.
