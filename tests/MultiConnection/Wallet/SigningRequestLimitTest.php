<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Wallet;

use App\Domain\Wallet\Models\HardwareWalletAssociation;
use App\Domain\Wallet\Models\PendingSigningRequest;
use App\Domain\Wallet\Services\HardwareWallet\HardwareWalletManager;
use App\Domain\Wallet\ValueObjects\TransactionData;
use App\Models\User;
use InvalidArgumentException;
use Tests\MultiConnection\MultiConnectionTestCase;

it('does not go over the limit of open signing requests when two arrive at once', function (): void {
    /** @var MultiConnectionTestCase $this */
    config(['blockchain.hardware_wallets.security.max_pending_requests' => 1]);
    $association = HardwareWalletAssociation::create([
        'user_id'          => User::factory()->createOne()->id,
        'device_type'      => 'ledger_nano_x',
        'device_id'        => 'ledger_mc',
        'device_label'     => 'Test Ledger',
        'public_key'       => '04' . str_repeat('ab', 64),
        'address'          => '0x1234567890123456789012345678901234567890',
        'chain'            => 'ethereum',
        'derivation_path'  => "44'/60'/0'/0/0",
        'supported_chains' => ['ethereum'],
        'is_active'        => true,
    ]);
    $transaction = new TransactionData(
        from: '0x1234567890123456789012345678901234567890',
        to: '0x0987654321098765432109876543210987654321',
        value: '1000000000000000000',
        chain: 'ethereum',
        gasLimit: '21000',
        gasPrice: '50000000000',
        nonce: 5,
    );
    $request = fn () => app(HardwareWalletManager::class)->createSigningRequest($association, $transaction);
    $waited = null;
    $armed = true;
    PendingSigningRequest::creating(function () use (&$armed, &$waited, $request): void {
        if ($armed) {
            $armed = false;
            $waited = $this->competeWith($request);
        }
    });

    $request();

    expect($waited)->not->toBeNull()
        ->and($request)->toThrow(InvalidArgumentException::class)
        ->and(PendingSigningRequest::query()->count())->toBe(1);
});
