<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\ComplianceAlert;
use App\Domain\Compliance\Models\KycVerification;
use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Models\SepaPayeeCheck;
use App\Domain\Sepa\Payee\PayeeCheck;
use App\Domain\Sepa\Payee\PayeeCheckGate;
use App\Domain\Sepa\Payee\PayeeMatch;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * The payee name check after the legal review of 2026-12-18: the law needs
 * the holder's name on a close match, so the protection against reading
 * names in bulk comes from the verified name, limits and a check log.
 */

beforeEach(function (): void {
    config([
        'cache.default'     => 'array',
        'demo.mode'         => false,
        'sepa.enabled'      => true,
        'sepa.transport'    => 'simulator',
        'sepa.bank_code'    => '12345',
        'sepa.vop.provider' => 'simulated',
    ]);
    $this->user = User::factory()->create(['name' => 'Jonas Jonaitis']);
    $this->holder = User::factory()->create(['name' => 'Onute the Great']);
    $this->holderIban = app(IbanAllocator::class)->forAccount(Account::factory()->create(['user_uuid' => $this->holder->uuid]))->value();
    payeeVerifiedName($this->holder, 'Ona', 'Onaitė');

    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);
});

function payeeVerifiedName(User $user, string $first, string $last): void
{
    KycVerification::create([
        'user_id'            => $user->id,
        'type'               => KycVerification::TYPE_IDENTITY,
        'status'             => KycVerification::STATUS_COMPLETED,
        'provider'           => 'ondato',
        'provider_reference' => 'idv-' . Str::random(10),
        'target_level'       => 'verified',
        'verification_data'  => [],
        'first_name'         => $first,
        'last_name'          => $last,
        'completed_at'       => now(),
    ]);
}

/** An IBAN at another Lithuanian bank, so the simulated check answers it. */
function payeeOtherIban(int $n): string
{
    return Iban::lithuanian('73000', str_pad((string) $n, 11, '0', STR_PAD_LEFT))->value();
}

/** A verifier that answers every IBAN with $result and counts the calls. */
function payeeAnsweringVerifier(PayeeMatch $result): object
{
    $verifier = new class ($result) implements PayeeVerifier {
        public int $calls = 0;

        public function __construct(private readonly PayeeMatch $result)
        {
        }

        public function verify(Iban $iban, string $name): PayeeCheck
        {
            $this->calls++;

            return new PayeeCheck($this->result, $this->result === PayeeMatch::CloseMatch ? 'Hans Muster' : null);
        }
    };
    app()->instance(PayeeVerifier::class, $verifier);

    return $verifier;
}

describe('the name an answer reveals', function (): void {
    it('answers a close match with the verified legal name, not the name the customer chose', function (): void {
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $this->holderIban, 'name' => 'Ona Onaitte'])
            ->assertOk()
            ->assertJsonPath('data.result', 'close_match')
            ->assertJsonPath('data.suggested_name', 'Ona Onaitė');

        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $this->holderIban, 'name' => 'Onute the Great'])
            ->assertOk()
            ->assertJsonPath('data.result', 'no_match')
            ->assertJsonPath('data.suggested_name', null);
    });

    it('answers not possible for a holder without a completed identity check', function (): void {
        $unverified = User::factory()->create(['name' => 'Petras Petraitis']);
        $iban = app(IbanAllocator::class)->forAccount(Account::factory()->create(['user_uuid' => $unverified->uuid]))->value();

        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $iban, 'name' => 'Petras Petraitis'])
            ->assertOk()
            ->assertJsonPath('data.result', 'not_possible')
            ->assertJsonPath('data.suggested_name', null);
    });

    it('gives a name on the demo only for a demo persona or the person asking', function (): void {
        config(['demo.mode' => true]);
        $persona = User::factory()->create(['name' => 'Sofia Martinez', 'email' => 'demo.argentina@gcu.global']);
        $personaIban = app(IbanAllocator::class)->forAccount(Account::factory()->create(['user_uuid' => $persona->uuid]))->value();
        $ownIban = app(IbanAllocator::class)->forAccount(Account::factory()->create(['user_uuid' => $this->user->uuid]))->value();

        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $this->holderIban, 'name' => 'Ona Onaitė'])->assertJsonPath('data.result', 'not_possible');
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $personaIban, 'name' => 'Sofia Martines'])
            ->assertJsonPath('data.result', 'close_match')
            ->assertJsonPath('data.suggested_name', 'Sofia Martinez');
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $ownIban, 'name' => 'Jonas Jonaitis'])->assertJsonPath('data.result', 'match');
    });
});

describe('answers after the final review', function (): void {
    it('answers not possible for the IBAN of a holder who deleted their account', function (): void {
        $this->holder->update(['name' => 'ANONYMIZED_x', 'email' => 'deleted-' . $this->holder->uuid . '@anonymized.local']);

        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $this->holderIban, 'name' => 'Ona Onaitte'])
            ->assertOk()
            ->assertJsonPath('data.result', 'not_possible')
            ->assertJsonPath('data.suggested_name', null);
    });

    it('repeats the answer of the last 15 minutes without asking or counting again', function (): void {
        $verifier = payeeAnsweringVerifier(PayeeMatch::Match);
        $iban = payeeOtherIban(7);

        for ($i = 0; $i < 8; $i++) {
            $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $iban, 'name' => 'Hans Muster'])->assertJsonPath('data.result', 'match');
        }

        expect($verifier->calls)->toBe(1)
            ->and(SepaPayeeCheck::query()->count())->toBe(1);

        $this->travel(16)->minutes();
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $iban, 'name' => 'Hans Muster'])->assertJsonPath('data.result', 'match');
        expect($verifier->calls)->toBe(2);
    });

    it('lets the payer still pay once the limit is reached, without showing a name', function (): void {
        $account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
        Tests\Support\LedgerBalances::seed($account->uuid, 'EUR', 100000);
        RateLimiter::clear(PayeeCheckGate::limitKey($this->user));
        for ($i = 0; $i < PayeeCheckGate::CHECKS_PER_MINUTE; $i++) {
            RateLimiter::hit(PayeeCheckGate::limitKey($this->user), 60);
        }
        $body = [
            'account_uuid'  => $account->uuid,
            'creditor_name' => 'VOP CLOSE MATCH',
            'creditor_iban' => payeeOtherIban(3),
            'amount'        => '12.50',
        ];

        $this->postJson('/api/v1/sepa/payments', $body, ['Idempotency-Key' => 'payee-limit-pay-0001'])
            ->assertStatus(422)
            ->assertJsonPath('error.payee_check.result', 'not_possible')
            ->assertJsonPath('error.payee_check.suggested_name', null);

        $this->postJson('/api/v1/sepa/payments', $body + ['payee_check_accepted' => true], ['Idempotency-Key' => 'payee-limit-pay-0002'])
            ->assertSuccessful();
    });
});

describe('the limits', function (): void {
    it('uses the limits of the legal review', function (): void {
        expect(PayeeCheckGate::CHECKS_PER_MINUTE)->toBe(10)
            ->and(PayeeCheckGate::CHECKS_PER_DAY)->toBe(100)
            ->and(PayeeCheckGate::DEMO_CHECKS_PER_MINUTE)->toBe(5)
            ->and(PayeeCheckGate::DEMO_CHECKS_PER_DAY)->toBe(30)
            ->and(PayeeCheckGate::CHECKS_PER_IBAN)->toBe(5)
            ->and(PayeeCheckGate::MISMATCHED_IBANS_PER_DAY)->toBe(20)
            ->and(PayeeCheckGate::IBAN_ALERT_ANSWERS)->toBe(20);
    });

    it('allows 10 checks a minute', function (): void {
        for ($i = 0; $i < PayeeCheckGate::CHECKS_PER_MINUTE; $i++) {
            $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban($i), 'name' => 'Hans Muster'])->assertOk();
        }

        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban(99), 'name' => 'Hans Muster'])->assertStatus(429)->assertHeader('Retry-After');
    });

    it('allows 100 checks a day', function (): void {
        for ($i = 0; $i < PayeeCheckGate::CHECKS_PER_DAY; $i++) {
            if ($i % PayeeCheckGate::CHECKS_PER_MINUTE === 0) {
                RateLimiter::clear(PayeeCheckGate::limitKey($this->user));
            }
            $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban($i), 'name' => 'Hans Muster'])->assertOk();
        }
        RateLimiter::clear(PayeeCheckGate::limitKey($this->user));

        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban(500), 'name' => 'Hans Muster'])->assertStatus(429)->assertHeader('Retry-After');
    });

    it('has smaller limits on the demo', function (): void {
        config(['demo.mode' => true]);

        for ($i = 0; $i < PayeeCheckGate::DEMO_CHECKS_PER_MINUTE; $i++) {
            $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban($i), 'name' => 'Hans Muster'])->assertOk();
        }

        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban(99), 'name' => 'Hans Muster'])->assertStatus(429);
    });

    it('stops asking about one IBAN after 5 checks in a day, and the payer can still pay', function (): void {
        $verifier = payeeAnsweringVerifier(PayeeMatch::Match);
        $iban = payeeOtherIban(1);

        // Different names: the same name within 15 minutes gets the answer it
        // already had, without counting again.
        for ($i = 0; $i < PayeeCheckGate::CHECKS_PER_IBAN; $i++) {
            $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $iban, 'name' => "Hans Muster {$i}"])->assertJsonPath('data.result', 'match');
        }
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $iban, 'name' => 'Hans Muster 9'])->assertOk()->assertJsonPath('data.result', 'not_possible');

        expect($verifier->calls)->toBe(PayeeCheckGate::CHECKS_PER_IBAN);

        $this->travel(25)->hours();
        RateLimiter::clear(PayeeCheckGate::limitKey($this->user));
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $iban, 'name' => 'Hans Muster'])->assertJsonPath('data.result', 'match');
    });

    it('stops answering for the day after 20 IBANs that did not match, and opens one review', function (): void {
        $verifier = payeeAnsweringVerifier(PayeeMatch::NoMatch);

        for ($i = 0; $i < PayeeCheckGate::MISMATCHED_IBANS_PER_DAY; $i++) {
            if ($i % PayeeCheckGate::CHECKS_PER_MINUTE === 0) {
                RateLimiter::clear(PayeeCheckGate::limitKey($this->user));
            }
            $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban($i), 'name' => 'Hans Muster'])->assertJsonPath('data.result', 'no_match');
        }
        RateLimiter::clear(PayeeCheckGate::limitKey($this->user));

        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban(100), 'name' => 'Hans Muster'])->assertOk()->assertJsonPath('data.result', 'not_possible');
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban(101), 'name' => 'Hans Muster'])->assertOk()->assertJsonPath('data.result', 'not_possible');

        expect($verifier->calls)->toBe(PayeeCheckGate::MISMATCHED_IBANS_PER_DAY)
            ->and(ComplianceAlert::query()->where('type', 'sepa_payee_check_review')->count())->toBe(1);
        $alert = ComplianceAlert::query()->where('type', 'sepa_payee_check_review')->firstOrFail();
        expect($alert->entity_type)->toBe('user')
            ->and($alert->entity_id)->toBe((string) $this->user->uuid);
    });

    it('raises one fraud alert when one of our IBANs gets more than 20 answers other than a match in a day', function (): void {
        for ($u = 0; $u < 5; $u++) {
            Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
            for ($i = 0; $i < PayeeCheckGate::CHECKS_PER_IBAN; $i++) {
                // The answers themselves do not change.
                $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $this->holderIban, 'name' => "Someone Else {$i}"])->assertJsonPath('data.result', 'no_match');
            }
        }

        $alerts = ComplianceAlert::query()->where('type', 'sepa_payee_check_iban')->get();
        expect($alerts)->toHaveCount(1)
            ->and(json_encode($alerts->first()?->toArray()))->not->toContain($this->holderIban);
    });
});

describe('the check log', function (): void {
    it('keeps a keyed hash of the IBAN and the answer, never a name', function (): void {
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $this->holderIban, 'name' => 'Ona Onaitte'])->assertJsonPath('data.result', 'close_match');

        $row = SepaPayeeCheck::query()->sole();
        $stored = (string) json_encode($row->getAttributes());

        expect($row->user_id)->toBe($this->user->id)
            ->and($row->iban_hash)->toBe(hash_hmac('sha256', $this->holderIban, (string) config('app.key')))
            ->and($row->country)->toBe('LT')
            ->and($row->path)->toBe('own')
            ->and($row->result)->toBe('close_match')
            ->and($row->limited)->toBeFalse()
            ->and($stored)->not->toContain('Ona')
            ->and($stored)->not->toContain($this->holderIban)
            ->and(Schema::getColumnListing('sepa_payee_checks'))->not->toContain('name');
    });

    it('deletes the log after 13 months', function (): void {
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban(1), 'name' => 'Hans Muster']);
        $this->travel(13)->months();
        $this->travel(1)->days();
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => payeeOtherIban(2), 'name' => 'Hans Muster']);

        $this->artisan('model:prune', ['--model' => [SepaPayeeCheck::class]])->assertSuccessful();

        expect(SepaPayeeCheck::query()->count())->toBe(1);
    });
});

it('gives out account numbers that cannot be guessed from the order of accounts', function (): void {
    $allocator = app(IbanAllocator::class);
    $numbers = [];
    for ($i = 0; $i < 3; $i++) {
        $numbers[] = substr($allocator->forAccount(Account::factory()->create())->value(), 9);
    }

    expect($numbers)->not->toBe(['00000000002', '00000000003', '00000000004'])
        ->and(array_unique($numbers))->toHaveCount(3);
    foreach ($numbers as $number) {
        expect((int) $number)->toBeGreaterThan(1000);
    }
});
