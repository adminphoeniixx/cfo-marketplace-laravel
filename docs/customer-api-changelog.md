# Customer API — changelog

Every change to the customer API lands here, newest first, so an app team can
see what moved without diffing routes. The full reference stays in
[`customer-api.md`](customer-api.md), and the Postman collection is kept in
step with both.

**Rules for entries**

- One entry per dated release, newest at the top.
- Group each entry under **Added**, **Changed**, **Fixed** or **Removed**.
- Say what an app has to _do_ about it. A change nobody has to act on is worth
  one line; a breaking one gets the migration note spelled out.
- Anything marked **Breaking** must name the old behaviour as well as the new.

---

## 2026-12-18

### Added

- **`contact` on every category**, on `GET /home`, `GET /categories` and
  wherever else a category appears: `phone`, `whatsapp`, `call_url`
  (`tel:+91…`) and `whatsapp_url` (`https://wa.me/91…`), or `null` when the
  category has no number. **What an app must do:** on the home screen, show
  a Call button and a WhatsApp button beside each category whose `contact`
  is not `null`, and open the two URLs.

### Changed

- **`GET /home` categories carry `children`** (active ones, in order), as
  `GET /categories` already did. **What an app must do:** nothing, unless it
  wants to draw the sub-categories and their numbers on the home screen,
  which is where most of the numbers are.

## 2026-12-08

### Added

- **`flow` and `gateway` on every payment method**, on `GET /checkout`,
  `GET /reference` and `GET /payments/config`. `flow` is `cod` (place the order
  and stop), `gateway` (place it, then `create-intent` and open the SDK named
  in `gateway`) or `none` (no gateway on; the order is marked paid on
  placement). **What an app must do:** branch on `flow` after `POST /orders`
  instead of combining `is_pay_on_delivery` with `payment_gateway.enabled`.
  The old fields stay.
- **`methods` on `GET /payments/config`.** The payment methods, with `flow`,
  in the same shape as checkout. Not checked against a basket; checkout still
  decides whether cash is allowed. **What an app must do:** nothing, unless it
  wants the list before there is a basket.
- **`order_id` on `POST /payments/create-intent` and `POST /payments/verify`**,
  as well as `order_number`. Sending only `order_id` used to be `422` *"The
  order number field is required."* **What an app must do:** nothing; either
  now works.
- **`has_pending_cancellation` on orders.** `true` while a cancellation the
  shopper asked for waits for the seller. **What an app must do:** show
  "Cancellation requested" from this flag. `status` does not change until the
  seller approves.

### Fixed

- **A real Razorpay payment could be refused as "That payment could not be
  verified."** when the app passed back a wrong or missing
  `razorpay_signature`. The server now asks Razorpay for the order's payments
  before refusing, and settles the order if one was captured for the full
  amount. An authorised payment is `422` *"The payment has not been received
  yet."* instead of a failure. Razorpay can also be settled with just
  `order_number` / `order_id`, like Cashfree. **What an app must do:** pass
  `checkout` to Razorpay Checkout unchanged (its `order_id` above all), and
  retry `verify` after a few seconds on *"not received yet"*.
- **Cancelling twice opened two requests for the same goods.** Each tap on
  Cancel made another pending cancellation, and `can_cancel` stayed `true`.
  Units already in a pending cancellation are now held: omitting `items` asks
  only for what is left, `can_cancel` turns `false` once nothing is left, and
  asking again is `422` on `order` with *"A cancellation for this order is
  already waiting for the seller."* **What an app must do:** show that
  message; hide the button when `can_cancel` is `false`.

---

## 2026-11-05

### Added

- **`POST /reviews/{id}/report`** — `{ reason, details }`. `reason` is one of
  `spam`, `offensive`, `fake`, `off_topic`, `personal_info`, `other`;
  `details` optional, ≤ 1000 chars. `201` on the first report, `200` on a
  repeat (replaces the reason), `404` for a hidden or missing review, `422`
  on your own. **What an app must do:** point the existing Report sheet at
  this endpoint and send one of those six keys; until this deploy it 404'd.
- **App-review login.** With `DEMO_LOGIN_PHONE` + `DEMO_LOGIN_CODE` set on the
  server, that number signs in with that fixed code through the normal
  `/auth/otp` → `/auth/otp/verify` pair, in production, without an SMS.
  **What an app must do:** nothing.

### Changed

- **`DELETE /me` now erases personal data**, not only the sign-in: name, date
  of birth, gender, photo, password, saved addresses, saved payment methods,
  wishlist, basket and the shopper's own reviews. Orders, invoices and
  tickets are kept. Same request, same response. **What an app must do:**
  nothing; the confirm screen may now say the data is deleted.
- A review staff removed stays removed when its author edits it
  (`POST /products/{id}/reviews` no longer republishes it).

---

## 2026-10-31

### Added

- **`GET /payments/config`** (no token). Which payment gateway the admin has
  switched on: `{ enabled, gateway, name, mode, config }`. `config` carries
  only what the app may know — Razorpay's publishable `key`, or Cashfree's
  `environment`. Secrets never appear. **What an app must do:** read it (or
  the same block below) to decide which SDK to open; do not hardcode Razorpay
  or its key.
- **`payment_gateway` on `GET /checkout`.** The same block, so the review
  screen knows before the shopper taps Place order.
- **`checkout` on `POST /payments/create-intent`.** Exactly what the
  gateway's SDK wants, keyed by the response's `gateway`. Razorpay: `key`,
  `order_id`, `amount` (paise), `currency`, `name`, `description`, `prefill`.
  Cashfree: `payment_session_id`, `order_id`, `environment`. Also `mode`
  (`test`/`live`).
- **Cashfree as a second gateway.** `POST /payments/verify` now also accepts
  just `{ "order_number": "…" }`; the server asks Cashfree whether the order
  is paid. `422` on `order_number` means not received yet — retry, or let the
  webhook settle it.
- **`POST /payments/webhook/cashfree`**, beside the Razorpay one.

### Changed

- **The gateway is switched in the admin panel**, not the server's
  environment. At most one is on. Keys are typed into the panel and stored
  encrypted; Razorpay still falls back to `RAZORPAY_*` env keys, but only
  when its row is switched on.
- **`create-intent` asks only for what store credit left.** `amount` (and
  the amount sent to the gateway) is `grand_total − totals.wallet_amount`.
  Before this, an order part-paid with credit opened a payment for the whole
  `grand_total`. **What an app must do:** show `amount` from this response as
  the figure being charged.

### Unchanged

- The Razorpay flow an app already built still works as is: `key` and
  `gateway_order_id` stay at the top level of `create-intent`, and `verify`
  takes the same three `razorpay_*` fields. The webhook URL
  `/payments/webhook/razorpay` is the same.

## 2026-10-30

### Added

- **`GET /states` and `GET /cities?state=`.** The address form's two pickers,
  open without a token. `/states` is the same list as `/reference`'s
  `states`; `/cities` returns a state's towns (about 1,250 across India) and
  echoes `state` as the list spells it. **What an app must do:** fill the city
  picker from `/cities` once a state is chosen, and keep a "type your city"
  option — the list is the census town list, not every village, and `city` is
  still accepted as free text.

- **`states` on `GET /reference`.** All 28 states and 8 union territories,
  alphabetical: `[{ "name": "Andaman and Nicobar Islands", "is_union_territory": true }, …]`.
  **What an app must do:** build the address form's state picker from this
  list. The picker that shipped hardcoded six states, so a shopper in Bihar or
  Kerala could not save an address.

### Changed

- **`POST`/`PUT /addresses` check `state`.** For an Indian address (`country`
  `IN` or absent) `state` must be a name from `/reference`'s `states`, or the
  request is a `422` on `state`. Case and spacing are forgiven — `"tamil nadu"`
  is saved as `"Tamil Nadu"`. `state` is still optional, and `city` is still
  free text.

---

## 2026-10-29

### Changed

- **`POST /orders` refuses a product that has come off sale.** A product can
  leave the shop while it sits in a basket — archived by its seller, or sent
  back to the marketplace for re-pricing. Placing the order is now a `422` on
  `items` naming it ("… is no longer available. Remove it to continue.").
  Before, it was sold at the price it had when it went off sale. **What an app
  must do:** show the message and send the shopper back to the basket.
- Prices are now set by the marketplace rather than the seller. Nothing in the
  shopper's API changes shape: `price` and `mrp` are what they always were, and
  a product still waiting on a price is never listed.

---

## 2026-09-07 — store credit

### Added

- **`wallet` on `GET /checkout`.** `balance`, `applicable`, `covers_order`,
  `remaining_to_pay`. **What an app must do:** offer the balance as a way to
  pay, and show `applicable` rather than `balance` — a ₹5,000 balance against a
  ₹900 basket spends ₹900.
- **`use_wallet` on `POST /orders`** (boolean, default false). Credit is never
  spent unless asked for. Where it covers the whole order the order is `paid` on
  placement and no gateway opens; where it covers part, the rest is collected as
  before.
- **`totals.wallet_amount` on an order.** How much of it credit paid for. **What
  an app must do:** show it, or the order screen implies a card charge that
  never happened.
- **`price_changed`, `previous_price` and `price` on each `added` entry of
  `POST /orders/{number}/reorder`.** **What an app must do:** a price that moved
  is not a refusal — the line is in the basket at today's price. Show "prices
  have changed since your last order" rather than letting the shopper find it in
  the total.

### Changed

- **A basket fully covered by credit is no longer refused over cash.** A seller
  who does not take cash, and a pincode with no COD, both stop mattering when
  nobody is collecting anything at the door. **What an app must do:** nothing;
  fewer `422`s on `payment_method`.
- **Refunds return credit to credit.** The share of an order paid from the
  balance comes back to the balance whatever method the marketplace picks for
  the rest. **What an app must do:** nothing — `GET /wallet` simply adds up.

---

## 2026-09-07 — push

### Changed

- **Push is delivered now, not just configured.** Registering a token on
  `POST /push/device` used to store a row nothing ever read: the delivery
  channel refused anything that was not a staff login, so a shopper could
  switch push on and hear nothing for the life of an order. Tokens registered
  before this release start working without re-registering.

### Added

- **Order progress reaches the phone.** `kind: "order"` — on the way, arriving
  today, delivered, a delivery attempt that failed, a parcel coming back, plus
  cancelled and refunded. Driven by the courier's own scans where a courier is
  connected. Governed by the `order_updates` preference.
- **Decisions reach the phone.** `kind: "request"` when a cancellation or return
  is approved, declined, or the refund settles; `kind: "ticket"` when support
  replies. **Neither is governed by a preference** — a shopper who muted order
  updates has not asked to stop hearing whether we agreed to refund them.
- **Deal broadcasts.** `kind: "deal"`, written by hand in the panel and governed
  by `deals_price_drops`, which is **off by default**.

**What an app must do:**

- Route the tap with `data.link` — an in-app route beginning with `/`, never a
  URL — and pick the icon from `data.kind`.
- Create the Android channel named in `FIREBASE_ANDROID_CHANNEL` (`cfo_alerts`).
  Android 8+ drops anything whose channel it does not know, and that looks
  exactly like push being broken.
- Keep reading `GET /notifications`. **Every push has a row behind it**, written
  first — the push is the tap on the shoulder, the row is the record.
- Expect alerts about one order to replace each other on the lock screen, and
  alerts about different orders never to.

---

## 2026-09-07 — invoices

### Added

- **`GET /orders/{number}/invoices` — the tax invoices, one per seller.** The
  marketplace supplies nothing: each seller sells their own goods, so each
  raises their own invoice under their own GSTIN and their own consecutive
  series. **What an app must do:** render a **list**. A basket across two stores
  answers with two documents, and an empty `data` is a real answer — an order
  still awaiting payment, or cancelled, has had no invoice raised against it.
  Each entry carries `number`, `seller`, `seller_gstin`, `issued_at`, `total`
  and a signed seven-day `url`.

### Changed

- **`GET /orders/{number}/invoice` is now described as the order summary.**
  Nothing about it moved — same shape, same URL, same signed link on
  `invoice_url`. It is simply not the tax document, and calling it "the
  invoice" was steering apps into printing the wrong page for an accountant.
  **What an app must do:** keep it where it is for "view my order", and point
  anything labelled *invoice* or *bill* at `/invoices` instead.

---

## 2026-09-07

### Added

- **`GET /serviceability?pincode=`.** Open, no token: whether anybody delivers
  to a pincode and whether cash is one of the ways, with a ready-made `message`.
  **What an app must do:** put a pincode check on the product page. Act on
  `serviceable: false` **only** when `checked` is `true` — `checked: false`
  means no courier could be asked, everything else reads `true` so nothing
  closes, and `message` is `null`. Cached twelve hours, so asking often is fine.
- **`delivery` on `GET /checkout`.** The same answer for the chosen address:
  `serviceable`, `cod_available`, `checked`, `carrier`.

### Changed

- **Cash can now be refused by the pincode as well as by the seller.** A
  payment method's `unavailable_reason` may now read "Cash on delivery is not
  available for this pincode." **What an app must do:** nothing new — keep
  greying the option out and showing the reason. `POST /orders` refuses the same
  case with a `422` on `payment_method`, as it already did for a seller who
  will not take cash.
- **Tracking tells the truth sooner and about more.** On
  `GET /orders/{number}/track`: "Out for delivery" now reaches `done` on the
  morning it happens rather than only once the parcel arrived; a failed delivery
  attempt says so in that row's description; and a parcel the courier has
  started returning ends the timeline with a `returning` row — "On its way back
  to the seller", then "Returned to the seller" — **instead of** a `delivered`
  row. **What an app must do:** handle a timeline whose last key is `returning`
  and do not assume `delivered` is always present.

---

## 2026-09-05

### Added

- **Support tickets.** `GET`/`POST /support/tickets`,
  `GET /support/tickets/{number}`,
  `POST /support/tickets/{number}/replies` and `.../close`. The help screen
  could offer answers, a phone number and a chat link; anything an FAQ did not
  cover became a call nobody wrote down. A ticket can be attached to one of
  your own orders, `status_label` is the sentence to put on screen, and
  replying to a resolved ticket reopens it. Staff answer as "Support", and
  internal notes never leave the panel. 85 endpoints now.
- **A ticket now has an audience.** `POST /support/tickets` takes an optional
  `vendor_id` — or works the seller out from `order_number` where the order has
  one — and the ticket goes to that store rather than to the marketplace.
  Send neither and it goes to the marketplace as before. Responses carry
  `audience`, `audience_label` and `seller`. **What an app must do:** offer the
  seller as the recipient on anything about a parcel or a product; you may only
  name a seller the shopper has bought from. A store's replies are attributed
  to the store by name, so `author_type` is now `customer`, `vendor` or
  `support`.

---

## 2026-09-04 (later)

The app team's second gap list: everything the app was still drawing from its
own source, plus the account screen's counts. 82 endpoints now.

### Added

- **`GET /products/filters`.** The filter sheet, counted against the catalogue
  the current search actually leaves: price bands, star ranges, discount
  ranges, sellers, brands, the boolean chips and the sort list, each option
  with a `count`. Each facet is counted with every filter *except its own*, so
  picking one seller narrows the listing but not the seller list. **What an app
  must do:** stop shipping filter chips; draw whatever this returns.
- **`assured` and `cod` filters, and they are real.** Both live on the store —
  "Assured" is the marketplace's badge, granted in the panel, and a seller who
  will not take cash says so once. `cod` also asks whether the marketplace is
  still offering a pay-on-delivery method: with it switched off the chip
  matches nothing rather than promising cash nobody will take. Product cards
  gained `assured` and `cod_available`, and `vendor.is_assured`.
- **`banners[]` on `GET /home`** — `title`, `subtitle`, `image_url`,
  `deeplink_route`, `deeplink_params`, `sort_order`. Dated, so a sale takes
  itself down. Managed in the panel under **App content**.
- **`GET /app-config`, `GET /support/config`, `GET /legal`,
  `GET /legal/{slug}`.** All open, no token. Support config offers chat only
  where there is a URL behind it; a legal page 404s until somebody writes it,
  and carries `updated_at`, which is half the point of a policy.
- **`GET /me/summary`** — every count the account screen draws, in one call:
  orders, spend, wishlist, usable coupons, reviews written and still to write,
  addresses, devices, requests.
- **`GET`/`PUT /notification-preferences`** — `push_enabled`, `order_updates`,
  `deals_price_drops`, `email_marketing`, `sms_order_updates`. Kept on the
  marketplace, so a reinstall no longer turns them all back on.
  `email_marketing` is the profile's `accepts_marketing` under the name the
  screen uses.
- **`DELETE /me`.** Revokes every token and device, releases the email and
  phone, soft-deletes the row. An order still in flight is a `422`.
- **Saved ways to pay**: `GET`/`POST /payment-methods`,
  `DELETE /payment-methods/{id}`, `PATCH /payment-methods/{id}/default`. **The
  card number never reaches this API** — tokenise with the gateway and post
  back a masked value plus the token; twelve digits in a row is a `422`. Not to
  be confused with `/reference`, which is what the marketplace accepts from
  anybody.
- **`GET /wallet`** — store credit as a ledger: balance, currency, when it
  lapses, and every movement behind it. A refund settled to store credit now
  lands here; the panel used to say "refunded" while the wallet said zero.
- **`events[]` on `GET /orders/{number}/track` and `GET /requests/{number}`** —
  the same steps with one `state` each (`done`, `current`, `pending`) instead
  of a flag to combine with a position. Tracking events carry `location`; the
  track payload also gained `support_phone` and `eta_label`, and a request
  gained `seller_approved_at`, `refund_issued_at`, `cancelled_at`,
  `withdrawn_at` (and `picked_up_at`, always null — no courier reports a
  return collection).
- `cart_count` on `POST /orders/{number}/reorder`.
- **`is_available` / `unavailable_reason` on every payment method** returned by
  `GET /checkout`. A seller who does not take cash now greys cash on delivery
  out with the reason beside it, and `POST /orders` refuses that method for
  such a basket with a `422` rather than letting a courier find out at the
  door.
- Admin: an **App content** screen (banners, help answers, legal pages),
  **Marketplace Assured** and **cash on delivery** toggles per vendor, and
  support hours / chat provider / seller-onboarding link in settings.

### Changed

- **Breaking — `skipped[].reason` on reorder is now a code**, not a sentence:
  `out_of_stock`, `inactive_product`, `variant_missing`, `seller_unavailable`.
  **Migration:** show `message`, which carries the old wording.
- **Login codes are texted where a provider is configured** (`MSG91_AUTHKEY`
  plus `MSG91_TEMPLATE_ID`, which flips the driver to `http` on its own), and
  `debug_code` then stops coming back. `POST /auth/otp` gained `delivered`,
  which says whether the provider took it; `sent` stays `true` either way,
  because telling a caller which numbers are registered helps whoever is
  probing more than it helps the shopper.

### Fixed

- **`POST /auth/reset-password` was a 500, always.** The reset wrote a
  `remember_token` and `customers` has no such column, so every password reset
  died on the one screen a locked-out user cannot retry their way out of.
- The login code was written to the **production** log in plaintext. It no
  longer is.

---

## 2026-09-04

Closing the gap list the app team raised: everywhere the shopper app was
hardcoding something the server knew, plus the four holes the first release
named as "not built yet". 66 endpoints now.

### Added

- **Payments, for real.** `POST /payments/create-intent`,
  `POST /payments/verify` and `POST /payments/webhook/razorpay`. Configure
  `RAZORPAY_KEY_ID` / `RAZORPAY_KEY_SECRET` / `RAZORPAY_WEBHOOK_SECRET` and an
  online order is written `pending` and waits for a real capture; leave them
  unset and nothing changes from before. Orders gained `transaction_id`,
  `payment_required` and `payment_icon`. **What an app must do:** after
  `POST /orders`, check `data.payment_required` — if true, open an intent,
  show Razorpay Checkout, then post `verify`. The webhook settles the same
  order if the app dies in between, and capture is idempotent either way.
- **Invoices.** `GET /orders/{number}/invoice` returns a signed seven-day URL
  to a print-ready HTML invoice, and every order carries the same link as
  `invoice_url`. The prototype's "download invoice" now has an API behind it.
- **`GET /cart` answers the whole cart screen.** `selected_address` (so the
  address strip no longer costs an extra `GET /checkout`) and
  `available_coupon_count` (so "3 offers available" is not a constant in the
  app). The count is exactly how many rows `GET /cart/coupons` returns.
- **Delivery options come display-ready**: `price_label` ("FREE", "₹99"),
  `eta_label` ("Arrives 4–6 Sep") and `note` ("Free over ₹999"), on both
  `/cart` and `/checkout`. `delivery_days_min`/`max` are unchanged and still
  there.
- **`icon` on payment methods** (and `is_pay_on_delivery`), on `/reference` and
  `/checkout` alike — the app's local code→emoji map can go. Admin-settable,
  with a sensible glyph derived from the code where it is not set.
  `/reference` couriers also gained `tracking_url`.
- **`emoji` on products, basket lines, order lines and return items; `icon` on
  categories.** Always filled. Both are admin-settable on a category, derived
  from the name otherwise.
- **`eta` on orders** — "Arriving 4–6 Sep" — frozen at checkout from the option
  the shopper chose, not recomputed later. Orders gained `eta_min_at` /
  `eta_max_at` for it.
- **`help` on orders**: the sellers with their phone numbers, plus the
  marketplace's support email, phone and chat link. `seller_phone` is filled in
  only where the order has exactly one seller — a shared basket has no "the
  seller".
- **`GET /orders/{number}/track` answers the whole screen**: a `carrier` object
  with `support_phone` and `tracking_url`, `eta`, `progress_step`,
  `progress_total`, `milestones[]` with `subtitle`/`done`/`current`, the
  `items` in the box and their `sellers`. The screen no longer needs to call
  `/orders/{number}` as well.
- **`eta` and `timeline` on cancellations and returns**, and `image`/`emoji` on
  their items.
- **What a coupon is actually worth.** The applied coupon now carries
  `shipping_discount` and `savings` (items + delivery), and `totals` gained
  `shipping_full_total`. **What an app must do:** quote `coupon.savings` on the
  "you saved" line — `discount` alone reads as ₹0 for a free-shipping code.
  `GET /cart/coupons` rows gained the same two fields.
- Admin: a **support chat link** setting, an **icon** field on payment methods
  and on categories.

### Changed

- **Breaking — `POST /orders/{number}/reorder`.** `added` was a count and is now
  a list of what went in (`cart_item_id`, `name`, `quantity`,
  `requested_quantity`, `status`, `warning`); `skipped` was a list of names and
  is now a list of objects with a `reason`. The response also carries `cart` —
  the full `GET /cart` payload — so the badge and totals are right immediately.
  **Migration:** read `added.length` where you read `added`, and
  `skipped[].name` where you read `skipped[]`.
- **`POST /orders` with a gateway configured** now writes `status: pending`
  rather than `processing` for online payments, and `payment_status` stays
  `pending` until capture. Cash on delivery is unchanged. With no gateway
  configured, nothing changes at all.
- `GET /checkout` returns `selected_address` alongside `selected_address_id`,
  and **remembers a chosen `address_id` on the basket** — which is what makes
  the cart strip and the checkout picker agree. Selection order: the request's
  `address_id`, then the basket's saved choice, then `is_default_shipping`,
  then the first address.
- `payments`, `carts.selected_address_id`, `orders.eta_min_at`/`eta_max_at`,
  `payment_methods.icon` and `categories.icon` are new schema.

### Fixed

- **`POST /auth/reset-password` was a 500, always.** The reset wrote a
  `remember_token` onto the shopper, and `customers` has no such column —
  shoppers are never remembered by a session cookie. Every password reset died
  on the one screen a locked-out user cannot retry their way out of. The token
  write is gone; the reset still signs every other device out.
- **A coupon could be applied and change nothing.** `FREESHIP` on a basket
  already over the free-delivery threshold was accepted, and the total sat
  there unmoved — which reads as a broken checkout. Such a code is now `422`
  with the reason, and the coupon sheet greys it out.
- **Shipping rate types were matched on names nothing writes.** `QuoteBasket`
  switched on `per_item` and `weight`; the panel and `ShippingRate::TYPES` use
  `item_based` and `weight_based`, so every rate fell through to a default that
  added the base rate, the per-item rate *and* the per-kg rate together.
  Panel-made rates came out right only because the columns the form hides stay
  at zero — one hand-edited row would have been charged twice over.
- **Basket-value bands were collected and then ignored.** A rate with
  `min_order_amount` / `max_order_amount` was offered on every basket
  regardless. It is now filtered to the band the panel promised.
- The cart priced delivery against the shopper's **default** address while
  checkout priced it against the **selected** one, so the shipping line could
  move between the two screens for no visible reason. Both now go through the
  same rule.

---

## 2026-08-31

First release. 61 endpoints under `/api/customer`, built against the prototype
in [`customer-app.html`](customer-app.html).

### Added

- **Auth.** Phone + OTP (`/auth/otp`, `/auth/otp/verify`) which creates the
  account on first sign-in, and email + password
  (`/auth/register`, `/auth/login`, `/auth/forgot-password`,
  `/auth/reset-password`). Plus `/auth/refresh`, `/auth/logout`,
  `/auth/logout-all` and the device list.
- **Browsing without a token.** `/home`, `/categories`, `/products` (search,
  eight filters, five sorts), `/products/{id-or-slug}`,
  `/products/suggestions`, `/sellers/{vendor}`, `/reference`.
- **Basket.** `/cart` and its lines, save-for-later, coupons. Every response
  is the whole basket, priced and grouped by seller.
- **Checkout.** `/checkout` for the review screen and `POST /orders` to place
  it, re-quoting server-side.
- **Orders.** List with filters, detail, tracking, reorder.
- **Cancellations and returns.** Raised per order, merged into one
  `/requests` queue, withdrawable while pending.
- **Account.** Profile, password, addresses, wishlist, reviews,
  notifications, push tokens.

### Changed

- `customers` gained `password` (nullable — OTP-only shoppers never set one)
  and `phone_verified_at`. `Customer` is now authenticatable and holds Sanctum
  tokens.
- New tables: `carts`, `cart_items`, `wishlist_items`, `product_reviews`,
  `coupons`, `customer_device_tokens`.
- `Order` gained `canBeCancelledByCustomer()`, `canBeReturnedByCustomer()` and
  `RETURN_WINDOW_DAYS`, so one rule decides what the app may offer.

### Fixed

- `Order::recordEvent()` wrote `auth()->id()` into `order_events.user_id`, a
  foreign key to `users`. On a customer request that id belongs to a
  **customer** — a different table — which would have attached the event to
  whichever unrelated staff login shared that number. It now records an actor
  only when one is a `User`.

### Not built yet

Payment gateway, SMS delivery, push to shoppers, notifications on seller-side
status changes, invoices, guest checkout. See the end of
[`customer-api.md`](customer-api.md).
