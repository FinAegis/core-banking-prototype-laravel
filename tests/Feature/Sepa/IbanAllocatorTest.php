<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\ValueObjects\Iban;

beforeEach(function (): void {
    config(['sepa.bank_code' => '12345']);
});

it('gives an account one IBAN and keeps it', function (): void {
    $account = Account::factory()->create();
    $allocator = app(IbanAllocator::class);

    $first = $allocator->forAccount($account);
    $second = $allocator->forAccount($account);

    expect($first->value())->toBe($second->value())
        ->and(substr($first->value(), 0, 9))->toStartWith('LT')
        ->and(substr($first->value(), 4, 5))->toBe('12345')
        ->and(SepaAccountIban::query()->where('account_uuid', $account->uuid)->count())->toBe(1);
});

it('gives two accounts different IBANs', function (): void {
    $allocator = app(IbanAllocator::class);

    expect($allocator->forAccount(Account::factory()->create())->value())
        ->not->toBe($allocator->forAccount(Account::factory()->create())->value());
});

it('finds the account of one of our IBANs', function (): void {
    $account = Account::factory()->create();
    $allocator = app(IbanAllocator::class);
    $iban = $allocator->forAccount($account);

    expect($allocator->accountFor($iban)?->uuid)->toBe($account->uuid)
        ->and($allocator->accountFor(Iban::fromString('DE89370400440532013000')))->toBeNull();
});
