<x-filament-panels::page>
    @php($reports = $this->reports())

    <p class="text-sm text-gray-600 dark:text-gray-400">
        Each night the reconciliation compares every account's balances with the balances held at the custodians and writes one report. The money ledger has its own nightly check, ledger:verify-balances.
    </p>

    @if (count($reports) === 0)
        <x-filament::section>
            No reconciliation has run yet.
        </x-filament::section>
    @else
        <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-left dark:bg-white/5">
                    <tr>
                        <th class="px-4 py-2">Date</th>
                        <th class="px-4 py-2">Accounts</th>
                        <th class="px-4 py-2">Discrepancies</th>
                        <th class="px-4 py-2">Total discrepancy</th>
                        <th class="px-4 py-2">Status</th>
                        <th class="px-4 py-2">Duration</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($reports as $report)
                        @php($s = $report['summary'])
                        <tr>
                            <td class="px-4 py-2">{{ $s['date'] ?? '' }}</td>
                            <td class="px-4 py-2">{{ (int) ($s['accounts_checked'] ?? 0) }}</td>
                            <td class="px-4 py-2 {{ ($s['discrepancies_found'] ?? 0) > 0 ? 'text-danger-600 font-semibold' : 'text-success-600' }}">{{ (int) ($s['discrepancies_found'] ?? 0) }}</td>
                            <td class="px-4 py-2">${{ number_format(((int) ($s['total_discrepancy_amount'] ?? 0)) / 100, 2) }}</td>
                            <td class="px-4 py-2">{{ $s['status'] ?? 'unknown' }}</td>
                            <td class="px-4 py-2">{{ \App\Filament\Admin\Resources\ReconciliationReportResource\Pages\ListReconciliationReports::duration($s) }}</td>
                        </tr>
                        @if (count($report['discrepancies']) > 0)
                            <tr>
                                <td colspan="6" class="bg-danger-50 px-4 py-2 dark:bg-danger-500/10">
                                    <ul class="space-y-1">
                                        @foreach ($report['discrepancies'] as $d)
                                            <li>
                                                {{ $d['type'] ?? 'discrepancy' }}: account {{ $d['account_uuid'] ?? '?' }}, {{ $d['asset_code'] ?? '' }},
                                                internal {{ $d['internal_balance'] ?? '?' }}, external {{ $d['external_balance'] ?? '?' }}, difference {{ $d['difference'] ?? '?' }}
                                            </li>
                                        @endforeach
                                    </ul>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-filament-panels::page>
