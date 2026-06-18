# Deferred Dual-Provider Auth Service Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Require users to authorize both Daftra and Foodics before the app exchanges OAuth codes, persists provider tokens, and logs the user in.

**Architecture:** Move provider callback orchestration into a dedicated service so `AuthController` remains thin. The service stores pending authorization codes in the session, redirects immediately to the missing provider, and exchanges both codes only after both providers have authorized. The existing login page remains available for manual or interrupted connection flows.

**Tech Stack:** Laravel, Pest, Laravel HTTP client fakes, encrypted Eloquent provider tokens

---

## File Structure

| File | Action | Responsibility |
|------|--------|----------------|
| `app/Services/Auth/ProviderConnectionService.php` | Create | Own deferred OAuth callback flow, token exchange, user creation, token persistence, login, and session cleanup |
| `app/Http/AuthController.php` | Modify | Delegate callbacks to `ProviderConnectionService` and keep provider redirect/login page actions |
| `tests/Feature/Services/Auth/ProviderConnectionServiceTest.php` | Create | Prove deferred code storage, immediate redirects, final token exchange, login, and cleanup |
| `tests/Feature/AuthControllerTest.php` | Modify | Preserve login page behavior and add/adjust Foodics callback redirect coverage |
| `tests/Feature/DaftraCallbackTest.php` | Modify | Adjust Daftra callback expectations for deferred exchange |

No database migrations, route changes, config changes, or new dependencies are required.

---

## Task 1: Add ProviderConnectionService tests

**Files:**
- Create: `tests/Feature/Services/Auth/ProviderConnectionServiceTest.php`

- [x] **Step 1: Create the failing service test file**

```php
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
```

- [x] **Step 2: Run the new test and verify it fails**

Run:

```bash
php artisan test --compact tests/Feature/Services/Auth/ProviderConnectionServiceTest.php
```

Expected: FAIL because `App\Services\Auth\ProviderConnectionService` does not exist yet.

---

## Task 2: Implement ProviderConnectionService

**Files:**
- Create: `app/Services/Auth/ProviderConnectionService.php`

- [x] **Step 1: Create the service**

```php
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

        if (! $request->session()->has('pending_foodics_code')) {
            return 'foodics.auth';
        }

        $this->exchangePendingAuthorizationCodes($request);

        return 'dashboard';
    }

    public function handleFoodicsCallback(Request $request): string
    {
        $this->validateFoodicsState($request);

        $request->session()->put('pending_foodics_code', $request->input('code'));

        if (! $request->session()->has('pending_daftra_code')) {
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
        $daftra = $this->exchangeDaftraCode($request->session()->get('pending_daftra_code'));
        $foodics = $this->exchangeFoodicsCode($request->session()->get('pending_foodics_code'));

        $request->session()->put('daftra_account', $daftra);
        $request->session()->put('foodics_account', $foodics);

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
```

- [x] **Step 2: Run the service tests**

Run:

```bash
php artisan test --compact tests/Feature/Services/Auth/ProviderConnectionServiceTest.php
```

Expected: PASS.

- [x] **Step 3: Commit**

```bash
git add app/Services/Auth/ProviderConnectionService.php tests/Feature/Services/Auth/ProviderConnectionServiceTest.php
git commit -m "test: cover deferred provider connection service"
```

---

## Task 3: Thin AuthController callbacks

**Files:**
- Modify: `app/Http/AuthController.php`

- [x] **Step 1: Update the controller to inject and delegate to the service**

Replace the existing callback methods and remove now-unused imports/logic from the controller. The resulting file should keep `daftraRedirect()`, `foodicsRedirect()`, and `loginForm()`, and delegate callbacks like this:

```php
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
```

- [x] **Step 2: Run focused existing auth tests**

Run:

```bash
php artisan test --compact tests/Feature/AuthControllerTest.php tests/Feature/DaftraCallbackTest.php tests/Feature/Services/Auth/ProviderConnectionServiceTest.php
```

Expected: FAIL because existing callback tests still expect first callback to redirect to `/login` and still expect token exchange during a single provider callback when the other provider account is stored in session.

---

## Task 4: Update callback feature tests for deferred exchange

**Files:**
- Modify: `tests/Feature/DaftraCallbackTest.php`
- Modify: `tests/Feature/AuthControllerTest.php`

- [x] **Step 1: Update Daftra callback tests**

In `tests/Feature/DaftraCallbackTest.php`, replace the current first two tests with these tests and keep the existing site-info failure test adjusted to run only after both codes are present:

```php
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
```

Update the existing failing site-info test session setup to include `pending_foodics_code` and fake the Foodics token/whoami endpoints:

```php
$response = $this
    ->withSession(['pending_foodics_code' => 'foodics-code'])
    ->get(route('daftra.callback', ['code' => 'test-code']));
```

- [x] **Step 2: Add Foodics callback tests to `tests/Feature/AuthControllerTest.php`**

Add these tests near the existing OAuth redirect tests:

```php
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
```

- [x] **Step 3: Run focused auth tests**

Run:

```bash
php artisan test --compact tests/Feature/AuthControllerTest.php tests/Feature/DaftraCallbackTest.php tests/Feature/Services/Auth/ProviderConnectionServiceTest.php
```

Expected: PASS.

- [x] **Step 4: Commit**

```bash
git add app/Http/AuthController.php tests/Feature/AuthControllerTest.php tests/Feature/DaftraCallbackTest.php
git commit -m "feat: defer provider token exchange until both callbacks complete"
```

---

## Task 5: Formatting and final verification

**Files:**
- Modify only files touched by Pint if formatting changes are needed.

- [x] **Step 1: Run Pint**

Run:

```bash
vendor/bin/pint --dirty --format agent
```

Expected: PASS and either no files changed or only formatting changes in touched PHP files.

- [x] **Step 2: Re-run focused tests**

Run:

```bash
php artisan test --compact tests/Feature/AuthControllerTest.php tests/Feature/DaftraCallbackTest.php tests/Feature/Services/Auth/ProviderConnectionServiceTest.php
```

Expected: PASS.

- [x] **Step 3: Commit formatting if Pint changed files**

```bash
git add app/Http/AuthController.php app/Services/Auth/ProviderConnectionService.php tests/Feature/AuthControllerTest.php tests/Feature/DaftraCallbackTest.php tests/Feature/Services/Auth/ProviderConnectionServiceTest.php
git commit -m "style: format deferred auth flow"
```

Skip this commit if `git status --short` shows no formatting changes after Pint.

---

## Acceptance Criteria

- First Daftra callback stores only `pending_daftra_code` and redirects immediately to Foodics auth.
- First Foodics callback stores only `pending_foodics_code` and redirects immediately to Daftra auth.
- No `User` or `ProviderToken` records are created until both provider authorization codes are present.
- When the second provider callback completes, both codes are exchanged, both provider tokens are persisted, the app user is created or reused, and the user is authenticated.
- Existing `/login` screen remains functional and keeps its current provider connection buttons and connected-state rendering.
- Foodics state validation remains enforced.
- Focused auth tests pass.

## Notes for Implementers

- The requested deferred code-exchange behavior depends on provider authorization codes remaining valid long enough for the second provider redirect. If either provider uses very short-lived authorization codes, the final exchange can fail with the existing server-error behavior.
- Do not introduce a new database table for pending auth state unless tests prove the session approach is insufficient.
- Do not remove current session keys `daftra_account` or `foodics_account`; the existing login UI and layout already understand them.
