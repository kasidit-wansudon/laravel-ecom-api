<?php

namespace App\Http\Controllers\Admin;

use App\Models\Coupon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

class CouponController
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->merge(['code' => is_string($request->code) ? Str::upper($request->code) : $request->code]);

        $input = $request->validate([
            'code' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9-]+$/', 'unique:coupons'],
            'percent' => ['required_without:amount_cents', 'prohibits:amount_cents', 'integer', 'between:1,100'],
            'amount_cents' => ['required_without:percent', 'integer', 'min:1', 'max:9999999999'],
            'min_subtotal_cents' => ['integer', 'min:0', 'max:9999999999'],
            'max_uses' => ['integer', 'min:1', 'max:1000000000'],
            'once_per_customer' => ['boolean'],
            'starts_at' => ['date'],
            'ends_at' => ['date', 'after:starts_at'],
        ]);
        foreach (Arr::only($input, ['starts_at', 'ends_at']) as $field => $date) {
            $input[$field] = Date::parse($date)->utc(); // the column has no time zone, "+07:00" would be dropped
        }
        $coupon = Coupon::create($input);

        return new JsonResponse(['data' => $coupon], 201);
    }
}
