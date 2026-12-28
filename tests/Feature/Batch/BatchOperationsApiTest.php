<?php

/**
 * The batch operations of the REST interface were recorded as running, but
 * nothing ever ran. The interface must say so and must not save a batch.
 */

declare(strict_types=1);

use App\Domain\Batch\Models\BatchJob;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

it('says that batch operations are not available and saves nothing', function (): void {
    Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    Sanctum::actingAs($admin, ['read', 'write', 'delete']);

    $this->postJson('/api/batch-operations/execute', [
        'operations' => [['type' => 'account_interest', 'parameters' => ['rate' => 0.02]]],
    ])
        ->assertStatus(501)
        ->assertJsonPath('error', 'BATCH_OPERATIONS_NOT_AVAILABLE');

    expect(BatchJob::query()->count())->toBe(0);
});
