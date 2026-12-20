<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('SEPA payments') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white dark:bg-gray-800 shadow-xl sm:rounded-lg p-6 lg:p-8 space-y-4">
                @if (($refusal ?? null) === \App\Domain\Sepa\Services\RussiaMeasures::RESIDENCE_REQUIRED)
                    <h3 class="text-lg font-medium text-gray-900 dark:text-white">Tell us the country where you live</h3>
                    <p class="text-gray-600 dark:text-gray-400">European Union rules limit euro payments for people who live in some countries. We ask once, before your SEPA account opens.</p>
                    <form method="POST" action="{{ route('wallet.sepa.residence') }}" class="space-y-3">
                        @csrf
                        <label for="country" class="block text-sm font-medium text-gray-700 dark:text-gray-300">The two-letter code of your country, such as LT for Lithuania</label>
                        <input id="country" name="country" type="text" maxlength="2" autocomplete="country" value="{{ old('country') }}" required class="block w-24 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 uppercase">
                        @error('country')
                            <p class="text-sm text-red-600">{{ $message }}</p>
                        @enderror
                        <p class="text-sm text-gray-500 dark:text-gray-400">You can set it only once. If you move, contact support to change it.</p>
                        <button type="submit" class="inline-flex items-center px-4 py-2 bg-indigo-600 text-white rounded-md text-sm font-medium hover:bg-indigo-700">Save the country</button>
                    </form>
                @elseif (($refusal ?? null) === \App\Domain\Sepa\Services\RussiaMeasures::NOT_AVAILABLE)
                    <h3 class="text-lg font-medium text-gray-900 dark:text-white">SEPA payments are not available on this account</h3>
                    <p class="text-gray-600 dark:text-gray-400">European Union rules do not allow them for citizens and residents of Russia, or for companies registered there.</p>
                    <p class="text-gray-600 dark:text-gray-400">The rules do not apply to citizens of the European Union, the European Economic Area or Switzerland, or to people with a residence permit there. If one of these applies to you, send the document to our support team.</p>
                    <a href="{{ route('support.contact') }}" class="inline-flex items-center text-sm font-medium text-indigo-600 hover:text-indigo-700 dark:text-indigo-400">Contact support</a>
                @elseif ($business ?? false)
                    <h3 class="text-lg font-medium text-gray-900 dark:text-white">SEPA payments open after we check your business</h3>
                    <p class="text-gray-600 dark:text-gray-400">We check who owns and runs a business before it sends and receives euro, as the law requires.</p>
                    <p class="text-gray-600 dark:text-gray-400">Send the company documents to our support team. Your SEPA account opens once we have checked them.</p>
                    <a href="{{ route('support.contact') }}" class="inline-flex items-center text-sm font-medium text-indigo-600 hover:text-indigo-700 dark:text-indigo-400">Contact support</a>
                @else
                    <h3 class="text-lg font-medium text-gray-900 dark:text-white">SEPA payments need a completed identity check</h3>
                    <p class="text-gray-600 dark:text-gray-400">We check who sends and receives euro, as the law requires. For that we use the name and date of birth from your identity document.</p>
                    <p class="text-gray-600 dark:text-gray-400">Complete the identity check in the {{ config('brand.name', 'Zelta') }} app. Your SEPA account opens once the check is done.</p>
                @endif
                <a href="{{ route('wallet.index') }}" class="inline-flex items-center px-4 py-2 bg-indigo-600 text-white rounded-md text-sm font-medium hover:bg-indigo-700">Back to the wallet</a>
            </div>
        </div>
    </div>
</x-app-layout>
