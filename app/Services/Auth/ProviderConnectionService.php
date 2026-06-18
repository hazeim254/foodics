<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class ProviderConnectionService
{
    public function handleDaftraCallback(Request $request): string
    {
        $request->session()->put('pending_daftra_code', $request->input('code'));

        if (! $request->session()->has('pending_foodics_code') && ! $request->session()->has('foodics_account')) {
            return 'foodics.auth';
        }

        $this->exchangePendingAuthorizationCodes($request);

        return 'dashboard';
    }

    public function handleFoodicsCallback(Request $request): string
    {
        $this->validateFoodicsState($request);

        $request->session()->put('pending_foodics_code', $request->input('code'));

        if (! $request->session()->has('pending_daftra_code') && ! $request->session()->has('daftra_account')) {
            return 'daftra.auth';
        }

        $this->exchangePendingAuthorizationCodes($request);

        return 'dashboard';
    }

    private function validateFoodicsState(Request $request): void
    {
        if ($request->session()->has('foodics_state') && $request->session()->get('foodics_state') !== $request->input('state')) {
            throw new BadRequestHttpException('Invalid state parameter');
        }
    }

    private function exchangePendingAuthorizationCodes(Request $request): void
    {
        // Authorization codes are single-use, so each code is pulled (consumed) the
        // moment we attempt its exchange and the resulting account data is persisted
        // before the next provider is attempted. If a later exchange fails, the
        // already-connected provider stays in the session and its consumed code is
        // gone, so a retry only needs to re-authorize the provider that failed.
        if ($request->session()->has('pending_daftra_code')) {
            $request->session()->put(
                'daftra_account',
                $this->exchangeDaftraCode($request->session()->pull('pending_daftra_code')),
            );
        }

        if ($request->session()->has('pending_foodics_code')) {
            $request->session()->put(
                'foodics_account',
                $this->exchangeFoodicsCode($request->session()->pull('pending_foodics_code')),
            );
        }

        $this->loginOrCreateUser($request);
    }

    /**
     * @return array{site_id: string, subdomain: string, business_name: string|null, access_token: string, refresh_token: string, expires_in: int}
     */
    private function exchangeDaftraCode(string $code): array
    {
        $response = Http::asForm()
            ->acceptJson()
            ->post(config('services.daftra.base_url').'/oauth/token', [
                'grant_type' => 'authorization_code',
                'client_id' => config('services.daftra.client_id'),
                'client_secret' => config('services.daftra.client_secret'),
                'code' => $code,
                'redirect_uri' => config('services.daftra.redirect_uri'),
            ]);

        if ($response->failed()) {
            throw new \Exception('Failed to exchange Daftra authorization code for tokens.');
        }

        $result = $response->json();

        $siteInfoResponse = Http::asJson()
            ->acceptJson()
            ->withToken($result['access_token'])
            ->withHeaders(['Site-Id' => $result['site_id']])
            ->get(config('services.daftra.base_url').'/api2/site_info');

        if ($siteInfoResponse->failed()) {
            throw new \Exception('Failed to fetch Daftra site info.');
        }

        return [
            'site_id' => $result['site_id'],
            'subdomain' => $result['subdomain'],
            'business_name' => $siteInfoResponse->json('data.Site.business_name'),
            'access_token' => $result['access_token'],
            'refresh_token' => $result['refresh_token'],
            'expires_in' => $result['expires_in'],
        ];
    }

    /**
     * @return array{business_id: string, business_ref: string, business_name: string, user_name: string, user_email: string, access_token: string, refresh_token: string, expires_in: int}
     */
    private function exchangeFoodicsCode(string $code): array
    {
        $response = Http::asJson()
            ->acceptJson()
            ->post(config('services.foodics.oauth_url').'/oauth/token', [
                'grant_type' => 'authorization_code',
                'client_id' => config('services.foodics.client_id'),
                'client_secret' => config('services.foodics.client_secret'),
                'code' => $code,
                'redirect_uri' => config('services.foodics.redirect_uri'),
            ]);

        if ($response->failed()) {
            \Log::warning('Failed to exchange Foodics authorization code for tokens.', $response->json());
            throw new \Exception('Failed to exchange Foodics authorization code for tokens.');
        }

        $result = $response->json();

        $whoamiResponse = Http::asJson()
            ->acceptJson()
            ->withToken($result['access_token'])
            ->get(config('services.foodics.oauth_url').'/v5/whoami');

        if ($whoamiResponse->failed()) {
            \Log::warning('Failed to fetch Foodics account info.', $whoamiResponse->json());
            throw new \Exception('Failed to fetch Foodics account info.');
        }

        $whoami = $whoamiResponse->json('data');

        return [
            'business_id' => $whoami['business']['id'],
            'business_ref' => $whoami['business']['reference'],
            'business_name' => $whoami['business']['name'],
            'user_name' => $whoami['user']['name'],
            'user_email' => $whoami['user']['email'],
            'access_token' => $result['access_token'],
            'refresh_token' => $result['refresh_token'],
            'expires_in' => $result['expires_in'],
        ];
    }

    private function loginOrCreateUser(Request $request): void
    {
        $daftra = $request->session()->get('daftra_account');
        $foodics = $request->session()->get('foodics_account');

        $user = User::where('daftra_id', $daftra['site_id'])
            ->where('foodics_ref', $foodics['business_ref'])
            ->first();

        if (! $user) {
            $user = User::create([
                'name' => $foodics['business_name'],
                'email' => $foodics['user_email'],
                'password' => Str::password(40),
                'daftra_id' => $daftra['site_id'],
                'daftra_meta' => [
                    'subdomain' => $daftra['subdomain'],
                    'business_name' => $daftra['business_name'],
                ],
                'foodics_ref' => $foodics['business_ref'],
                'foodics_id' => $foodics['business_id'],
                'foodics_meta' => [
                    'business_name' => $foodics['business_name'],
                    'business_id' => $foodics['business_id'],
                ],
            ]);
        }

        $user->providerTokens()->updateOrCreate(
            ['provider' => 'daftra'],
            [
                'token' => $daftra['access_token'],
                'refresh_token' => $daftra['refresh_token'],
                'expires_at' => now()->addSeconds($daftra['expires_in']),
            ]
        );

        $user->providerTokens()->updateOrCreate(
            ['provider' => 'foodics'],
            [
                'token' => $foodics['access_token'],
                'refresh_token' => $foodics['refresh_token'],
                'expires_at' => now()->addSeconds($foodics['expires_in']),
            ]
        );

        Auth::login($user, true);

        $request->session()->forget([
            'daftra_account',
            'foodics_account',
            'foodics_state',
            'pending_daftra_code',
            'pending_foodics_code',
        ]);
    }
}
