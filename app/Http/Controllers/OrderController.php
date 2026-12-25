<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Http\Resources\OrderResource;
use App\Shop\Checkout;
use App\Shop\Orders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class OrderController
{
    public function store(Request $request, Checkout $checkout): JsonResponse
    {
        $input = $request->validate([
            'expected_total_cents' => ['required', 'integer', 'min:0'],
            'coupon' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:1000'],
            'shipping_address' => ['required', 'array:name,line1,line2,city,postal_code,country,phone'],
            'shipping_address.name' => ['required', 'string', 'max:255'],
            'shipping_address.line1' => ['required', 'string', 'max:255'],
            'shipping_address.line2' => ['nullable', 'string', 'max:255'],
            'shipping_address.city' => ['required', 'string', 'max:255'],
            'shipping_address.postal_code' => ['required', 'string', 'max:20'],
            'shipping_address.country' => ['required', 'string', 'size:2'],
            'shipping_address.phone' => ['nullable', 'string', 'max:30'],
        ]);

        $order = $checkout->place(
            $request->user(), $input['shipping_address'], (int) $input['expected_total_cents'], $input['coupon'] ?? null, $input['note'] ?? null,
        );

        return (new OrderResource($order->load('items', 'payments', 'coupon')))->response()->setStatusCode(201);
    }

    public function index(Request $request): ResourceCollection
    {
        return OrderResource::collection($request->user()->orders()->with('items', 'payments', 'coupon')->latest('id')->paginate(20));
    }

    /** Orders of others do not exist here, so the answer is 404 and not 403. */
    public function show(Request $request, int $order): OrderResource
    {
        return new OrderResource($request->user()->orders()->with('items', 'payments', 'coupon')->findOrFail($order));
    }

    public function cancel(Request $request, int $order, Orders $orders): OrderResource
    {
        $request->user()->orders()->findOrFail($order);

        return new OrderResource($orders->cancel($order, [OrderStatus::Pending, OrderStatus::Paid])->load('items', 'payments', 'coupon'));
    }
}
