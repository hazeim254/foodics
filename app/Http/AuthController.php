<?php

namespace App\Http;

use App\Services\Auth\ProviderConnectionService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AuthController
{
    public function __construct(
        private ProviderConnectionService $providerConnectionService,
    ) {}

    public function daftraRedirect(Request $request): RedirectResponse
    {
        $url = config('services.daftra.oauth_url').'?app_id='.config('services.daftra.client_id')
            .'&redirect_url='.urldecode(config('services.daftra.redirect_uri'));

        return redirect()->away($url);
    }

    public function foodicsRedirect(Request $request): RedirectResponse
    {
        $state = Str::uuid()->toString();
        $request->session()->put('foodics_state', $state);
        $scopes = implode(' ', [
            'orders.list',
            'orders.get',
            'general.read',
            'customers.list',
            'customers.get',
        ]);

        $url = config('services.foodics.base_url').'/authorize?'.http_build_query([
            'client_id' => config('services.foodics.client_id'),
            'redirect_uri' => config('services.foodics.redirect_uri'),
            'state' => $state,
            'scope' => $scopes,
        ]);

        return redirect()->away($url);
    }

    public function loginForm(): RedirectResponse|View
    {
        if (auth()->check()) {
            return redirect()->route('dashboard');
        }

        if (session()->has('daftra_account') && session()->has('foodics_account')) {
            return redirect()->route('dashboard');
        }

        return view('login');
    }

    public function daftraCallback(Request $request): RedirectResponse
    {
        return redirect()->route(
            $this->providerConnectionService->handleDaftraCallback($request),
        );
    }

    public function foodicsCallback(Request $request): RedirectResponse
    {
        return redirect()->route(
            $this->providerConnectionService->handleFoodicsCallback($request),
        );
    }
}
