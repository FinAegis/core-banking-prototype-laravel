{{--
    Cookie policy of the FinAegis demo website (finaegis.org: APP_ENV=demo or
    SHOW_PROMO_PAGES=true). The /legal/cookies route picks this view on the
    demo and resources/views/legal/cookies.blade.php on zelta.app.

    The list must match what the site really sets: the session cookie
    (config session.cookie), XSRF-TOKEN (Laravel's CSRF middleware), the
    "remember me" cookie (SessionGuard, 576000 minutes), cookie_consent and the
    Google Analytics cookies (partials/analytics-consent.blade.php), and the
    github_cta_dismissed local storage entry (components/floating-invest-cta).
--}}
@php
    $brand = config('brand.name');
    $gaId = (string) config('brand.ga_id');
    $sessionMinutes = (int) config('session.lifetime', 120);
    $sessionLasts = $sessionMinutes % 60 === 0
        ? ($sessionMinutes === 60 ? '1 hour' : ($sessionMinutes / 60) . ' hours')
        : $sessionMinutes . ' minutes';
@endphp
<x-guest-layout
    :title="'Cookie Policy - ' . $brand"
    :description="'This cookie policy lists the cookies that the ' . $brand . ' demo website sets.' . ($gaId !== '' ? ' Google Analytics runs only if you allow it.' : '')">
    <div class="bg-white">
        <!-- Header -->
        <div class="bg-gray-50 border-b">
            <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
                <h1 class="text-4xl font-bold text-gray-900">Cookie Policy</h1>
                <p class="mt-4 text-lg text-gray-600">Last updated: December 16, 2026</p>
            </div>
        </div>

        <!-- Content -->
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
            <div class="prose prose-lg max-w-none">
                <h2>1. What cookies are</h2>
                <p>A cookie is a small text file that a website stores in your browser. The website reads it again on your next page view.</p>
                <p>This page lists every cookie that the {{ $brand }} website sets. It also lists one entry that the website keeps in your browser&rsquo;s local storage.</p>

                <h2>2. Necessary cookies</h2>
                <p>The website does not work without these cookies, so they are always on. They are not used to track you.</p>
                <div class="not-prose overflow-x-auto my-6">
                    <table class="w-full text-sm text-left border border-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-3 py-2 font-semibold">Name</th>
                                <th class="px-3 py-2 font-semibold">What it does</th>
                                <th class="px-3 py-2 font-semibold">How long it stays</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr>
                                <td class="px-3 py-2 font-mono align-top">{{ config('session.cookie') }}</td>
                                <td class="px-3 py-2 align-top">It keeps your visit together from page to page. It also keeps you signed in.</td>
                                <td class="px-3 py-2 align-top">{{ $sessionLasts }} after your last page view</td>
                            </tr>
                            <tr>
                                <td class="px-3 py-2 font-mono align-top">XSRF-TOKEN</td>
                                <td class="px-3 py-2 align-top">It protects forms. It stops other websites from sending a form to us in your name.</td>
                                <td class="px-3 py-2 align-top">{{ $sessionLasts }} after your last page view</td>
                            </tr>
                            <tr>
                                <td class="px-3 py-2 font-mono align-top">remember_web_&hellip;</td>
                                <td class="px-3 py-2 align-top">It keeps you signed in after you close the browser. It is set only if you tick &ldquo;Remember me&rdquo; when you sign in.</td>
                                <td class="px-3 py-2 align-top">400 days, or until you sign out</td>
                            </tr>
                            @if($gaId !== '')
                            <tr>
                                <td class="px-3 py-2 font-mono align-top">cookie_consent</td>
                                <td class="px-3 py-2 align-top">It remembers whether you allowed analytics, so that the banner does not ask you again on every page.</td>
                                <td class="px-3 py-2 align-top">180 days</td>
                            </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
                <p>Our website traffic passes through Cloudflare, which protects the website against attacks. When Cloudflare suspects automated traffic, it can set its own security cookie, such as __cf_bm or cf_clearance. This cookie is also necessary, and it stays for at most one year.</p>

                @if($gaId !== '')
                <h2>3. Analytics cookies</h2>
                <p>We use Google Analytics to count visits and to see which pages people read. It helps us improve the website.</p>
                <p>Google Analytics loads only after you choose &ldquo;Allow analytics&rdquo; in the cookie banner. Until then, the website does not load any script from Google and no analytics cookie is set.</p>
                <div class="not-prose overflow-x-auto my-6">
                    <table class="w-full text-sm text-left border border-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-3 py-2 font-semibold">Name</th>
                                <th class="px-3 py-2 font-semibold">What it does</th>
                                <th class="px-3 py-2 font-semibold">How long it stays</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr>
                                <td class="px-3 py-2 font-mono align-top">_ga</td>
                                <td class="px-3 py-2 align-top">Google Analytics uses it to tell one visitor from another.</td>
                                <td class="px-3 py-2 align-top">2 years</td>
                            </tr>
                            <tr>
                                <td class="px-3 py-2 font-mono align-top">_ga_{{ str_starts_with($gaId, 'G-') ? substr($gaId, 2) : $gaId }}</td>
                                <td class="px-3 py-2 align-top">Google Analytics uses it to group your page views into visits.</td>
                                <td class="px-3 py-2 align-top">2 years</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p>Google processes this data for us. We do not use Google Analytics for advertising.</p>
                @endif

                <h2>{{ $gaId !== '' ? '4' : '3' }}. Local storage</h2>
                <p>On pages for signed-in users, a small button invites you to the source code on GitHub. If you close it, the website stores the entry github_cta_dismissed in your browser&rsquo;s local storage. It only keeps the button closed, and it stays until you clear your browser data.</p>

                <h2 id="cookie-settings">{{ $gaId !== '' ? '5' : '4' }}. How to change your choice</h2>
                @if($gaId !== '')
                <p>You can allow or refuse analytics at any time.</p>
                <p data-cookie-status class="font-medium">Your current choice is shown here when JavaScript is turned on.</p>
                <p><button type="button" data-cookie-settings class="not-prose rounded-lg border border-gray-900 px-4 py-2 font-semibold text-gray-900 hover:bg-gray-900 hover:text-white">Change your cookie choice</button></p>
                <p>If you refuse analytics after you allowed it, we delete the Google Analytics cookies from your browser.</p>
                @endif
                <p>You can also delete cookies or block them in your browser settings. If you block the necessary cookies, you cannot sign in.</p>

                <h2>{{ $gaId !== '' ? '6' : '5' }}. Contact</h2>
                <p>If you have a question about cookies, please write to us at {{ config('brand.privacy_email') }}. Our <a href="{{ route('legal.privacy') }}">Privacy Policy</a> explains how we handle personal data.</p>
            </div>
        </div>
    </div>

    @if($gaId !== '')
    <script>
        (function () {
            function showStatus() {
                var status = document.querySelector('[data-cookie-status]');
                if (!status || !window.cookieConsent) {
                    return;
                }
                status.textContent = window.cookieConsent.analyticsAllowed()
                    ? 'You have allowed analytics.'
                    : 'Analytics is off.';
            }
            document.addEventListener('DOMContentLoaded', showStatus);
            document.addEventListener('cookie-consent:changed', showStatus);
        })();
    </script>
    @endif
</x-guest-layout>
