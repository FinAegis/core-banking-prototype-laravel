<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('SEPA payments') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('wallet.sepa._messages')

            <div class="bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 rounded text-sm">
                These payments run against a simulator of the Bank of Lithuania's CENTROlink system. No real money moves.
            </div>

            <div class="bg-white dark:bg-gray-800 shadow-xl sm:rounded-lg p-6 lg:p-8">
                <h3 class="text-lg font-medium text-gray-900 dark:text-white">Your account for euro payments</h3>
                <dl class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">IBAN</dt>
                        <dd class="font-mono text-gray-900 dark:text-white break-all">{{ $iban }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">BIC</dt>
                        <dd class="font-mono text-gray-900 dark:text-white">{{ $bic }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">Balance</dt>
                        <dd class="text-gray-900 dark:text-white font-semibold">{{ $balance }} EUR</dd>
                    </div>
                </dl>
                @unless ($hasEuro)
                    <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">This account holds no euro yet. The first payment has to come in from another bank.</p>
                @endunless
                <div class="mt-6 flex flex-wrap gap-3">
                    <a href="{{ route('wallet.sepa.create') }}" class="inline-flex items-center px-4 py-2 bg-indigo-600 text-white rounded-md text-sm font-medium hover:bg-indigo-700">Send a payment</a>
                    @if ($otherBank)
                        <a href="{{ route('wallet.sepa.other-bank') }}" class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 rounded-md text-sm font-medium hover:bg-gray-50 dark:hover:bg-gray-700">Receive money from a simulated bank</a>
                    @endif
                </div>
            </div>

            <div class="bg-white dark:bg-gray-800 shadow-xl sm:rounded-lg p-6 lg:p-8">
                <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">Your last payments</h3>
                @if ($payments->isEmpty())
                    <p class="text-sm text-gray-600 dark:text-gray-400">You have no SEPA payments yet.</p>
                @else
                    <ul class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach ($payments as $payment)
                            @php($outgoing = $payment->direction->value === 'outgoing')
                            <li class="py-3">
                                <a href="{{ route('wallet.sepa.show', $payment->uuid) }}" class="flex items-center justify-between gap-4 hover:underline">
                                    <span class="text-gray-900 dark:text-white">
                                        {{ $outgoing ? 'To ' . $payment->creditor_name : 'From ' . $payment->debtor_name }}
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $payment->scheme->value === 'sct_inst' ? 'Instant payment' : 'Ordinary transfer' }} · {{ \App\Http\Controllers\Wallet\SepaWalletController::statusLabel(\App\Domain\Sepa\Support\SepaPaymentPresenter::publicStatus($payment)) }}</span>
                                    </span>
                                    <span class="font-semibold {{ $outgoing ? 'text-gray-900 dark:text-white' : 'text-green-700 dark:text-green-400' }}">{{ $outgoing ? '−' : '+' }}{{ bcdiv((string) $payment->amount_cents, '100', 2) }} EUR</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
