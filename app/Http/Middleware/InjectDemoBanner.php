<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a dismissible demo notice at the top of every HTML page. It stays on
 * screen and pushes the fixed public site menu down by its own height.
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

            // The bar sticks to the top of the screen. The public site menu
            // (#main-nav) is fixed at the top, so it is moved below the bar by
            // the bar's measured height (the bar wraps to two lines on a phone).
            // Closing the bar moves the menu back to the top.
            $demoBanner = <<<'HTML'
            <style>#main-nav { top: var(--demo-banner-h, 0px); }</style>
            <div id="demo-banner" style="background-color: #fbbf24; color: #451a03; text-align: center; padding: 12px 44px; font-size: 14px; line-height: 20px; font-family: system-ui, -apple-system, sans-serif; position: sticky; top: 0; z-index: 9999;">
                <strong>This is a demo.</strong> Its data may be reset from time to time.
                <button type="button" aria-label="Close" onclick="document.getElementById('demo-banner').style.display='none'; document.documentElement.style.setProperty('--demo-banner-h', '0px');" style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); background: transparent; border: none; cursor: pointer; font-size: 18px; color: inherit;">&times;</button>
            </div>
            <script>
                (function () {
                    var bar = document.getElementById('demo-banner');
                    function fit() {
                        if (bar.style.display !== 'none') {
                            document.documentElement.style.setProperty('--demo-banner-h', bar.offsetHeight + 'px');
                        }
                    }
                    fit();
                    window.addEventListener('resize', fit);
                    window.addEventListener('load', fit);
                    if (window.ResizeObserver) {
                        new ResizeObserver(fit).observe(bar);
                    }
                })();
            </script>
            HTML;

            // Inject right after the opening body tag.
            $response->setContent((string) preg_replace('/(<body[^>]*>)/i', '$1' . $demoBanner, $content, 1));
        }

        return $response;
    }
}
