<x-app-layout>
    <x-slot name="header">
        @if ($open)
            <meta http-equiv="refresh" content="5">
        @endif
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('SEPA payment') }}</h2>
    </x-slot>

    @php($outgoing = $payment->direction->value === 'outgoing')

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="bg-white dark:bg-gray-800 shadow-xl sm:rounded-lg p-6 lg:p-8">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $payment->scheme->label() }}</p>
                <p class="mt-1 text-3xl font-semibold text-gray-900 dark:text-white">{{ bcdiv((string) $payment->amount_cents, '100', 2) }} {{ $payment->currency }}</p>
                <p class="mt-2 text-lg text-gray-900 dark:text-white">{{ \App\Http\Controllers\Wallet\SepaWalletController::paymentLabel($payment) }}</p>
                @if ($open)
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">This page updates itself every few seconds until the payment is finished.</p>
                @endif
                {{-- While a check is open, no text names its reason (legal review point S1). --}}
                @php($freezeNotice = $payment->status->value === 'frozen' ? (($payment->metadata['freeze_decision'] ?? [])['notice'] ?? null) : null)
                @if ($freezeNotice === \App\Domain\Sepa\Services\SepaFreezeDecisions::NOTICE_SANCTIONS)
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">This payment is frozen under European Union sanctions law. It is not on your balance. You can ask the Financial Crime Investigation Service of the Republic of Lithuania for an authorisation to use this money. If you have a question, write to us at {{ config('brand.support_email') }}.</p>
                @elseif ($freezeNotice === \App\Domain\Sepa\Services\SepaFreezeDecisions::NOTICE_LEGAL)
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">We are holding this payment for legal reasons. It is not on your balance. If you have a question, write to us at {{ config('brand.support_email') }}.</p>
                @elseif (in_array($payment->status->value, ['frozen', 'held'], true))
                    @if ($payment->status->value === 'frozen')
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">We received this payment and are holding it for a compliance check. It is not on your balance yet. We will add it to your balance if the check clears it.</p>
                    @else
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">We are holding this payment for a compliance check. The money has left your balance. We send the payment if the check clears it, and otherwise the money comes back to you.</p>
                    @endif
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">Most checks finish within three working days. If you have a question, write to us at {{ config('brand.support_email') }}.</p>
                    @if (app(\App\Domain\Sepa\Services\HeldPaymentDeadlines::class)->takingLonger($payment))
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">The check is taking longer than usual. We are still working on it, and this page shows the result when it is finished.</p>
                    @endif
                @endif
                @if ($payment->status->value === 'unknown')
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">The payment system has not answered yet. We have asked it for the status. The money stays reserved until the answer comes.</p>
                @endif

                <dl class="mt-6 grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">{{ $outgoing ? 'To' : 'From' }}</dt>
                        <dd class="text-gray-900 dark:text-white">{{ $outgoing ? $payment->creditor_name : $payment->debtor_name }}</dd>
                        <dd class="font-mono text-gray-700 dark:text-gray-300 break-all">{{ $outgoing ? $payment->creditor_iban : $payment->debtor_iban }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Payment reference</dt>
                        <dd class="text-gray-900 dark:text-white">{{ $payment->remittance_info ?? 'None' }}</dd>
                    </div>
                    @if ($payment->reason_code)
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">Reason</dt>
                            <dd class="text-gray-900 dark:text-white">{{ \App\Http\Controllers\Wallet\SepaWalletController::reason($payment->reason_code) }}</dd>
                        </div>
                    @endif
                </dl>
            </div>

            <div class="bg-white dark:bg-gray-800 shadow-xl sm:rounded-lg p-6 lg:p-8">
                <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">History</h3>
                <ol class="space-y-2 text-sm">
                    @foreach ($history as $step)
                        <li class="flex justify-between gap-4">
                            <span class="text-gray-900 dark:text-white">{{ $step['label'] }}@if ($step['reason']) <span class="block text-gray-500">{{ $step['reason'] }}</span>@endif</span>
                            <span class="text-gray-500 dark:text-gray-400">{{ $step['at'] }} UTC</span>
                        </li>
                    @endforeach
                </ol>
            </div>

            <a href="{{ route('wallet.sepa.index') }}" class="text-sm text-indigo-600 hover:underline">Back to SEPA payments</a>
        </div>
    </div>
</x-app-layout>
