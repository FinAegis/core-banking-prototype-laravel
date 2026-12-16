<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Cards;

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Providers\CardProviderException;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardLifecycle;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The card-details page the app opens in a WebView (GET issued/{card}/sensitive).
 * Interlace Widget.js shows the card number, expiry and security code in its
 * own frames, with a token Lepo issues when the page opens; our servers never
 * see those values. The signed link is valid for 5 minutes and opens once.
 */
final class HostedCardDetailsController extends Controller
{
    public function __construct(private readonly LepoCardLifecycle $cards)
    {
    }

    public function show(Request $request, string $card): Response
    {
        if (! $request->hasValidRelativeSignature()) {
            return $this->page('expired', 403);
        }

        $owned = Card::query()->whereKey($card)->where('issuer', 'lepo')->first();
        abort_if($owned === null || ! $owned->isOpenAtProvider(), 404);

        // One open per link: a reload or a forwarded link shows nothing.
        $nonce = (string) $request->query('n', '');
        if ($nonce === '' || ! Cache::add("cards:details:nonce:{$nonce}", $owned->id, now()->addMinutes(6))) {
            return $this->page('used', 403);
        }

        try {
            $widget = $this->cards->widgetToken($owned);
        } catch (CardProviderException $e) {
            // Lepo allows one card-details request per card every 15 seconds.
            return $e->reason() === 'provider_busy' ? $this->page('busy', 429) : $this->page('unavailable', 502);
        }

        // Lepo's own card page, framed: it tells this page how it went by
        // postMessage to the parentOrigin we name (this page sends no referrer).
        // Outside local runs the page is only served over https, whatever
        // the proxy in front tells PHP, and the origin must match exactly.
        $pageUrl = $widget['page_url'];
        if ($pageUrl !== null) {
            $ownOrigin = app()->environment('local', 'testing') ? $request->getSchemeAndHttpHost() : 'https://' . $request->getHttpHost();
            $pageUrl .= (str_contains($pageUrl, '?') ? '&' : '?') . http_build_query(['parentOrigin' => $ownOrigin]);
        }

        return $this->page('ready', 200, [
            'token'      => $widget['token'],
            'scriptUrl'  => (string) config('cardissuance.issuers.lepo.widget_script_url'),
            'pageUrl'    => $pageUrl,
            'pageOrigin' => $pageUrl === null ? null : self::origin($pageUrl),
            'nonce'      => $nonce,
            'reportUrl'  => route('cards.details.client-error', ['card' => $owned->id], absolute: false),
        ]);
    }

    /**
     * The page reports a failure of the card partner's frame here, so the
     * cause reaches the server log without an app update. Bound to the
     * opened link: the nonce must be the one that opened this card's page in
     * the last six minutes, and each link reports once. Only the card, the
     * user, the reason and a short error name are logged, never card data or
     * a token.
     */
    public function clientError(Request $request, string $card): Response
    {
        $nonce = (string) $request->input('n', '');
        $opened = $nonce !== '' && preg_match('/^[0-9a-f]{32}$/', $nonce) === 1 ? Cache::get("cards:details:nonce:{$nonce}") : null;
        if ($opened !== $card) {
            return response()->noContent(404);
        }

        if (Cache::add("cards:details:reported:{$nonce}", true, now()->addMinutes(6))) {
            $owned = Card::query()->whereKey($card)->first(['id', 'user_id']);
            Log::warning('Card details: the card partner frame failed', [
                'card_id' => $card,
                'user_id' => $owned?->user_id,
                'reason'  => self::clean((string) $request->input('reason', ''), 32),
                'detail'  => self::clean((string) $request->input('detail', ''), 120),
            ]);
        }

        return response()->noContent();
    }

    /**
     * Printable text only, shortened; a long unbroken run (a token or a
     * card number) is replaced, so the log never holds one.
     */
    private static function clean(string $text, int $max): string
    {
        $text = (string) preg_replace('/[^\x20-\x7E]/', ' ', $text);
        $text = (string) preg_replace('/[A-Za-z0-9_\-\.=+\/]{25,}/', '[removed]', $text);
        $text = (string) preg_replace('/\d[\d ]{11,}\d/', '[removed]', $text);

        return mb_substr(trim($text), 0, $max);
    }

    private static function origin(string $url): string
    {
        return 'https://' . strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /**
     * @param  array<string, string|null>  $data
     */
    private function page(string $state, int $status = 200, array $data = []): Response
    {
        return response()
            ->view('cards.card-details', ['state' => $state, 'brand' => (string) config('brand.name', 'Zelta'), ...$data], $status)
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
