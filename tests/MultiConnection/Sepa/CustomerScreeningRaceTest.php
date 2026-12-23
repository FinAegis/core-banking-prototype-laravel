<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Sepa;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Models\User;
use Closure;
use Tests\MultiConnection\MultiConnectionTestCase;

function mcListedCustomer(): User
{
    config([
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'simulated',
        'sepa.screening.simulated_names' => ['SANCTIONED PERSON'],
    ]);
    $user = User::factory()->createOne(['name' => 'Sanctioned Person']);
    app(IbanAllocator::class)->forAccount(Account::factory()->createOne(['user_uuid' => $user->uuid]));

    return $user;
}

/** Runs $write once, just before the first result of the customer is saved. */
function mcBeforeFirstResult(User $user, Closure $write): void
{
    $armed = true;
    SepaCustomerScreening::creating(function (SepaCustomerScreening $row) use ($user, $write, &$armed): void {
        if ($armed && (int) $row->user_id === (int) $user->id) {
            $armed = false;
            $write();
        }
    });
}

it('stores the first result of a customer once when two checks race', function (): void {
    /** @var MultiConnectionTestCase $this */
    $user = mcListedCustomer();
    $raced = false;
    mcBeforeFirstResult($user, function () use ($user, &$raced): void {
        $raced = $this->asAnotherRequest(fn (): bool => SepaCustomerScreening::query()->insert([
            'user_id' => $user->id, 'status' => 'clear', 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));
    });

    $row = app(CustomerScreening::class)->screen($user);

    expect($raced)->toBeTrue()
        ->and($row->status)->toBe('hit')
        ->and(SepaCustomerScreening::query()->where('user_id', $user->id)->pluck('status')->all())->toBe(['hit'])
        ->and(SepaException::query()->where('type', 'customer_screening_hit')->count())->toBe(1);
});

it('opens no second case when another check of the first result already opened one', function (): void {
    /** @var MultiConnectionTestCase $this */
    $user = mcListedCustomer();
    // The other check has stored the hit and opened the case, but has not yet
    // linked the case to the stored result.
    $case = null;
    mcBeforeFirstResult($user, function () use ($user, &$case): void {
        $case = $this->asAnotherRequest(function () use ($user): SepaException {
            SepaCustomerScreening::query()->insert([
                'user_id' => $user->id, 'status' => 'hit', 'entity_key' => 'simulated:SANCTIONED PERSON', 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return app(SepaExceptionQueue::class)->open('customer_screening_hit', null, ['user_id' => $user->id, 'entity_key' => 'simulated:SANCTIONED PERSON']);
        });
    });

    $row = app(CustomerScreening::class)->screen($user);

    expect($case)->toBeInstanceOf(SepaException::class)
        ->and(SepaException::query()->where('type', 'customer_screening_hit')->count())->toBe(1)
        ->and($row->case_uuid)->toBe($case?->uuid)
        ->and(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::BLOCKED);
});
