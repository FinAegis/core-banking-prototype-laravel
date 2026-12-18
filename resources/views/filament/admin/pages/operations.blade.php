@php
    $colors = [
        'ok'   => 'bg-success-50 text-success-700 ring-success-600/20 dark:bg-success-400/10 dark:text-success-400',
        'warn' => 'bg-warning-50 text-warning-700 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-400',
        'fail' => 'bg-danger-50 text-danger-700 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-400',
    ];
    $summary = [
        'ok'   => 'Everything works.',
        'warn' => 'Something needs a look, but nothing has stopped.',
        'fail' => 'Something has stopped and needs action now.',
    ];
    $overall = $this->overall;
@endphp
<x-filament-panels::page>
    <div wire:poll.60s class="space-y-6">
        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <span class="inline-flex items-center rounded-md px-2 py-1 text-sm font-medium ring-1 ring-inset {{ $colors[$overall->value] }}">{{ $overall->label() }}</span>
            <span class="ml-3 text-sm text-gray-700 dark:text-gray-300">{{ $summary[$overall->value] }}</span>
        </div>

        <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <table class="w-full divide-y divide-gray-200 text-sm dark:divide-white/5">
                <thead>
                    <tr class="text-left text-gray-500 dark:text-gray-400">
                        <th class="px-4 py-3 font-medium">Check</th>
                        <th class="px-4 py-3 font-medium">State</th>
                        <th class="px-4 py-3 font-medium">What we see</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/5">
                    @foreach ($this->checks as $check)
                        <tr>
                            <td class="px-4 py-3 font-medium text-gray-950 dark:text-white">{{ $check->label }}</td>
                            <td class="px-4 py-3">
                                <span class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset {{ $colors[$check->status->value] }}">{{ $check->status->label() }}</span>
                            </td>
                            <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $check->detail }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <p class="text-sm text-gray-500 dark:text-gray-400">This page reads the same checks as the external monitor and refreshes every minute. Times are in UTC.</p>
    </div>
</x-filament-panels::page>
