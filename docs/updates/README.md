# Updates, by date

One file per day's change. Each file says what changed, who has to act, and what the app should do. Newest first.

| Date | What | Who acts |
|---|---|---|
| [22 Dec 2026](2026-12-22.md) | New app orders can fulfil themselves and book their courier; a switch in admin, off by default | Admin |
| [21 Dec 2026](2026-12-21.md) | Packed orders book the default courier, then the backup; `booking` and `book_courier` on fulfil; admin fulfilment books too; morning pickup fixed | Seller app (breaking), admin |
| [18 Dec 2026](2026-12-18.md) | Call and WhatsApp number beside each category: `contact` on every category; `/home` categories carry `children`. Shipway connectable as a courier | Customer app, admin |
| [15 Dec 2026](2026-12-15.md) | Shadowfax connected through its API; `books_automatically` on `GET /delivery-partners` so the seller app knows when to leave the tracking number empty | Seller app (small), admin |
| [8 Dec 2026](2026-12-08.md) | `create-intent`/`verify` take `order_id`; Razorpay verify asks Razorpay before refusing a payment; each payment method says its `flow` (`cod` / `gateway` / `none`); `GET /payments/config` lists methods; cancel no longer opens duplicate requests, `has_pending_cancellation` on orders | Customer app |
| [5 Nov 2026](2026-11-05.md) | Report a review (`POST /reviews/{id}/report`) + admin moderation; app-review demo login; `DELETE /me` erases personal data | Customer app, admin, whoever runs Dokploy |
| [31 Oct 2026](2026-10-31.md) | Payment gateways (Razorpay, Cashfree) switched and keyed from the admin panel; `GET /payments/config` | Customer app, admin |
| [30 Oct 2026](2026-10-30.md) | State and city pickers: `GET /states`, `GET /cities?state=` | Customer app |
| [29 Oct 2026](2026-10-29.md) | Seller sets the cost, marketplace sets the price | Seller app (breaking), customer app (small) |

The full detail stays in the API changelogs: [`customer-api-changelog.md`](../customer-api-changelog.md), [`seller-api-changelog.md`](../seller-api-changelog.md).
