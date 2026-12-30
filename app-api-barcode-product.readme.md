# SNG POS Mobile: Add Product by Barcode Scan

This adds one feature to the existing SNG POS Flutter app: scan a barcode or QR code, fill in a short form, and save the product, with opening stock if wanted. No purchase entry is needed.

Everything else (base URL, headers, bearer token, error handling, number parsing) works as in `app-apis.readme.md`. All paths are relative to `{BASE_URL}/api/v1`.

## 1. What to build

| | |
|---|---|
| New endpoints | `GET /products/by-barcode`, `POST /products/quick` |
| Existing endpoint used | `GET /lookups/units` |
| New ability | `abilities.stock.adjust` in the `user` object (`POST /auth/login`, `GET /auth/me`, `POST /shops/{id}/select`) |
| New screens | Scanner, quick-add form |
| Changed model | `Product.category` can now be `null` |

### Flow

1. The user taps **Scan & add**. Show this button only when `abilities.products.create` is `true`.
2. The scanner reads a code. Stop scanning after the first result.
3. Call `GET /products/by-barcode?barcode=<code>`.
   - `200`: the product already exists. Open its detail screen and don't show the form. If `abilities.products.view` is `false`, show the name, price and stock from this response instead.
   - `404` with code `barcode_not_found`: it is new. Open the quick-add form with the barcode filled in.
4. The user picks a unit, fills in any other fields and taps **Save**, which calls `POST /products/quick`.
5. On `201`, show a success message and go back to the scanner for the next product.

## 2. `GET /products/by-barcode`

Finds the product in the active shop whose barcode is exactly the scanned text. Needs `products.view` or `products.create`.

| Query parameter | Type | Rules |
|---|---|---|
| `barcode` | string | **required**, max 255 |

A QR code can contain a URL or spaces, so the value must be URL-encoded. Pass it through `queryParameters` in `dio`, which encodes it. Don't build the URL by hand.

**Found, `200`:** `{"data": <product object>}`, the same object as in section 3.

**Not found, `404`:**

```json
{
  "message": "এই বারকোডের কোনো পণ্য নেই। / No product has this barcode.",
  "code": "barcode_not_found"
}
```

Check `code`, not only the `404` status, before opening the form.

## 3. `POST /products/quick`

Needs `products.create`. When `stock` is above 0 it also needs `stock.adjust`.

### Request

The smallest valid request:

```json
{ "barcode": "8941100500123", "unit_id": 1 }
```

With every field:

```json
{
  "barcode": "8941100500123",
  "unit_id": 1,
  "name": "Lux Soap 100g",
  "purchase_price": 50,
  "sale_price": 65,
  "min_sale_price": 60,
  "stock": 24
}
```

| Field | Type | Rules | If left out, `null` or `""` |
|---|---|---|---|
| `barcode` | **string** | **required**, max 255, unique in the shop | `422` |
| `unit_id` | integer | **required**, an `id` from `GET /lookups/units` | `422` |
| `name` | string | max 255 | the barcode is used as the name |
| `purchase_price` | number | ≥ 0; **must be above 0 when `stock` is above 0** | `0` |
| `sale_price` | number | ≥ 0 | `0` |
| `min_sale_price` | number | ≥ 0 and ≤ `sale_price` | see below |
| `stock` | number | ≥ 0, at most 2 decimals, counted in the chosen unit | `0` |

- Send `barcode` as a JSON string, even when it is all digits. A number is rejected, and would lose leading zeros.
- Prices are per one of the chosen unit.
- **Blank `min_sale_price`:** the server uses `purchase_price` + 10%, but never more than `sale_price`. If either price is blank or 0, there is no minimum (`null`).
- **Stock:** the server creates the batch in the shop's default warehouse and records it in the stock history. The app sends only the quantity.
- There is no category field. The product is saved without one, and it can be set later on the website.

### Response `201`

```json
{
  "data": {
    "id": 125,
    "name": "Lux Soap 100g",
    "sku": null,
    "size": null,
    "barcode": "8941100500123",
    "purchase_price": 50,
    "min_sale_price": 60,
    "sale_price": 65,
    "current_stock": 24,
    "status": "active",
    "image_url": null,
    "category": null,
    "unit": { "id": 1, "name": "Piece", "short_code": "pcs" },
    "units": [
      { "id": 1, "name": "Piece", "short_code": "pcs", "is_base": true, "conversion_factor": 1, "is_smaller_unit": false }
    ]
  }
}
```

### Errors

| HTTP | Key or `code` | When | What the app should do |
|---|---|---|---|
| `422` | `errors.barcode` | The barcode already exists, or is missing | If it exists, call `GET /products/by-barcode` and open that product |
| `422` | `errors.unit_id` | No unit, or a unit of another shop | Show under the unit picker |
| `422` | `errors.purchase_price` | Stock was entered without a purchase price | Show under purchase price |
| `422` | `errors.min_sale_price` | Minimum is above the sale price, or was entered without a sale price | Show under minimum price |
| `422` | `errors.stock` | Negative, more than 2 decimals, or the shop has no active warehouse | Show under stock |
| `403` | `stock_forbidden` | `stock` is above 0 but the user may not add stock | Show the message |
| `403` | `plan_limit_reached` | The shop's plan has no room for more products | Show the message |
| `403` | no `code` | The user may not add products | Show the message |

Example `422`:

```json
{
  "message": "স্টক যোগ করতে ক্রয় মূল্য দিন। / Enter the purchase price to add stock.",
  "errors": {
    "purchase_price": ["স্টক যোগ করতে ক্রয় মূল্য দিন। / Enter the purchase price to add stock."]
  }
}
```

When any error is returned, nothing is saved: neither the product nor the stock.

**After a timeout or lost connection**, call `GET /products/by-barcode` first. If the product is there, the save worked. Sending the same request again is also safe: it returns `422` on `barcode` and never adds the stock twice.

## 4. Quick-add form

| Field | Input | Notes |
|---|---|---|
| Barcode | read-only | From the scanner, with a "scan again" button |
| Product name | text | Prefill with the barcode and select all the text, so typing replaces it |
| Unit | dropdown, **required** | From `GET /lookups/units`. Preselect the last unit used, saved per shop |
| Purchase price | decimal keyboard | Mark as required once stock is above 0 |
| Sales price | decimal keyboard | |
| Minimum sales price | decimal keyboard | Hint: "Automatic if blank" |
| Stock | decimal keyboard | Show only when `abilities.stock.adjust` is `true`. Show the unit's short code beside it |

- Check these before sending: a unit is chosen, purchase price is above 0 when stock is above 0, and minimum price is not above sales price.
- Disable **Save** while the request is running.
- If the unit list is empty, tell the user to add a unit on the website first.
- A product saved without a sales price has a price of 0. On the sale screen, ask the user for a price when `sale_price` is 0.

## 5. Dart reference

Adapt the names to the app's existing API client and error class. The code assumes an `ApiException` with `statusCode`, `code` and `errors`, as described in `app-apis.readme.md`.

```dart
class QuickProductRequest {
  const QuickProductRequest({
    required this.barcode,
    required this.unitId,
    this.name,
    this.purchasePrice,
    this.salePrice,
    this.minSalePrice,
    this.stock,
  });

  final String barcode;
  final int unitId;
  final String? name;
  final double? purchasePrice;
  final double? salePrice;
  final double? minSalePrice;
  final double? stock;

  Map<String, dynamic> toJson() => {
        'barcode': barcode,
        'unit_id': unitId,
        'name': name,
        'purchase_price': purchasePrice,
        'sale_price': salePrice,
        'min_sale_price': minSalePrice,
        'stock': stock,
      };
}

/// The product with this barcode, or null when it is new.
Future<Product?> findByBarcode(String barcode) async {
  try {
    final response = await dio.get(
      '/products/by-barcode',
      queryParameters: {'barcode': barcode},
    );
    return Product.fromJson(response.data['data']);
  } on ApiException catch (e) {
    if (e.code == 'barcode_not_found') return null;
    rethrow;
  }
}

Future<Product> quickAdd(QuickProductRequest request) async {
  final response = await dio.post('/products/quick', data: request.toJson());
  return Product.fromJson(response.data['data']);
}
```

Changes to existing models:

```dart
// Product: category may be null
category: json['category'] == null ? null : Category.fromJson(json['category']),

// Abilities: new; treat a missing value as false
canAdjustStock: json['stock']?['adjust'] == true,
```

For scanning, `mobile_scanner` reads both barcodes and QR codes. It needs camera permission: `CAMERA` in `AndroidManifest.xml` and `NSCameraUsageDescription` in `Info.plist`. Use the code's raw text without changing it, apart from trimming spaces at the ends.

## 6. Test checklist

- [ ] Scanning a new code opens the form with the barcode filled in.
- [ ] Scanning an existing code opens that product.
- [ ] Saving with only a unit works; the name is the barcode and stock is 0.
- [ ] Saving with stock 24 and a purchase price shows `current_stock` 24 in the product list.
- [ ] Stock without a purchase price is stopped with a message under purchase price.
- [ ] A user without `stock.adjust` doesn't see the stock field and can still add products.
- [ ] A QR code containing a URL with `?` and `&` can be saved, then found again.
- [ ] A barcode with leading zeros keeps them.
- [ ] Products without a category open without errors in the list, detail and sale screens.
- [ ] Tapping **Save** twice quickly creates one product.
