<?php

namespace App\Http\Controllers;

use App\Domain\Account\Ledger\MoneyHistory;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use OpenApi\Attributes as OA;

#[OA\Tag(
    name: 'Wallet',
    description: 'Multi-asset wallet management'
)]
class WalletController extends Controller
{
        #[OA\Get(
            path: '/wallet',
            operationId: 'walletIndex',
            tags: ['Wallet'],
            summary: 'Wallet dashboard',
            description: 'Returns the wallet overview dashboard',
            security: [['sanctum' => []]]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function index()
    {
        $user = Auth::user();
        /** @var User $user */
        $account = $user->accounts()->first();

        return view('wallet.index', compact('account'));
    }

        #[OA\Get(
            path: '/wallet/deposit',
            operationId: 'walletShowDeposit',
            tags: ['Wallet'],
            summary: 'Show deposit page',
            description: 'Shows the wallet deposit page',
            security: [['sanctum' => []]]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function showDeposit()
    {
        $account = Auth::user()->accounts()->first();
        $assets = Asset::where('is_active', true)->get();

        return view('wallet.deposit', compact('account', 'assets'));
    }

        #[OA\Get(
            path: '/wallet/withdraw',
            operationId: 'walletShowWithdraw',
            tags: ['Wallet'],
            summary: 'Show withdraw page',
            description: 'Shows the wallet withdrawal page',
            security: [['sanctum' => []]]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function showWithdraw()
    {
        $account = Auth::user()->accounts()->first();
        $balances = $account ? $account->balances()->with('asset')->where('balance', '>', 0)->get() : collect();

        return view('wallet.withdraw-options', compact('account', 'balances'));
    }

        #[OA\Get(
            path: '/wallet/transfer',
            operationId: 'walletShowTransfer',
            tags: ['Wallet'],
            summary: 'Show transfer page',
            description: 'Shows the wallet transfer page',
            security: [['sanctum' => []]]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function showTransfer()
    {
        $account = Auth::user()->accounts()->first();
        $balances = $account ? $account->balances()->with('asset')->where('balance', '>', 0)->get() : collect();

        return view('wallet.transfer', compact('account', 'balances'));
    }

        #[OA\Get(
            path: '/wallet/convert',
            operationId: 'walletShowConvert',
            tags: ['Wallet'],
            summary: 'Show convert page',
            description: 'Shows the wallet currency conversion page',
            security: [['sanctum' => []]]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function showConvert()
    {
        $account = Auth::user()->accounts()->first();
        $balances = $account ? $account->balances()->with('asset')->where('balance', '>', 0)->get() : collect();
        $assets = Asset::where('is_active', true)->get();
        $rates = ExchangeRate::getLatestRates();

        return view('wallet.convert', compact('account', 'balances', 'assets', 'rates'));
    }

        #[OA\Get(
            path: '/wallet/transactions',
            operationId: 'walletTransactions',
            tags: ['Wallet'],
            summary: 'Wallet transactions',
            description: 'Returns wallet transaction history',
            security: [['sanctum' => []]]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function transactions(MoneyHistory $history)
    {
        $account = Auth::user()->accounts()->first();

        if (! $account) {
            return view(
                'wallet.transactions',
                [
                    'transactionRows'  => [],
                    'transactionTotal' => 0,
                ]
            );
        }

        // The first page. The script on the page asks the API for the next ones.
        $transactions = $history->ofAccount($account->uuid)->paginate(20, page: 1);

        // Transform transactions for the view
        $rows = collect($transactions->items())->map(
            function (TransactionProjection $transaction): array {
                return [
                    'id'           => $transaction->uuid,
                    'created_at'   => $transaction->created_at?->toISOString(),
                    'type'         => $transaction->type,
                    'description'  => $transaction->description,
                    'reference'    => $transaction->reference ?? '',
                    'asset_code'   => $transaction->asset_code,
                    'asset_symbol' => $this->getAssetSymbol($transaction->asset_code),
                    'amount'       => in_array($transaction->type, MoneyHistory::OUTGOING, true) ? -$transaction->amount : $transaction->amount,
                ];
            }
        );

        return view(
            'wallet.transactions',
            [
                'transactionRows'  => $rows->all(),
                'transactionTotal' => $transactions->total(),
            ]
        );
    }

    private function getAssetSymbol($assetCode)
    {
        $symbols = [
            'GCU' => 'Ǥ',
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
        ];

        return $symbols[$assetCode] ?? $assetCode;
    }
}
