<?php

use App\Enums\PaymentStatus;
use App\Jobs\RefundPayment;
use App\Models\Cart;
use App\Models\Payment;
use App\Models\User;
use App\Payments\Payments;
use App\Shop\Orders;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('orders:expire', function (Orders $orders, Payments $payments) {
    $this->info($orders->expire($payments).' unpaid orders cancelled.');
})->purpose('Cancel orders that were not paid in time and put their goods back');

Artisan::command('payments:sync', function (Payments $payments) {
    // Also of cancelled orders: money may arrive for them, and has to go back.
    $open = Payment::where('status', PaymentStatus::Pending)->whereBetween('created_at', [now()->subDays(7), now()->subHour()]);

    $open->lazyById()->each(fn (Payment $payment) => rescue(fn () => $payments->sync($payment)));

    // The six tries of a refund are over after 33 hours. What is open after two days has lost its job or failed: start over.
    Payment::where('status', PaymentStatus::Refunding)->where('updated_at', '<', now()->subDays(2))->lazyById()
        ->each(function (Payment $payment) {
            $payment->touch();
            RefundPayment::dispatch($payment->id);
        });
})->purpose('Ask the gateways about payments whose webhook never came, and start forgotten refunds again');

Artisan::command('shop:admin {email}', function () {
    User::where('email', Str::lower($this->argument('email')))->sole()->forceFill(['is_admin' => true])->save();
    $this->info('Done.');
})->purpose('Let a registered user run the shop');

Schedule::command('orders:expire')->everyMinute()->withoutOverlapping(10);
Schedule::command('payments:sync')->hourly()->withoutOverlapping(60);
Schedule::command('model:prune', ['--model' => [Cart::class]])->daily();
Schedule::command('sanctum:prune-expired')->daily();
