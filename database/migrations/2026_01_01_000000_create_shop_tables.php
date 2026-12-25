<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_admin')->default(false);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('category', 100)->nullable()->index();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        // Price and stock live here only. A product without options has one variant.
        Schema::create('variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained();
            $table->string('sku', 100)->unique();
            $table->json('options');
            $table->unsignedBigInteger('price_cents');
            $table->unsignedBigInteger('compare_price_cents')->nullable();
            $table->unsignedInteger('stock_qty')->default(0);
            $table->timestamps();
        });

        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained();
            $table->unsignedInteger('quantity');
            $table->unique(['cart_id', 'variant_id']);
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->unsignedTinyInteger('percent')->nullable();
            $table->unsignedBigInteger('amount_cents')->nullable();
            $table->unsignedBigInteger('min_subtotal_cents')->default(0);
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('uses')->default(0);
            $table->boolean('once_per_customer')->default(false);
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 20)->unique();
            $table->foreignId('user_id')->constrained();
            $table->string('status', 20);
            $table->unsignedBigInteger('subtotal_cents');
            $table->unsignedBigInteger('discount_cents');
            $table->unsignedBigInteger('shipping_cents');
            $table->unsignedBigInteger('total_cents');
            $table->char('currency', 3);
            $table->foreignId('coupon_id')->nullable()->constrained();
            $table->json('shipping_address');
            $table->text('note')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });

        // Name, SKU and price as they were on the day of the order.
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained();
            $table->string('sku', 100);
            $table->string('name');
            $table->json('options');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price_cents');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->string('gateway', 20);
            $table->string('reference', 60)->unique();
            $table->string('charge_id', 200)->nullable();
            $table->string('status', 20);
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3);
            $table->text('failure')->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
            $table->unique(['gateway', 'charge_id']);
        });
    }

    public function down(): void
    {
        foreach (['payments', 'order_items', 'orders', 'coupons', 'cart_items', 'carts', 'variants', 'products', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
