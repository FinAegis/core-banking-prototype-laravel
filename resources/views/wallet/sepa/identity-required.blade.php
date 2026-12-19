<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('SEPA payments') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white dark:bg-gray-800 shadow-xl sm:rounded-lg p-6 lg:p-8 space-y-4">
                @if ($business ?? false)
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
