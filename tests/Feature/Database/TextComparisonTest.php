<?php

declare(strict_types=1);

use App\Actions\Fortify\CreateNewUser;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Newsletter\Models\Subscriber;
use App\Domain\Newsletter\Services\SubscriberEmailService;
use App\Domain\User\Services\UserInvitationService;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/** SQLite has no escape character in LIKE, so it answers the escaped searches differently. */
function searchHasEscapes(): bool
{
    return DB::getDriverName() !== 'sqlite';
}

/** @return array<string, mixed> */
function textComparisonTransaction(string $addressUuid): array
{
    return ['uuid' => (string) Str::uuid(), 'address_uuid' => $addressUuid, 'tx_hash' => '0x1', 'type' => 'receive', 'amount' => '1', 'from_address' => 'a', 'to_address' => 'b', 'chain' => 'polygon', 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()];
}

it('finds a name in other letters', function (): void {
    $account = Account::factory()->create(['name' => 'Savings of Agnė']);
    Account::factory()->create(['name' => 'Something else']);

    expect(Account::query()->where('name', 'like', '%SAVINGS%')->pluck('uuid')->all())->toBe([$account->uuid])
        ->and(Account::query()->where('name', 'LIKE', 'savings of%')->pluck('uuid')->all())->toBe([$account->uuid])
        ->and(Account::query()->whereLike('name', '%SAVINGS%')->pluck('uuid')->all())->toBe([$account->uuid])
        ->and(Account::query()->where('name', 'not like', '%SAVINGS%')->pluck('uuid')->all())->not->toContain($account->uuid)
        ->and(Account::query()->where('name', 'not like', '%SAVINGS%')->count())->toBe(Account::count() - 1);
});

it('keeps a search exact when the code asks for it', function (): void {
    $account = Account::factory()->create(['name' => 'Savings']);

    expect(Account::query()->whereLike('name', 'savings', caseSensitive: true)->exists())->toBeFalse()
        ->and(Account::query()->whereLike('name', 'Savings', caseSensitive: true)->value('uuid'))->toBe($account->uuid)
        ->and(Account::query()->whereNotLike('name', 'savings', caseSensitive: true)->where('uuid', $account->uuid)->exists())->toBeTrue();
})->skip(fn () => DB::getDriverName() === 'sqlite', 'SQLite writes this search with GLOB');

it('reads the special characters of a search the same way', function (string $search, array $found): void {
    foreach (['100% Safe', '100 Safe', 'a_b', 'aXb', 'back\\slash'] as $name) {
        Account::factory()->create(['name' => $name]);
    }

    expect(Account::query()->where('name', 'like', $search)->orderBy('id')->pluck('name')->all())->toBe($found);
})->with([
    'a percent sign as a wildcard' => ['100% SAFE', ['100% Safe', '100 Safe']],
    'an escaped percent sign'      => ['100\\% SAFE', ['100% Safe']],
    'an underscore as a wildcard'  => ['A_B', ['a_b', 'aXb']],
    'an escaped underscore'        => ['A\\_B', ['a_b']],
    'an escaped backslash'         => ['BACK\\\\slash', ['back\\slash']],
])->skip(fn () => ! searchHasEscapes(), 'SQLite has no escape character');

it('searches in numbers, identifiers and json', function (): void {
    $row = TransactionProjection::factory()->create(['amount' => 123456, 'metadata' => ['bank' => ['name' => 'Bank of Test']]]);
    $uuid = (string) $row->uuid;
    $query = fn () => DB::table('transaction_projections');

    expect($query()->where('amount', 'like', '1234%')->value('uuid'))->toBe($uuid)
        ->and($query()->where('uuid', 'like', strtoupper(substr($uuid, 0, 13)) . '%')->value('uuid'))->toBe($uuid)
        // MySQL and MariaDB look at letter case inside JSON, so the search has the same letters.
        ->and($query()->where('metadata->bank->name', 'like', '%Bank of%')->value('uuid'))->toBe($uuid);
});

describe('an email address in other letters', function (): void {
    beforeEach(function (): void {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite compares letters exactly');
        }
        config(['cache.default' => 'array', 'registration.api_enabled' => true]);
        $this->user = User::factory()->create(['email' => 'Agne.Person@Example.com', 'password' => Hash::make('Correct-Horse-9')]);
    });

    it('finds the account at sign-in and at a password reset', function (): void {
        Notification::fake();

        $this->postJson('/api/auth/login', ['email' => 'agne.person@example.com', 'password' => 'Correct-Horse-9'])->assertOk();
        expect(Password::sendResetLink(['email' => 'AGNE.PERSON@example.com']))->toBe(Password::RESET_LINK_SENT);
        Notification::assertSentTo($this->user, ResetPassword::class);
    });

    it('cannot be registered again', function (): void {
        $this->postJson('/api/auth/register', [
            'name'                  => 'Second',
            'email'                 => 'AGNE.person@example.com',
            'password'              => 'Correct-Horse-9',
            'password_confirmation' => 'Correct-Horse-9',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email']);

        expect(fn () => DB::transaction(fn () => User::factory()->create(['email' => 'agne.person@EXAMPLE.com'])))->toThrow(UniqueConstraintViolationException::class);
    });

    it('is not invited again', function (): void {
        app(UserInvitationService::class)->invite('AGNE.person@example.com', 'private', $this->user);
    })->throws(RuntimeException::class, 'already exists');

    it('leaves the newsletter', function (): void {
        $subscriber = Subscriber::factory()->create(['email' => 'Reader@Example.com', 'status' => Subscriber::STATUS_ACTIVE]);

        app(SubscriberEmailService::class)->processUnsubscribe('reader@example.com');

        expect($subscriber->refresh()->status)->toBe(Subscriber::STATUS_UNSUBSCRIBED);
    });
});

it('finds a referral code in other letters', function (): void {
    $owner = User::factory()->create();
    ReferralCode::create(['user_id' => $owner->id, 'code' => 'ABCD1234']);
    $owner->forceFill(['referral_code' => 'ABCD1234'])->save();
    config(['fortify.registration_enabled' => true]);

    $friend = app(CreateNewUser::class)->create([
        'name'                  => 'Friend',
        'email'                 => 'friend@example.com',
        'referral_code'         => 'abcd1234',
        'password'              => 'Correct-Horse-9',
        'password_confirmation' => 'Correct-Horse-9',
        'terms'                 => '1',
    ]);

    expect(ReferralCode::query()->where('code', 'abcd1234')->exists())->toBeTrue()
        ->and($friend->refresh()->referred_by)->toBe($owner->id);
})->skip(fn () => DB::getDriverName() === 'sqlite', 'SQLite compares letters exactly');

describe('on PostgreSQL', function (): void {
    beforeEach(function (): void {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL runs this migration');
        }
        $this->migration = require database_path('migrations/2026_12_23_000001_ignore_letter_case_on_postgresql.php');
    });

    it('gives every email column the type that ignores letter case', function (): void {
        $others = DB::table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('column_name', 'email')
            ->where('udt_name', '!=', 'citext')
            ->pluck('table_name');

        expect($others->all())->toBe([]);
    });

    it('keeps the stored rows on the way back and forth', function (): void {
        $user = User::factory()->create(['email' => 'Agne.Person@Example.com']);
        $address = BlockchainAddress::create(['user_uuid' => $user->uuid, 'chain' => 'polygon', 'address' => '0x' . str_repeat('a', 40), 'public_key' => 'key', 'is_active' => true]);
        DB::table('blockchain_address_transactions')->insert(textComparisonTransaction((string) $address->uuid));

        $this->migration->down();
        expect(User::query()->where('email', 'agne.person@example.com')->exists())->toBeFalse();
        $this->migration->up();

        expect(User::query()->where('email', 'agne.person@example.com')->value('email'))->toBe('Agne.Person@Example.com')
            ->and($user->blockchainTransactions()->count())->toBe(1);
    });

    it('stops when an old database holds one address twice, and names no address', function (): void {
        $this->migration->down();
        User::factory()->create(['email' => 'Twice@Example.com']);
        User::factory()->create(['email' => 'twice@example.com']);

        try {
            $this->migration->up();
            $refusal = '';
        } catch (RuntimeException $e) {
            $refusal = $e->getMessage();
        }

        expect($refusal)->toContain('users has 1 values of email')
            ->and(str_contains(strtolower($refusal), 'twice@'))->toBeFalse();
        expect(User::query()->whereRaw('lower(email) = ?', ['twice@example.com'])->count())->toBe(2);
    });

    it('stops when an on-chain transaction refers to no identifier', function (): void {
        $this->migration->down();
        DB::table('blockchain_address_transactions')->insert(textComparisonTransaction('not-an-identifier'));

        expect(fn () => $this->migration->up())->toThrow(RuntimeException::class, 'blockchain_address_transactions has 1 rows');
    });
});
