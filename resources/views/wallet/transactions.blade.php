<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Transaction History') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white dark:bg-gray-800 overflow-hidden shadow-xl sm:rounded-lg">
                <div class="p-6 lg:p-8" x-data="transactionHistory()">
                    <!-- Filters -->
                    <div class="mb-6 grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Asset</label>
                            <select x-model="filters.asset" @change="goToPage(1)" class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                                <option value="">All Assets</option>
                                <option value="GCU">GCU</option>
                                <option value="USD">USD</option>
                                <option value="EUR">EUR</option>
                                <option value="GBP">GBP</option>
                            </select>
                        </div>
                        
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Type</label>
                            <select x-model="filters.type" @change="goToPage(1)" class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                                <option value="">All Types</option>
                                <option value="credit">Money in</option>
                                <option value="debit">Money out</option>
                            </select>
                        </div>
                    </div>

                    <!-- Transactions Table -->
                    <div class="bg-white dark:bg-gray-800 shadow overflow-hidden sm:rounded-lg">
                        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                            <thead class="bg-gray-50 dark:bg-gray-700">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">Date</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">Type</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">Description</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">Asset</th>
                                    <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">Amount</th>
                                    <th class="px-6 py-3 text-center text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">Status</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                                <template x-for="transaction in transactions" :key="transaction.id">
                                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900 dark:text-white">
                                            <div>
                                                <div x-text="formatDate(transaction.created_at)"></div>
                                                <div class="text-xs text-gray-500 dark:text-gray-400" x-text="formatTime(transaction.created_at)"></div>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full" :class="getTypeClass(transaction.type)">
                                                <span x-text="getTypeLabel(transaction.type)"></span>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                                            <div x-text="transaction.description"></div>
                                            <div x-show="transaction.reference" class="text-xs text-gray-500 dark:text-gray-400">
                                                Ref: <span x-text="transaction.reference"></span>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900 dark:text-white">
                                            <div class="flex items-center">
                                                <span class="mr-2" x-text="transaction.asset_code"></span>
                                                <span class="text-xs text-gray-500 dark:text-gray-400" x-text="transaction.asset_symbol"></span>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-right font-medium" :class="transaction.amount >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'">
                                            <span x-text="transaction.amount >= 0 ? '+' : '-'"></span><span x-text="formatCurrencyAmount(transaction.amount, transaction.asset_code)"></span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-center">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800 dark:bg-green-800 dark:text-green-100">
                                                Completed
                                            </span>
                                        </td>
                                    </tr>
                                </template>
                                <tr x-show="transactions.length === 0">
                                    <td colspan="6" class="px-6 py-12 text-center text-gray-500 dark:text-gray-400">
                                        <svg class="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path>
                                        </svg>
                                        <p class="mt-2" x-text="failed ? 'Your transactions could not be loaded. Please try again.' : 'No transactions found'"></p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <div x-show="totalPages > 1" class="mt-4 flex items-center justify-between">
                        <div class="text-sm text-gray-700 dark:text-gray-300">
                            Showing <span x-text="((currentPage - 1) * perPage) + 1"></span> to 
                            <span x-text="Math.min(currentPage * perPage, totalTransactions)"></span> of 
                            <span x-text="totalTransactions"></span> transactions
                        </div>
                        <div class="flex space-x-2">
                            <button 
                                @click="previousPage()" 
                                :disabled="currentPage === 1"
                                class="px-3 py-1 text-sm bg-gray-200 dark:bg-gray-700 rounded hover:bg-gray-300 dark:hover:bg-gray-600 disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                Previous
                            </button>
                            <template x-for="page in pageNumbers" :key="page">
                                <button 
                                    @click="goToPage(page)"
                                    :class="currentPage === page ? 'bg-indigo-600 text-white' : 'bg-gray-200 dark:bg-gray-700 hover:bg-gray-300 dark:hover:bg-gray-600'"
                                    class="px-3 py-1 text-sm rounded"
                                    x-text="page"
                                ></button>
                            </template>
                            <button 
                                @click="nextPage()" 
                                :disabled="currentPage === totalPages"
                                class="px-3 py-1 text-sm bg-gray-200 dark:bg-gray-700 rounded hover:bg-gray-300 dark:hover:bg-gray-600 disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                Next
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        function transactionHistory() {
            return {
                transactions: @json($transactionRows),
                failed: false,
                filters: {
                    asset: '',
                    type: ''
                },
                currentPage: 1,
                perPage: 20,
                totalTransactions: @json($transactionTotal),
                
                get totalPages() {
                    return Math.ceil(this.totalTransactions / this.perPage);
                },
                
                get pageNumbers() {
                    const pages = [];
                    const start = Math.max(1, this.currentPage - 2);
                    const end = Math.min(this.totalPages, start + 4);
                    
                    for (let i = start; i <= end; i++) {
                        pages.push(i);
                    }
                    return pages;
                },
                
                async loadTransactions() {
                    try {
                        // Build query parameters
                        const params = new URLSearchParams({
                            page: this.currentPage,
                            per_page: this.perPage
                        });
                        
                        if (this.filters.asset) params.append('asset_code', this.filters.asset);
                        if (this.filters.type) params.append('type', this.filters.type);
                        
                        const accountUuid = '{{ auth()->user()->accounts->first()->uuid ?? '' }}';
                        const response = await fetch(`/api/accounts/${accountUuid}/transactions?${params}`, {
                            headers: { Accept: 'application/json' }
                        });
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);
                        const data = await response.json();
                        
                        this.transactions = (data.data || []).map(row => ({
                            ...row,
                            type: row.description === 'Transfer'
                                ? { credit: 'transfer_in', debit: 'transfer_out' }[row.type]
                                : { credit: 'deposit', debit: 'withdrawal' }[row.type],
                            amount: row.type === 'debit' ? -row.amount : row.amount,
                        }));
                        this.totalTransactions = data.meta?.total || 0;
                        this.failed = false;
                    } catch (error) {
                        console.error('Failed to load transactions:', error);
                        this.transactions = [];
                        this.totalTransactions = 0;
                        this.failed = true;
                    }
                },
                
                formatCurrencyAmount(amount, assetCode) {
                    const value = Math.abs(amount / 100);
                    return value.toFixed(2) + ' ' + assetCode;
                },
                
                formatDate(dateString) {
                    return new Date(dateString).toLocaleDateString();
                },
                
                formatTime(dateString) {
                    return new Date(dateString).toLocaleTimeString();
                },
                
                getTypeLabel(type) {
                    const labels = {
                        'deposit': 'Deposit',
                        'withdrawal': 'Withdrawal',
                        'transfer_in': 'Transfer In',
                        'transfer_out': 'Transfer Out',
                        'conversion': 'Conversion'
                    };
                    return labels[type] || type;
                },
                
                getTypeClass(type) {
                    const classes = {
                        'deposit': 'bg-green-100 text-green-800 dark:bg-green-800 dark:text-green-100',
                        'withdrawal': 'bg-red-100 text-red-800 dark:bg-red-800 dark:text-red-100',
                        'transfer_in': 'bg-blue-100 text-blue-800 dark:bg-blue-800 dark:text-blue-100',
                        'transfer_out': 'bg-orange-100 text-orange-800 dark:bg-orange-800 dark:text-orange-100',
                        'conversion': 'bg-purple-100 text-purple-800 dark:bg-purple-800 dark:text-purple-100'
                    };
                    return classes[type] || 'bg-gray-100 text-gray-800 dark:bg-gray-800 dark:text-gray-100';
                },
                
                goToPage(page) {
                    this.currentPage = page;
                    this.loadTransactions();
                },
                
                previousPage() {
                    if (this.currentPage > 1) {
                        this.currentPage--;
                        this.loadTransactions();
                    }
                },
                
                nextPage() {
                    if (this.currentPage < this.totalPages) {
                        this.currentPage++;
                        this.loadTransactions();
                    }
                }
            };
        }
    </script>
</x-app-layout>