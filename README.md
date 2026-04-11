# laravel-ecom-api

Full-featured E-commerce REST API built with Laravel 11. Products, variants, cart, orders, payments (Stripe/Omise), and inventory sync.

[![Laravel](https://img.shields.io/badge/Laravel-11-red)](https://laravel.com)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

## Features

- Product catalog with variants (color, size) and SKU
- Shopping cart (session + authenticated)
- Order lifecycle management
- Payment: Stripe and Omise adapters
- Inventory sync with laravel-wms-core
- Coupon / discount code support
- Webhook handler for payment confirmation
- Media uploads via S3

## Database Schema

```sql
CREATE TABLE products (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku             VARCHAR(100) NOT NULL UNIQUE,
    name            VARCHAR(255) NOT NULL,
    slug            VARCHAR(255) NOT NULL UNIQUE,
    description     TEXT,
    price           DECIMAL(12,2) NOT NULL,
    compare_price   DECIMAL(12,2),
    stock_qty       INT          NOT NULL DEFAULT 0,
    category_id     INT UNSIGNED,
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      DATETIME,
    updated_at      DATETIME
) ENGINE=InnoDB;

CREATE TABLE product_variants (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id      INT UNSIGNED NOT NULL,
    sku             VARCHAR(100) NOT NULL UNIQUE,
    options         JSON         NOT NULL,
    price           DECIMAL(12,2) NOT NULL,
    stock_qty       INT          NOT NULL DEFAULT 0,
    FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

CREATE TABLE carts (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED,
    session_id      VARCHAR(100),
    expires_at      DATETIME,
    created_at      DATETIME
) ENGINE=InnoDB;

CREATE TABLE cart_items (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cart_id         INT UNSIGNED NOT NULL,
    product_id      INT UNSIGNED NOT NULL,
    variant_id      INT UNSIGNED,
    quantity        INT          NOT NULL DEFAULT 1,
    unit_price      DECIMAL(12,2) NOT NULL,
    FOREIGN KEY (cart_id)    REFERENCES carts(id),
    FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

CREATE TABLE orders (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_number    VARCHAR(50)  NOT NULL UNIQUE,
    user_id         INT UNSIGNED,
    status          ENUM('pending','paid','processing','shipped','delivered','cancelled','refunded') NOT NULL DEFAULT 'pending',
    subtotal        DECIMAL(12,2) NOT NULL,
    discount        DECIMAL(12,2) NOT NULL DEFAULT 0,
    shipping_fee    DECIMAL(12,2) NOT NULL DEFAULT 0,
    tax             DECIMAL(12,2) NOT NULL DEFAULT 0,
    total           DECIMAL(12,2) NOT NULL,
    currency        CHAR(3)      NOT NULL DEFAULT 'USD',
    shipping_address JSON,
    coupon_code     VARCHAR(50),
    note            TEXT,
    created_at      DATETIME,
    updated_at      DATETIME
) ENGINE=InnoDB;

CREATE TABLE order_items (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id        INT UNSIGNED NOT NULL,
    product_id      INT UNSIGNED NOT NULL,
    variant_id      INT UNSIGNED,
    quantity        INT          NOT NULL,
    unit_price      DECIMAL(12,2) NOT NULL,
    subtotal        DECIMAL(12,2) NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;

CREATE TABLE payments (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id        INT UNSIGNED NOT NULL,
    gateway         ENUM('stripe','omise','cod') NOT NULL,
    gateway_charge_id VARCHAR(200),
    amount          DECIMAL(12,2) NOT NULL,
    currency        CHAR(3)      NOT NULL DEFAULT 'USD',
    status          ENUM('pending','authorized','captured','failed','refunded') NOT NULL DEFAULT 'pending',
    metadata        JSON,
    paid_at         DATETIME,
    created_at      DATETIME,
    FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;
```

## API Reference

### Products

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/v1/products` | List products (filter, search, paginate) |
| GET | `/api/v1/products/{slug}` | Product detail + variants |
| POST | `/api/v1/admin/products` | Create product |
| PUT | `/api/v1/admin/products/{id}` | Update product |
| DELETE | `/api/v1/admin/products/{id}` | Delete product |

### Cart

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/v1/cart` | Get current cart |
| POST | `/api/v1/cart/items` | Add item |
| PUT | `/api/v1/cart/items/{id}` | Update quantity |
| DELETE | `/api/v1/cart/items/{id}` | Remove item |
| DELETE | `/api/v1/cart` | Clear cart |

### Orders

| Method | Endpoint | Description |
|--------|----------|-------------|
| POST | `/api/v1/orders` | Checkout: create order from cart |
| GET | `/api/v1/orders` | List my orders |
| GET | `/api/v1/orders/{id}` | Order detail |
| POST | `/api/v1/orders/{id}/cancel` | Cancel order |

### Payments

| Method | Endpoint | Description |
|--------|----------|-------------|
| POST | `/api/v1/payments/stripe/intent` | Create Stripe PaymentIntent |
| POST | `/api/v1/payments/omise/charge` | Charge via Omise |
| POST | `/api/v1/webhooks/stripe` | Stripe webhook |
| POST | `/api/v1/webhooks/omise` | Omise webhook |

## Related Projects

- [laravel-wms-core](https://github.com/kasidit-wansudon/laravel-wms-core) — inventory sync
- [laravel-api-scaffold](https://github.com/kasidit-wansudon/laravel-api-scaffold)

## License

MIT
