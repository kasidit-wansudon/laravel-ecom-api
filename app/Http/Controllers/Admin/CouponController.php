<?php

namespace App\Http\Controllers\Admin;

use App\Models\Coupon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CouponController
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->merge(['code' => is_string($request->code) ? Str::upper($request->code) : $request->code]);

        $coupon = Coupon::create($request->validate([
            'code' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9-]+$/', 'unique:coupons'],
            'percent' => ['required_without:amount_cents', 'prohibits:amount_cents', 'integer', 'between:1,100'],
            'amount_cents' => ['required_without:percent', 'integer', 'min:1', 'max:9999999999'],
            'min_subtotal_cents' => ['integer', 'min:0', 'max:9999999999'],
            'max_uses' => ['integer', 'min:1', 'max:1000000000'],
            'once_per_customer' => ['boolean'],
            'starts_at' => ['date'],
            'ends_at' => ['date', 'after:starts_at'],
        ]));

        return new JsonResponse(['data' => $coupon], 201);
    }
}
