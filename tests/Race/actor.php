<?php

/*
 * One participant of a race, in a process of its own. Started by RaceTest, it gets ready,
 * says so on stdout, waits for a line on stdin and then does one thing:
 *
 *   buy <user id> <total> [coupon]   |   cancel <order id>   |   captured <payment id>
 *   merge <user id> <cart token>   |   add <user id> <variant id>
 *   guests <how many> <variant id>   |   register 0 <e-mail>
 *
 * The last line of the output is "ok", the reason why not, or the status code.
 */

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Cart;
use App\Models\Payment;
use App\Models\User;
use App\Payments\Charge;
use App\Payments\Payments;
use App\Shop\Carts;
use App\Shop\Checkout;
use App\Shop\Orders;
use App\Shop\ShopException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app['db']->connection()->getPdo();

[, $action, $id, $argument, $coupon] = $argv + [3 => '', 4 => null];

$request = function (array $server) use ($id) {
    $request = Request::create('/', server: $server);
    $request->setUserResolver(fn () => User::find($id));

    return $request;
};

$act = match ($action) {
    'buy' => fn () => app(Checkout::class)->place(User::find($id), ['name' => 'Ann'], (int) $argument, $coupon),
    'cancel' => fn () => app(Orders::class)->cancel((int) $id, [OrderStatus::Pending, OrderStatus::Paid]),
    'captured' => function () use ($id) {
        $payment = Payment::find($id);
        app(Payments::class)->settle($payment, new Charge("pi_$id", $payment->reference, PaymentStatus::Captured, $payment->amount_cents, $payment->currency));
    },
    'merge' => fn () => app(Carts::class)->find($request(['HTTP_X_CART_TOKEN' => $argument])),
    'add' => fn () => app(Carts::class)->change($request([]), fn (Cart $cart) => app(Carts::class)->put($cart, (int) $argument, 1)),
    'guests' => function () use ($id, $argument) {
        foreach (range(1, (int) $id) as $guest) {
            app(Carts::class)->change(Request::create('/'), fn (Cart $cart) => app(Carts::class)->put($cart, (int) $argument, 1));
        }
    },
    'register' => fn () => app(HttpKernel::class)->handle(Request::create('/api/v1/register', 'POST', [
        'name' => 'Ann', 'email' => $argument, 'password' => 'long enough',
    ]))->getStatusCode(),
};

echo "ready\n";
fgets(STDIN);

try {
    $answer = $act();
    echo is_int($answer) ? $answer : 'ok';
} catch (ShopException $e) {
    echo $e->reason;
}
