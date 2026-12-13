<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a small "Demo site" badge to the bottom-left corner of every HTML
 * page. Pressing it opens the notice that the data may be reset.
 *
 * DemoServiceProvider adds it to the web group only when APP_ENV=demo; the
 * environment check below is a second guard. DEMO_SHOW_BANNER=false
 * (`demo.ui.show_banner`) turns it off.
 */
class InjectDemoBanner
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if (
            app()->environment('demo')
            && config('demo.ui.show_banner', true)
            // Symfony sends `text/html; charset=utf-8` (lowercase charset),
            // so match the media type, not one exact header string.
            && str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'text/html')
        ) {
            $content = (string) $response->getContent();

            // One small badge in the bottom-left corner. It takes no room
            // from the page or the menu; pressing it opens the full notice.
            $demoBanner = <<<'HTML'
            <div id="demo-banner" style="position: fixed; left: 16px; bottom: 16px; z-index: 9999; font-family: system-ui, -apple-system, sans-serif;">
                <p id="demo-banner-note" hidden style="margin: 0 0 8px; max-width: 260px; padding: 12px 14px; background: #ffffff; color: #1e293b; border: 1px solid #fcd34d; border-radius: 10px; box-shadow: 0 8px 24px rgba(15, 23, 42, 0.18); font-size: 14px; line-height: 20px;"><strong>This is a demo.</strong> Its data may be reset from time to time. No real money moves.</p>
                <button type="button" aria-expanded="false" aria-controls="demo-banner-note" onclick="var n = document.getElementById('demo-banner-note'); n.hidden = !n.hidden; this.setAttribute('aria-expanded', n.hidden ? 'false' : 'true');" style="display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; background: #fbbf24; color: #451a03; border: 0; border-radius: 999px; box-shadow: 0 4px 12px rgba(15, 23, 42, 0.2); font: 600 13px/18px system-ui, -apple-system, sans-serif; cursor: pointer;">
                    <span aria-hidden="true" style="width: 8px; height: 8px; border-radius: 999px; background: #451a03;"></span>Demo site
                </button>
            </div>
            HTML;

            // Inject right after the opening body tag.
            $response->setContent((string) preg_replace('/(<body[^>]*>)/i', '$1' . $demoBanner, $content, 1));
        }

        return $response;
    }
}
