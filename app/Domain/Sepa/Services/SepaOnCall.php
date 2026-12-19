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
    /**
     * Returns whether the page went out: by email when the address is set,
     * otherwise to the log. The caller tries again when it did not.
     */
    public function page(string $text, string $path): bool
    {
        $link = rtrim((string) config('app.url'), '/') . '/' . ltrim($path, '/');

        $logged = true;
        try {
            Log::critical('The SEPA on-call person was paged. ' . $text, ['link' => $link]);
        } catch (Throwable) {
            $logged = false;
        }

        $address = trim((string) config('sepa.on_call.email', ''));
        if ($address === '') {
            return $logged;
        }

        try {
            Notification::route('mail', $address)->notify(new SepaOnCallPage($text, $link));
        } catch (Throwable $e) {
            try {
                Log::error('The SEPA on-call email could not be sent. It is tried again at the next scan.', ['error' => $e->getMessage()]);
            } catch (Throwable) {
            }

            return false;
        }

        return true;
    }
}
