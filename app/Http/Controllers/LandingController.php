<?php

namespace App\Http\Controllers;

use App\Models\Merchant;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class LandingController extends Controller
{
    public function __invoke(): View|\Illuminate\Http\RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('merchant.dashboard');
        }
        if (Auth::guard('customer')->check()) {
            return redirect()->route('customer.dashboard');
        }

        $merchants = Merchant::query()
            ->whereNotNull('owner_user_id')
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('landing', compact('merchants'));
    }
}
