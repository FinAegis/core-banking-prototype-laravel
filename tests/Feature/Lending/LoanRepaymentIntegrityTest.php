<?php

declare(strict_types=1);

use App\Domain\Lending\Aggregates\Loan as LoanAggregate;
use App\Domain\Lending\Models\Loan;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * An active loan of 1200 over 12 months for the given borrower.
 *
 * @return array{0: string, 1: array<string, mixed>}
 */
function activeLoanFor(User $borrower): array
{
    $loanId = (string) Str::uuid();

    LoanAggregate::createFromApplication($loanId, (string) Str::uuid(), (string) $borrower->id, '1200.00', 10.0, 12, [])
        ->fund(['investor_1'], '1200.00')
        ->disburse('1200.00')
        ->persist();

    $loan = Loan::findOrFail($loanId);
    $first = collect($loan->repayment_schedule)->firstWhere('payment_number', 1);
    assert(is_array($first));

    return [$loanId, $first];
}

/**
 * @param array<string, mixed> $payment
 */
function scheduledTotal(array $payment): string
{
    $principal = (string) $payment['principal'];
    $interest = (string) $payment['interest'];
    assert(is_numeric($principal) && is_numeric($interest));

    return bcadd($principal, $interest, 2);
}

beforeEach(function (): void {
    config(['sub_products.lending.enabled' => true, 'demo.mode' => true]);
    $subProducts = Mockery::mock(App\Domain\Product\Services\SubProductService::class);
    $subProducts->shouldReceive('isEnabled')->andReturn(true);
    app()->instance(App\Domain\Product\Services\SubProductService::class, $subProducts);
    $this->borrower = User::factory()->create();
    Sanctum::actingAs($this->borrower, ['read', 'write', 'delete']);
});

it('refuses a payment smaller than the scheduled amount and leaves the loan untouched', function (): void {
    [$loanId] = activeLoanFor($this->borrower);

    $this->postJson("/api/lending/loans/{$loanId}/payments", ['amount' => '0.01', 'payment_number' => 1])
        ->assertStatus(422);

    expect((string) Loan::findOrFail($loanId)->total_principal_paid)->toBeIn(['0', '0.00', '']);
});

it('records the scheduled payment once and refuses the same payment number again', function (): void {
    [$loanId, $first] = activeLoanFor($this->borrower);
    $amount = scheduledTotal($first);

    $this->postJson("/api/lending/loans/{$loanId}/payments", ['amount' => $amount, 'payment_number' => 1])
        ->assertOk();
    $this->postJson("/api/lending/loans/{$loanId}/payments", ['amount' => $amount, 'payment_number' => 1])
        ->assertStatus(422);

    $paidPrincipal = (string) Loan::findOrFail($loanId)->total_principal_paid;
    $scheduledPrincipal = (string) $first['principal'];
    assert(is_numeric($paidPrincipal) && is_numeric($scheduledPrincipal));
    expect(bccomp($paidPrincipal, $scheduledPrincipal, 2))->toBe(0);
});

it('refuses repayments outside demo mode, because the API takes no money from the borrower', function (): void {
    config(['demo.mode' => false, 'demo.sandbox.enabled' => false]);
    [$loanId, $first] = activeLoanFor($this->borrower);

    $this->postJson("/api/lending/loans/{$loanId}/payments", ['amount' => scheduledTotal($first), 'payment_number' => 1])
        ->assertStatus(503)
        ->assertJsonPath('error', 'LOAN_REPAYMENT_UNAVAILABLE');
});
