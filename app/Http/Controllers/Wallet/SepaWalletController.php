<?php

declare(strict_types=1);

namespace App\Http\Controllers\Wallet;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Models\SepaEvent;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Payee\PayeeCheckGate;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\RussiaMeasures;
use App\Domain\Sepa\Services\SepaFreezeDecisions;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Support\SepaPaymentPresenter;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\DecimalString;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The SEPA pages of the web wallet. They call the same services as the API,
 * so every booking still goes through the SEPA services and the ledger.
 * The "other bank" pages exist only with the CENTROlink simulator.
 */
final class SepaWalletController extends Controller
{
    /** Words a customer reads for each state. Final states end the refresh. */
    private const array STATUS_LABELS = [
        'pending'   => 'Waiting to be sent',
        'submitted' => 'Sent, waiting for the answer',
        'unknown'   => 'Waiting for the answer',
        'received'  => 'Received, being checked',
        'settled'   => 'Done',
        'credited'  => 'Paid into your account',
        'rejected'  => 'Rejected',
        'returned'  => 'Returned',
        'frozen'    => 'Held for a compliance check',
        'held'      => 'Held for a compliance check',
    ];

    /** Plain words for the reason codes a customer can meet. */
    private const array REASONS = [
        'AC01' => 'The account number is not valid.',
        'AC04' => 'The account is closed.',
        'AC06' => 'The account is blocked.',
        'AM03' => 'The payment was not in euro.',
        'AM04' => 'There was not enough money.',
        'AM12' => 'The amount is not valid.',
        'AB05' => 'The payment system did not answer in time.',
        'AB06' => 'The payment system did not answer in time.',
        'MS03' => 'The payment could not be checked in time.',
        // No reason beyond the legal one is given (legal review point S1).
        'RR04' => 'The payment was stopped for legal reasons.',
        'LEGL' => 'The payment was stopped for legal reasons.',
        'DUPL' => 'The payment was sent twice by mistake.',
        'CUST' => 'The customer asked for it.',
        'FOCR' => 'The payment was recalled.',
        'TECH' => 'There was a technical problem.',
    ];

    private const array OPEN_STATUSES = ['pending', 'submitted', 'unknown', 'received'];

    private const string CHECKED_PAYEE = 'sepa_checked_payee';

    private const int PAY_IN_PER_MINUTE = 5;

    private const int PAY_IN_PER_DAY = 20;

    public function __construct(
        private readonly IbanAllocator $ibans,
        private readonly SepaPaymentService $payments,
        private readonly PayeeCheckGate $payeeChecks,
    ) {
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    /**
     * The label of a payment as it stands now. Frozen money that an operator
     * confirmed is labelled by the message the operator chose.
     */
    public static function paymentLabel(SepaPayment $payment): string
    {
        if ($payment->status === SepaPaymentStatus::Frozen) {
            $notice = ($payment->metadata['freeze_decision'] ?? [])['notice'] ?? null;
            if ($notice === SepaFreezeDecisions::NOTICE_SANCTIONS) {
                return 'Frozen under sanctions law';
            }
            if ($notice === SepaFreezeDecisions::NOTICE_LEGAL) {
                return 'Held for legal reasons';
            }
        }

        return self::statusLabel(SepaPaymentPresenter::publicStatus($payment));
    }

    public static function reason(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return self::REASONS[$code] ?? 'The payment system gave no reason in words.';
    }

    /**
     * The customer states the country where they live, once, before SEPA
     * opens (RussiaMeasures). The page that asks is the identity page.
     */
    public function storeResidence(Request $request, RussiaMeasures $russia): RedirectResponse
    {
        $input = $request->validate(
            ['country' => ['required', 'string', 'regex:/^[A-Za-z]{2}$/']],
            ['country.required' => 'Enter the country where you live.', 'country.regex' => 'Enter the country as its two-letter code, such as LT.'],
        );
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        try {
            $russia->declare($user, (string) $input['country']);
        } catch (SepaPaymentRefused $e) {
            return back()->withErrors(['country' => $e->getMessage()]);
        }

        return redirect()->route('wallet.sepa.index');
    }

    public function index(Request $request): View
    {
        $user = $this->user($request);
        $account = $this->account($user);
        $euro = $account->getBalanceForAsset('EUR');

        return view('wallet.sepa.index', [
            'iban'      => $this->ibans->forAccount($account)->value(),
            'bic'       => (string) config('sepa.participant_bic', ''),
            'balance'   => bcdiv((string) ($euro !== null ? $account->getBalance('EUR') : 0), '100', 2),
            'hasEuro'   => $euro !== null,
            'payments'  => SepaPayment::query()->where('user_id', $user->id)->latest('id')->limit(20)->get(),
            'otherBank' => $this->simulatorOn(),
        ]);
    }

    public function create(Request $request): View
    {
        $this->account($this->user($request));

        return view('wallet.sepa.send', [
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function checkPayee(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $this->account($user);
        $input = $this->validateSend($request);

        try {
            $iban = Iban::fromString((string) $input['creditor_iban']);
        } catch (InvalidArgumentException) {
            return redirect()->route('wallet.sepa.create')->withInput()
                ->with('sepa_error', (string) config('error_codes.ERR_SEPA_001.description'));
        }

        $check = $this->payeeChecks->check($user, $iban, trim((string) $input['creditor_name']));
        $request->session()->put(self::CHECKED_PAYEE, $this->payeeKey($iban->value(), (string) $input['creditor_name']));

        return redirect()->route('wallet.sepa.create')->withInput()
            ->with('payee_check', $check->toArray());
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $account = $this->account($user);
        $input = $this->validateSend($request);

        // A confirmation counts only for the name and IBAN the customer saw
        // the check result for.
        $accepted = (bool) ($input['payee_check_accepted'] ?? false)
            && $request->session()->get(self::CHECKED_PAYEE) === $this->payeeKey((string) $input['creditor_iban'], (string) $input['creditor_name']);

        try {
            $payment = $this->payments->send($user, new OutgoingPayment(
                accountUuid: $account->uuid,
                creditorName: (string) $input['creditor_name'],
                creditorIban: (string) $input['creditor_iban'],
                creditorBic: isset($input['creditor_bic']) && $input['creditor_bic'] !== '' ? (string) $input['creditor_bic'] : null,
                amount: (string) $input['amount'],
                remittanceInfo: isset($input['remittance_info']) ? (string) $input['remittance_info'] : null,
                idempotencyKey: (string) $input['idempotency_key'],
                scheme: SepaScheme::from((string) $input['scheme']),
                payeeCheckAccepted: $accepted,
            ));
        } catch (SepaPaymentRefused $refused) {
            $back = redirect()->route('wallet.sepa.create')->withInput()
                ->with('sepa_error', (string) config("error_codes.{$refused->errorCode}.description"));
            if (isset($refused->context['payee_check']) && is_array($refused->context['payee_check'])) {
                $back->with('payee_check', $refused->context['payee_check']);
                $request->session()->put(self::CHECKED_PAYEE, $this->payeeKey((string) $input['creditor_iban'], (string) $input['creditor_name']));
            }

            return $back;
        }

        // The same key brings back the payment it was first used for. If the
        // form was changed since (the back button), nothing new was sent.
        $cents = DecimalString::toMinorUnitsInt($input['amount'], 2);
        if ($payment->amount_cents !== $cents || $payment->creditor_iban !== $this->normalIban((string) $input['creditor_iban'])) {
            return redirect()->route('wallet.sepa.create')->withInput($request->except('idempotency_key'))
                ->with('sepa_error', 'This form was already used for another payment. Please check the details and send again.');
        }

        return redirect()->route('wallet.sepa.show', $payment->uuid);
    }

    public function show(Request $request, string $uuid): View
    {
        $user = $this->user($request);
        $payment = SepaPayment::query()->where('uuid', $uuid)->where('user_id', $user->id)->first();
        abort_unless($payment instanceof SepaPayment, 404);

        $history = [];
        $awaitingSignature = SepaPaymentPresenter::publicStatus($payment) !== $payment->status->value;
        foreach (SepaEvent::query()->where('aggregate_uuid', $payment->uuid)->orderBy('aggregate_version')->get() as $event) {
            $props = $event->event_properties;
            if (! isset($props['to']) || ! is_string($props['to'])) {
                continue;
            }
            $history[] = [
                // Not sent while the payment system still waits for a signature.
                'label'  => self::statusLabel($props['to'] === 'submitted' && $awaitingSignature ? 'pending' : $props['to']),
                'reason' => self::reason(isset($props['reasonCode']) && is_string($props['reasonCode']) ? $props['reasonCode'] : null),
                'at'     => Carbon::parse((string) $event->getRawOriginal('created_at'))->format('Y-m-d H:i:s'),
            ];
        }

        return view('wallet.sepa.show', [
            'payment' => $payment,
            'history' => $history,
            'open'    => in_array(SepaPaymentPresenter::publicStatus($payment), self::OPEN_STATUSES, true),
        ]);
    }

    public function otherBank(Request $request): View
    {
        abort_unless($this->simulatorOn(), 404);
        $account = $this->account($this->user($request));

        return view('wallet.sepa.other-bank', [
            'iban'      => $this->ibans->forAccount($account)->value(),
            'maxAmount' => $this->payInMax(),
        ]);
    }

    public function payIn(Request $request): RedirectResponse
    {
        abort_unless($this->simulatorOn(), 404);
        $user = $this->user($request);
        $account = $this->account($user);

        $input = $request->validate([
            'debtor_name'     => ['required', 'string', 'min:1', 'max:70'],
            'amount'          => ['required', 'string', 'regex:/^\d{1,7}(\.\d{1,2})?$/'],
            'remittance_info' => ['nullable', 'string', 'max:140'],
            'scheme'          => ['required', 'in:sct,sct_inst'],
        ]);

        $amount = DecimalString::fromNumeric($input['amount'], 2);
        $max = $this->payInMax();
        if ($amount === null || bccomp($amount, '0.01', 2) < 0 || bccomp($amount, $max, 2) > 0) {
            return redirect()->route('wallet.sepa.other-bank')->withInput()
                ->withErrors(['amount' => "The amount must be between 0.01 and {$max} EUR."]);
        }

        if (! $this->countPayIn($user)) {
            return redirect()->route('wallet.sepa.other-bank')->withInput()
                ->with('sepa_error', 'The simulated bank takes at most ' . self::PAY_IN_PER_MINUTE . ' payments a minute and ' . self::PAY_IN_PER_DAY . ' a day for each person. Please try again later.');
        }

        $scheme = SepaScheme::from((string) $input['scheme']);
        app(SimulatorTransport::class)->deliverIncoming(
            trim((string) $input['debtor_name']),
            Iban::fromString((string) config('sepa.simulator.counterparty_iban', 'DE89370400440532013000')),
            $this->ibans->forAccount($account),
            $amount,
            isset($input['remittance_info']) && $input['remittance_info'] !== '' ? (string) $input['remittance_info'] : null,
            $scheme,
        );

        return redirect()->route('wallet.sepa.index')->with('sepa_success', $scheme === SepaScheme::SctInst
            ? 'The simulated bank sent an instant payment. It is shown below.'
            : 'The simulated bank sent an ordinary transfer. It arrives within about a minute; reload this page to see it.');
    }

    /** @return array<string, mixed> */
    private function validateSend(Request $request): array
    {
        return $request->validate([
            'creditor_name'        => ['required', 'string', 'max:70'],
            'creditor_iban'        => ['required', 'string', 'max:34'],
            'creditor_bic'         => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{8}([A-Za-z0-9]{3})?$/'],
            'amount'               => ['required', 'string', 'max:15'],
            'remittance_info'      => ['nullable', 'string', 'max:140'],
            'scheme'               => ['required', 'in:sct,sct_inst'],
            'payee_check_accepted' => ['nullable', 'boolean'],
            'idempotency_key'      => ['required', 'uuid'],
        ]);
    }

    private function payeeKey(string $iban, string $name): string
    {
        return hash('sha256', $this->normalIban($iban) . '|' . mb_strtolower(trim($name)));
    }

    private function normalIban(string $iban): string
    {
        try {
            return Iban::fromString($iban)->value();
        } catch (InvalidArgumentException) {
            return strtoupper((string) preg_replace('/\s+/', '', $iban));
        }
    }

    private function countPayIn(User $user): bool
    {
        $minute = "sepa:payin:m:{$user->id}";
        $day = "sepa:payin:d:{$user->id}:" . now()->utc()->format('Y-m-d');
        Cache::add($minute, 0, 60);
        Cache::add($day, 0, 86400);

        // A refusal by the minute limit does not use up the day.
        if ((int) Cache::increment($minute) > self::PAY_IN_PER_MINUTE) {
            return false;
        }

        return (int) Cache::increment($day) <= self::PAY_IN_PER_DAY;
    }

    /** @return numeric-string */
    private function payInMax(): string
    {
        return DecimalString::fromNumeric(config('sepa.simulator.pay_in_max_amount', '1000.00'), 2) ?? '1000.00';
    }

    private function simulatorOn(): bool
    {
        return config('sepa.transport') === 'simulator' && ! app()->environment('production');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function account(User $user): Account
    {
        $account = $user->accounts()->first();
        if (! $account instanceof Account) {
            // The wallet page tells the visitor to open an account first.
            throw new HttpResponseException(redirect()->route('wallet.index'));
        }

        return $account;
    }
}
