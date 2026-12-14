<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiTenant;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;
use Tests\Support\FinventiTestKit;

/*
 * Finventi numbers payments per tenant and environment. When one database
 * moves from the sandbox tenant to the production tenant, payment 901 of
 * production is another payment than payment 901 of the sandbox, and must
 * be credited, answered and checked as its own.
 */

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
    Http::fake([
        FinventiTestKit::TOKEN_URL                                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments?*direction=INBOUND*' => Http::response(['data' => [], 'meta' => ['nextPageToken' => null]]),
    ]);
});

function tenantReceive(TestCase $test, string $iban, int $cents, string $endToEndId, string $scheme = 'SEPA_CT'): void
{
    Http::fake([
        FinventiTestKit::API . '/v3/payments/901' => Http::response(FinventiTestKit::payment([
            'id'               => 901,
            'direction'        => 'INBOUND',
            'status'           => 'COMPLETED',
            'scheme'           => $scheme,
            'instructedAmount' => $cents,
            'endToEndId'       => $endToEndId,
            'debtor'           => ['name' => 'Jonas Jonaitis', 'account' => ['iban' => 'DE89370400440532013000'], 'agent' => ['bic' => 'COBADEFFXXX']],
            'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $iban], 'agent' => ['bic' => 'FINALT21XXX']],
        ])),
    ]);
    FinventiTestKit::webhook($test, FinventiTestKit::notification(['trx_id' => 901, 'direction' => 'INBOUND', 'status' => 'Completed', 'amount' => $cents, 'end_to_end_id' => $endToEndId]))->assertOk();
}

it('credits payment 901 of the production tenant although the sandbox had a payment 901', function (): void {
    tenantReceive($this, $this->iban, 4000, 'SANDBOX-E2E');
    $sandboxId = FinventiIds::incomingMessageId(901);

    config(['sepa.finventi.environment' => 'production']);
    tenantReceive($this, $this->iban, 4000, 'SANDBOX-E2E');
    $productionId = FinventiIds::incomingMessageId(901);

    $received = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->orderBy('id')->get();
    expect($sandboxId)->not->toBe($productionId)
        ->and($received->pluck('message_id')->all())->toBe([$sandboxId, $productionId])
        ->and($received->pluck('status')->all())->toBe([SepaPaymentStatus::Credited, SepaPaymentStatus::Credited])
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(8000);
});

it('opens a case for each tenant\'s own transaction 901', function (): void {
    tenantReceive($this, $this->iban, 4000, 'E2E-1', 'SWIFT');
    tenantReceive($this, $this->iban, 4000, 'E2E-1', 'SWIFT');

    config(['sepa.finventi.environment' => 'production']);
    tenantReceive($this, $this->iban, 4000, 'E2E-1', 'SWIFT');

    $cases = SepaException::query()->where('type', 'finventi_not_sepa')->get();
    expect($cases)->toHaveCount(2)
        ->and($cases->pluck('details.tenant_key')->all())->toBe(['sandbox:tenant1', 'production:tenant1']);
});

it('reads only the message ids of the current tenant', function (): void {
    $sandbox = FinventiIds::incomingMessageId(901);

    expect(FinventiIds::incomingPaymentId($sandbox))->toBe(901)
        ->and(mb_strlen(FinventiIds::incomingMessageId(PHP_INT_MAX)))->toBeLessThanOrEqual(35);

    config(['sepa.finventi.environment' => 'production']);
    expect(FinventiIds::incomingPaymentId($sandbox))->toBeNull()
        // An untagged id from before the tenant scoping is read only for the
        // tenant those rows were declared to belong to.
        ->and(FinventiIds::incomingPaymentId('FNV901'))->toBeNull();

    config(['sepa.finventi.existing_rows_tenant_key' => 'production:tenant1']);
    expect(FinventiIds::incomingPaymentId('FNV901'))->toBe(901)
        ->and(FinventiIds::incomingMessageIds(901))->toBe([FinventiIds::incomingMessageId(901), 'FNV901']);
});

it('stamps rows from before the tenant scoping only with a tenant key named for them', function (): void {
    config(['sepa.finventi.existing_rows_tenant_key' => '']);
    expect(fn () => FinventiTenant::keyForExistingRows())->toThrow(RuntimeException::class);

    config(['sepa.finventi.existing_rows_tenant_key' => 'sandbox:tenant1']);
    expect(FinventiTenant::keyForExistingRows())->toBe('sandbox:tenant1');
});
