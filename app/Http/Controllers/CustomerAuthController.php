<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Merchant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CustomerAuthController extends Controller
{
    public function showRegister(Merchant $merchant): View
    {
        abort_unless($merchant->owner_user_id, 404);

        return view('customer-auth', ['merchant' => $merchant, 'mode' => 'register']);
    }

    public function register(Request $request, Merchant $merchant): RedirectResponse
    {
        abort_unless($merchant->owner_user_id, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $customer = DB::transaction(function () use ($data, $merchant): ?Customer {
            $customer = Customer::query()
                ->where('merchant_id', $merchant->id)
                ->where('email', $data['email'])
                ->lockForUpdate()
                ->first();

            if ($customer && $customer->password !== null) {
                return null;
            }

            if (!$customer) {
                $customer = new Customer([
                    'merchant_id' => $merchant->id,
                    'email' => $data['email'],
                ]);
            }
            $customer->name = $data['name'];
            $customer->password = $data['password'];
            $customer->save();

            return $customer;
        });

        if (!$customer) {
            return back()->withErrors(['email' => 'An account already exists. Please sign in.'])->onlyInput('email');
        }

        Auth::guard('customer')->login($customer);
        $request->session()->regenerate();

        return redirect()->route('customer.dashboard');
    }

    public function showLogin(Merchant $merchant): View
    {
        abort_unless($merchant->owner_user_id, 404);

        return view('customer-auth', ['merchant' => $merchant, 'mode' => 'login']);
    }

    public function login(Request $request, Merchant $merchant): RedirectResponse
    {
        abort_unless($merchant->owner_user_id, 404);
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $credentials['merchant_id'] = $merchant->id;

        if (!Auth::guard('customer')->attempt($credentials)) {
            return back()->withErrors(['email' => 'These credentials do not match this merchant’s customer accounts.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        return redirect()->intended(route('customer.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('customer')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
