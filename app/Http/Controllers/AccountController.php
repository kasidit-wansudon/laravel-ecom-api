<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** As much of an account as a shop needs to run. */
class AccountController
{
    public function register(Request $request): JsonResponse
    {
        $request->merge(['email' => is_string($request->email) ? Str::lower($request->email) : $request->email]);

        $user = User::create($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'min:8'],
        ]));

        return $this->token($user, 201);
    }

    public function login(Request $request): JsonResponse
    {
        $input = $request->validate(['email' => ['required', 'string'], 'password' => ['required', 'string']]);
        $user = User::firstWhere('email', Str::lower($input['email']));

        if (! $user || ! Hash::check($input['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'E-mail or password is wrong.']);
        }

        return $this->token($user);
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    private function token(User $user, int $status = 200): JsonResponse
    {
        return new JsonResponse(['token' => $user->createToken('shop', expiresAt: now()->addDays(30))->plainTextToken], $status);
    }
}
