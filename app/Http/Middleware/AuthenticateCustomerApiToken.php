<?php

namespace App\Http\Middleware;

use App\Models\CustomerApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateCustomerApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();
        if (!$plainTextToken) {
            return response()->json(['message' => 'A valid bearer token is required.'], 401);
        }

        $token = CustomerApiToken::query()
            ->with('customer')
            ->where('token_hash', hash('sha256', $plainTextToken))
            ->first();

        if (!$token || $token->expires_at->isPast()) {
            return response()->json(['message' => 'The bearer token is invalid or expired.'], 401);
        }

        $token->forceFill(['last_used_at' => now()])->save();
        Auth::guard('customer')->setUser($token->customer);
        $request->attributes->set('customer_api_token', $token);

        return $next($request);
    }
}
