<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('Receive money from a simulated bank') }}</h2>
    </x-slot>

    @php($field = 'mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 shadow-sm focus:border-indigo-500 focus:ring-indigo-500')

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('wallet.sepa._messages')

            <div class="bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 rounded text-sm">
                This page plays another bank in the CENTROlink simulator. It exists only in the demo and moves no real money. The payment goes to your own IBAN, {{ $iban }}.
            </div>

            <form method="POST" action="{{ route('wallet.sepa.pay-in') }}" class="bg-white dark:bg-gray-800 shadow-xl sm:rounded-lg p-6 lg:p-8 space-y-5">
                @csrf
                <div>
                    <label for="debtor_name" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Name of the sender</label>
                    <input id="debtor_name" name="debtor_name" type="text" maxlength="70" required value="{{ old('debtor_name', 'Petras Petraitis') }}" class="{{ $field }}">
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">The name "SANCTIONED PERSON" is on the simulated sanctions list. An ordinary payment from it is frozen. It does not reach your balance and is not sent back. An instant payment from a bank in the European Union is not screened, because EU rules have each bank check its own customers every day instead.</p>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                    <div>
                        <label for="amount" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Amount in euro, up to {{ $maxAmount }}</label>
                        <input id="amount" name="amount" type="text" inputmode="decimal" required value="{{ old('amount', '100.00') }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label for="scheme" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Speed</label>
                        <select id="scheme" name="scheme" class="{{ $field }}">
                            <option value="sct_inst" @selected(old('scheme', 'sct_inst') === 'sct_inst')>Instant payment, within seconds</option>
                            <option value="sct" @selected(old('scheme') === 'sct')>Ordinary transfer, within about a minute</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label for="remittance_info" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Payment reference</label>
                    <input id="remittance_info" name="remittance_info" type="text" maxlength="140" value="{{ old('remittance_info') }}" class="{{ $field }}">
                </div>
                <button type="submit" class="inline-flex items-center px-4 py-2 bg-indigo-600 text-white rounded-md text-sm font-medium hover:bg-indigo-700">Send to my account</button>
            </form>

            <a href="{{ route('wallet.sepa.index') }}" class="text-sm text-indigo-600 hover:underline">Back to SEPA payments</a>
        </div>
    </div>
</x-app-layout>
