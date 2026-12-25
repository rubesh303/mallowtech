<?php

namespace App\Http\Controllers;

use App\Models\Merchant;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardPageController extends Controller
{
    public function __invoke(): View
    {
        $selectedMerchant = Merchant::query()
            ->where('owner_user_id', Auth::guard('web')->id())
            ->firstOrFail();
        $merchants = collect([$selectedMerchant]);

        return view('dashboard', compact('merchants', 'selectedMerchant'));
    }
}
