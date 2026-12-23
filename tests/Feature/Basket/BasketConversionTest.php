<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Ledger\MoneyHistory;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Models\Asset;
use App\Domain\Basket\Models\BasketAsset;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LedgerBalances;

/*
 * Composing a basket and splitting it exchange assets inside one account. Both
 * are one conversion posting: everything moves or nothing does, and no money
 * enters or leaves the platform.
 */

beforeEach(function (): void {
    foreach (['USD' => 'US Dollar', 'EUR' => 'Euro', 'GBP' => 'British Pound'] as $code => $name) {
        Asset::query()->firstOrCreate(['code' => $code], ['name' => $name, 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    }

    $this->basket = BasketAsset::create([
        'code' => 'TRIO', 'name' => 'Trio', 'type' => 'fixed', 'rebalance_frequency' => 'never', 'is_active' => true,
    ]);
    $this->basket->components()->createMany([
        ['asset_code' => 'USD', 'weight' => 40.0],
        ['asset_code' => 'EUR', 'weight' => 35.0],
        ['asset_code' => 'GBP', 'weight' => 25.0],
    ]);
    $this->basket->toAsset();

    $this->owner = User::factory()->create();
    $this->account = Account::factory()->create(['user_uuid' => $this->owner->uuid, 'frozen' => false]);
    Sanctum::actingAs($this->owner, ['read', 'write', 'delete']);
});

/** @return array<string, int> what the account's stream holds; the rows must say the same */
function basketHoldings(Account $account): array
{
    $stream = AssetTransactionAggregate::retrieve($account->uuid);
    $held = [];
    foreach (['TRIO', 'USD', 'EUR', 'GBP'] as $code) {
        $held[$code] = $stream->getBalance($code);
        expect((int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', $code)->value('balance'))->toBe($held[$code]);
    }

    return $held;
}

it('splits a basket in one posting that is not a deposit or a withdrawal', function (): void {
    LedgerBalances::seed($this->account->uuid, 'TRIO', 10_000);
    $before = app(MoneyHistory::class)->movements()->count();

    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/decompose", ['basket_code' => 'TRIO', 'amount' => 5_000])
        ->assertOk()
        ->assertJsonPath('basket_amount', 5_000)
        ->assertJsonPath('components', ['USD' => 2_000, 'EUR' => 1_750, 'GBP' => 1_250]);

    expect(basketHoldings($this->account))->toBe(['TRIO' => 5_000, 'USD' => 2_000, 'EUR' => 1_750, 'GBP' => 1_250])
        ->and(LedgerPosting::query()->where('kind', 'conversion')->count())->toBe(1)
        ->and(app(MoneyHistory::class)->movements()->count())->toBe($before)
        ->and(app(MoneyHistory::class)->ofAccount($this->account->uuid)->where('subtype', 'basket_decompose')->pluck('type')->countBy()->all())
        ->toBe(['transfer_in' => 3, 'transfer_out' => 1]);
});

it('composes a basket in one posting', function (): void {
    foreach (['USD' => 2_000, 'EUR' => 1_750, 'GBP' => 1_300] as $code => $amount) {
        LedgerBalances::seed($this->account->uuid, $code, $amount);
    }

    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/compose", ['basket_code' => 'TRIO', 'amount' => 5_000])
        ->assertOk()
        ->assertJsonPath('components_used', ['USD' => 2_000, 'EUR' => 1_750, 'GBP' => 1_250]);

    expect(basketHoldings($this->account))->toBe(['TRIO' => 5_000, 'USD' => 0, 'EUR' => 0, 'GBP' => 50])
        ->and(LedgerPosting::query()->where('kind', 'conversion')->count())->toBe(1);
});

it('moves nothing when one part is missing', function (): void {
    LedgerBalances::seed($this->account->uuid, 'USD', 2_000);
    LedgerBalances::seed($this->account->uuid, 'EUR', 1_750);

    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/compose", ['basket_code' => 'TRIO', 'amount' => 5_000])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Insufficient GBP balance. Required: 1250, Available: 0');
    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/decompose", ['basket_code' => 'TRIO', 'amount' => 1])->assertStatus(422);

    expect(basketHoldings($this->account))->toBe(['TRIO' => 0, 'USD' => 2_000, 'EUR' => 1_750, 'GBP' => 0]);
});

it('never gives out more parts than were put in, whatever the amounts', function (): void {
    foreach (['USD', 'EUR', 'GBP'] as $code) {
        LedgerBalances::seed($this->account->uuid, $code, 100);
    }

    // 3 units need 1.2, 1.05 and 0.75 parts, so each is rounded up.
    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/compose", ['basket_code' => 'TRIO', 'amount' => 3])
        ->assertOk()
        ->assertJsonPath('components_used', ['USD' => 2, 'EUR' => 2, 'GBP' => 1]);

    // One unit is worth less than one part of anything.
    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/decompose", ['basket_code' => 'TRIO', 'amount' => 1])->assertStatus(422)->assertJsonPath('message', 'The amount is too small to split.');

    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/decompose", ['basket_code' => 'TRIO', 'amount' => 3])
        ->assertOk()
        ->assertJsonPath('components', ['USD' => 1, 'EUR' => 1]);

    expect(basketHoldings($this->account))->toBe(['TRIO' => 0, 'USD' => 99, 'EUR' => 99, 'GBP' => 99]);
});

it('does not split a basket whose parts add up to more than the whole', function (): void {
    LedgerBalances::seed($this->account->uuid, 'TRIO', 1_000);
    $this->basket->components()->where('asset_code', 'USD')->update(['weight' => 60]);

    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/decompose", ['basket_code' => 'TRIO', 'amount' => 1_000])->assertStatus(422);

    expect(basketHoldings($this->account)['TRIO'])->toBe(1_000);
});

it('refuses a frozen account and an account of another user', function (): void {
    LedgerBalances::seed($this->account->uuid, 'TRIO', 1_000);
    $this->account->update(['frozen' => true]);
    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/decompose", ['basket_code' => 'TRIO', 'amount' => 1_000])->assertStatus(422);

    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/decompose", ['basket_code' => 'TRIO', 'amount' => 1_000])->assertForbidden();

    expect(basketHoldings($this->account)['TRIO'])->toBe(1_000);
});

it('is closed with the other direct changes of a balance', function (string $action): void {
    config(['ledger.direct_funding_enabled' => false]);

    $this->postJson("/api/v2/accounts/{$this->account->uuid}/baskets/{$action}", ['basket_code' => 'TRIO', 'amount' => 100])->assertNotFound();
    $this->getJson("/api/v2/accounts/{$this->account->uuid}/baskets")->assertOk();
})->with(['compose', 'decompose']);

it('keeps a conversion inside one account and with both sides', function (array $legs): void {
    $other = Account::factory()->create();
    $named = array_map(fn (array $leg): PostingLeg => new PostingLeg(
        $leg[0] === 'other' ? $other->uuid : $this->account->uuid,
        $leg[1],
        $leg[2],
        $leg[2] > 0 ? 'transfer_in' : 'transfer_out',
        'Test',
    ), array_values($legs));

    expect(fn () => app(LedgerPostingService::class)->post(new PostingRequest('conversion:test', 'conversion', $named)))
        ->toThrow(PostingRefused::class);
})->with([
    'another account' => [[['own', 'TRIO', -100], ['own', 'USD', 60], ['other', 'EUR', 40]]],
    'only credits'    => [[['own', 'USD', 60], ['own', 'EUR', 40]]],
    'only debits'     => [[['own', 'USD', -60], ['own', 'EUR', -40]]],
    'one leg'         => [[['own', 'USD', -60]]],
]);
