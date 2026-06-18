<?php

use App\Models\ProviderToken;
use App\Models\User;
use App\Services\Auth\ProviderConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.daftra.base_url' => 'https://api.daftra.test',
        'services.daftra.client_id' => 'daftra-client-id',
        'services.daftra.client_secret' => 'daftra-client-secret',
        'services.daftra.redirect_uri' => 'https://app.test/daftra/auth/callback',
        'services.foodics.oauth_url' => 'https://api.foodics.test',
        'services.foodics.client_id' => 'foodics-client-id',
        'services.foodics.client_secret' => 'foodics-client-secret',
        'services.foodics.redirect_uri' => 'https://app.test/foodics/auth/callback',
    ]);
});

function callbackRequest(array $query = [], array $session = []): Request
{
    $request = Request::create('/callback', 'GET', $query);
    $request->setLaravelSession(app('session.store'));

    foreach ($session as $key => $value) {
        $request->session()->put($key, $value);
    }

    return $request;
}

it('stores daftra authorization code and redirects to foodics when foodics is missing', function () {
    $request = callbackRequest(['code' => 'daftra-code']);

    $routeName = app(ProviderConnectionService::class)->handleDaftraCallback($request);

    expect($routeName)->toBe('foodics.auth');
    expect($request->session()->get('pending_daftra_code'))->toBe('daftra-code');
    expect($request->session()->has('pending_foodics_code'))->toBeFalse();
    expect(User::query()->count())->toBe(0);
    expect(ProviderToken::query()->count())->toBe(0);
    $this->assertGuest();
});

it('stores foodics authorization code and redirects to daftra when daftra is missing', function () {
    $request = callbackRequest(
        ['code' => 'foodics-code', 'state' => 'valid-state'],
        ['foodics_state' => 'valid-state'],
    );

    $routeName = app(ProviderConnectionService::class)->handleFoodicsCallback($request);

    expect($routeName)->toBe('daftra.auth');
    expect($request->session()->get('pending_foodics_code'))->toBe('foodics-code');
    expect($request->session()->has('pending_daftra_code'))->toBeFalse();
    expect(User::query()->count())->toBe(0);
    expect(ProviderToken::query()->count())->toBe(0);
    $this->assertGuest();
});

it('rejects an invalid foodics state parameter', function () {
    $request = callbackRequest(
        ['code' => 'foodics-code', 'state' => 'invalid-state'],
        ['foodics_state' => 'valid-state'],
    );

    expect(fn () => app(ProviderConnectionService::class)->handleFoodicsCallback($request))
        ->toThrow(BadRequestHttpException::class, 'Invalid state parameter');
});

it('exchanges both pending codes, creates the user, stores provider tokens, logs in, and clears session state', function () {
    Http::fake([
        'api.daftra.test/oauth/token' => Http::response([
            'access_token' => 'daftra-access-token',
            'refresh_token' => 'daftra-refresh-token',
            'expires_in' => 3600,
            'site_id' => '12345',
            'subdomain' => 'myshop.daftra.com',
        ]),
        'api.daftra.test/api2/site_info' => Http::response([
            'result' => 'successful',
            'code' => 200,
            'data' => [
                'Site' => [
                    'id' => '12345',
                    'business_name' => 'My Shop',
                    'subdomain' => 'myshop.daftra.com',
                ],
            ],
        ]),
        'api.foodics.test/oauth/token' => Http::response([
            'access_token' => 'foodics-access-token',
            'refresh_token' => 'foodics-refresh-token',
            'expires_in' => 3600,
        ]),
        'api.foodics.test/v5/whoami' => Http::response([
            'data' => [
                'business' => [
                    'id' => 'uuid-123',
                    'reference' => '67890',
                    'name' => 'Foodics Restaurant',
                ],
                'user' => [
                    'name' => 'John Doe',
                    'email' => 'john@example.com',
                ],
            ],
        ]),
    ]);

    $request = callbackRequest(
        ['code' => 'foodics-code', 'state' => 'valid-state'],
        [
            'foodics_state' => 'valid-state',
            'pending_daftra_code' => 'daftra-code',
        ],
    );

    $routeName = app(ProviderConnectionService::class)->handleFoodicsCallback($request);

    expect($routeName)->toBe('dashboard');
    $this->assertAuthenticated();

    $user = User::query()->first();
    expect($user)->not->toBeNull();
    expect($user->daftra_id)->toBe('12345');
    expect($user->daftra_meta)->toBe([
        'subdomain' => 'myshop.daftra.com',
        'business_name' => 'My Shop',
    ]);
    expect($user->foodics_ref)->toBe('67890');
    expect($user->foodics_id)->toBe('uuid-123');
    expect($user->foodics_meta)->toBe([
        'business_name' => 'Foodics Restaurant',
        'business_id' => 'uuid-123',
    ]);

    expect($user->providerTokens()->where('provider', 'daftra')->exists())->toBeTrue();
    expect($user->providerTokens()->where('provider', 'foodics')->exists())->toBeTrue();

    expect($request->session()->has('pending_daftra_code'))->toBeFalse();
    expect($request->session()->has('pending_foodics_code'))->toBeFalse();
    expect($request->session()->has('daftra_account'))->toBeFalse();
    expect($request->session()->has('foodics_account'))->toBeFalse();
    expect($request->session()->has('foodics_state'))->toBeFalse();
});

it('keeps the exchanged daftra account and clears consumed pending codes when the foodics exchange fails', function () {
    Http::fake([
        'api.daftra.test/oauth/token' => Http::response([
            'access_token' => 'daftra-access-token',
            'refresh_token' => 'daftra-refresh-token',
            'expires_in' => 3600,
            'site_id' => '12345',
            'subdomain' => 'myshop.daftra.com',
        ]),
        'api.daftra.test/api2/site_info' => Http::response([
            'result' => 'successful',
            'code' => 200,
            'data' => [
                'Site' => [
                    'id' => '12345',
                    'business_name' => 'My Shop',
                    'subdomain' => 'myshop.daftra.com',
                ],
            ],
        ]),
        'api.foodics.test/oauth/token' => Http::response([
            'access_token' => 'foodics-access-token',
            'refresh_token' => 'foodics-refresh-token',
            'expires_in' => 3600,
        ]),
        'api.foodics.test/v5/whoami' => Http::response(['error' => 'Unavailable'], 500),
    ]);

    $request = callbackRequest(
        ['code' => 'foodics-code', 'state' => 'valid-state'],
        [
            'foodics_state' => 'valid-state',
            'pending_daftra_code' => 'daftra-code',
        ],
    );

    expect(fn () => app(ProviderConnectionService::class)->handleFoodicsCallback($request))
        ->toThrow(Exception::class, 'Failed to fetch Foodics account info.');

    expect($request->session()->has('daftra_account'))->toBeTrue();
    expect($request->session()->get('daftra_account')['site_id'])->toBe('12345');
    expect($request->session()->has('foodics_account'))->toBeFalse();
    expect($request->session()->has('pending_daftra_code'))->toBeFalse();
    expect($request->session()->has('pending_foodics_code'))->toBeFalse();
    expect(User::query()->count())->toBe(0);
    expect(ProviderToken::query()->count())->toBe(0);
    $this->assertGuest();
});

it('clears the consumed daftra pending code but preserves the unconsumed foodics code when daftra exchange fails', function () {
    Http::fake([
        'api.daftra.test/oauth/token' => Http::response(['error' => 'invalid_grant'], 400),
    ]);

    $request = callbackRequest(
        ['code' => 'foodics-code', 'state' => 'valid-state'],
        [
            'foodics_state' => 'valid-state',
            'pending_daftra_code' => 'spent-daftra-code',
            'pending_foodics_code' => 'foodics-code',
        ],
    );

    expect(fn () => app(ProviderConnectionService::class)->handleFoodicsCallback($request))
        ->toThrow(Exception::class, 'Failed to exchange Daftra authorization code for tokens.');

    expect($request->session()->has('pending_daftra_code'))->toBeFalse();
    expect($request->session()->has('pending_foodics_code'))->toBeTrue();
    expect($request->session()->get('pending_foodics_code'))->toBe('foodics-code');
    expect($request->session()->has('daftra_account'))->toBeFalse();
    expect(User::query()->count())->toBe(0);
    $this->assertGuest();
});

it('completes login reusing an already connected daftra account when only foodics is re-authorized', function () {
    Http::fake([
        'api.foodics.test/oauth/token' => Http::response([
            'access_token' => 'foodics-access-token',
            'refresh_token' => 'foodics-refresh-token',
            'expires_in' => 3600,
        ]),
        'api.foodics.test/v5/whoami' => Http::response([
            'data' => [
                'business' => [
                    'id' => 'uuid-123',
                    'reference' => '67890',
                    'name' => 'Foodics Restaurant',
                ],
                'user' => [
                    'name' => 'John Doe',
                    'email' => 'john@example.com',
                ],
            ],
        ]),
    ]);

    $request = callbackRequest(
        ['code' => 'foodics-code', 'state' => 'valid-state'],
        [
            'foodics_state' => 'valid-state',
            'daftra_account' => [
                'site_id' => '12345',
                'subdomain' => 'myshop.daftra.com',
                'business_name' => 'My Shop',
                'access_token' => 'daftra-access-token',
                'refresh_token' => 'daftra-refresh-token',
                'expires_in' => 3600,
            ],
        ],
    );

    $routeName = app(ProviderConnectionService::class)->handleFoodicsCallback($request);

    expect($routeName)->toBe('dashboard');
    $this->assertAuthenticated();

    $user = User::query()->first();
    expect($user)->not->toBeNull();
    expect($user->daftra_id)->toBe('12345');
    expect($user->foodics_ref)->toBe('67890');
    expect($user->providerTokens()->where('provider', 'daftra')->exists())->toBeTrue();
    expect($user->providerTokens()->where('provider', 'foodics')->exists())->toBeTrue();
});
