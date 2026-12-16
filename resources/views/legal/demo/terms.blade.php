{{--
    Terms of the FinAegis demo website (finaegis.org: APP_ENV=demo or
    SHOW_PROMO_PAGES=true). The /legal/terms route picks this view on the demo
    and resources/views/legal/terms.blade.php on zelta.app, whose text is in
    force for real customers and changes only with notice.

    Copy rules: plain full sentences, one thought per sentence, no
    abbreviations in visible text. The two paragraphs under "Regulatory
    status" are the regulatory copy kit, word for word
    (docs/REGULATORY-CLAIMS.md); tests/Feature/RegulatoryDisclaimerTest.php
    checks the first one.
--}}
@php
    $brand = config('brand.name');
    $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: request()->getHost();
    $githubUrl = config('brand.github_url');
@endphp
<x-guest-layout
    :title="'Terms of Service - ' . $brand"
    :description="'These terms apply to the ' . $brand . ' website and its demonstration. The demonstration uses test data only, and no real money moves through it.'">
    <div class="bg-white">
        <!-- Header -->
        <div class="bg-gray-50 border-b">
            <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
                <h1 class="text-4xl font-bold text-gray-900">Terms of Service</h1>
                <p class="mt-4 text-lg text-gray-600">Last updated: December 16, 2026</p>
            </div>
        </div>

        <!-- Content -->
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
            <div class="prose prose-lg max-w-none">
                <p>These terms apply to the {{ $brand }} website at {{ $host }} and to the demonstration that runs on it. By using the website or creating a demo account, you agree to these terms. In these terms, &ldquo;we&rdquo; means the people who run this website. Their contact details are at the end of this page.</p>

                <h2 id="regulatory-status">Regulatory status</h2>
                <p>FinAegis is open-source software. Using it does not make a deployment compliant. Licensing and regulatory compliance are the responsibility of the operator of each deployment. Nothing here is legal advice.</p>
                <p>FinAegis is a software project and does not hold any banking, e-money, payment-institution, crypto-asset service provider or token-issuer licence or authorisation.</p>

                <h2>1. What this website is</h2>
                <p>{{ $brand }} is open-source software for building core banking systems.</p>
                <p>This website explains the software and runs a demonstration of it. The demonstration shows what the software can do. It uses test data only.</p>

                <h2>2. No real money and no financial service</h2>
                <p>No real money moves through the demonstration.</p>
                <p>The balances, accounts, payments, cards, loans, exchange rates and other figures in the demonstration are simulated. They have no value and cannot be paid out.</p>
                <p>A demo account is not a bank account, a payment account or an electronic money account.</p>
                <p>We do not offer any financial service on this website.</p>
                <p>Please do not enter real bank details, card numbers or identity documents in the demonstration. Never send real money to an account number or a wallet address that the demonstration shows.</p>

                <h2>3. Your demo account</h2>
                <p>You can create a demo account with your name, an email address and a password. You must be at least 18 years old to create one.</p>
                <p>Please use an email address that you control. We use it to confirm your account and to let you reset your password.</p>
                <p>Keep your password safe. You are responsible for what happens in your demo account.</p>
                <p>We may reset the demonstration at any time. A reset can delete demo accounts and all the test data in them.</p>
                <p>We may close a demo account that is used against these terms.</p>
                <p>You can delete your demo account at any time on your profile page. Our <a href="{{ route('legal.privacy') }}">Privacy Policy</a> explains what the deletion removes.</p>

                <h2>4. Availability</h2>
                <p>The website and the demonstration are free of charge.</p>
                <p>They may be unavailable, slow or contain errors. We can change them or switch them off at any time, without notice.</p>

                <h2>5. Fair use</h2>
                <p>Do not use the website or the demonstration for anything illegal.</p>
                <p>Do not attack the website, overload it or try to get into other people&rsquo;s accounts.</p>
                <p>Do not use the demonstration to send spam or to collect other people&rsquo;s personal data.</p>
                @if($githubUrl)
                <p>If you find a security problem, please report it privately. The security policy in the source code repository at <a href="{{ $githubUrl }}" rel="noopener">{{ preg_replace('#^https?://#', '', $githubUrl) }}</a> explains how. Please do not publish the problem before we have fixed it.</p>
                @else
                <p>If you find a security problem, please report it privately. The security policy in the source code repository explains how. Please do not publish the problem before we have fixed it.</p>
                @endif

                <h2>6. The open-source licence</h2>
                <p>The source code of {{ $brand }} is published under the Apache License, Version 2.0.</p>
                <p>The licence decides how you may use, copy, change and share the code. You can read it in the LICENSE file of the source code repository.</p>
                <p>These terms cover only this website and its demonstration. They do not change the licence.</p>

                <h2>7. No advice and no warranty</h2>
                <p>Nothing on this website is financial, legal or tax advice.</p>
                <p>We provide the website and the demonstration as they are, without any warranty.</p>
                <p>To the extent the law allows, we are not liable for any loss that comes from using the demonstration or from relying on its test data.</p>
                <p>Nothing in these terms limits a liability that the law does not allow us to limit. Your mandatory rights as a consumer stay in place.</p>

                <h2>8. Your personal data</h2>
                <p>Our <a href="{{ route('legal.privacy') }}">Privacy Policy</a> explains which personal data the website collects and why. Our <a href="{{ route('legal.cookies') }}">Cookie Policy</a> lists the cookies it sets.</p>

                <h2>9. Changes to these terms</h2>
                <p>We may change these terms. The date at the top of this page shows when they last changed.</p>
                <p>If you keep using the website after a change, the new terms apply to you.</p>

                <h2>10. Contact</h2>
                <p>If you have a question about these terms, please write to us.</p>
                <div class="bg-gray-50 p-6 rounded-lg mt-6">
                    <p><strong>{{ config('brand.legal_entity') }}</strong><br>
                    Email: {{ config('brand.legal_email') }}<br>
                    @include('legal.partials.operator')</p>
                </div>
            </div>
        </div>
    </div>
</x-guest-layout>
