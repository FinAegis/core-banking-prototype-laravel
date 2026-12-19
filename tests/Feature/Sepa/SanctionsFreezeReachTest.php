<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Asset\Models\Asset;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SanctionsFreeze;
use App\Domain\Sepa\Services\SanctionsReportPack;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Domain\Sepa\Services\SanctionsWalletGuard;
use App\Domain\Wallet\Exceptions\NewReceiverLimitException;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Send\EvmUserOpPreparer;
use App\Domain\Wallet\Services\Send\SolanaSendPreparer;
use App\Domain\Wallet\Services\Send\SolanaSendSubmitter;
use App\Domain\Wallet\Services\SponsorshipBudget;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\Support\LedgerBalances;

/*
 * Step 2b of the sanctions work. A send that we sponsor to the wallet of a
 * listed person makes funds available, so we refuse it. The freeze of a
 * confirmed customer covers every account of every team the customer owns.
 * Nobody here is on a real list, and the addresses are made up.
 */

const SWG_SENDER_SOLANA = 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z';
const SWG_HELD_SOLANA = '7xKXtg2CW87d97TXJSDpbD5jBkheTqA83TZRuJosgAsU';
const SWG_HELD_SMART_ACCOUNT = '0xabcdef0000000000000000000000000000000001';
const SWG_HELD_SIGNER = '0xabcdef0000000000000000000000000000000002';
const SWG_OTHER_SOLANA = '9WzDXwBbmkg8ZTbNMqUxvQRAyrZzDsGYdLVL9zYtAWWM';

beforeEach(function (): void {
    Http::preventStrayRequests();
    // Registering an address queues the webhook watch jobs; they are not
    // what these tests are about.
    Queue::fake();
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'simulated',
        'sepa.screening.simulated_names' => ['SANCTIONED PERSON'],
    ]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

/**
 * A customer on the simulated list with an EVM smart account, its signer and
 * a Solana address. The hit stays open unless confirmed.
 */
function swgHeldCustomer(User $admin, bool $confirm = true): User
{
    $user = User::factory()->create(['name' => 'Sanctioned Person']);
    $rows = [
        ['polygon', SWG_HELD_SMART_ACCOUNT, true, 'privy_smart_account'],
        ['polygon', SWG_HELD_SIGNER, false, 'privy_embedded_signer'],
        ['solana', SWG_HELD_SOLANA, true, 'privy'],
    ];
    foreach ($rows as [$chain, $address, $active, $type]) {
        BlockchainAddress::create([
            'user_uuid'  => $user->uuid,
            'chain'      => $chain,
            'address'    => $address,
            'public_key' => $address,
            'is_active'  => $active,
            'metadata'   => ['provider' => 'privy', 'type' => $type],
        ]);
    }
    $screening = app(CustomerScreening::class);
    $screening->screen($user);
    if ($confirm) {
        $screening->decide($user, 'confirmed', $admin, 'Same person as the listed one.');
    }

    return $user;
}

function swgSender(string $name = 'Ona Siuntejaite'): User
{
    $sender = User::factory()->create(['name' => $name]);
    BlockchainAddress::create([
        'user_uuid'  => $sender->uuid,
        'chain'      => 'solana',
        'address'    => SWG_SENDER_SOLANA,
        'public_key' => SWG_SENDER_SOLANA,
        'is_active'  => true,
        'metadata'   => ['provider' => 'privy'],
    ]);

    return $sender;
}

/**
 * Bind the preparers before the first request: the route keeps its
 * controller for the rest of the test. With $reaches the Solana preparer
 * answers that the receiver allowance is used up, which proves the send got
 * past the guard.
 */
function swgPreparers(bool $reaches): void
{
    $solana = Mockery::mock(SolanaSendPreparer::class);
    $evm = Mockery::mock(EvmUserOpPreparer::class);
    if ($reaches) {
        $solana->shouldReceive('prepare')->once()->andThrow(new NewReceiverLimitException('limit'));
    } else {
        $solana->shouldNotReceive('prepare');
    }
    $evm->shouldNotReceive('prepare');
    app()->instance(SolanaSendPreparer::class, $solana);
    app()->instance(EvmUserOpPreparer::class, $evm);
}

/**
 * @return TestResponse<SymfonyResponse>
 */
function swgPrepare(PHPUnitTestCase $test, User $sender, string $to, string $network): TestResponse
{
    Sanctum::actingAs($sender, ['read', 'write', 'delete']);

    return $test->postJson('/api/v1/wallet/transactions/prepare', [
        'to'       => $to,
        'token'    => 'USDC',
        'amount'   => '5.00',
        'network'  => $network,
        'quote_id' => 'q_' . Str::random(8),
    ]);
}

function swgUserSends(User $user): int
{
    return (int) cache()->get(SponsorshipBudget::perUserCountCacheKey($user->id), 0);
}

/**
 * A team that the listed customer owns, not a business organisation, in
 * which another member holds an account.
 *
 * @return array{0: User, 1: Team, 2: Account}
 */
function swgOwnedTeam(): array
{
    $customer = User::factory()->create(['name' => 'Sanctioned Person']);
    $team = Team::factory()->create(['user_id' => $customer->id, 'name' => 'Kaimynai', 'personal_team' => false, 'is_business_organization' => false]);
    $member = User::factory()->create(['current_team_id' => $team->id]);
    $team->users()->attach($member, ['role' => 'editor']);
    $memberAccount = Account::factory()->create(['user_uuid' => $member->uuid, 'team_id' => $team->id]);

    return [$customer, $team, $memberAccount];
}

describe('wallet sends to a held customer', function (): void {
    it('refuses a send to the smart account of a confirmed customer and opens one case', function (): void {
        $held = swgHeldCustomer($this->admin);
        $sender = swgSender();
        swgPreparers(reaches: false);

        // An EVM address typed in mixed case is still found.
        swgPrepare($this, $sender, '0xAbCdEf0000000000000000000000000000000001', 'polygon')
            ->assertStatus(422)
            ->assertJsonPath('error.code', SanctionsWalletGuard::RECIPIENT_CODE)
            ->assertJsonPath('error.message', 'Sends to this address are not available. Please contact support.');
        swgPrepare($this, $sender, SWG_HELD_SMART_ACCOUNT, 'polygon')->assertStatus(422);

        $cases = SepaException::query()->where('type', SanctionsWalletGuard::CASE_TYPE)->get();
        expect($cases)->toHaveCount(1)
            ->and($cases->first()?->user_id)->toBe($held->id)
            ->and($cases->first()?->details['sender_user_id'] ?? null)->toBe($sender->id)
            ->and($cases->first()?->details['recipient_address'] ?? null)->toBe(SWG_HELD_SMART_ACCOUNT)
            ->and($cases->first()?->details['hit'] ?? null)->toBe('confirmed')
            ->and(swgUserSends($sender))->toBe(0);
    });

    it('refuses a send to the signer and to the Solana address of a confirmed customer', function (): void {
        swgHeldCustomer($this->admin);
        $sender = swgSender();
        swgPreparers(reaches: false);

        swgPrepare($this, $sender, SWG_HELD_SIGNER, 'base')->assertStatus(422)->assertJsonPath('error.code', SanctionsWalletGuard::RECIPIENT_CODE);
        swgPrepare($this, $sender, SWG_HELD_SOLANA, 'SOLANA')->assertStatus(422)->assertJsonPath('error.code', SanctionsWalletGuard::RECIPIENT_CODE);
    });

    it('does not match a Solana address in another case', function (): void {
        swgHeldCustomer($this->admin);
        $sender = swgSender();
        swgPreparers(reaches: true);

        swgPrepare($this, $sender, strtolower(SWG_HELD_SOLANA), 'SOLANA')->assertStatus(429);
    });

    it('refuses a send to a customer whose hit is still open', function (): void {
        $held = swgHeldCustomer($this->admin, confirm: false);
        $sender = swgSender();
        swgPreparers(reaches: false);

        swgPrepare($this, $sender, SWG_HELD_SOLANA, 'SOLANA')->assertStatus(422)->assertJsonPath('error.code', SanctionsWalletGuard::RECIPIENT_CODE);

        expect(SepaException::query()->where('type', SanctionsWalletGuard::CASE_TYPE)->sole()->details['hit'] ?? null)->toBe('open')
            ->and($held->fresh()?->isBlocked())->toBeFalse();
    });

    it('lets a send to a customer whose hit was cleared through to the preparer', function (): void {
        $held = swgHeldCustomer($this->admin, confirm: false);
        app(CustomerScreening::class)->decide($held, 'cleared', $this->admin, 'A namesake: another birth date.');
        $sender = swgSender();
        swgPreparers(reaches: true);

        swgPrepare($this, $sender, SWG_HELD_SOLANA, 'SOLANA')->assertStatus(429);

        expect(SepaException::query()->where('type', SanctionsWalletGuard::CASE_TYPE)->count())->toBe(0);
    });

    it('lets a send to an address that is not ours through to the preparer', function (): void {
        swgHeldCustomer($this->admin);
        $sender = swgSender();
        swgPreparers(reaches: true);

        swgPrepare($this, $sender, SWG_OTHER_SOLANA, 'SOLANA')->assertStatus(429);
    });

    it('refuses a sender whose hit is open before anything is prepared', function (): void {
        $sender = swgSender('Sanctioned Person');
        app(CustomerScreening::class)->screen($sender);
        swgPreparers(reaches: false);

        swgPrepare($this, $sender, SWG_OTHER_SOLANA, 'SOLANA')
            ->assertStatus(403)
            ->assertJsonPath('error.code', SanctionsWalletGuard::SENDER_CODE)
            ->assertJsonPath('error.message', 'Sends are not available on your account right now. Please contact support.');

        expect(swgUserSends($sender))->toBe(0)
            ->and(SepaException::query()->where('type', SanctionsWalletGuard::CASE_TYPE)->count())->toBe(0);
    });

    it('refuses at submit a pending send whose recipient became held, and never broadcasts it', function (): void {
        $sender = swgSender();
        $record = WalletSendRecord::create([
            'public_id'         => 'pi_send_' . Str::random(20),
            'user_id'           => $sender->id,
            'network'           => 'solana',
            'asset'             => 'USDC',
            'amount'            => '5.00',
            'sender_address'    => SWG_SENDER_SOLANA,
            'recipient_address' => SWG_HELD_SOLANA,
            'status'            => WalletSendRecord::STATUS_PENDING,
        ]);
        swgHeldCustomer($this->admin);
        $submitter = Mockery::mock(SolanaSendSubmitter::class);
        $submitter->shouldNotReceive('submit');
        app()->instance(SolanaSendSubmitter::class, $submitter);

        Sanctum::actingAs($sender, ['read', 'write', 'delete']);
        $this->postJson('/api/v1/wallet/transactions/submit', ['intent_id' => $record->public_id, 'signature' => base64_encode(random_bytes(64))])
            ->assertStatus(422)
            ->assertJsonPath('error.code', SanctionsWalletGuard::RECIPIENT_CODE);

        expect($record->fresh()?->status)->toBe(WalletSendRecord::STATUS_FAILED)
            ->and($record->fresh()?->error_code)->toBe(SanctionsWalletGuard::RECIPIENT_CODE)
            ->and($record->fresh()?->failed_at)->not->toBeNull();
    });
});

describe('the accounts of teams the customer owns', function (): void {
    it('freezes the accounts other members hold in a team the customer owns, but not in a team the customer only joined', function (): void {
        [$customer, , $memberAccount] = swgOwnedTeam();
        $otherOwner = User::factory()->create();
        $joined = Team::factory()->create(['user_id' => $otherOwner->id, 'name' => 'Svetimi', 'personal_team' => false]);
        $joined->users()->attach($customer, ['role' => 'admin']);
        $joinedAccount = Account::factory()->create(['user_uuid' => $otherOwner->uuid, 'team_id' => $joined->id]);
        $screening = app(CustomerScreening::class);
        $screening->screen($customer);

        $screening->decide($customer, 'confirmed', $this->admin, 'Same person as the listed one.');

        $case = SepaException::query()->where('type', SanctionsFreeze::CASE_TYPE)->sole();
        expect($memberAccount->fresh()?->frozen)->toBeTrue()
            ->and($joinedAccount->fresh()?->frozen)->toBeFalse()
            ->and(SanctionsFreeze::accounts($customer)->pluck('uuid')->all())->toContain($memberAccount->uuid)
            ->and($case->details['member_of_teams'] ?? null)->toBe(1)
            ->and($case->details['note'] ?? '')->toContain('member of teams of other owners');
    });

    it('counts the money in the owned team in the report and names its accounts in the evidence pack', function (): void {
        Notification::fake();
        [$customer, , $memberAccount] = swgOwnedTeam();
        Account::factory()->create(['user_uuid' => $customer->uuid]);
        $iban = app(IbanAllocator::class)->forAccount($memberAccount);
        Asset::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
        LedgerBalances::seed($memberAccount->uuid, 'EUR', 12_345);
        app(CustomerScreening::class)->screen($customer);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $officer = User::factory()->create();
        $officer->assignRole('admin');
        $officer->assignRole('compliance_officer');

        $balances = app(SanctionsReports::class)->balances($customer->id);
        $pack = app(SanctionsReportPack::class)->build(SepaSanctionsReport::query()->sole(), $officer);

        expect(collect($balances)->firstWhere('what', $memberAccount->uuid)['amount'] ?? null)->toBe('123.45')
            ->and($pack)->toContain('The customer owns the team Kaimynai. Other members hold these accounts in it, and the freeze covers them.')
            ->toContain('- The account ' . $memberAccount->uuid . ', with the IBAN ' . $iban->value() . '.');
    });
});
