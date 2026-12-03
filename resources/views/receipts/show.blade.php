@php
    /** @var \App\Domain\MobilePayment\Models\PaymentReceipt $receipt */
    $brand = config('brand.name', 'Zelta');
    $forPdf = $forPdf ?? false;

    // Amount without its sign (the headline says the direction), trailing
    // zeros trimmed but at least two decimals.
    $rawAmount = ltrim((string) $receipt->amount, '+-');
    if (str_contains($rawAmount, '.')) {
        [$whole, $fraction] = explode('.', $rawAmount, 2);
        $fraction = rtrim($fraction, '0');
        $rawAmount = $whole . '.' . str_pad($fraction, 2, '0');
    }
    $asset = (string) $receipt->asset;

    $label = trim((string) $receipt->merchant_name);
    $headline = match ($label) {
        'Sent'      => 'Sent',
        'Received'  => 'Received',
        'Converted' => 'Converted to ' . $asset,
        '', 'Payment' => 'Payment',
        default     => 'Paid to ' . $label,
    };

    $network = strtolower(is_string($receipt->network) ? $receipt->network : '');
    $networkNames = ['polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'ethereum' => 'Ethereum', 'solana' => 'Solana', 'tron' => 'Tron'];
    $networkName = $networkNames[$network] ?? ($network !== '' ? ucfirst($network) : null);
    $explorers = [
        'polygon'  => ['Polygonscan', 'https://polygonscan.com/tx/'],
        'base'     => ['Basescan', 'https://basescan.org/tx/'],
        'arbitrum' => ['Arbiscan', 'https://arbiscan.io/tx/'],
        'ethereum' => ['Etherscan', 'https://etherscan.io/tx/'],
        'solana'   => ['Solscan', 'https://solscan.io/tx/'],
    ];

    $txHash = is_string($receipt->tx_hash) ? $receipt->tx_hash : '';
    $explorer = $txHash !== '' && isset($explorers[$network]) ? [$explorers[$network][0], $explorers[$network][1] . rawurlencode($txHash)] : null;

    // A sponsored transaction shows a zero fee: say so in words.
    $fee = trim((string) $receipt->network_fee);
    $feeIsZero = preg_match('/^0+(\.0+)?\s*[A-Z]*$/', $fee) === 1;
    $feeText = $feeIsZero ? 'Free' : $fee;

    $when = $receipt->transaction_at->copy()->setTimezone('UTC');
    $whenText = $when->format('j F Y') . ' at ' . $when->format('H:i') . ' UTC';

    $short = static fn (string $value): string => mb_strlen($value) > 16 ? mb_substr($value, 0, 6) . '…' . mb_substr($value, -4) : $value;

    // Identifiers: label and value; the browser shows them shortened with a
    // copy button, the PDF shows them in full on their own line.
    $ids = array_values(array_filter([
        $txHash !== '' ? ['Transaction', $txHash] : null,
        ['Receipt number', (string) $receipt->public_id],
    ]));

    $pdfUrl = $receipt->pdf_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($receipt->pdf_path) : null;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $headline }} {{ $rawAmount }} {{ $asset }}, receipt from {{ $brand }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: {!! $forPdf ? "'DejaVu Sans', sans-serif" : "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif" !!};
            color: #14213D;
            background: {{ $forPdf ? '#FFFFFF' : '#F5F7FA' }};
            font-size: 14px;
            line-height: 1.5;
        }
        .page { padding: {{ $forPdf ? '0' : '24px 16px 40px' }}; }
        .receipt {
            max-width: 440px;
            margin: 0 auto;
            background: #FFFFFF;
            border: 1px solid #E3E7EC;
            border-radius: 16px;
        }
        .top { padding: 22px 24px 0; }
        .top table { width: 100%; border-collapse: collapse; }
        .brand { font-size: 15px; font-weight: bold; color: #14213D; }
        .kind { font-size: 13px; color: #5B6577; text-align: right; }

        .hero { padding: 22px 24px 24px; }
        .status {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 999px;
            background: #E7F5EE;
            color: #0F7B52;
            font-size: 12px;
            font-weight: bold;
        }
        .headline { margin-top: 14px; font-size: 15px; color: #5B6577; }
        .amount {
            margin-top: 2px;
            font-size: 34px;
            line-height: 1.15;
            font-weight: bold;
            letter-spacing: -0.5px;
            font-variant-numeric: tabular-nums;
            overflow-wrap: anywhere;
            word-wrap: break-word;
        }
        .amount .asset { font-size: 20px; font-weight: normal; color: #5B6577; letter-spacing: 0; }
        .when { margin-top: 6px; font-size: 13px; color: #5B6577; }

        /* The tear line: a receipt's perforation between the sum and the details. */
        .tear { position: relative; height: 0; border-top: 2px dashed #E3E7EC; margin: 0 24px; }

        .details { padding: 8px 24px 4px; }
        .row { width: 100%; border-collapse: collapse; table-layout: fixed; border-bottom: 1px solid #EEF1F4; }
        .row td { padding: 12px 0; vertical-align: middle; }
        .row .label { color: #5B6577; font-size: 13px; width: 36%; }
        .row .value { text-align: right; font-size: 14px; font-weight: bold; overflow-wrap: anywhere; word-wrap: break-word; }
        .row.last { border-bottom: 0; }

        .mono { font-family: {!! $forPdf ? "'DejaVu Sans Mono', monospace" : "ui-monospace, 'SF Mono', Menlo, Consolas, monospace" !!}; font-weight: normal; font-size: 13px; }
        .full-id { display: block; padding: 0 6px 12px 0; text-align: left; word-break: break-all; overflow-wrap: anywhere; color: #14213D; font-size: 11.5px; }

        .copy {
            margin-left: 6px;
            white-space: nowrap;
            padding: 3px 9px;
            border: 1px solid #D5DBE3;
            border-radius: 8px;
            background: #FFFFFF;
            color: #14213D;
            font: inherit;
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
            vertical-align: middle;
        }
        .copy:focus-visible, .action:focus-visible { outline: 2px solid #0F7B52; outline-offset: 2px; }
        .copy.done { border-color: #0F7B52; color: #0F7B52; }

        .actions { padding: 16px 24px 4px; }
        .action {
            display: block;
            padding: 12px;
            border-radius: 10px;
            text-align: center;
            text-decoration: none;
            font-weight: bold;
            font-size: 14px;
            margin-bottom: 10px;
        }
        .action.primary { background: #14213D; color: #FFFFFF; }
        .action.secondary { border: 1px solid #D5DBE3; color: #14213D; }

        .note { padding: 14px 24px 22px; color: #5B6577; font-size: 12px; line-height: 1.6; }
    </style>
</head>
<body>
    <div class="page">
        <main class="receipt">
            <div class="top">
                <table>
                    <tr>
                        <td class="brand">{{ $brand }}</td>
                        <td class="kind">Receipt</td>
                    </tr>
                </table>
            </div>

            <section class="hero">
                <span class="status">&#10003; Completed</span>
                <p class="headline">{{ $headline }}</p>
                <p class="amount">{{ $rawAmount }} <span class="asset">{{ $asset }}</span></p>
                <p class="when">{{ $whenText }}</p>
            </section>

            <div class="tear" aria-hidden="true"></div>

            <section class="details">
                @if ($networkName)
                    <table class="row"><tr><td class="label">Network</td><td class="value">{{ $networkName }}</td></tr></table>
                @endif
                <table class="row"><tr><td class="label">Network fee</td><td class="value">{{ $feeText }}</td></tr></table>

                @foreach ($ids as $i => [$idLabel, $idValue])
                    @php $last = $i === count($ids) - 1; @endphp
                    @if ($forPdf)
                        <table class="row{{ $last ? ' last' : '' }}">
                            <tr><td class="label" colspan="2" style="padding-bottom: 4px;">{{ $idLabel }}</td></tr>
                            <tr><td colspan="2" style="padding: 0;"><span class="mono full-id">{{ $idValue }}</span></td></tr>
                        </table>
                    @else
                        <table class="row{{ $last ? ' last' : '' }}">
                            <tr>
                                <td class="label">{{ $idLabel }}</td>
                                <td class="value">
                                    <span class="mono" title="{{ $idValue }}">{{ $short($idValue) }}</span><button type="button" class="copy" data-copy="{{ $idValue }}" aria-label="Copy the full {{ strtolower($idLabel) }}">Copy</button>
                                </td>
                            </tr>
                        </table>
                    @endif
                @endforeach
            </section>

            @if (! $forPdf && ($explorer || $pdfUrl))
                <div class="actions">
                    @if ($explorer)
                        <a class="action primary" href="{{ $explorer[1] }}" target="_blank" rel="noopener noreferrer">View on {{ $explorer[0] }}</a>
                    @endif
                    @if ($pdfUrl)
                        <a class="action secondary" href="{{ $pdfUrl }}">Download PDF</a>
                    @endif
                </div>
            @endif

            <p class="note">
                This receipt shows a transaction recorded on the {{ $networkName ?? 'blockchain' }} network.
                @if ($txHash !== '')
                    Anyone can check it with the transaction number.
                @endif
                Issued by {{ $brand }}.
            </p>
        </main>
    </div>

    @unless ($forPdf)
        <script>
            document.querySelectorAll('.copy').forEach(function (button) {
                button.addEventListener('click', function () {
                    var text = button.getAttribute('data-copy') || '';
                    var done = function () {
                        button.textContent = 'Copied';
                        button.classList.add('done');
                        setTimeout(function () { button.textContent = 'Copy'; button.classList.remove('done'); }, 1600);
                    };
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(text).then(done).catch(function () {});
                    } else {
                        var field = document.createElement('textarea');
                        field.value = text;
                        document.body.appendChild(field);
                        field.select();
                        try { document.execCommand('copy'); done(); } catch (e) {}
                        document.body.removeChild(field);
                    }
                });
            });
        </script>
    @endunless
</body>
</html>
