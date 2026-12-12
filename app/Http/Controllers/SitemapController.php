<?php

namespace App\Http\Controllers;

use App\Domain\Pricing\Services\PricePage;
use App\Models\BlogPost;
use Carbon\Carbon;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

#[OA\Tag(
    name: 'Sitemap',
    description: 'XML sitemap and robots.txt generation'
)]
class SitemapController extends Controller
{
    /** Used when a page has no single view file to date it by. */
    private const FALLBACK_LASTMOD = '2026-11-30';

        #[OA\Get(
            path: '/sitemap.xml',
            operationId: 'sitemapIndex',
            tags: ['Sitemap'],
            summary: 'Get XML sitemap',
            description: 'Returns the XML sitemap for search engines'
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function index(): Response
    {
        $sitemap = $this->generateSitemap();

        return response(
            $sitemap,
            200,
            [
                'Content-Type' => 'application/xml',
            ]
        );
    }

    /**
     * Generate the sitemap XML.
     */
    private function generateSitemap(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        $routes = $this->withLastModified($this->getPublicRoutes(), (string) config('app.url'));

        foreach ($routes as $route) {
            $xml .= $this->generateUrlEntry($route);
        }

        $xml .= '</urlset>';

        return $xml;
    }

    /**
     * Generate a single URL entry.
     */
    private function generateUrlEntry(array $route): string
    {
        $url = '<url>';
        $url .= '<loc>' . htmlspecialchars($route['url']) . '</loc>';
        $url .= '<lastmod>' . $route['lastmod'] . '</lastmod>';
        $url .= '<changefreq>' . $route['changefreq'] . '</changefreq>';
        $url .= '<priority>' . $route['priority'] . '</priority>';
        $url .= '</url>';

        return $url;
    }

    /**
     * Get all public routes for the sitemap.
     *
     * @return array<int, array{url: string, changefreq: string, priority: string}>
     */
    private function getPublicRoutes(): array
    {
        $baseUrl = (string) config('app.url');
        $showPromo = (bool) config('brand.show_promo_pages', true);

        $routes = [
            // Homepage - always included
            [
                'url'        => $baseUrl,
                'changefreq' => 'daily',
                'priority'   => '1.0',
            ],
        ];

        // Legal pages — always included regardless of promo mode
        $legalRoutes = [
            [
                'url'        => $baseUrl . '/legal/terms',
                'changefreq' => 'monthly',
                'priority'   => '0.5',
            ],
            [
                'url'        => $baseUrl . '/legal/privacy',
                'changefreq' => 'monthly',
                'priority'   => '0.5',
            ],
            [
                'url'        => $baseUrl . '/legal/cookies',
                'changefreq' => 'monthly',
                'priority'   => '0.5',
            ],
        ];

        // The account deletion page is about the Zelta app, so it belongs in
        // the zelta.app sitemap only, not in the open-source demo's.
        if (! $showPromo) {
            $legalRoutes[] = [
                'url'        => $baseUrl . '/legal/delete-account',
                'changefreq' => 'monthly',
                'priority'   => '0.5',
            ];
        }

        // The Zelta price page exists only from the notice day.
        if (app(PricePage::class)->isPublished()) {
            $legalRoutes[] = [
                'url'        => $baseUrl . '/prices',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ];
        }

        // Promo/marketing pages — only when SHOW_PROMO_PAGES=true (e.g. finaegis.org)
        if (! $showPromo) {
            return array_merge($routes, $legalRoutes);
        }

        $promoRoutes = [
            // Main pages - high priority
            [
                'url'        => $baseUrl . '/about',
                'changefreq' => 'weekly',
                'priority'   => '0.9',
            ],
            [
                'url'        => $baseUrl . '/platform',
                'changefreq' => 'weekly',
                'priority'   => '0.9',
            ],
            [
                'url'        => $baseUrl . '/gcu',
                'changefreq' => 'weekly',
                'priority'   => '0.9',
            ],
            [
                'url'        => $baseUrl . '/pricing',
                'changefreq' => 'weekly',
                'priority'   => '0.9',
            ],

            // Feature pages
            [
                'url'        => $baseUrl . '/features',
                'changefreq' => 'weekly',
                'priority'   => '0.8',
            ],
            [
                'url'        => $baseUrl . '/changelog',
                'changefreq' => 'weekly',
                'priority'   => '0.8',
            ],
            [
                'url'        => $baseUrl . '/features/multi-asset',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/settlements',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/governance',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/bank-integration',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/api',
                'changefreq' => 'weekly',
                'priority'   => '0.8',
            ],
            [
                'url'        => $baseUrl . '/features/crosschain-defi',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/privacy-identity',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/mobile-payments',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/regtech-compliance',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/baas-platform',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/ai-framework',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/ai-framework',
                'changefreq' => 'weekly',
                'priority'   => '0.8',
            ],
            [
                'url'        => $baseUrl . '/ai-framework/demo',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/ai-framework/docs',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/multi-tenancy',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/features/x402-protocol',
                'changefreq' => 'weekly',
                'priority'   => '0.8',
            ],
            [
                'url'        => $baseUrl . '/features/visa-cli',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/virtuals-protocol',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/plugin-marketplace',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/marketplace',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/machine-payments',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/agent-protocol',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/zelta-cli',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/iso20022',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/open-banking',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/payment-rails',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/interledger',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/ledger',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/microfinance',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/developer-experience',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/features/mcp',
                'changefreq' => 'monthly',
                'priority'   => '0.8',
            ],
            [
                'url'        => $baseUrl . '/security',
                'changefreq' => 'monthly',
                'priority'   => '0.8',
            ],
            [
                'url'        => $baseUrl . '/compliance',
                'changefreq' => 'monthly',
                'priority'   => '0.8',
            ],

            // Sub-products
            [
                'url'        => $baseUrl . '/sub-products',
                'changefreq' => 'weekly',
                'priority'   => '0.8',
            ],
            [
                'url'        => $baseUrl . '/subproducts/exchange',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/subproducts/lending',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/subproducts/stablecoins',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/subproducts/treasury',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],

            // Developer resources
            [
                'url'        => $baseUrl . '/developers',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/developers/sdks',
                'changefreq' => 'monthly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/developers/api-docs',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/developers/graphql',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/developers/webhooks',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/developers/event-streaming',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/developers/mcp-tools',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/developers/postman',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/developers/sandbox',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/developers/examples',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/developers/plugins',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],

            // Support pages
            [
                'url'        => $baseUrl . '/support',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/support/contact',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/support/faq',
                'changefreq' => 'weekly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/support/guides',
                'changefreq' => 'weekly',
                'priority'   => '0.6',
            ],

            // Other pages
            [
                'url'        => $baseUrl . '/cgo',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ],
            [
                'url'        => $baseUrl . '/partners',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
            [
                'url'        => $baseUrl . '/demo/ai-agent',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],

            // Status page
            [
                'url'        => $baseUrl . '/status',
                'changefreq' => 'hourly',
                'priority'   => '0.6',
            ],

            // Financial institutions
            [
                'url'        => $baseUrl . '/financial-institutions/apply',
                'changefreq' => 'monthly',
                'priority'   => '0.6',
            ],
        ];

        // The blog is listed only once it has a published post.
        if ($this->blogHasPosts()) {
            $promoRoutes[] = [
                'url'        => $baseUrl . '/blog',
                'changefreq' => 'weekly',
                'priority'   => '0.7',
            ];
        }

        // Auth pages excluded from sitemap — they provide no SEO value
        // and are blocked by robots.txt anyway

        return array_merge($routes, $promoRoutes, $legalRoutes);
    }

    /**
     * Set each entry's lastmod from the view file that renders the page, so
     * the date only moves when the page changes (not on every request).
     *
     * @param  array<int, array{url: string, changefreq: string, priority: string}>  $routes
     * @return array<int, array{url: string, lastmod: string, changefreq: string, priority: string}>
     */
    private function withLastModified(array $routes, string $baseUrl): array
    {
        return array_map(function (array $route) use ($baseUrl): array {
            $path = trim(substr($route['url'], strlen($baseUrl)), '/');

            return [
                'url'        => $route['url'],
                'lastmod'    => $this->lastModifiedFor($path),
                'changefreq' => $route['changefreq'],
                'priority'   => $route['priority'],
            ];
        }, $routes);
    }

    private function lastModifiedFor(string $path): string
    {
        if ($path === '') {
            $path = app()->environment('production') ? 'app' : 'welcome';
        }

        $candidates = [
            resource_path('views/' . $path . '.blade.php'),
            resource_path('views/' . $path . '/index.blade.php'),
        ];

        foreach ($candidates as $file) {
            if (is_file($file)) {
                $mtime = filemtime($file);
                if ($mtime !== false) {
                    return Carbon::createFromTimestamp($mtime)->toW3cString();
                }
            }
        }

        return Carbon::parse(self::FALLBACK_LASTMOD)->toW3cString();
    }

    private function blogHasPosts(): bool
    {
        // The sitemap must still render when the database is unreachable.
        return (bool) rescue(fn (): bool => BlogPost::query()->published()->exists(), false, false);
    }

        #[OA\Get(
            path: '/robots.txt',
            operationId: 'sitemapRobots',
            tags: ['Sitemap'],
            summary: 'Get robots.txt',
            description: 'Returns the robots.txt file'
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function robots(): Response
    {
        $content = "User-agent: *\n";
        $content .= "Allow: /\n";
        $content .= "Disallow: /admin/\n";
        $content .= "Disallow: /api/\n";
        $content .= "Disallow: /dashboard/\n";
        $content .= "Disallow: /user/\n";
        $content .= "Disallow: /wallet/\n";
        $content .= "Disallow: /exchange/\n";
        $content .= "Disallow: /lending/\n";
        $content .= "Disallow: /liquidity/\n";
        $content .= "Disallow: /compliance/\n";
        $content .= "Disallow: /audit/\n";
        $content .= "Disallow: /risk/\n";
        $content .= "Disallow: /monitoring/\n";
        $content .= "Disallow: /api-keys/\n";
        $content .= "Disallow: /profile/\n";
        $content .= "Disallow: /teams/\n";
        $content .= "Disallow: /subscriber/unsubscribe/\n";
        $content .= "Disallow: /login\n";
        $content .= "Disallow: /register\n";
        $content .= "Disallow: /forgot-password\n";
        $content .= "Disallow: /reset-password\n";
        $content .= "Disallow: /email/verify\n";

        // In production, also disallow API documentation paths
        if (app()->environment('production')) {
            $content .= "Disallow: /api/documentation/\n";
            $content .= "Disallow: /docs/\n";
        }

        $content .= "\n";
        $content .= 'Sitemap: ' . config('app.url') . "/sitemap.xml\n";

        return response(
            $content,
            200,
            [
                'Content-Type' => 'text/plain',
            ]
        );
    }
}
