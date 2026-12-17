{{--
    Cookie policy of zelta.app. The demo site uses legal/demo/cookies instead.
    The list must match what the site really sets: the session cookie
    (config session.cookie), XSRF-TOKEN (Laravel's CSRF middleware), the
    "remember me" cookie (the web sign-in always asks for it), and, when
    brand.ga_id is set, cookie_consent and the Google Analytics cookies
    (partials/analytics-consent.blade.php).
--}}
@php
    $gaId = (string) config('brand.ga_id');
    $sessionMinutes = (int) config('session.lifetime', 120);
    $sessionLasts = $sessionMinutes % 60 === 0
        ? ($sessionMinutes === 60 ? '1 hour' : ($sessionMinutes / 60) . ' hours')
        : $sessionMinutes . ' minutes';
@endphp
<x-guest-layout
    :title="'Cookie Policy - ' . config('brand.name')"
    :description="'This cookie policy explains which cookies the ' . config('brand.name') . ' website uses. It also explains how you can control them.'">
    <div class="bg-white">
        <!-- Header -->
        <div class="bg-gray-50 border-b">
            <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
                <h1 class="text-4xl font-bold text-gray-900">Cookie Policy</h1>
                <p class="mt-4 text-lg text-gray-600">Last updated: December 17, 2026</p>
            </div>
        </div>

        <!-- Content -->
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
            <div class="prose prose-lg max-w-none">

                <h2>1. What Are Cookies</h2>
                <p>Cookies are small text files that are stored on your device when you visit our website. They help us provide you with a better experience by remembering your preferences and enabling essential functionality.</p>

                <h2>2. How We Use Cookies</h2>
                <p>The table in section 3 lists every cookie that {{ config('brand.name') }} sets. Section 4 lists the cookies that other services can set.</p>

                <h3>2.1 Essential Cookies</h3>
                <p>These cookies are necessary for the website to function properly:</p>
                <ul>
                    <li><strong>Authentication:</strong> Keep you logged in during your session</li>
                    <li><strong>Security:</strong> Protect against cross-site request forgery (CSRF)</li>
                    <li><strong>Session Management:</strong> Maintain your session state across pages</li>
                </ul>

                @if($gaId !== '')
                <h3>2.2 Analytics Cookies</h3>
                <p>We use Google Analytics to count visits and to see which pages people read. It helps us improve the website.</p>
                <p>Google Analytics loads only after you choose &ldquo;Allow analytics&rdquo; in the cookie banner. Until then, the website does not load any script from Google and no analytics cookie is set.</p>
                @endif

                <h2>3. Types of Cookies We Use</h2>

                <div class="bg-gray-50 rounded-lg p-6 my-6">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200">
                                <th class="text-left py-2 font-semibold">Cookie Name</th>
                                <th class="text-left py-2 font-semibold">Purpose</th>
                                <th class="text-left py-2 font-semibold">Duration</th>
                                <th class="text-left py-2 font-semibold">Type</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr>
                                <td class="py-2 font-mono">{{ config('session.cookie', 'laravel_session') }}</td>
                                <td class="py-2">User authentication and session management</td>
                                <td class="py-2">{{ $sessionLasts }} after your last page view</td>
                                <td class="py-2">Essential</td>
                            </tr>
                            <tr>
                                <td class="py-2 font-mono">XSRF-TOKEN</td>
                                <td class="py-2">Cross-site request forgery protection</td>
                                <td class="py-2">{{ $sessionLasts }} after your last page view</td>
                                <td class="py-2">Essential</td>
                            </tr>
                            <tr>
                                <td class="py-2 font-mono">remember_web_&hellip;</td>
                                <td class="py-2">Keeps you signed in after you close the browser</td>
                                <td class="py-2">400 days, or until you sign out</td>
                                <td class="py-2">Essential</td>
                            </tr>
                            @if($gaId !== '')
                            <tr>
                                <td class="py-2 font-mono">cookie_consent</td>
                                <td class="py-2">Remembers whether you allowed analytics, so that the banner does not ask you again on every page</td>
                                <td class="py-2">180 days</td>
                                <td class="py-2">Essential</td>
                            </tr>
                            <tr>
                                <td class="py-2 font-mono">_ga</td>
                                <td class="py-2">Google Analytics uses it to tell one visitor from another</td>
                                <td class="py-2">2 years</td>
                                <td class="py-2">Analytics</td>
                            </tr>
                            <tr>
                                <td class="py-2 font-mono">_ga_{{ str_starts_with($gaId, 'G-') ? substr($gaId, 2) : $gaId }}</td>
                                <td class="py-2">Google Analytics uses it to group your page views into visits</td>
                                <td class="py-2">2 years</td>
                                <td class="py-2">Analytics</td>
                            </tr>
                            @endif
                        </tbody>
                    </table>
                </div>

                <h2>4. Third-Party Cookies</h2>
                <p>We may use third-party services that set their own cookies:</p>

                <h3>4.1 Security Services</h3>
                <ul>
                    <li><strong>Cloudflare:</strong> DDoS protection and content delivery. When Cloudflare suspects automated traffic, it can set its own security cookie, such as __cf_bm or cf_clearance.</li>
                </ul>

                @if($gaId !== '')
                <h3>4.2 Analytics Services</h3>
                <ul>
                    <li><strong>Google Analytics (Google LLC):</strong> Usage analytics, only after you allow it</li>
                </ul>
                @endif

                <h2>5. Managing Your Cookie Preferences</h2>
                
                <h3>5.1 Browser Settings</h3>
                <p>You can control cookies through your browser settings:</p>
                <ul>
                    <li><strong>Chrome:</strong> Settings > Privacy and Security > Cookies</li>
                    <li><strong>Firefox:</strong> Settings > Privacy & Security > Cookies and Site Data</li>
                    <li><strong>Safari:</strong> Preferences > Privacy > Cookies and website data</li>
                    <li><strong>Edge:</strong> Settings > Site permissions > Cookies and site data</li>
                </ul>

                <h3 id="cookie-settings">5.2 Our Cookie Preferences</h3>
                <p>You can manage your cookie preferences directly on our platform:</p>
                <div class="bg-blue-50 border border-blue-200 rounded-lg p-6 mt-6">
                    <h4 class="font-semibold text-blue-900 mb-3">Cookie Preference Center</h4>
                    <div class="space-y-3">
                        <label class="flex items-center">
                            <input type="checkbox" checked disabled class="mr-3">
                            <span class="text-blue-800">Essential Cookies (Required)</span>
                        </label>
                        @if($gaId !== '')
                        <label class="flex items-center">
                            <input type="checkbox" class="mr-3">
                            <span class="text-blue-800">Analytics Cookies</span>
                        </label>
                        @endif
                    </div>
                    <button class="mt-4 bg-blue-600 text-white px-4 py-2 rounded hover:bg-blue-700 transition duration-200">
                        Save Preferences
                    </button>
                </div>

                <h2>6. Impact of Disabling Cookies</h2>
                <p>If you disable certain cookies, some features may not work properly:</p>
                <ul>
                    <li><strong>Essential Cookies:</strong> You won't be able to log in or use secure features</li>
                    @if($gaId !== '')
                    <li><strong>Analytics Cookies:</strong> We can't improve our service based on usage data</li>
                    @endif
                </ul>

                <h2>7. Data Protection</h2>
                <p>We protect cookie data through:</p>
                <ul>
                    <li><strong>Encryption:</strong> All cookies are encrypted in transit and at rest</li>
                    <li><strong>Secure Flags:</strong> Cookies are marked as secure and HTTP-only where appropriate</li>
                    <li><strong>Domain Restrictions:</strong> Cookies are restricted to our domain only</li>
                    <li><strong>Expiration:</strong> All cookies have appropriate expiration dates</li>
                </ul>

                <h2>8. Updates to This Policy</h2>
                <p>We may update this Cookie Policy to reflect changes in our practices or applicable laws. We will notify you of any material changes by:</p>
                <ul>
                    <li>Posting the updated policy on our website</li>
                    <li>Sending you an email notification</li>
                    <li>Displaying a prominent notice on our platform</li>
                </ul>

                <h2>9. Contact Us</h2>
                <p>If you have questions about our use of cookies, please contact us:</p>
                <div class="bg-gray-50 p-6 rounded-lg mt-6">
                    <p><strong>Data Protection Officer</strong><br>
                    Email: {{ config('brand.privacy_email') }}<br>
                    Address: {{ config('brand.legal_jurisdiction') }}</p>
                </div>

                <div class="bg-green-50 border border-green-200 rounded-lg p-6 mt-8">
                    <p class="text-sm text-green-800">
                        <strong>Your Privacy Matters:</strong> We use cookies responsibly to enhance your experience while protecting your privacy. You have full control over your cookie preferences and can change them at any time.
                    </p>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Cookie preference management. The "Analytics Cookies" box is the
        // real analytics consent (window.cookieConsent from
        // partials/analytics-consent): it shows the stored choice and saving
        // it allows or refuses Google Analytics. It is the only box that can
        // change.
        document.addEventListener('DOMContentLoaded', function() {
            const saveButton = document.querySelector('.prose button');
            const centre = saveButton ? saveButton.parentNode : null;
            const boxes = centre ? centre.querySelectorAll('input[type="checkbox"]:not([disabled])') : [];
            const typeOf = checkbox => checkbox.nextElementSibling.textContent.toLowerCase().replace(' cookies', '');
            const consent = window.cookieConsent || null;

            const showConsent = function() {
                boxes.forEach(checkbox => {
                    if (consent && typeOf(checkbox) === 'analytics') {
                        checkbox.checked = consent.analyticsAllowed();
                    }
                });
            };

            // Load saved preferences
            const savedPrefs = localStorage.getItem('cookiePreferences');
            if (savedPrefs) {
                const prefs = JSON.parse(savedPrefs);
                boxes.forEach(checkbox => {
                    const type = typeOf(checkbox);
                    if (prefs[type] !== undefined) {
                        checkbox.checked = prefs[type];
                    }
                });
            }
            showConsent();
            document.addEventListener('cookie-consent:changed', showConsent);

            // Save preferences
            if (saveButton) {
                saveButton.addEventListener('click', function() {
                    const preferences = {};
                    boxes.forEach(checkbox => {
                        const type = typeOf(checkbox);
                        if (consent && type === 'analytics') {
                            consent.choose(checkbox.checked);
                            return;
                        }
                        preferences[type] = checkbox.checked;
                    });

                    localStorage.setItem('cookiePreferences', JSON.stringify(preferences));

                    // Show success message
                    const successMsg = document.createElement('div');
                    successMsg.className = 'mt-2 text-green-600 text-sm';
                    successMsg.textContent = 'Preferences saved successfully!';
                    saveButton.parentNode.appendChild(successMsg);

                    setTimeout(() => successMsg.remove(), 3000);
                });
            }
        });
    </script>
</x-guest-layout>