<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('Send a SEPA payment') }}</h2>
    </x-slot>

    @php
        $check = session('payee_check');
        $result = is_array($check) ? ($check['result'] ?? null) : null;
        $field = 'mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 shadow-sm focus:border-indigo-500 focus:ring-indigo-500';
    @endphp

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('wallet.sepa._messages')

            @if ($result !== null)
                <div class="px-4 py-3 rounded border {{ $result === 'match' ? 'bg-green-50 border-green-300 text-green-800' : 'bg-amber-50 border-amber-300 text-amber-900' }}" role="status">
                    @switch($result)
                        @case('match')
                            The name matches the account holder.
                            @break
                        @case('close_match')
                            The name is close to the account holder's name, {{ $check['suggested_name'] ?? '' }}. Check the name before you send.
                            @break
                        @case('no_match')
                            The name does not match the account holder. The money may reach someone else.
                            @break
                        @default
                            The name could not be checked. You can still send the payment.
                    @endswitch
                </div>
            @endif

            <form method="POST" action="{{ route('wallet.sepa.store') }}" class="bg-white dark:bg-gray-800 shadow-xl sm:rounded-lg p-6 lg:p-8 space-y-5">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', $idempotencyKey) }}">

                <div>
                    <label for="creditor_name" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Name of the payee</label>
                    <input id="creditor_name" name="creditor_name" type="text" maxlength="70" required value="{{ old('creditor_name') }}" class="{{ $field }}">
                </div>
                <div>
                    <label for="creditor_iban" class="block text-sm font-medium text-gray-700 dark:text-gray-300">IBAN of the payee</label>
                    <input id="creditor_iban" name="creditor_iban" type="text" maxlength="34" required value="{{ old('creditor_iban') }}" class="{{ $field }} font-mono">
                </div>
                <div>
                    <label for="creditor_bic" class="block text-sm font-medium text-gray-700 dark:text-gray-300">BIC of the payee's bank (you can leave it empty)</label>
                    <input id="creditor_bic" name="creditor_bic" type="text" maxlength="11" value="{{ old('creditor_bic') }}" class="{{ $field }} font-mono">
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                    <div>
                        <label for="amount" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Amount in euro</label>
                        <input id="amount" name="amount" type="text" inputmode="decimal" placeholder="25.00" required value="{{ old('amount') }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label for="scheme" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Speed</label>
                        <select id="scheme" name="scheme" class="{{ $field }}">
                            <option value="sct" @selected(old('scheme') !== 'sct_inst')>Ordinary transfer</option>
                            <option value="sct_inst" @selected(old('scheme') === 'sct_inst')>Instant payment, within seconds</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label for="remittance_info" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Payment reference</label>
                    <input id="remittance_info" name="remittance_info" type="text" maxlength="140" value="{{ old('remittance_info') }}" class="{{ $field }}">
                </div>

                @if ($result !== null && $result !== 'match')
                    <label class="flex items-start gap-2 text-sm text-gray-700 dark:text-gray-300">
                        <input type="checkbox" name="payee_check_accepted" value="1" class="mt-1 rounded border-gray-300">
                        <span>I have read the result of the name check and I want to send the payment anyway.</span>
                    </label>
                @endif

                <div class="flex flex-wrap gap-3">
                    <button type="submit" formaction="{{ route('wallet.sepa.check') }}" class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 rounded-md text-sm font-medium hover:bg-gray-50 dark:hover:bg-gray-700">Check the name</button>
                    <button type="submit" class="inline-flex items-center px-4 py-2 bg-indigo-600 text-white rounded-md text-sm font-medium hover:bg-indigo-700">Send</button>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">Before a payment goes out, the payee's name is checked against the account holder. An ordinary payment is also screened against a sanctions list, and so is its purpose text. An instant payment to a bank in the European Union is not, because EU rules have each bank check its own customers every day instead. An instant payment to a bank outside the European Union is screened like an ordinary one. Both checks are simulated in this demo.</p>
            </form>

            <a href="{{ route('wallet.sepa.index') }}" class="text-sm text-indigo-600 hover:underline">Back to SEPA payments</a>
        </div>
    </div>
</x-app-layout>
