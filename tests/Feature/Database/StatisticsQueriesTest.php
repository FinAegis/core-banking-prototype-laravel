<?php

declare(strict_types=1);

use App\Domain\Batch\Models\BatchJob;
use App\Domain\Cgo\Models\CgoInvestment;
use App\Domain\Cgo\Models\CgoRefund;
use App\Domain\Cgo\Services\RefundProcessingService;
use App\Domain\Exchange\Projections\Order;
use App\Domain\Exchange\Repositories\OrderRepository;
use App\Http\Controllers\BatchProcessingController;
use Illuminate\Support\Str;

beforeEach(function (): void {
    // The refund service builds its Stripe client at once.
    config(['cashier.secret' => 'sk_test_statistics']);
});

it('counts the batch jobs of a user', function (): void {
    foreach (['completed', 'completed', 'failed'] as $status) {
        (new BatchJob())->forceFill([
            'uuid'            => (string) Str::uuid(),
            'name'            => 'Payroll',
            'type'            => 'transfer',
            'user_uuid'       => $this->user->uuid,
            'status'          => $status,
            'total_items'     => 10,
            'processed_items' => 8,
            'failed_items'    => 2,
        ])->save();
    }

    $controller = app(BatchProcessingController::class);
    $statistics = (new ReflectionMethod($controller, 'getBatchStatistics'))->invoke($controller, $this->user);

    expect((int) $statistics->total_jobs)->toBe(3)
        ->and((int) $statistics->completed_jobs)->toBe(2)
        ->and((int) $statistics->failed_jobs)->toBe(1)
        ->and((int) $statistics->total_items)->toBe(30)
        ->and((int) $statistics->processed_items)->toBe(24)
        ->and((int) $statistics->failed_items)->toBe(6);
});

it('counts the orders of a currency pair', function (): void {
    foreach ([['filled', '1.5', '100'], ['filled', '2.5', '200'], ['cancelled', '9', null]] as [$status, $amount, $price]) {
        Order::create([
            'order_id'       => (string) Str::uuid(),
            'account_id'     => (string) Str::uuid(),
            'type'           => 'buy',
            'order_type'     => 'limit',
            'base_currency'  => 'BTC',
            'quote_currency' => 'EUR',
            'amount'         => $amount,
            'average_price'  => $price,
            'status'         => $status,
        ]);
    }

    $statistics = app(OrderRepository::class)->getStatistics('BTC', 'EUR');

    expect((int) $statistics['total_orders'])->toBe(3)
        ->and((int) $statistics['filled_orders'])->toBe(2)
        ->and((int) $statistics['cancelled_orders'])->toBe(1)
        ->and((float) $statistics['avg_fill_price'])->toBe(150.0)
        ->and((float) $statistics['total_volume'])->toBe(4.0);
});

it('counts the refunds and their average time', function (): void {
    $investment = CgoInvestment::create([
        'uuid'                 => (string) Str::uuid(),
        'user_id'              => $this->user->id,
        'amount'               => 10000,
        'currency'             => 'USD',
        'share_price'          => 10,
        'shares_purchased'     => 1000,
        'ownership_percentage' => 0.1,
        'tier'                 => 'bronze',
        'status'               => 'confirmed',
        'payment_method'       => 'stripe',
    ]);
    $asked = now()->subDay()->startOfSecond();

    foreach ([['completed', 60], ['completed', 120], ['completed', null], ['failed', 600]] as [$status, $minutes]) {
        $refund = new CgoRefund([
            'investment_id' => $investment->id,
            'user_id'       => $this->user->id,
            'initiated_by'  => $this->user->id,
            'amount'        => 5000,
            'currency'      => 'USD',
            'reason'        => 'customer_request',
            'status'        => $status,
            'processed_at'  => $minutes === null ? null : $asked->copy()->addMinutes($minutes),
        ]);
        $refund->created_at = $asked;
        $refund->save();
    }

    $statistics = app(RefundProcessingService::class)->getRefundStatistics();

    expect((int) $statistics['total_refunds'])->toBe(4)
        ->and((int) $statistics['completed_refunds'])->toBe(3)
        ->and((int) $statistics['failed_refunds'])->toBe(1)
        ->and((int) $statistics['pending_refunds'])->toBe(0)
        ->and((int) $statistics['total_refunded_amount'])->toBe(15000)
        ->and($statistics['avg_processing_time'])->toBe('1.5 hours');
});

it('gives zeros for refunds when there are none', function (): void {
    $statistics = app(RefundProcessingService::class)->getRefundStatistics();

    expect((int) $statistics['total_refunds'])->toBe(0)
        ->and((int) $statistics['completed_refunds'])->toBe(0)
        ->and($statistics['avg_processing_time'])->toBe('N/A');
});
