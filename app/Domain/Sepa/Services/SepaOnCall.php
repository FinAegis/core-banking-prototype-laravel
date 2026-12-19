<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Notifications\SepaOnCallPage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Pages the on-call person (legal review of 2026-12-18, point S7): a new
 * customer hit must be reviewed at once, not on the next business day. The
 * page goes to the critical log, which reaches Slack when Slack is set, and
 * to SEPA_ON_CALL_EMAIL, which the institution's paging tool turns into an
 * alert. The text names no customer and no list entry.
 */
final class SepaOnCall
{
    public function page(string $text, string $path): void
    {
        $link = rtrim((string) config('app.url'), '/') . '/' . ltrim($path, '/');
        Log::critical('SEPA on-call: ' . $text, ['link' => $link]);

        $address = trim((string) config('sepa.on_call.email', ''));
        if ($address === '') {
            return;
        }

        try {
            Notification::route('mail', $address)->notify(new SepaOnCallPage($text, $link));
        } catch (Throwable $e) {
            Log::error('The SEPA on-call email could not be sent.', ['error' => $e->getMessage()]);
        }
    }
}
