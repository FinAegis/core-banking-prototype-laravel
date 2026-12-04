<?php

/**
 * Card notifications beyond money (owner decision 2026-12-04, "create all
 * logical ones"): the card is ready, support or the issuer froze, unfroze
 * or closed it, the card application moved a step, and the card expires
 * soon. Never for what the owner did in the app.
 */

declare(strict_types=1);

use App\Domain\CardIssuance\Events\Broadcast\CardOnboardingUpdated;
use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardLifecycle;
use App\Domain\Mobile\Models\MobilePushNotification;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'cache.default'                      => 'array',
        'cardissuance.issuers.lepo.base_url' => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'  => 'test-key',
    ]);
});

function statusCard(string $status = 'active', ?string $expiresAt = null, string $token = '888'): Card
{
    $user = User::factory()->create();
    $holder = new Cardholder();
    $holder->forceFill(['user_id' => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => 'verified', 'issuer_cardholder_id' => '12345']);
    $holder->save();
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'provider' => 'lepo', 'status' => 'active']);

    return Card::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'funding_account_id' => $account->id, 'issuer' => 'lepo', 'status' => $status,
        'issuer_card_token'        => $token, 'last4' => '6129', 'network' => 'visa', 'balance_cents' => 500, 'expires_at' => $expiresAt]);
}

/**
 * @return array<int, MobilePushNotification>
 */
function statusPushes(int $userId): array
{
    return MobilePushNotification::query()->where('user_id', $userId)->orderBy('id')->get()->all();
}

/** Lepo answers every card call; a read shows the card in the given state. */
function lepoCardIn(string $lepoStatus): void
{
    Http::fake(['lepo.test/*' => fn (Request $r) => Http::response($r->method() === 'GET'
        ? ['id' => 888, 'status' => $lepoStatus, 'cardNumber' => '****6129', 'balance' => ['available' => '5.00']]
        : ['success' => true])]);
}

it('tells the owner once when the card first becomes active', function (string $before): void {
    $card = statusCard($before);
    $cards = app(LepoCardLifecycle::class);

    $cards->sync($card, ['status' => 'ACTIVE']);
    $cards->sync($card, ['status' => 'FROZEN']);
    $cards->sync($card, ['status' => 'ACTIVE']);

    $ready = array_values(array_filter(statusPushes((int) $card->user_id), fn ($p) => $p->notification_type === 'card.ready'));
    expect($ready)->toHaveCount(1)
        ->and($ready[0]->title)->toBe('Your card is ready')
        ->and($ready[0]->body)->toBe('You can now pay with your card.')
        ->and($ready[0]->data)->toEqual(['type' => 'card.ready', 'card_id' => $card->id]);
})->with(['pending', 'payment_required']);

it('tells the owner when support or the issuer froze, unfroze or closed the card', function (string $before, string $lepoStatus, string $status, string $title, string $body): void {
    $card = statusCard($before);

    app(LepoCardLifecycle::class)->sync($card, ['status' => $lepoStatus]);

    $pushes = statusPushes((int) $card->user_id);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->notification_type)->toBe('card.status.changed')
        ->and($pushes[0]->title)->toBe($title)
        ->and($pushes[0]->body)->toBe($body)
        ->and($pushes[0]->data)->toEqual(['type' => 'card.status.changed', 'card_id' => $card->id, 'status' => $status]);
})->with([
    'frozen by support'       => ['active', 'FROZEN', 'frozen', 'Your card was frozen', 'Your card was frozen. Contact support if you have questions.'],
    'suspended by the issuer' => ['active', 'SUSPENDED', 'frozen', 'Your card was frozen', 'Your card was frozen. Contact support if you have questions.'],
    'blocked by the issuer'   => ['active', 'BLOCKED', 'blocked', 'Your card was frozen', 'Your card was frozen. Contact support if you have questions.'],
    'unfrozen'                => ['frozen', 'ACTIVE', 'active', 'Your card works again', 'You can pay with your card again.'],
    'closed'                  => ['active', 'CANCELLED', 'cancelled', 'Your card was closed', 'Your card can no longer be used.'],
]);

it('stays quiet when the owner froze, unfroze or closed the card in the app', function (string $before, string $action, string $lepoStatus): void {
    $card = statusCard($before);
    lepoCardIn($lepoStatus);
    $cards = app(LepoCardLifecycle::class);

    $cards->{$action}($card);
    // The webhook about the same change arrives afterwards.
    $cards->sync($card->refresh(), ['status' => $lepoStatus]);

    expect(statusPushes((int) $card->user_id))->toBeEmpty();
})->with([
    'freeze'   => ['active', 'freeze', 'FROZEN'],
    'unfreeze' => ['frozen', 'unfreeze', 'ACTIVE'],
]);

it('stays quiet when the webhook about the owner\'s freeze arrives before Lepo can be read again', function (): void {
    $card = statusCard('active');
    Http::fake(['lepo.test/*' => fn (Request $r) => $r->method() === 'GET'
        ? Http::response(['message' => 'busy'], 503)
        : Http::response(['success' => true])]);
    $cards = app(LepoCardLifecycle::class);

    try {
        $cards->freeze($card);
    } catch (Throwable) {
        // The read after the freeze failed; the app shows the error.
    }
    $cards->sync($card->refresh(), ['status' => 'FROZEN']);

    expect(statusPushes((int) $card->user_id))->toBeEmpty();
});

it('sends nothing for a card that never opened or did not change', function (string $before, string $lepoStatus): void {
    $card = statusCard($before);

    app(LepoCardLifecycle::class)->sync($card, ['status' => $lepoStatus]);

    expect(statusPushes((int) $card->user_id))->toBeEmpty();
})->with([
    'still active'                 => ['active', 'ACTIVE'],
    'pending card cancelled'       => ['pending', 'CANCELLED'],
    'pending card failed'          => ['pending', 'FAILED'],
    'waiting for the first top-up' => ['pending', 'PAYMENT_REQUIRED'],
]);

it('tells the owner when the card application moves to a step they act on, once per step', function (string $step, string $title, string $body): void {
    $user = User::factory()->create();

    CardOnboardingUpdated::dispatch((int) $user->id, 'lepo', $step);
    CardOnboardingUpdated::dispatch((int) $user->id, 'lepo', $step);

    $pushes = statusPushes((int) $user->id);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->notification_type)->toBe('cards.onboarding.updated')
        ->and($pushes[0]->title)->toBe($title)
        ->and($pushes[0]->body)->toBe($body)
        ->and($pushes[0]->data)->toEqual(['type' => 'cards.onboarding.updated', 'step' => $step]);
})->with([
    'identity confirmed' => ['funding_pending', 'Your identity is confirmed', 'Your card account is being set up. We will tell you when you can create your card.'],
    'more needed'        => ['kyc_action_required', 'We need a little more from you', 'Open Zelta to finish your identity check for the card.'],
    'not approved'       => ['kyc_rejected', 'Your card application was not approved', 'Open Zelta to see what you can do next.'],
    'ready'              => ['ready', 'You can create your card', 'Your card account is ready. Open Zelta to create your card.'],
]);

it('sends the same step to two people', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();

    CardOnboardingUpdated::dispatch((int) $first->id, 'lepo', 'ready');
    CardOnboardingUpdated::dispatch((int) $second->id, 'lepo', 'ready');

    expect(statusPushes((int) $first->id))->toHaveCount(1)
        ->and(statusPushes((int) $second->id))->toHaveCount(1);
});

it('sends nothing for the steps where the person waits or has not started', function (string $step): void {
    $user = User::factory()->create();

    CardOnboardingUpdated::dispatch((int) $user->id, 'lepo', $step);

    expect(statusPushes((int) $user->id))->toBeEmpty();
})->with(['cardholder', 'kyc', 'kyc_review', 'something_new']);

it('reminds the owner once, 30 days before the card expires', function (): void {
    $this->travelTo(now()->setDate(2029, 11, 5));
    $soon = statusCard('active', '2029-11-30 23:59:59');
    $later = statusCard('active', '2030-01-31 23:59:59', '889');
    $closed = statusCard('cancelled', '2029-11-30 23:59:59', '890');

    $this->artisan('cards:notify-expiring')->assertSuccessful();
    $this->artisan('cards:notify-expiring')->assertSuccessful();

    $pushes = statusPushes((int) $soon->user_id);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->notification_type)->toBe('card.expiring')
        ->and($pushes[0]->title)->toBe('Your card expires soon')
        ->and($pushes[0]->body)->toBe('Your card ending 6129 expires on 30 November 2029.')
        ->and($pushes[0]->data)->toEqual(['type' => 'card.expiring', 'card_id' => $soon->id])
        ->and(statusPushes((int) $later->user_id))->toBeEmpty()
        ->and(statusPushes((int) $closed->user_id))->toBeEmpty();
});
