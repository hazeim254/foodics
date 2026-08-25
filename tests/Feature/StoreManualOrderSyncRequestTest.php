<?php

use App\Http\Requests\StoreManualOrderSyncRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

beforeEach(function () {
    Route::post('/_test/manual-order-sync', function (StoreManualOrderSyncRequest $request) {
        return response()->json(['order_ids' => $request->orderIds()]);
    });
});

it('normalizes non-empty lines and keeps submitted order', function () {
    $first = fake()->uuid();
    $second = fake()->uuid();

    $this->postJson('/_test/manual-order-sync', [
        'order_ids' => "  {$first}  \n\n{$second}\n",
    ])->assertOk()->assertExactJson(['order_ids' => [$first, $second]]);
});

it('rejects more than fifty non-empty lines', function () {
    $ids = collect(range(1, 51))->map(fn () => fake()->uuid())->implode("\n");

    $this->post('/_test/manual-order-sync', ['order_ids' => $ids])
        ->assertSessionHasErrors('normalized_order_ids', errorBag: 'manualSync');
});

it('accepts exactly fifty non-empty lines', function () {
    $ids = collect(range(1, 50))->map(fn () => fake()->uuid());

    $this->postJson('/_test/manual-order-sync', [
        'order_ids' => $ids->implode("\n"),
    ])->assertOk()->assertJsonCount(50, 'order_ids');
});

it('rejects an empty textarea', function () {
    $this->post('/_test/manual-order-sync', ['order_ids' => "\n\n"])
        ->assertSessionHasErrors('normalized_order_ids', errorBag: 'manualSync');
});

it('reports the original line number for a malformed uuid', function () {
    $this->post('/_test/manual-order-sync', [
        'order_ids' => fake()->uuid()."\n\nnot-a-uuid",
    ])->assertSessionHasErrors([
        'normalized_order_ids.1' => 'line 3 must be a valid Foodics order UUID.',
    ], errorBag: 'manualSync');
});

it('rejects every duplicated uuid line', function () {
    $id = fake()->uuid();

    $this->post('/_test/manual-order-sync', [
        'order_ids' => "{$id}\n{$id}",
    ])->assertSessionHasErrors([
        'normalized_order_ids.0',
        'normalized_order_ids.1',
    ], errorBag: 'manualSync');
});
