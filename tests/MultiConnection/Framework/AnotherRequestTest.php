<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Framework;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\MultiConnection\MultiConnectionTestCase;
use Throwable;

// The race tests in this folder stand on these two promises of the test base.
it('commits what another request writes while this one has an open transaction', function (): void {
    /** @var MultiConnectionTestCase $this */
    DB::beginTransaction();
    User::factory()->createOne(['email' => 'first@example.com']);

    $second = $this->asAnotherRequest(function (): array {
        User::factory()->createOne(['email' => 'second@example.com']);

        return User::query()->pluck('email')->all();
    });
    DB::rollBack();

    expect($second)->toBe(['second@example.com'])
        ->and(User::query()->pluck('email')->all())->toBe(['second@example.com']);
});

it('makes another request wait for a row that this one has locked', function (): void {
    /** @var MultiConnectionTestCase $this */
    $user = User::factory()->createOne();
    DB::beginTransaction();
    User::query()->whereKey($user->id)->lockForUpdate()->first();

    $refused = null;
    try {
        $this->asAnotherRequest(fn () => DB::transaction(fn () => User::query()->whereKey($user->id)->lockForUpdate()->first()), 1);
    } catch (Throwable $e) {
        $refused = $e;
    }
    DB::rollBack();

    expect($refused)->not->toBeNull()
        ->and($refused !== null && $this->wasLockTimeout($refused))->toBeTrue();
});
