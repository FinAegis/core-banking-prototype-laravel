<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domain\MobilePayment\Models\PaymentReceipt;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceiptPageTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private function makeReceipt(array $overrides = []): PaymentReceipt
    {
        $user = User::factory()->create();

        return PaymentReceipt::create(array_merge([
            'public_id'      => 'rcpt_' . Str::random(24),
            'user_id'        => $user->id,
            'merchant_name'  => 'Coffee Shop',
            'amount'         => '12.50000000',
            'asset'          => 'USDC',
            'network'        => 'SOLANA',
            'tx_hash'        => '5xVgGJzqFVmLqnRkLGJpKfMoNu3ssKYfQYz4XbUmSqJxHfrx7c2yBz8tNvMwQs9X',
            'network_fee'    => '0.0003 USD',
            'share_token'    => Str::random(64),
            'transaction_at' => now()->subMinutes(3),
        ], $overrides));
    }

    public function test_renders_the_hosted_receipt_page_for_a_valid_share_token(): void
    {
        $receipt = $this->makeReceipt();

        $response = $this->get('/receipt/' . $receipt->share_token);

        $response->assertOk()
            ->assertSee('Paid to Coffee Shop')
            ->assertSee('Completed')
            ->assertSee('12.5')
            ->assertSee('USDC')
            ->assertSee($receipt->public_id);
    }

    public function test_returns_404_for_an_unknown_share_token(): void
    {
        $this->get('/receipt/' . Str::random(64))->assertNotFound();
    }

    public function test_shows_the_download_button_only_when_a_pdf_exists(): void
    {
        $withPdf = $this->makeReceipt(['pdf_path' => 'receipts/example.pdf']);
        $this->get('/receipt/' . $withPdf->share_token)->assertSee('Download PDF');

        $withoutPdf = $this->makeReceipt(['pdf_path' => null]);
        $this->get('/receipt/' . $withoutPdf->share_token)->assertDontSee('Download PDF');
    }

    public function test_shortens_a_long_transaction_id_with_a_copy_button_and_an_explorer_link(): void
    {
        $signature = '5VERv8NMvzbJMEkV8xnrLkEaWRtSz9CosKDYjCJjBRnbJLgp8uirBgmQpjKhoR4tjF3ZpRzrFmBV6UjKdiSZkQUW';
        $receipt = $this->makeReceipt(['merchant_name' => 'Received', 'network' => 'solana', 'tx_hash' => $signature, 'network_fee' => '0.00 USD']);

        $this->get('/receipt/' . $receipt->share_token)
            ->assertOk()
            ->assertSee('Received')
            ->assertSee('5VERv8…kQUW')
            ->assertSee('data-copy="' . $signature . '"', false)
            ->assertSee('https://solscan.io/tx/' . $signature, false)
            ->assertSee('View on Solscan')
            // A sponsored transaction costs the person nothing.
            ->assertSee('Free');
    }

    public function test_the_pdf_shows_the_full_transaction_id_and_no_buttons(): void
    {
        $hash = '0xf4891bd8f3e8ad80ca50bec79521ac2a61c29f3a5b0ebfcc51faf272a33b3ed1';
        $receipt = $this->makeReceipt(['merchant_name' => 'Converted', 'network' => 'polygon', 'tx_hash' => $hash, 'amount' => '9.999329']);

        $html = view('receipts.show', ['receipt' => $receipt, 'forPdf' => true])->render();

        $this->assertStringContainsString('Converted to USDC', $html);
        $this->assertStringContainsString('9.999329', $html);
        $this->assertStringContainsString('>' . $hash . '<', $html);
        $this->assertStringNotContainsString('class="copy"', $html);
        $this->assertStringNotContainsString('View on Polygonscan', $html);
    }
}
