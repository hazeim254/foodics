<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('redirects authenticated user from login to home', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/login')
        ->assertRedirect(route('dashboard'));
});

it('shows login page for guests', function () {
    $this->get('/login')
        ->assertOk()
        ->assertViewIs('login');
});

it('shows login page with no providers connected', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('daftra-ar.svg', false)
        ->assertSee('foodics-logo.svg', false);
});

it('shows daftra connected state when daftra_account in session', function () {
    $this->withSession(['daftra_account' => ['subdomain' => 'myshop', 'site_id' => 1]])
        ->get('/login')
        ->assertOk()
        ->assertSee('Daftra Connected')
        ->assertSee('foodics-logo.svg', false);
});

it('shows foodics connected state when foodics_account in session', function () {
    $this->withSession(['foodics_account' => ['business_name' => 'My Restaurant', 'business_id' => 'abc']])
        ->get('/login')
        ->assertOk()
        ->assertSee('Foodics Connected')
        ->assertSee('daftra-ar.svg', false);
});

it('redirects to home when both providers are in session', function () {
    $this->withSession([
        'daftra_account' => ['subdomain' => 'myshop', 'site_id' => 1],
        'foodics_account' => ['business_name' => 'My Restaurant', 'business_id' => 'abc'],
    ])
        ->get('/login')
        ->assertRedirect(route('dashboard'));
});

it('redirects unauthenticated users from dashboard to login', function () {
    $this->get('/dashboard')
        ->assertRedirect('/login');
});

it('allows authenticated users to access the dashboard', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk();
});

it('requests required scopes when redirecting to foodics oauth', function () {
    $response = $this->get(route('foodics.auth'));

    $response->assertRedirect();

    $redirectUrl = $response->headers->get('Location');
    $query = [];
    parse_str((string) parse_url((string) $redirectUrl, PHP_URL_QUERY), $query);

    expect($query)->toHaveKey('scope');

    $requestedScopes = explode(' ', $query['scope']);

    expect($requestedScopes)->toContain(
        'orders.list',
        'orders.get',
        'general.read',
        'customers.list',
        'customers.get',
    );
});

it('stores foodics code and redirects to daftra without exchanging tokens', function () {
    $response = $this
        ->withSession(['foodics_state' => 'valid-state'])
        ->get(route('foodics.callback', [
            'code' => 'foodics-code',
            'state' => 'valid-state',
        ]));

    $response->assertRedirect(route('daftra.auth'));
    $response->assertSessionHas('pending_foodics_code', 'foodics-code');
    expect(User::query()->count())->toBe(0);
    $this->assertGuest();
});

it('rejects foodics callback with invalid state', function () {
    $response = $this
        ->withSession(['foodics_state' => 'valid-state'])
        ->get(route('foodics.callback', [
            'code' => 'foodics-code',
            'state' => 'invalid-state',
        ]));

    $response->assertBadRequest();
});

it('login page uses ltr direction for english locale', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('dir="ltr"', false);
});

it('login page uses rtl direction for arabic locale', function () {
    app()->setLocale('ar');

    $this->get('/login')
        ->assertOk()
        ->assertSee('dir="rtl"', false);
});
