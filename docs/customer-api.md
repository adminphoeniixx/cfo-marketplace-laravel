# Customer API

Token-authenticated REST API for the shopper app. Everything lives under
`/api/customer` and every response is JSON.

Its sibling is the [Seller API](seller-api.md) — same shell, opposite side of
the counter. What changed and when:
[`customer-api-changelog.md`](customer-api-changelog.md).

The clickable prototype this was built against is
[`customer-app.html`](customer-app.html): every screen there maps onto endpoints
below, and where the two disagree the API is right.

## Authentication

Sanctum personal access tokens, exactly as the seller app uses them:

```
Authorization: Bearer <token>
Accept: application/json
```

The important difference is **who the token belongs to**. A seller's token is
issued to a `User`; a shopper's is issued to a `Customer` — a different table,
with its own ids. Both are valid Sanctum tokens, so every private endpoint here
sits behind `customer` middleware that insists the token's own model is a
customer. A seller's token on a customer endpoint is `403`, not a peek.

### Two doors in

| Door | Endpoint | When to use it |
|---|---|---|
| Phone + code | `POST /auth/otp` → `POST /auth/otp/verify` | The default. Creates the account on first sign-in. |
| Email + password | `POST /auth/register`, `POST /auth/login` | For shoppers who set a password. |

Both end in the same place: `{ "token": "...", "customer": { … } }`.

There is **no SMS provider wired up yet**. `POST /auth/otp` logs the code and,
outside production, returns it as `debug_code` so the app and the tests can run
end to end. When a provider is added, that one method changes and nothing else.

**The app-review number.** When the server sets `DEMO_LOGIN_PHONE` and a
six-digit `DEMO_LOGIN_CODE`, that one number signs in with that fixed code —
in production too — and is never texted. It goes through the same two calls
as everybody else (`POST /auth/otp`, then `/auth/otp/verify`), so the app needs
no special case. `debug_code` is never returned for it. Every other number is
untouched.

### Three tiers of access

| Tier | What it means |
|---|---|
| public | No token. Browsing, and the six auth endpoints (throttled 10/min). |
| optional | Browsing endpoints read a token if one is sent — that is the only reason `is_wishlisted` appears. |
| customer | Everything personal. `401` without a token, `403` with a non-customer or blocked one. |

50 of the 66 routes are in the last tier. Two of the public ones are not
browsing at all: the signed invoice link and Razorpay's webhook, both of which
are reached by signature rather than by token.

### Scoping

Every list and lookup is scoped to the token's own customer by
`ScopesToCustomer`. No endpoint takes a customer id from the caller, and
another shopper's order, address, request or cart line is a **404**, never a
`403` — the existence of someone else's data is not something to confirm.

---

## Browsing (no token needed)

| Method | Path | What it does |
|---|---|---|
| GET | `/home` | Everything the home screen draws: `banners`, categories (with their `children` and each one's `contact`), deals, top-rated, new arrivals, sellers. One call, because three round trips to paint one screen is two too many. |
| GET | `/categories` | The tree — parents with their children and product counts. |
| GET | `/products` | The listing. Search, filter, sort, paginate. |
| GET | `/products/suggestions?q=` | Type-ahead. Silent under two characters. |
| GET | `/products/{id-or-slug}` | The product page. |
| GET | `/products/{id}/reviews` | Published reviews, newest first. |
| GET | `/sellers/{vendor}` | A storefront and its listings. Approved stores only. |
| GET | `/products/filters` | The filter sheet, counted against the catalogue this search actually leaves. |
| GET | `/reference` | Payment methods, couriers, cancellation/refund reasons, refund methods, return window, and `states` for the address form. |
| GET | `/states` | Every state and union territory: `[{ "name": "Bihar", "is_union_territory": false }, …]`. |
| GET | `/cities?state=` | The towns of one state, alphabetical: `{ "state": "Tamil Nadu", "data": ["Chennai", …] }`. `state` any case; `422` if it is not one. |
| GET | `/serviceability?pincode=` | Whether anybody delivers there, and whether cash is one of the ways. |
| GET | `/app-config` | Store name, currency, support contacts, the "sell with us" link, and which legal pages exist. |
| GET | `/support/config` | Chat, phone, hours and the answered questions. |
| GET | `/legal`, `/legal/{slug}` | `terms`, `privacy`, `returns`, `licenses`, `grievance-officer`. |

**Only `active`, published products are visible** — by id, by slug, by search
or by category. A draft is a 404 however it is reached.

### Banners, and the words around the shopping

`banners` on `/home` carries `title`, `subtitle`, `image_url`,
`deeplink_route`, `deeplink_params` and `sort_order`. The route name is the
**app's own** — the marketplace carries the instruction without pretending to
know the app's navigation. A banner with dates takes itself down; the list is
empty until an admin adds one.

`/support/config` gives `chat_enabled` (true only where there is a URL behind
it), `chat_provider`, `chat_session_url`, `phone`, `email`, `hours` and
`faq[]`. `/legal/{slug}` gives `title`, `body` and `updated_at` for one of
`terms`, `privacy`, `returns`, `licenses`, `grievance-officer` — and **404s
until somebody has written it**, which is better than a blank screen under a
legal title. `/legal` lists the ones that exist, and `/app-config` carries the
same list plus `seller_onboarding_url`.

### Tiles without a photograph

Every product carries `emoji` and every category carries `icon`, always
filled — an admin's own choice where they set one, otherwise a glyph read off
the name. The same `emoji` appears on basket lines, order lines and the items
on a return, so **no client needs a lookup table of its own**. A card draws
`image` when it has one and falls back to the glyph when it does not; neither
field is ever null.

### Call and WhatsApp beside a category

Every category, on `/home`, `/categories` and anywhere else a category is
returned, carries `contact`. It is `null` when nobody is set for it.
Otherwise it looks like this:

```json
"contact": {
  "phone": "+918267939232",
  "whatsapp": "+918267939232",
  "call_url": "tel:+918267939232",
  "whatsapp_url": "https://wa.me/918267939232"
}
```

Open `call_url` for the Call button and `whatsapp_url` for the WhatsApp
button; both are ready to hand to the OS. `whatsapp` is the calling number
unless the admin set a different one. Draw **no buttons** when `contact` is
`null`. The numbers are set per category in the admin panel and can change at
any time, so never keep a copy in the app.

Most numbers belong to sub-categories (Cookware, Skincare), not the five
parents, which is why `/home` now sends each parent's `children` too.

### `GET /products` — the filters

| Parameter | Notes |
|---|---|
| `q` | Matches name, brand and short description. |
| `category_id` | The category **and everything under it**. Tapping a parent means the whole family. |
| `vendor_id`, `brand` | |
| `min_price`, `max_price` | |
| `min_rating` | 0–5. |
| `min_discount` | Percent off the compare-at price. |
| `in_stock` | Counts backorderable products as in stock. |
| `assured` | Products from a store the marketplace has vouched for. |
| `cod` | Products from a store that takes cash — **and** only while the marketplace still offers a pay-on-delivery method. With it switched off in the panel this matches nothing, rather than promising cash it will not take. |
| `sort` | `relevance` (default), `price_low`, `price_high`, `rating`, `discount`, `newest`. An unknown value is a `422`, not a silent fallback. |
| `per_page` | 1–60, default 20. |

Paginated in Laravel's standard envelope — `total`, `per_page`, `current_page`,
`last_page` alongside `data`. Send a token and every card gains
`is_wishlisted`; without one the field is absent rather than a misleading
`false`.

Every card carries `id`, `slug`, `name`, `brand`, `image`, `emoji`, `price`,
`mrp`, `discount_percent`, `rating`, `ratings_count`, `in_stock`, `assured`,
`cod_available` and `vendor`.

### `GET /products/filters` — the sheet, not a guess

Takes **every parameter `/products` takes** and answers what the filter sheet
should offer for that search: `price_ranges`, `rating_ranges`,
`discount_ranges`, `sellers`, `brands`, `boolean_filters` and `sorts`, each
option carrying a `count`, plus the `total` the current filters leave.

Each facet is counted with every filter **except its own**. Picking one seller
narrows the listing but not the seller list — otherwise the sheet would close
around a single choice with no way back.

### `GET /products/{id}` — options vs variants

Variants come back twice, on purpose:

- `options` — one entry per attribute (Size, Colour) with each value and
  whether anything is left of it. This is what the pickers draw.
- `variants` — the combinations that actually exist, with their own price and
  stock. This is what a chosen pair resolves to.

The app never has to work out which combinations exist.

---

## The basket

`GET /cart` · `POST /cart/items` · `PATCH /cart/items/{item}` ·
`DELETE /cart/items/{item}` · `DELETE /cart` ·
`POST /cart/items/{item}/save-for-later` · `POST /cart/items/{item}/move-to-cart` ·
`GET /cart/coupons` · `POST /cart/coupon` · `DELETE /cart/coupon`

**Every one of these answers with the whole basket, priced.** Adding a line
moves the total, the coupon's worth and whether delivery is still free;
returning just the line that changed would leave the app guessing at the rest.

```json
{ "data": {
  "id": 12,
  "selected_address": { "id": 4, "label": "Home", "first_name": "Priya",
                        "city": "Chennai", "postcode": "600090" },
  "available_coupon_count": 3,
  "coupon": { "code": "FIRST100", "discount": 100, "covers_shipping": false },
  "totals": { "items_count": 3, "mrp_total": 11497, "subtotal": 9000,
              "saved_on_mrp": 2497, "discount_total": 100,
              "shipping_total": 0, "tax_total": 445, "grand_total": 9345 },
  "shipping_options": [ … ],
  "groups": [ { "vendor": { "id": 1, "name": "Meera Textiles" },
                "items_count": 2, "subtotal": 6000, "items": [ … ] } ],
  "saved_for_later": [ … ]
} }
```

Things worth knowing:

- **`selected_address` is the address strip**, so the cart screen does not have
  to call `GET /checkout` to draw it. It is the same address checkout will
  pre-select — see [Where a basket is heading](#where-a-basket-is-heading).
- **`available_coupon_count`** is how many rows `GET /cart/coupons` will
  return. The count and the sheet cannot disagree.
- **Lines are grouped by seller.** A basket across two stores is normal and
  ships as two parcels; nothing may treat the first line's vendor as "the"
  vendor of the order.
- A line carries `in_stock` and `available`, so the cart can say "only 2 left"
  before the shopper reaches payment and gets refused.
- Quantity is capped at 10 per line.
- A variable product cannot be added without a variant — `422` on
  `product_variant_id`.
- **Save for later** keeps the line on the basket rather than moving it to the
  wishlist, so the chosen size survives. Saved lines are not bought at
  checkout.
- Coupons: `flat`, `percent` and `free_shipping`. Under the minimum spend the
  apply is `422` and the message names the shortfall. `GET /cart/coupons`
  judges every live code against the current basket, so the screen can show
  "add ₹400 more to use this" without trying it.
- **A code that would take nothing off is refused, not applied.** A
  `free_shipping` coupon on a basket already over the free-delivery threshold
  saves nothing, and accepting it looks exactly like a broken checkout — so it
  is a `422` naming the reason, and `GET /cart/coupons` marks the row
  `usable: false` with the same words.
- The applied coupon carries `discount` (off the items), `shipping_discount`
  (off delivery) and `savings` — the two added up. **`savings` is the figure
  the "you saved" line should quote**; `discount` alone misses a free-shipping
  code entirely. `totals.shipping_full_total` is what delivery would have cost
  without it.
- A guest basket built before sign-in can be handed over with an
  `X-Cart-Token` header on the first authenticated call; it is merged into the
  shopper's own basket and then deleted.

---

## Checkout

`GET /checkout` is the review screen: addresses, delivery choices, ways to pay,
and what the combination costs. `POST /orders` places the order.

### Where a basket is heading

`GET /checkout` answers with both `selected_address_id` and the whole
`selected_address`, decided by one rule — used by the cart strip too, so the two
screens cannot disagree:

1. `address_id` on the request, if it names one of the shopper's own;
2. the address already chosen for this basket;
3. the default shipping address (`is_default_shipping`);
4. whatever exists.

**Passing `address_id` is what "choosing" means.** It is remembered on the
basket, so it survives the app being closed and `GET /cart` shows the same one.

### Delivery options come display-ready

```json
{ "code": "standard-delivery", "name": "Standard delivery", "rate": 0,
  "price_label": "FREE", "eta_label": "Arrives 4–6 Sep",
  "note": "Free over ₹999", "delivery_days_min": 4, "delivery_days_max": 6 }
```

`price_label`, `eta_label` and `note` are the strings the row draws. The day
counts are still there for anything that would rather compute its own, but the
labels are the API's answer — clients building their own from `delivery_days_*`
is how the checkout screen and the order screen ended up promising different
days for one parcel. `note` is `null` when there is nothing to add.

`full_rate` is the same option before any coupon, which is what makes a
free-shipping code's worth arithmetic rather than a guess.

**Only rates whose basket-value band fits are offered.** A rate carrying
`min_order_amount` / `max_order_amount` in the admin panel is left out of the
list when the basket falls outside it. If nothing at all fits the address, free
standard delivery (3–7 days) is the fallback, so an order can always be taken.

### Ways to pay, and when cash is not one

Each method carries `is_available` and, where it is false, an
`unavailable_reason`. Two things can cause it: **a seller in the basket who does
not handle cash**, and **a pincode the courier will not collect cash from** —
plenty of Indian pincodes take prepaid and not COD. The seller's refusal is
named first, because it is the one a shopper can act on by shopping elsewhere.

Grey the option out and show the reason — an option that vanishes reads as a
bug, one with a sentence beside it reads as an answer.

The screen is not the rule: `POST /orders` refuses a pay-on-delivery method for
either case with a `422` on `payment_method`, so an older build cannot place an
order that would fail at the courier days later.

### Whether it can get there at all

`GET /checkout` carries a `delivery` block for the chosen address:

```json
{ "serviceable": true, "cod_available": false, "checked": true, "carrier": "Delhivery" }
```

`GET /serviceability?pincode=600090` asks the same question **without an
account**, which is what a product page needs — a shopper checks a pincode long
before there is a basket. It answers `serviceable`, `cod_available`,
`prepaid_available`, `checked`, `carrier` and a ready-made `message`.

**`checked` is the field that matters.** False means no courier could be asked,
not that the answer was no; everything else reads `true` so the checkout stays
open, and `message` is `null`. Show nothing in that case — a promise nobody
verified is worse than silence. Only act on `serviceable: false` when `checked`
is `true`.

Answers are cached for twelve hours, so asking on every product view is fine.

### Ways to pay

Each method carries `icon` (an emoji — the admin's own, or one derived from the
code) and `is_pay_on_delivery`, so nothing has to match on code spellings to
know whether a gateway needs opening.

**`flow` says what happens after `POST /orders` with that method**, so the app
branches on one field:

| `flow` | Means | After `POST /orders` |
|---|---|---|
| `cod` | Cash on delivery. | Done. Show the confirmation. |
| `gateway` | Paid online through the gateway named in `gateway` (`razorpay`, `cashfree`). | `POST /payments/create-intent`, open that SDK, then `POST /payments/verify`. |
| `none` | No gateway is switched on, so the order is marked paid when it is placed. | Done. Nothing opens. |

`gateway` is `null` for `cod` and `none`. The same fields come on
`GET /checkout`, `GET /reference` and `GET /payments/config`; only checkout
also says whether *this* basket and pincode take cash (`is_available`).

```json
{ "code": "upi", "name": "UPI", "icon": "⚡", "is_pay_on_delivery": false,
  "flow": "gateway", "gateway": "razorpay", "is_available": true, "unavailable_reason": null }
```

```
POST /orders
{ "address_id": 4, "payment_method": "upi", "shipping_code": "standard",
  "note": "Leave with the neighbour" }
```

- **The quote is re-run server-side at the moment of writing.** The client's
  arithmetic is never trusted, so a price that moved while the app sat open is
  caught here rather than sold at the stale figure.
- Anything that cannot be shipped stops the order with `422` and a message
  naming the line — nothing is half-sold.
- So does a product that has **come off sale** since it went in the basket —
  archived by its seller, or waiting on the marketplace to re-price it. The
  `422` is on `items` and names the product: "… is no longer available. Remove
  it to continue."
- `payment_method` is a **code from `/reference`**, not free text. The order
  records the label the shopper saw. What happens to `payment_status` next
  depends on whether a gateway is switched on in the admin panel — see
  [Paying](#paying).
- One basket across two sellers becomes **one order with two sets of lines**,
  each line carrying its own vendor and its own split between seller and
  marketplace. None of that is in the shopper's response.
- Stock comes down, the coupon's `used_count` goes up, the basket is emptied
  (saved-for-later survives), and every seller involved is notified with their
  own share rather than the shopper's total.

Commission never appears in a customer response. It is between the marketplace
and the seller.

---

## Paying

| Method | Path | Tier | |
|---|---|---|---|
| GET | `/payments/config` | open | Which gateway is switched on, its publishable key, and every payment method with the `flow` it leads to. |
| POST | `/payments/create-intent` | customer | Opens a payment for an order that is waiting for one. |
| POST | `/payments/verify` | customer | Settles it from what the gateway's SDK handed the app. |
| POST | `/payments/webhook/{gateway}` | signature | Settles it from the gateway's own account of events. `razorpay` or `cashfree`. |

**Which gateway takes the money is decided in the admin panel**, under
Payment methods → Payment gateways. Each gateway the code can speak (Razorpay,
Cashfree) has its keys typed in there, stored encrypted, and **at most one is
switched on at a time**. Switching takes effect on the next request; no
deploy, no app release.

With **none** switched on the marketplace behaves as it always has: anything
but cash on delivery is marked paid the moment it is placed. With one on, an
online order is written `status: pending, payment_status: pending` and waits
for a real capture, because nothing should be packed against money that has
not arrived.

### `GET /payments/config`

Open, no token. Call it at app start (or read the same block as
`payment_gateway` on `GET /checkout`) to know which SDK to load:

```json
{ "data": { "enabled": true, "gateway": "razorpay", "name": "Razorpay", "mode": "live",
            "config": { "key": "rzp_live_XXXXXXXX" },
            "methods": [
              { "code": "cash-on-delivery", "name": "Cash on Delivery", "icon": "💵",
                "is_pay_on_delivery": true, "flow": "cod", "gateway": null,
                "is_available": true, "unavailable_reason": null },
              { "code": "upi", "name": "UPI", "icon": "⚡",
                "is_pay_on_delivery": false, "flow": "gateway", "gateway": "razorpay",
                "is_available": true, "unavailable_reason": null } ] } }
```

The examples below leave `methods` out for brevity; it is always there.

```json
{ "data": { "enabled": true, "gateway": "cashfree", "name": "Cashfree", "mode": "test",
            "config": { "environment": "SANDBOX" } } }
```

```json
{ "data": { "enabled": false, "gateway": null, "name": null, "mode": null, "config": null } }
```

- `methods` is not checked against a basket, so `is_available` is always
  `true` here. Whether this basket and this pincode take cash is answered by
  `GET /checkout`. See [Ways to pay](#ways-to-pay) for what `flow` means.
- **`config` never carries a secret.** Razorpay's key ID is publishable by
  design; Cashfree's SDK needs no key on the phone at all. Key secrets and
  webhook secrets never leave the server.
- Do not cache it for long. An admin can switch gateways at any moment, and
  `create-intent` always answers with the gateway actually used.

### The flow

Orders carry `payment_required: true` while they are waiting for money.

```
POST /orders                     → 201, data.payment_required = true
POST /payments/create-intent     → 201, { gateway, checkout, amount, … }
   … open the SDK named by `gateway`, passing `checkout` …
POST /payments/verify            → 200, the order, now paid
```

`create-intent` answers:

```json
{ "data": {
    "gateway": "razorpay", "mode": "live",
    "key": "rzp_live_XXXXXXXX", "gateway_order_id": "order_Nx…",
    "order_number": "#1043", "amount": 700.0, "amount_in_paise": 70000, "currency": "INR",
    "name": "CFO Market", "description": "Order #1043",
    "prefill": { "name": "Priya Nair", "email": "priya@example.com", "contact": "9876543210" },
    "checkout": { "key": "rzp_live_XXXXXXXX", "order_id": "order_Nx…", "amount": 70000, "currency": "INR",
                  "name": "CFO Market", "description": "Order #1043", "prefill": { … } } } }
```

**`checkout` is exactly what that gateway's SDK wants**, so pass it through
rather than assembling it:

| `gateway` | `checkout` | Then call `verify` with |
|---|---|---|
| `razorpay` | `key`, `order_id`, `amount` (paise), `currency`, `name`, `description`, `prefill` → Razorpay Checkout `options` | `razorpay_order_id`, `razorpay_payment_id`, `razorpay_signature` from the success callback (or just `order_number` / `order_id`) |
| `cashfree` | `payment_session_id`, `order_id`, `environment` (`SANDBOX`/`PRODUCTION`) → Cashfree SDK session | `order_number` or `order_id` only |

**Naming the order.** `create-intent` and the order-number form of `verify`
take `order_number` (`1043`, with or without the `#`) or `order_id` (the order's
`id`). When both are sent, the number wins. Neither is a `422` on
`order_number`.

- **`amount` is what is left to pay after store credit**, not `grand_total`.
  An order where credit paid ₹300 of ₹1,000 opens a ₹700 payment.
- `key` and `gateway_order_id` stay at the top level for builds that read them
  there. `key` is `null` for a gateway without one (Cashfree).
- **Repeating `create-intent` on the same unpaid order returns the attempt
  already open**, not a second one. Backing out of the gateway sheet and tapping
  Pay again is ordinary, not a new order. If the admin switched gateway in
  between, the next tap opens the new gateway instead.
- Razorpay's `verify` is believed straight away if `razorpay_signature` is the
  HMAC of `order_id|payment_id` under the key secret. **If the signature is
  missing or does not match, the server asks Razorpay itself** for the
  payments on that order, under its own secret. A payment captured for the full
  amount settles the order, so a shopper who really paid is not stranded by
  the app passing back the wrong strings. An authorised one is a `422` with
  *"The payment has not been received yet."* (retry, or let the webhook settle
  it). Only when Razorpay has nothing to back the claim is it a `422` on
  `razorpay_signature` (*"That payment could not be verified."*), with the
  attempt recorded as failed.
- Pass `checkout` to Razorpay Checkout unchanged. Without its `order_id`,
  Razorpay takes a payment against no order, hands back no signature, and the
  server has nothing to settle it from.
- Cashfree hands back nothing signed, so `verify` with `order_number` makes
  the server ask Cashfree whether the order is `PAID`. Still waiting (the
  shopper is in their UPI app) is a `422` on `order_number` with *"The payment
  has not been received yet."* — retry after a few seconds, or let the webhook
  settle it.
- A payment opened through one gateway still settles through it after an
  admin switches to another, and its webhook is still believed.
- The webhooks are public because a gateway carries no token, and trusted only
  because the body is signed: Razorpay with the webhook secret
  (`X-Razorpay-Signature`), Cashfree with the secret key
  (`x-webhook-signature` over `x-webhook-timestamp` + body). Unsigned is `401`.
  They are also what saves an order when the app dies between paying and
  saying so. The URL to paste into each gateway's dashboard is shown in the
  admin panel.
- **The two settling paths race each other and that is fine.** Capture is
  idempotent: whichever arrives second changes nothing, and a replayed webhook
  writes no second payment event.
- A paid order carries `transaction_id`, the gateway's payment id, which is
  the receipt number the payment card shows.

---

## Orders

| Method | Path | Notes |
|---|---|---|
| GET | `/orders?filter=` | `all`, `open`, `delivered`, `cancelled`. |
| GET | `/orders/{number}` | `1043` or `#1043` — both spellings work. |
| GET | `/orders/{number}/track` | The whole tracking screen in one call. |
| GET | `/orders/{number}/invoice` | A signed, seven-day link to the order summary. |
| GET | `/orders/{number}/invoices` | The tax invoices, one per seller. May be empty. |
| POST | `/orders/{number}/reorder` | Puts the lines back in the basket and hands the basket back. |

An order carries `status_label` ("Being packed", "On the way"), its `sellers`,
a `timeline` built from its own timestamps, and `can_cancel` / `can_return` so
the app never offers a button the API will refuse. `has_pending_cancellation`
is `true` while a cancellation the shopper asked for waits for the seller.

The timeline is filtered to what a shopper may read — staff and seller notes
stay internal.

### Display-ready fields on an order

| Field | |
|---|---|
| `eta` | "Arriving 4–6 Sep", "Delivered 2 Sep", or `null` once it is called off. Frozen at checkout from the delivery option the shopper chose, so it is the date they were promised — not one recomputed off rates that have moved since. |
| `transaction_id` | The gateway's payment id. `null` on cash on delivery and until capture. |
| `payment_icon` | The glyph for the method the order recorded. |
| `payment_required` | Whether a gateway still has to be opened for it. |
| `invoice_url` | The same signed link `GET /orders/{number}/invoice` returns. |
| `help` | `sellers[]` (id, name, phone, email), `seller_phone` — filled in **only** where the order has exactly one seller — plus `support_email`, `support_phone` and `chat_url` from the admin panel. |

`help.seller_phone` is null on a two-seller order on purpose: "the seller" of a
shared basket does not exist, and the app should offer the list.

### `GET /orders/{number}/track`

Everything the courier screen draws, so it no longer needs this call *and*
`GET /orders/{number}`:

```json
{ "data": {
  "eta": "Arriving Mon, 1 Sep",
  "carrier": { "code": "delhivery", "name": "Delhivery",
               "support_phone": "1800 103 6354",
               "tracking_url": "https://…/TRK-88213" },
  "tracking_number": "TRK-88213",
  "progress_step": 3, "progress_total": 5,
  "milestones": [ { "key": "picked_up", "title": "Picked up from the seller",
                    "subtitle": "Meera Textiles, Chennai",
                    "at": "2026-08-31T09:41:00+00:00",
                    "done": true, "current": false } ],
  "support_phone": "1800 103 6354",
  "eta_label": "Arriving Mon, 1 Sep",
  "events": [ { "key": "picked_up", "label": "Picked up from the seller",
                "description": "Meera Textiles, Chennai", "location": "Chennai",
                "happened_at": "2026-08-31T09:41:00+00:00", "state": "done" } ],
  "items": [ … ], "sellers": [ … ], "steps": [ … ]
} }
```

- `events` is `milestones` in the shape a timeline draws: one `state` per row —
  `done`, `current` or `pending` — instead of a flag to combine with a
  position, plus the `location` the parcel was in where the marketplace knows
  it. Use whichever fits; they describe the same steps.
- `support_phone` is lifted out of `carrier` as well, because "call courier" is
  one tap and should not have to walk an object that is `null` until somebody
  collects the parcel.

- `done` is only ever true of something that actually happened, and **"Out for
  delivery" now reaches `done` on the morning it happens** — the courier reports
  its own scans, so the step no longer has to wait for the parcel to arrive to
  be filled in. Its `at` stays `null`: the scan says the state, not the minute.
- **A delivery that was tried and failed says so.** The `out_for_delivery` row's
  description becomes "Delivery was attempted and could not be completed". A
  shopper who thinks a parcel is still on its way does not answer the phone to
  the courier.
- **A parcel coming back replaces "Delivered" rather than sitting above it.**
  Where the courier has started a return, the last row is `returning` — "On its
  way back to the seller", or "Returned to the seller" once it lands — and there
  is no `delivered` row at all. A hollow "Delivered" underneath would read as
  "still coming".
- `current` marks the step the parcel is sitting on; `progress_step` is how many
  are done, which is how many segments of the bar to fill.
- A cancelled order stops at "Order cancelled" instead of pretending the rest is
  still coming.
- `steps` is the original four-key array, kept so nothing that reads it breaks.

### `POST /orders/{number}/reorder`

Partial success is the normal case, not an error — always `200` unless the order
itself is a 404.

```json
{ "added":   [ { "cart_item_id": 101, "product_id": 55, "product_variant_id": 12,
                 "name": "Kashmiri wool shawl", "requested_quantity": 2,
                 "quantity": 1, "status": "partial",
                 "warning": "Only 1 of 2 could be added." } ],
  "skipped": [ { "product_id": 77, "product_variant_id": 18, "variant_id": 18,
                 "name": "Old item", "reason": "out_of_stock",
                 "message": "Out of stock" } ],
  "cart":    { … exactly what GET /cart returns … },
  "cart_count": 3 }
```

- The original variant is restored, not just the product.
- Quantity is kept where the shelf allows it and trimmed where it does not;
  `status` is then `partial` and `warning` says so.
- `reason` is a **code** to branch on — `out_of_stock`, `inactive_product`,
  `variant_missing`, `seller_unavailable` — and `message` is the sentence to
  show. Show `message`; matching on English is how this went wrong before.
- **The whole basket comes back**, plus `cart_count` for a client that only
  wants the badge, so the cart is right the moment the call returns.

### Store credit at checkout

`GET /checkout` carries a `wallet` block:

```json
{ "balance": 5000.0, "applicable": 900.0, "covers_order": true, "remaining_to_pay": 0.0 }
```

`applicable` is what this basket would actually spend, not the balance —
showing the larger number and then charging differently is how a checkout loses
trust. `covers_order` is what lets an app hide the payment methods entirely.

`POST /orders` takes **`use_wallet`** (boolean, default false). Money the
shopper is owed is not spent on their behalf unless they ask.

- Credit is applied to the whole order — delivery and tax included — because it
  is money the marketplace already owes, not a discount on the goods.
- Credit covering the whole order **settles it outright**: `payment_status` is
  `paid` on placement, whatever `payment_method` was sent for the remaining
  zero, and no gateway is opened.
- Where credit covers everything, a seller who refuses cash and a pincode that
  refuses cash **no longer block the order** — nobody is collecting anything at
  the door.
- `totals.wallet_amount` on the order says how much of it credit paid for. An
  app that omits it shows a card charge that never happened.
- Lapsed credit cannot be spent, and two checkouts at once cannot spend the
  same balance twice.

**Refunds go back the way they came.** The part of an order paid with credit
returns to the balance whatever method the marketplace picks for the rest — a
card that was never charged cannot be refunded to. Two refunds on one order
cannot return the credit twice.

### Reorder and prices that moved

Each entry in `added` now carries `price_changed`, `previous_price` and `price`.
A price that moved is **not** a refusal: the line goes back in the basket at
today's price and says so, so an app can put "prices have changed since your
last order" above the basket rather than leaving the shopper to spot it in the
total.

### Invoices

Two endpoints, because a marketplace order has two different documents in it.

**`GET /orders/{number}/invoices` — the tax invoices.** One per seller, because
the marketplace sells nothing: each seller supplies their own goods, so each
raises their own invoice under their own GSTIN and their own consecutive series.
A basket across two stores answers with **two** documents.

```json
{
  "data": [
    {
      "number": "INV/2026-27/V12/00004",
      "seller": "Silk House",
      "seller_gstin": "33AABCU9603R1ZM",
      "issued_at": "2026-09-07T10:12:00+00:00",
      "total": 1230.0,
      "url": "https://…/api/invoices/41?expires=…&signature=…",
      "content_type": "text/html"
    }
  ],
  "meta": { "order_number": "#882549", "expires_at": "…", "count": 1 }
}
```

`data` may be **empty**, and that is an answer rather than a failure: an order
still waiting for payment, or cancelled before it was ever supplied, has had no
invoice raised against it. Render a list, not a single document — assuming one
is the mistake this endpoint exists to prevent.

A number, once issued, never changes, and neither do the names and addresses on
the document: they are copied in when it is raised, so a seller who moves
premises next March does not rewrite last April's paper.

**`GET /orders/{number}/invoice` — the order summary.** Unchanged: one page
covering the whole order, useful to a shopper reconciling a single payment.
It is *not* a tax document, and it is not the thing to print for an accountant.

Both hand back URLs that are **signed rather than token-authenticated**, so they
open in a browser, a download manager or an email client — none of which carries
the app's bearer token — and both expire after seven days.

The documents are **HTML, not PDF**: this marketplace has no PDF library, and a
print-ready page renders to PDF in one keystroke everywhere the app runs.
`content_type` says so rather than leaving anyone to guess.

---

## Cancellations and returns

Two tables, one screen. To a shopper these are one queue, so `GET /requests`
merges them and each row carries `kind`.

| Method | Path | Rule |
|---|---|---|
| POST | `/orders/{number}/cancellations` | Only while nothing has shipped. Omit `items` to cancel the whole order. |
| POST | `/orders/{number}/returns` | Only after delivery, within `RETURN_WINDOW_DAYS` (7). `items` required. |
| GET | `/requests`, `/requests/{number}` | Both kinds. |
| POST | `/requests/{number}/withdraw` | Only while still `pending`. |

- `{number}` is the order's `number` without the `#` (`/orders/1043/cancellations`),
  not its `id`. An `id` is a `404`. A raw `#` in a URL starts the fragment and
  is never sent; `%231043` also works.
- Reasons must come from `/reference` — the app must show exactly what the API
  accepts. Send the key (`ordered_by_mistake`), not the label; a label is a
  `422` on `reason`.
- **A cancellation is a request, not the cancellation itself.** It opens as
  `pending` and the seller approves it. Until then the order keeps its status
  (`processing` stays `processing`) and carries `has_pending_cancellation: true`.
  Show "Cancellation requested" from that flag, not from `status`.
- A unit already in a pending cancellation cannot be asked for again. Omitting
  `items` asks for everything not yet asked for. When nothing is left the answer
  is `422` on `order` (*"A cancellation for this order is already waiting for
  the seller."*), and the order's `can_cancel` is already `false`. Withdrawing
  the request frees the units again.
- Quantities are clamped to what is still live on the line: asking to cancel
  three of a pair returns two rather than an error.
- A cancellation on a paid order sets `refund_requested`; on cash on delivery
  there is nothing to refund.
- Withdrawing sets status `withdrawn`, a status the panels do not yet filter
  on. It is deliberately not a delete: the request happened.

Each request carries what the refund screen draws: `amount`, `method`,
`reason_label`, `note`, its `items` (with `image` and `emoji`), a `timeline` of
requested → reviewed → refunded with a `done` flag on each, and `eta` — "Back in
your account by 24 Aug" once approved, "Usually 3–5 working days once it is
approved" before that, and `null` where no money is coming back at all.

`events` carries the same steps with one `state` each (`done`, `current`,
`pending`), and the moments are named individually too: `seller_approved_at`,
`refund_issued_at`, `cancelled_at`, `withdrawn_at`. `picked_up_at` is always
`null` — no courier reports a return collection to this marketplace, and a
field that says so beats a step that never fills.

---

## Account

| Method | Path | |
|---|---|---|
| GET/PUT | `/me` | Changing the email un-verifies it; changing the phone un-verifies that. |
| PUT | `/me/password` | `current_password` required only if one is already set. Signs every other device out. |
| GET/POST/PUT/DELETE | `/addresses`, `/addresses/{id}` | `state` must be one of `/reference`'s `states` when `country` is `IN` (or absent); case is forgiven and stored as the list spells it. `city` is free text — pick it from `/cities`, but let the shopper type one the list is missing. |
| PATCH | `/addresses/{id}/default` | |
| GET/POST/DELETE | `/wishlist`, `/wishlist/{product}` | `POST` is idempotent — the heart is a toggle and a flaky tap must not be an error. |
| GET | `/reviews` | What you wrote, and what is still waiting to be rated. |
| POST | `/products/{id}/reviews` | Buyers of a delivered order only. Rating again edits the first one. |
| DELETE | `/reviews/{id}` | |
| POST | `/reviews/{id}/report` | Report somebody else's review — see below. |
| GET | `/me/summary` | Every count the account screen draws, in one call. |
| DELETE | `/me` | Closes the account and erases the personal details — see below. |
| GET/PUT | `/notification-preferences` | `push_enabled`, `order_updates`, `deals_price_drops`, `email_marketing`, `sms_order_updates`. |
| GET/POST | `/payment-methods` | The shopper's **own** saved cards, handles and wallets. |
| DELETE | `/payment-methods/{id}` | |
| PATCH | `/payment-methods/{id}/default` | |
| GET | `/wallet` | Store credit: balance, currency, when it lapses, and every movement behind it. |
| GET | `/notifications`, `/notifications/unread-count` | The list carries `unread_count` with it. |
| POST | `/notifications/{id}/read`, `/notifications/read-all` | |
| POST/DELETE | `/push/device` | FCM tokens, keyed by the token's hash. **Register one and push is delivered.** |
| GET/POST/DELETE | `/auth/devices`, `/auth/devices/{token}` | Signed-in devices. |

### Push, and what actually arrives

Registering a token on `POST /push/device` now **delivers**. Until this release
tokens were stored and never read, so an app could register, switch push on, and
be met with silence for the life of an order.

What is sent:

| `kind` | When | Preference that governs it |
|---|---|---|
| `order` | The parcel moved: on the way, arriving today, delivered, a failed attempt, coming back. Also cancelled and refunded. | `order_updates` |
| `request` | A cancellation or return was approved, declined, or the refund settled. | none — this is an answer the shopper is waiting on |
| `ticket` | Support replied. | none |
| `deal` | A broadcast written by the marketplace. | `deals_price_drops` |

**What an app must do:**

- Read `data.kind` to pick an icon, and `data.link` to route the tap. `link` is
  an **in-app route** beginning with `/`, never a web address — the app owns its
  own navigation.
- Create the Android notification channel named in `FIREBASE_ANDROID_CHANNEL`
  (`cfo_alerts` by default). Android 8+ silently drops anything whose channel it
  does not know, and that failure looks exactly like "push is broken".
- Not treat the push as the record. **Every push has a matching row in
  `GET /notifications`**, written first. A phone that was off, uninstalled or
  out of battery loses the alert and keeps the notification.

`push_enabled` is the master switch; `order_updates` and `deals_price_drops`
narrow it. Switching deals off suppresses the feed row as well as the push —
muting marketing should not mean finding it waiting in the list later. Order
updates only suppress the push: the row stays, because it is the order's
history. Turning off order updates never silences a refund decision or a support
reply; those are answers to something the shopper asked for.

Rows about the same order replace each other on the lock screen. Rows about
different orders never do.

---

The first address saved becomes the default; deleting the default promotes
whatever is left; the last one cannot be deleted, because orders have to go
somewhere.

Reviews show a first name and a last initial. Only someone who received the
item can write one, and the product's cached `rating` is rewritten on every
change because that column is what listing and search sort on.

### Saved ways to pay

`/payment-methods` is personal — what this shopper saved. `/reference` stays
the marketplace's list of what it accepts from anybody. Do not confuse them.

**A card number never reaches this API.** Tokenise with the gateway and post
back `masked_value` ("•••• 4242", "priya@okhdfc"), a `type`
(`card`, `upi`, `wallet`, `netbanking`), an optional `label`/`provider`, and
the gateway's own token as `gateway_token`. Twelve digits in a row in
`masked_value` is a `422`, whatever the field was called on the way in. A row
counts as `verified` only where a `gateway_token` came with it — saying
`verified` in the payload does not make it one.

The first method saved becomes the default. Deleting the default promotes
another, so checkout never opens on nothing.

### Reporting a review

`POST /reviews/{id}/report` with `{ "reason": "…", "details": "…" }`.

| `reason` | Shown as |
|---|---|
| `spam` | Spam or advertising |
| `offensive` | Offensive or abusive |
| `fake` | Fake or misleading |
| `off_topic` | Not about this product |
| `personal_info` | Shares personal information |
| `other` | Something else |

`details` is optional free text, up to 1000 characters. The first report is
`201`; reporting the same review again is `200` and replaces the earlier
reason — one shopper is one report, however often they tap. `404` when the
review is hidden or does not exist; `422` on `review` when it is your own
(edit or delete it instead). Throttled to 20 a minute.

```json
{
  "reported": true,
  "message": "Thanks — our team will take a look at this review.",
  "data": { "id": 12, "review_id": 40, "reason": "spam", "details": null,
            "status": "open", "created_at": "2026-11-05T10:12:00+05:30" }
}
```

The review stays up until staff decide in the admin panel (**Catalog →
Reviews**). A removed review drops out of `/products/{id}/reviews` and the
product's star average; its author still sees it under `GET /reviews`, and
editing it does not publish it again.

### Closing an account

`DELETE /me` closes the account for good:

- every token and registered device is revoked;
- name, date of birth, gender, photo and password are erased;
- saved addresses and saved payment methods are deleted, the wishlist and
  basket emptied;
- reviews the shopper wrote are deleted and the products' averages recomputed;
- the email and phone are released so the same person can sign up again — a
  fresh sign-in with that number is a brand-new, empty account.

The row itself is soft-deleted rather than removed: orders, invoices, refunds,
store credit and support tickets stay attached to it, because they are a
seller's and the tax authority's records as much as the shopper's. An order
still in flight is a `422`: there is nobody left to deliver to.

### Notification preferences

Four switches on the marketplace rather than in the phone, so a reinstall does
not turn them all back on and two devices agree. `email_marketing` is the same
flag as the profile's `accepts_marketing`.

---

## Support tickets

| Method | Path | |
|---|---|---|
| GET | `/support/tickets` | `?filter=open` for the unfinished ones. Newest reply first. |
| POST | `/support/tickets` | `subject`, `message`, `category`, optional `order_number`. |
| GET | `/support/tickets/{number}` | The thread. |
| POST | `/support/tickets/{number}/replies` | `message`. Refused on a closed ticket. |
| POST | `/support/tickets/{number}/close` | The shopper is done with it. |

`category` is one of `order`, `delivery`, `return`, `payment`, `product`,
`account`, `other` — the same keys `GET /support/config` will eventually
label. `order_number` attaches the ticket to one of **your own** orders; naming
somebody else's is a `422`, not a silent miss.

### Who answers it

A ticket goes to **one of two places**, and `audience` says which:

- **`vendor`** — send `vendor_id`, or an `order_number` whose order has a
  single seller and the seller is worked out for you. Where is my parcel, does
  this run small: the seller's to answer.
- **`marketplace`** — send neither. Refunds, payments, the account itself.

`audience_label` is the sentence to show ("The seller" / "The marketplace") and
`seller` carries the store's id and name when there is one.

**You may only write to a seller you have bought from.** Any other `vendor_id`
is a `422` — nothing here opens a channel to a stranger's inbox.

Replies from a store are attributed to **the store by name**; replies from the
marketplace come back as **"Support"**. `author_type` is `customer`, `vendor`
or `support`.

**`status` is about who the ticket is waiting on**, and `status_label` says it
in the words to put on screen:

| `status` | `status_label` | Means |
|---|---|---|
| `open` | We are looking into it | Support owes a reply |
| `pending` | Waiting for your reply | The shopper does |
| `resolved` | Resolved | Support believes it is done |
| `closed` | Closed | It is done. `can_reply` is false |

Replying to a `resolved` ticket **reopens it** — support's opinion that it is
finished does not settle it. A `closed` one cannot be reopened; open a new
ticket instead.

Staff answer as **"Support"**, never as a named person, and internal notes
between staff are filtered out in the query — there is no shape of these
endpoints that returns one.

---

## Errors

Standard Laravel shapes.

| Code | Means |
|---|---|
| 401 | No token, or it is expired or revoked. |
| 403 | The token is not a customer's, or the account is blocked. |
| 404 | Not yours, or it does not exist — the API does not distinguish. |
| 422 | Validation. `errors` is keyed by field. |
| 429 | Throttled (auth endpoints allow 10/min). |

---

## What is not built yet

Said plainly, so nobody plans around a hole:

- **One gateway, Razorpay.** Cards, UPI and net banking all go through it, and
  with no credentials configured a non-COD order is still marked paid on
  placement. No other provider is wired up.
- **SMS is built and sending; the credentials are the open question.** MSG91 is
  wired and has delivered a real code end to end — set `MSG91_AUTHKEY` and the
  driver flips to `http` on its own. Where no provider is configured the code is
  logged instead and comes back as `debug_code` outside production, so an app
  must not depend on `debug_code` being there. `sent` is `true` either way;
  `delivered` says whether the provider actually took it.
- **Saved payment methods are stored, not charged.** They are display and
  tokens; `POST /payments/create-intent` still opens a fresh intent.
- **Push is transactional only.** Order progress, cancellation and return
  decisions, support replies, plus deal broadcasts a human writes in the panel.
  Nothing is generated — no abandoned-basket nudges, no "you might also like",
  no back-in-stock alerts.
- **Invoices are HTML, not PDF.** The tax invoices themselves are now one per
  seller, as they have to be; it is the rendering that is a print-ready page
  rather than a generated PDF.
- **No HSN or SAC code on an invoice line.** Products do not carry one, and it
  cannot be invented — a seller who needs it on their invoice has to have it
  recorded against the product first.
- **Courier milestones need a courier connected.** Where Delhivery or Shiprocket
  is configured the carrier's own scans drive the timeline — pushed as they
  happen, with a fifteen-minute sweep behind them. Where neither is, the
  milestones fall back to the order's own timestamps and "Out for delivery" is
  again only reachable in hindsight.
- **Guest checkout does not exist.** A basket may be built signed out and
  merged on sign-in, but placing an order needs an account.
