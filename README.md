# laravel-ecom-api

The backend of a small online shop as a REST API: products with variants, a cart that survives the login, coupons, orders, and payments with Stripe and Omise. Laravel 13, no frontend.

Two promises are kept even when many things happen at once: **what is not there is not sold, and nobody pays for something he does not get.**

## See it work

PHP 8.4.1 or newer and Composer. No keys and no accounts: the example brings its own database and a stand-in for Stripe.

```bash
git clone https://github.com/kasidit-wansudon/laravel-ecom-api
cd laravel-ecom-api
composer install
php examples/purchase.php
```

```
Guest     puts the last lamp and two cups into the cart, 119.00 USD with shipping
Ann       registers, her cart is still there: 107.60 USD with WELCOME10
Ann       orders: 201, O-7P6LBWJALWWX is pending
Bob       wants the lamp too: 409 out_of_stock
Ann       pays: 200, her browser gets pi_302cdb75f497_secret
Somebody  forges the webhook: 400, the order is pending
Stripe    sends the webhook: 200, the order is paid
Ann       changes her mind: the order is refunded
Bob       tries again: 201, O-IHFZQV8V4HMJ is pending
```

It uses the ports 8010 and 8011, or `SHOP_PORT` and `STRIPE_PORT`.

## Run your own

```bash
cp .env.example .env && php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed          # three products and the code WELCOME10
php artisan serve
php artisan schedule:work           # second terminal: unpaid orders expire, lost webhooks are made up for
php artisan queue:work              # third terminal: refunds
```

```bash
curl -s 'localhost:8000/api/v1/products?in_stock=1&sort=price'
curl -s localhost:8000/api/v1/register -d name=Me -d email=me@example.com -d password='long enough'
php artisan shop:admin me@example.com
```

Put the keys of your gateways into `.env` and point their webhooks to `/api/v1/webhooks/stripe` and `/api/v1/webhooks/omise`. Stripe needs the events `payment_intent.succeeded`, `payment_intent.payment_failed` and `payment_intent.canceled`.

## API

Below `/api/v1`. All amounts are integers in the smallest unit of the one currency of the shop: `1999` is 19.99 USD. Log in with `Authorization: Bearer <token>`.

**Catalogue and account**

| | |
|---|---|
| `GET /products` | `q`, `category`, `min_price`, `max_price`, `in_stock`, `sort` (`newest`, `name`, `price`, `-price`), `page`, `per_page` |
| `GET /products/{slug}` | with all variants |
| `POST /register`, `/login`, `/logout` | the first two answer with a token for 30 days |

**Cart**, for guests too. The first `POST` of a guest answers with a `cart_token`, which he sends as `X-Cart-Token` from then on. If he logs in and still sends it, the goods move into his own cart.

| | |
|---|---|
| `GET /cart` | `?coupon=` shows the total with a code |
| `POST /cart/items` | `variant_id`, `quantity` |
| `PUT` `DELETE /cart/items/{id}` | `quantity` |
| `DELETE /cart` | |

**Orders and payments**, after the login

| | |
|---|---|
| `POST /orders` | `shipping_address`, `expected_total_cents`, optional `coupon`, `note` |
| `GET /orders`, `/orders/{id}` | only your own |
| `POST /orders/{id}/cancel` | until the shop begins to pack; gives the money back |
| `POST /payments/stripe/intent` | `order_id`; answers with the `client_secret` for Stripe.js |
| `POST /payments/omise/charge` | `order_id`, `token` from Omise.js; answers with `authorize_uri` if the bank wants to see the customer |

**For administrators**, below `/admin`

| | |
|---|---|
| `POST /products`, `PUT` `DELETE /products/{id}` | with `variants`: `sku`, `price_cents`, `options`, and `stock_qty` for new ones |
| `POST /variants/{id}/stock` | `change`, for example `20` or `-1` |
| `POST /coupons` | `code`, `percent` or `amount_cents`, `min_subtotal_cents`, `max_uses`, `once_per_customer`, `starts_at`, `ends_at` |
| `GET /orders`, `POST /orders/{id}/status` | `processing`, `shipped`, `delivered`, `cancelled` |

What a customer has to know comes as `{"message": "...", "code": "out_of_stock"}`. The codes are made for programs and stay the same.

A user, or an address without a login, has 300 requests a minute, and an address 10 for `/register` and `/login` together. Behind a load balancer set `TRUSTED_PROXIES`, or all visitors share one address.

```
pending ─── paid ─── processing ─── shipped ─── delivered
   └──────────┴───────────┴──── cancelled ─── refunded
```

## What happens when

**ten customers want the last four pieces?** The checkout runs `UPDATE variants SET stock_qty = stock_qty - 1 WHERE id = ? AND stock_qty >= 1`. The database decides; four get an order and six get `out_of_stock`. A cart with several goods gets all of them or none.

**the price changes while the customer types his address?** He sends the total he has seen. If it is no longer right, he gets `total_changed` with the new one, and nothing is reserved.

**somebody orders and never pays?** The goods are his for 30 minutes. Then the shop asks the gateway whether money has come after all, since a webhook can get lost, and only then puts them back. If the gateway does not answer, it waits.

**the money comes after the order was cancelled, or a second time?** It goes back by itself.

**the gateway does not answer?** The payment was written down before the request, under a reference that the gateway knows as well. The next try finds or repeats the same payment: with Stripe through its `Idempotency-Key`, with Omise through a search and its `ref_id`.

**webhooks come twice, late or in the wrong order?** Money that has arrived stays booked; repetitions change nothing. A wrong signature, or one older than five minutes, gets a 400, and a charge with another amount or currency than the order is logged and not booked.

**a refund fails?** The job tries six times, the last time after more than a day, and then writes a critical log entry. Until the money is back the payment is `refunding`, and after two days the tries begin again.

## Not included

- **Neither gateway has been used for real.** Both are written from the public documentation (December 2026) and tested with a fake. The Stripe signature is also checked against the official library. Try them with your test keys first. How Omise answers a repeated `ref_id` is not documented; the code treats it as a refusal and keeps the payment open.
- One currency, and prices include tax. Shipping is one flat fee, free from an amount if you set one.
- Refunds are for whole orders before they are shipped. Returns and refunds made in the dashboard of the gateway do not arrive here.
- No e-mails, no password reset, no pictures. For accounts see [laravel-api-scaffold](https://github.com/kasidit-wansudon/laravel-api-scaffold).
- One stock per variant. For several warehouses with a ledger see [laravel-wms-core](https://github.com/kasidit-wansudon/laravel-wms-core); the two are not connected.

## Tests

```bash
composer test
```

No test talks to a gateway. The ones in `tests/Race` start up to ten PHP processes that really compete. SQLite is the default; `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` in the environment choose another database, **which is emptied**. The suite passes on SQLite, MySQL 9.6 and PostgreSQL 14, with PHP 8.4 and 8.5.

## License

[MIT](LICENSE)
