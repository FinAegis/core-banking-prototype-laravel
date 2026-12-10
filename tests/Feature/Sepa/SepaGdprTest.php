<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Services\GdprService;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Models\User;
use Tests\Support\LedgerBalances;

it('exports the user\'s SEPA payments without internal fields', function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);
    app(SepaPaymentService::class)->send($user, new OutgoingPayment($account->uuid, 'Hans Muster', 'DE89370400440532013000', null, '12.50', 'Rent', 'gdpr-key-000001'));

    $data = app(GdprService::class)->exportUserData($user);

    expect($data['sepa_payments'])->toHaveCount(1)
        ->and($data['sepa_payments'][0]['creditor_iban'])->toBe('DE89370400440532013000')
        ->and($data['sepa_payments'][0]['amount'])->toBe('12.50')
        ->and($data['sepa_payments'][0])->not->toHaveKeys(['metadata', 'idempotency_key', 'user_id']);
});
