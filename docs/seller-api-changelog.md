# Seller API — changelog

Every change to the seller API lands here, newest first, so an app team can see
what moved without diffing routes. The full reference stays in
[`seller-api.md`](seller-api.md), and the Postman collection is kept in step
with both.

**Rules for entries**

- One entry per dated release, newest at the top.
- Group each entry under **Added**, **Changed**, **Fixed** or **Removed**.
- Say what an app has to _do_ about it. A change nobody has to act on is worth
  one line; a breaking one gets the migration note spelled out.
- Anything marked **Breaking** must name the old behaviour as well as the new.

---

## 2026-12-21 — packed orders book their own courier

### Added

- **`booking` in the response of `POST /orders/{id}/fulfill`**, beside `data`:
  `{ "level": "success|warning|error", "message": "…" }`. **What an app must
  do:** show `message` after packing.
- **`book_courier`** (boolean, default `true`) on the same call. Send `false`
  when the seller is sending the parcel themselves.

### Changed

- **Breaking — fulfilling without a `carrier` can now book a real parcel.**
  Before, it booked nothing. Once the marketplace sets a default courier, an
  order whose every item is packed is booked with it, then with the backup.
  **What an app must do:** hide the courier picker behind "I am sending this
  myself", and send `book_courier: false` there.

### Fixed

- Booked parcels are now included in the morning pickup request (10:00 India
  time). Fulfilled orders used to be skipped, so `pickup_scheduled_at` stayed
  null.
- A Shipway parcel nobody has scanned reads `booked`, not `in_transit`.

---

## 2026-12-15 — the courier picker says which couriers book themselves

### Added

- **`books_automatically` on `GET /delivery-partners`.** `true` when the
  courier is connected in the admin panel with working credentials (Shadowfax
  is the first live one). Fulfilling with that `carrier` and **no**
  `tracking_number` books the parcel, and the waybill comes back in the
  fulfil response's `tracking_number`. **What an app must do:** when the picked
  courier has `books_automatically: true`, make the tracking number optional
  (hint: "Filled in by the courier") and do not send one unless the seller
  typed it. Sending a tracking number skips the booking. Couriers with `false`
  work exactly as before.
- **Shadowfax** can be connected in the admin panel. Nothing changes in the API
  for it; labels still come from `GET /orders/{id}/label`.

---

## 2026-10-29 — sellers set the cost, the marketplace sets the price

### Changed

- **Breaking — `price` is no longer yours to send.** Products and variants now
  take `cost_price`: what you are paid per unit sold. It is **required** on a
  simple product and on every variant. `price` and `compare_at_price` still come
  back, read-only, and are silently ignored if sent; a new product or variant
  reads `0` until the marketplace prices it. Before, `price` was required and
  `cost_price` optional and never used. **What an app must do:** replace the
  price field on the product form with a required "Cost per item", show the
  shopper price as read-only text (or "Not priced yet" at `0`), and send
  `variants[].cost_price` in place of `variants[].price`.
- **Breaking — a seller can no longer make a product live.** `status: "active"`
  on create or update, `PATCH /products/{id}/status` to `active`, and bulk
  `activate` all leave the product `pending` — waiting on the marketplace —
  unless it is already live. Before, each put it straight on sale. **What an app
  must do:** label the action "Send for pricing", and treat `pending` as
  "awaiting price".
- **A live product whose cost moves comes off sale.** Changing `cost_price`, a
  variant's `cost_price`, or adding a variant sends an `active` product back to
  `pending` until it is re-priced. Edits that leave the cost alone keep it live.
  **What an app must do:** warn before saving a new cost on a live product.
- **Earnings follow the cost.** `vendor_earning` on a line is now
  `cost_price × quantity`, and `commission_amount` is the marketplace's margin
  above that — after any coupon, which the marketplace now carries. Products
  with no `cost_price` are still settled on `commission_rate`.
- `/products/bulk` with `activate` counts in `changed` only the products it
  actually sent for pricing.

### Added

- `pending` is a product status, in `/catalog/options` and `?status=`.
- `cost_price` on each entry of `variants[]` in the product response.
- **`product-went-live` notification** when the marketplace prices and publishes
  one of your products. `url` is `/seller/products/{id}/edit`.

### Fixed

- A payout's `net_amount` is now the sum of the `vendor_earning` booked on its
  lines (plus any adjustment), and `gross_sales` is net of coupons. Before, it
  was the pre-coupon total less commission, which paid the store the coupon the
  marketplace had given.

---

## 2026-09-07 — invoices

### Added

- **`GET /orders/{id}/invoice` — the invoice you raise.** You sold the goods, so
  you are the supplier: your name, your GSTIN, your own series, addressed to the
  shopper. On a basket shared with another seller it holds **only your lines**.
  **What an app must do:** put "Invoice" beside "Print label" on a packed order.
  A `409` means nothing has been supplied yet, not that something failed.
- **`GET /payouts/{id}/commission-invoice` — the invoice raised against you.**
  The marketplace's fee for that period with GST charged on it, which is the
  document that lets that GST be claimed back. **What an app must do:** offer it
  on every payout. `409` means the period earned no commission, or the
  marketplace has not recorded its own GSTIN yet.
- Both answer `{ number, type, issued_at, taxable_value, tax_total, total, url,
  expires_at, content_type }`. `type` is `tax` for yours, `commission` for
  theirs; the `url` is signed rather than token-authenticated and lasts seven
  days.

### Notes

- Numbers are consecutive **per store** and restart each Indian financial year,
  so two sellers both hold number 1 in the same year.
- Tax splits into CGST + SGST within a state and IGST across one, decided by
  your state against the shipping address. Where either is missing the document
  says the treatment is unknown rather than guessing at it.
- An issued invoice never changes. Names, addresses and registration numbers are
  copied in when the number is claimed, so moving premises does not rewrite a
  document already sent.
- **Not on it yet:** an HSN or SAC code per line — products do not carry one.

---

## 2026-09-07

### Added

- **The label, as a URL.** `GET /orders/{id}/label` answers
  `200 {"url": …, "carrier": …, "tracking_number": …}` with a link to the
  courier's own PDF. **What an app must do:** put a "Print label" action on a
  fulfilled order. Treat `409` as information rather than failure — it means
  the parcel is not manifested yet (`message` says to try again) or there is no
  booking to print. `?refresh=1` re-asks for a link the courier has expired.
- **`shipment_status` on every order.** The courier's own account of the box,
  which is *not* `status`. One of `booked`, `in_transit`, `out_for_delivery`,
  `delivered`, `undelivered`, `returning`, `returned`, `cancelled`, `lost` —
  see the reference for the table. **What an app must do:** show `undelivered`
  and `returning` prominently; they are the two states where waiting achieves
  nothing. Both also raise a notification.
- **`delivery_attempts`, `pickup_scheduled_at`, `returned_at`.** How many times
  delivery was tried and failed, when a van was booked, and when a parcel got
  back to the seller. All nullable / zero until they apply.

### Changed

- **Parcels are followed by push as well as by polling.** Couriers now push
  updates to the marketplace as they happen; the fifteen-minute sweep stays for
  anything a push misses. **What an app must do:** nothing — the same fields
  move, just sooner.
- **A van is booked every morning** for parcels a connected courier has
  manifested and not collected. **What an app must do:** nothing. A seller no
  longer has to arrange a collection themselves; `pickup_scheduled_at` says
  when one was asked for.
- **Cancelling an order now cancels the booking.** Where the marketplace booked
  the waybill, cancelling the order — or approving a cancellation covering the
  whole of it — calls it off with the courier too. The waybill stays on the
  order for reconciliation, with `shipment_status: "cancelled"`. A courier that
  refuses leaves a `shipment` event saying so.

---

## 2026-09-05

### Added

- **Support tickets, both directions.** `GET`/`POST /support/tickets`,
  `GET /support/tickets/{number}`, `POST /support/tickets/{number}/replies`.
  Shoppers can now write to a store about an order or a product, and a store
  can write to the marketplace — which it had no way to do at all. One
  `direction` filter separates the two, `status_label` reads from the store's
  side of the desk, and `resolve` is accepted only on the incoming pile.
  Gated on a new `tickets` section, held by the vendor role by default.

---

## 2026-09-04

### Added

- **Delhivery books the waybill.** Fulfil with `carrier: "delhivery"` and no
  `tracking_number` and the marketplace books the parcel, putting the waybill
  on the order. **What an app must do:** nothing, but you can now leave the
  tracking field empty and read `tracking_number` back from the response.
  Sending one still wins, a refusal is not an error, and with no credentials
  configured nothing changes at all.
- `shipments:sync` follows booked parcels every fifteen minutes: courier scans
  land on the order timeline, and `shipped_at` / `delivered_at` — and the
  payment status of a cash-on-delivery order — come from the courier rather
  than from a seller pressing a button.


## 2026-08-26

### Fixed

- `POST /products` and `PUT /products/{id}` answered `500` whenever the payload
  carried `variants[]` (or `images[]`) with `id: null`, or with no `id` key at
  all — the null was written straight into the primary key and the database
  refused it. New rows are now inserted without an id, so send a variant with
  no `id` to add one and with its `id` to edit one, exactly as documented.
- A `variants[].id` or `images[].id` that belongs to a different product is now
  treated as a new row rather than rewriting — or colliding with — that other
  product's record.
- `POST /uploads` answered an unhandled `500` — and, when the wait outlived the
  gateway, the proxy's own `502` page — whenever the storage zone was slow or
  unreachable from the server. The storage request is now given a short timeout
  and every network failure comes back as this endpoint's documented
  `502 {"message":"Upload failed. Please try again."}`, so the app can offer a
  retry instead of showing a raw gateway error.

### Changed

- `POST /uploads` now documents a **resize-before-send** step. Nothing about the
  request changed — the 5 MB ceiling and the payload are the same — but a native
  client that sends a full-size camera file will keep losing the race to the
  gateway. Scale the longest edge to ~2000px and re-encode before posting.

## 2026-08-25

### Added

- `POST /orders` — raise an order by hand: a phone order, a repeat customer, a
  fix for a checkout that went wrong. Same code path the panels use, so
  pricing, tax, commission and stock come out identical. Returns `201` with the
  order in `/orders/{id}` shape. There is no `vendor_id` in the payload — the
  store comes from the token.
- `GET /orders/sellable` — this store's sellable products with price, stock,
  `track_inventory`, `allow_backorder`, `tax_rate` and variants. Build the
  manual-order picker from this; it lists exactly what `POST /orders` accepts.
- `GET /orders/customers` — people who have already bought from this store,
  capped at 100, `?search=` on name or email. Passing a `customer_id` from here
  attaches the order to that customer and copies their saved address.
- `GET /analytics/report` — the full analytics screen in one call: `metrics`
  (each a `{ value, change }` pair against the preceding window), `series`,
  `by_category`, `top_products`, `top_customers`, `by_payment_method` and the
  status, payment and fulfilment breakdowns. Accepts `?preset=7|30|90|365` or
  `?from=&to=`, the same query string the panel uses.
- `GET /analytics/export/{report}` — streams `products`, `categories`,
  `customers` or `orders` as CSV over the same window. `vendors` is the
  marketplace leaderboard and answers `404` for a seller; read the `exports`
  array from `/analytics/report` rather than hard-coding report names.

### Changed

- `GET /orders` and `GET /orders/{id}` now carry **`to_pack`** — units on this
  order still yours to pack — and **`shared_basket`**, true when the buyer's
  basket also holds another seller's goods. `shared_basket` is why `totals` may
  not match what the buyer paid; worth saying so on the screen.
- `GET /orders/{id}` now carries **`timeline`**, newest first, each entry
  `{ id, type, title, body, by, created_at }`. `by` is `store` for something
  your own store did and `marketplace` for something the marketplace did —
  never a staff name. Events written by another seller on a shared basket are
  not in the list at all. List endpoints do not include `timeline`.

Nothing in this release is breaking: every field named above is additive, and
no existing response changed shape.

---

## Earlier

The API's first release is documented in [`seller-api.md`](seller-api.md);
changes from before this file existed are in the git history.
