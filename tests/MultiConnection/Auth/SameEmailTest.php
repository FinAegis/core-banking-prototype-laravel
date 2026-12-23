<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Auth;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\MultiConnection\MultiConnectionTestCase;

// This request has already seen that the address is free when another request
// takes it in other letters. The database lets only one of the two accounts in.
it('creates one account when two requests register an address in different letters', function (): void {
    /** @var MultiConnectionTestCase $this */
    expect(User::query()->where('email', 'two.people@example.com')->exists())->toBeFalse();

    $this->asAnotherRequest(fn () => User::factory()->create(['email' => 'Two.People@Example.com']));

    expect(fn () => User::factory()->create(['email' => 'two.people@example.com']))
        ->toThrow(UniqueConstraintViolationException::class);
    expect(User::query()->where('email', 'TWO.PEOPLE@example.com')->count())->toBe(1);
});
