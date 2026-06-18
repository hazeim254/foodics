<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.daftra.base_url' => 'https://api.daftra.test']);
    config(['services.daftra.client_id' => 'test-client-id']);
    config(['services.daftra.client_secret' => 'test-client-secret']);
    config(['services.daftra.redirect_uri' => 'https://app.test/daftra/callback']);
    config(['services.foodics.oauth_url' => 'https://api.foodics.test']);
    config(['services.foodics.client_id' => 'foodics-client-id']);
    config(['services.foodics.client_secret' => 'foodics-client-secret']);
    config(['services.foodics.redirect_uri' => 'https://app.test/foodics/callback']);
});

it('stores daftra code and redirects to foodics without exchanging tokens', function () {
    $response = $this->get(route('daftra.callback', ['code' => 'test-code']));

    $response->assertRedirect(route('foodics.auth'));
    $response->assertSessionHas('pending_daftra_code', 'test-code');
    expect(User::query()->count())->toBe(0);
    $this->assertGuest();
});

it('creates user with business name in daftra meta when both provider codes are pending', function () {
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

    $response = $this
        ->withSession(['pending_foodics_code' => 'foodics-code'])
        ->get(route('daftra.callback', ['code' => 'daftra-code']));

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticated();

    $user = User::first();
    expect($user->daftra_id)->toBe('12345');
    expect($user->daftra_meta)->toBe([
        'subdomain' => 'myshop.daftra.com',
        'business_name' => 'My Shop',
    ]);
    expect($user->foodics_ref)->toBe('67890');
});

it('fails when site info request fails', function () {
    Http::fake([
        'api.daftra.test/oauth/token' => Http::response([
            'access_token' => 'daftra-access-token',
            'refresh_token' => 'daftra-refresh-token',
            'expires_in' => 3600,
            'site_id' => '12345',
            'subdomain' => 'myshop.daftra.com',
        ]),
        'api.daftra.test/api2/site_info' => Http::response(['error' => 'Unauthorized'], 401),
    ]);

    $response = $this
        ->withSession(['pending_foodics_code' => 'foodics-code'])
        ->get(route('daftra.callback', ['code' => 'test-code']));

    $response->assertServerError();
});
