<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerApiToken;
use App\Models\Merchant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CustomerApiAuthController extends Controller
{
    public function login(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['sometimes', 'string', 'max:100'],
        ]);

        $customer = Customer::query()
            ->where('merchant_id', $merchant->id)
            ->where('email', $data['email'])
            ->first();

        if (!$customer?->password || !Hash::check($data['password'], $customer->password)) {
            return response()->json(['message' => 'These credentials do not match this merchant’s customer accounts.'], 401);
        }

        $plainTextToken = Str::random(64);
        $token = CustomerApiToken::query()->create([
            'customer_id' => $customer->id,
            'name' => $data['device_name'] ?? 'API client',
            'token_hash' => hash('sha256', $plainTextToken),
            'expires_at' => now()->addDays(30),
        ]);

        return response()->json([
            'access_token' => $plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->expires_at->toIso8601String(),
        ]);
    }

    public function revoke(Request $request): JsonResponse
    {
        $token = $request->attributes->get('customer_api_token');
        abort_unless($token instanceof CustomerApiToken, 500);
        $token->delete();

        return response()->json(['revoked' => true]);
    }
}
