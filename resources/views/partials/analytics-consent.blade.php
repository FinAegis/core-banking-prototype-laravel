{{--
    Cookie consent and Google Analytics, shared by every layout that may load
    analytics (app, layouts.app, layouts.guest, layouts.public). Include it once
    in the <head>.

    Nothing from Google loads until the visitor allows analytics. The Google
    Consent Mode v2 defaults below are all "denied". Only after "Allow
    analytics" does the script add gtag.js and update analytics_storage to
    "granted". Advertising storage stays denied in every case. A refusal after
    an "allow" on the same page also sets window['ga-disable-<id>'], so the
    already loaded gtag.js sends nothing more.

    The choice is kept in the first-party cookie "cookie_consent" (granted or
    denied) for 180 days. Any element with data-cookie-settings opens the
    banner again (every layout that includes this partial has a "Cookie
    settings" link in its footer), and window.cookieConsent lets a page read
    or set the choice (the cookie policy pages use it).

    Without a configured brand.ga_id (GOOGLE_ANALYTICS_ID) this partial
    renders nothing, because no analytics cookie is ever set. It also renders
    nothing on the OAuth pages (oauth/*): their own Content Security Policy
    (SecurityHeaders) blocks Google, and a sign-in approval screen does not
    need analytics.
--}}
@if(config('brand.ga_id') && ! request()->is('oauth/*'))
<script>
    window.dataLayer = window.dataLayer || [];
    function gtag(){dataLayer.push(arguments);}
    gtag('consent', 'default', {
        ad_storage: 'denied',
        ad_user_data: 'denied',
        ad_personalization: 'denied',
        analytics_storage: 'denied'
    });
    (function () {
        var gaId = @json(config('brand.ga_id'));
        var cookieName = 'cookie_consent';
        var maxAge = 60 * 60 * 24 * 180;
        var loaded = false;
        var returnFocusTo = null;

        function read() {
            var match = document.cookie.match(/(?:^|;\s*)cookie_consent=(granted|denied)(?:;|$)/);
            return match ? match[1] : null;
        }

        function write(value) {
            document.cookie = cookieName + '=' + value + '; Max-Age=' + maxAge + '; Path=/; SameSite=Lax'
                + (location.protocol === 'https:' ? '; Secure' : '');
        }

        function loadAnalytics() {
            window['ga-disable-' + gaId] = false;
            gtag('consent', 'update', { analytics_storage: 'granted' });
            if (loaded) {
                return;
            }
            loaded = true;
            var script = document.createElement('script');
            script.async = true;
            script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(gaId);
            document.head.appendChild(script);
            gtag('js', new Date());
            gtag('config', gaId);
        }

        // Google Analytics sets _ga and _ga_<id> on the site's top domain.
        function removeAnalyticsCookies() {
            var parts = location.hostname.split('.');
            document.cookie.split(';').forEach(function (pair) {
                var name = pair.split('=')[0].trim();
                if (name !== '_ga' && name.indexOf('_ga_') !== 0 && name !== '_gid' && name.indexOf('_gat') !== 0) {
                    return;
                }
                document.cookie = name + '=; Max-Age=0; Path=/';
                for (var i = 0; i < parts.length - 1; i++) {
                    document.cookie = name + '=; Max-Age=0; Path=/; Domain=.' + parts.slice(i).join('.');
                }
            });
        }

        function hideBanner() {
            var banner = document.getElementById('cookie-consent');
            if (!banner) {
                return;
            }
            var hadFocus = banner.contains(document.activeElement);
            banner.remove();
            // Give focus back to the link or button that opened the banner.
            if (hadFocus && returnFocusTo && document.contains(returnFocusTo)) {
                returnFocusTo.focus();
            }
            returnFocusTo = null;
        }

        function showBanner(trigger) {
            if (document.getElementById('cookie-consent')) {
                return;
            }
            var template = document.getElementById('cookie-consent-template');
            if (!template || !document.body) {
                return;
            }
            // First in the page, so keyboard and screen reader users reach it first.
            document.body.insertBefore(template.content.cloneNode(true), document.body.firstChild);
            var banner = document.getElementById('cookie-consent');
            banner.querySelector('[data-cookie-choice="granted"]').addEventListener('click', function () { choose(true); });
            banner.querySelector('[data-cookie-choice="denied"]').addEventListener('click', function () { choose(false); });
            // Opened on purpose: move focus into the banner. Shown on page load: leave focus alone.
            if (trigger) {
                returnFocusTo = trigger;
                banner.focus({ preventScroll: true });
            }
        }

        function choose(allowAnalytics) {
            write(allowAnalytics ? 'granted' : 'denied');
            if (allowAnalytics) {
                loadAnalytics();
            } else {
                gtag('consent', 'update', { analytics_storage: 'denied' });
                window['ga-disable-' + gaId] = true;
                removeAnalyticsCookies();
            }
            hideBanner();
            document.dispatchEvent(new CustomEvent('cookie-consent:changed', { detail: { analytics: allowAnalytics } }));
        }

        window.cookieConsent = {
            analyticsAllowed: function () { return read() === 'granted'; },
            choose: choose,
            open: function () { showBanner(document.activeElement); }
        };

        if (read() === 'granted') {
            loadAnalytics();
        }

        document.addEventListener('DOMContentLoaded', function () {
            if (read() === null) {
                showBanner(null);
            }
        });

        document.addEventListener('click', function (event) {
            var trigger = event.target.closest ? event.target.closest('[data-cookie-settings]') : null;
            if (trigger) {
                event.preventDefault();
                showBanner(trigger);
            }
        });
    })();
</script>
{{-- One style element for the banner, so reopening it never adds another. --}}
<style>
    #cookie-consent { position: fixed; z-index: 2147483000; left: 1rem; right: 1rem; bottom: 1rem; max-width: 34rem; margin-left: auto; padding: 1.25rem; border-radius: 0.75rem; background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; box-shadow: 0 10px 30px rgba(15, 23, 42, 0.18); font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; font-size: 0.875rem; line-height: 1.5; }
    #cookie-consent:focus { outline: 2px solid #1d4ed8; outline-offset: 2px; }
    #cookie-consent h2 { margin: 0 0 0.5rem; font-size: 1rem; font-weight: 600; color: #0f172a; }
    #cookie-consent p { margin: 0 0 0.5rem; color: #334155; }
    #cookie-consent a { color: #1d4ed8; text-decoration: underline; }
    #cookie-consent .cookie-consent-actions { display: flex; flex-wrap: wrap; gap: 0.5rem; margin-top: 0.75rem; }
    #cookie-consent button { flex: 1 1 10rem; padding: 0.625rem 1rem; border-radius: 0.5rem; border: 1px solid #0f172a; background: #ffffff; color: #0f172a; font: inherit; font-weight: 600; cursor: pointer; }
    #cookie-consent button:hover, #cookie-consent button:focus-visible { background: #0f172a; color: #ffffff; outline: none; }
</style>
<template id="cookie-consent-template">
    <section id="cookie-consent" tabindex="-1" aria-labelledby="cookie-consent-title">
        <h2 id="cookie-consent-title">Cookies on this website</h2>
        <p>We would like to use Google Analytics to count visits and see which pages people read. It sets its cookies only if you allow it.</p>
        <p>The cookies that keep you signed in and protect forms are always on, because the website does not work without them.</p>
        <p>You can change your choice at any time. Use the &ldquo;Cookie settings&rdquo; link at the bottom of the page. You can read more in our <a href="{{ route('legal.cookies') }}">cookie policy</a>.</p>
        <div class="cookie-consent-actions">
            <button type="button" data-cookie-choice="denied">Only necessary cookies</button>
            <button type="button" data-cookie-choice="granted">Allow analytics</button>
        </div>
    </section>
</template>
@endif
