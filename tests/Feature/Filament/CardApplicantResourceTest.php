<?php

/**
 * Card applicants admin page: one row per cardholder with the step the app
 * shows, and a "Read status from Lepo" action on the detail page.
 */

declare(strict_types=1);

use App\Domain\CardIssuance\Events\Broadcast\CardOnboardingUpdated;
use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Filament\Admin\Resources\CardApplicantResource;
use App\Filament\Admin\Resources\CardApplicantResource\Pages\ListCardApplicants;
use App\Filament\Admin\Resources\CardApplicantResource\Pages\ViewCardApplicant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    config([
        'cache.default'                                => 'array',
        'cardissuance.issuers.lepo.base_url'           => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'            => 'test-key',
        'cardissuance.providers.lepo_deposit_networks' => 'arbitrum,polygon',
    ]);
    Event::fake([CardOnboardingUpdated::class]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);

    $this->actingAs(User::factory()->withAdminRole()->create());
});

/**
 * @param  array<string, mixed>  $data
 */
function applicant(string $status, string $name = 'Ernestas Tester', array $data = []): Cardholder
{
    $cardholder = new Cardholder();
    $cardholder->forceFill([
        'user_id'           => User::factory()->create(['name' => $name])->id, 'provider' => 'lepo',
        'first_name'        => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => $status, 'issuer_cardholder_id' => '1670',
        'verification_data' => ['questionnaire' => ['occupation' => '15-1252', 'annualSalary' => '30001-50000'], ...$data],
    ]);
    $cardholder->save();

    return $cardholder;
}

it('lists applicants with the step the app shows and the card', function (): void {
    $waiting = applicant('verified', 'Waiting Person', ['last_kyc_webhook_at' => '2026-12-01T12:20:51+00:00']);
    $ready = applicant('verified', 'Ready Person');
    $account = CardFundingAccount::create(['user_id' => $ready->user_id, 'cardholder_id' => $ready->id, 'provider' => 'lepo', 'status' => 'active']);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'arbitrum', 'asset' => 'USDC', 'address' => '0xarb', 'is_active' => true]);
    Card::create([
        'user_id' => $ready->user_id, 'cardholder_id' => $ready->id, 'issuer_card_token' => 'tok-1', 'issuer' => 'lepo',
        'last4'   => '4242', 'network' => 'visa', 'status' => 'active', 'currency' => 'USD',
    ]);

    Livewire::test(ListCardApplicants::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$waiting, $ready])
        ->assertSee('Waiting Person')
        ->assertSee('Waiting for the funding account')
        ->assertSee('Ready for a card')
        ->assertDontSee('funding_pending')
        ->assertSee('active · 4242')
        ->assertSee('2026-12-01 12:20');
});

it('shows Lepo\'s last answer on the detail page without personal data', function (): void {
    $cardholder = applicant('in_review', data: ['lepo_kyc_status' => [
        'checked_at' => '2026-12-01T12:25:00+00:00', 'cardIssuerKycApproved' => false,
        'interlace'  => ['status' => 'pending', 'attempts' => 1],
    ]]);

    Livewire::test(ViewCardApplicant::class, ['record' => $cardholder->getKey()])
        ->assertSuccessful()
        ->assertSee('interlace.status')
        ->assertSee('pending')
        ->assertSee('Identity check in review')
        ->assertDontSee('15-1252')
        ->assertDontSee('Lovelace');
});

it('reads the status from Lepo and finishes an approval', function (): void {
    Http::fake([
        'lepo.test/api/v2/users/1670/kyc/detailed-status'      => Http::response(['lepoFinanceKycApproved' => true, 'cardIssuerKycApproved' => true, 'interlace' => ['status' => 'approved', 'approved' => true]]),
        'lepo.test/api/v2/users/create-interlace-account/1670' => Http::response(['success' => true, 'interlaceAccountId' => 'ia-1']),
        'lepo.test/api/v2/users/1670/crypto-addresses'         => Http::response(['addresses' => [['address' => '0xarb', 'currency' => 'USDC', 'network' => 'ARBITRUM', 'isActive' => true]]]),
    ]);
    $cardholder = applicant('in_review');

    Livewire::test(ViewCardApplicant::class, ['record' => $cardholder->getKey()])
        ->callAction('readFromLepo')
        ->assertHasNoActionErrors()
        ->assertNotified('Status read from Lepo');

    expect($cardholder->refresh()->kyc_status)->toBe('verified')
        ->and(CardFundingAccount::query()->where('cardholder_id', $cardholder->id)->value('status'))->toBe('active');
    Event::assertDispatched(CardOnboardingUpdated::class, fn (CardOnboardingUpdated $e): bool => $e->step === 'ready');
});

it('reports a Lepo failure and keeps the status', function (): void {
    Http::fake(['lepo.test/*' => Http::response(['success' => false, 'errorCode' => 'INTERNAL_ERROR'], 500)]);
    $cardholder = applicant('in_review');

    Livewire::test(ViewCardApplicant::class, ['record' => $cardholder->getKey()])
        ->callAction('readFromLepo')
        ->assertNotified('Lepo could not be read');

    expect($cardholder->refresh()->kyc_status)->toBe('in_review');
});

it('is read-only', function (): void {
    $cardholder = applicant('in_review');

    expect(CardApplicantResource::canCreate())->toBeFalse()
        ->and(CardApplicantResource::canEdit($cardholder))->toBeFalse()
        ->and(CardApplicantResource::canDelete($cardholder))->toBeFalse()
        ->and(CardApplicantResource::canDeleteAny())->toBeFalse();
});
