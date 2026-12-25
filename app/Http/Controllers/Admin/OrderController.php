<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Shop\Orders;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Validation\Rule;

class OrderController
{
    public function index(Request $request): ResourceCollection
    {
        $request->validate(['status' => [Rule::enum(OrderStatus::class)]]);

        return OrderResource::collection(Order::with('items', 'payments', 'coupon')
            ->when($request->input('status'), fn ($query, $status) => $query->where('status', $status))
            ->latest('id')->paginate(50)->withQueryString());
    }

    /** "paid" and "refunded" are missing: only the gateways know that. */
    public function status(Request $request, int $order, Orders $orders): OrderResource
    {
        $request->validate(['status' => ['required', Rule::in(['processing', 'shipped', 'delivered', 'cancelled'])]]);
        Order::findOrFail($order);
        $next = OrderStatus::from($request->input('status'));

        $order = $next === OrderStatus::Cancelled
            ? $orders->cancel($order, [OrderStatus::Pending, OrderStatus::Paid, OrderStatus::Processing])
            : $orders->advance($order, $next);

        return new OrderResource($order->load('items', 'payments', 'coupon'));
    }
}
