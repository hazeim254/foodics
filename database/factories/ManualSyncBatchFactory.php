<?php

namespace Database\Factories;

use App\Enums\ManualSyncBatchStatus;
use App\Enums\ManualSyncItemStatus;
use App\Models\ManualSyncBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ManualSyncBatch>
 */
class ManualSyncBatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => ManualSyncBatchStatus::Queued,
            'items' => [[
                'order_id' => fake()->uuid(),
                'position' => 1,
                'status' => ManualSyncItemStatus::Queued->value,
                'reason' => null,
                'foodics_reference' => null,
                'invoice_id' => null,
            ]],
            'started_at' => null,
            'completed_at' => null,
        ];
    }
}
