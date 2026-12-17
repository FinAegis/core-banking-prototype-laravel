{{--
    Privacy policy of the FinAegis demo website (finaegis.org: APP_ENV=demo or
    SHOW_PROMO_PAGES=true). The /legal/privacy route picks this view on the
    demo and resources/views/legal/privacy.blade.php on zelta.app, whose text
    is in force for real customers and changes only with notice.

    Keep it true to the code. Sign-up: App\Actions\Fortify\CreateNewUser.
    Last sign-in: App\Listeners\RecordLastLogin. Contact form:
    App\Http\Controllers\ContactController. Email updates:
    App\Domain\Newsletter\Services\SubscriberEmailService. Investor form:
    App\Http\Controllers\Web\InvestorController. Integration interest form:
    App\Http\Controllers\FinancialInstitutionApplicationController (log only).
    Document uploads in the demo screens: App\Domain\Compliance\Services\KycService
    (private disk). Deletion: App\Actions\Jetstream\DeleteUser (anonymises
    the user, deletes uploaded identity documents; blocks in
    GdprService::canDeleteUserData). Application log: 14 days
    (LOG_DAILY_DAYS). Audit records (AuditLog, with IP address and browser)
    and Telescope entries are never pruned, and neither are contact
    messages, their attachments or newsletter subscribers: if a pruning job
    is added, update section 5. Emails depend on the mailer ($emailService).
    Cookies: legal/demo/cookies.blade.php. Deletion steps:
    legal/demo/delete-account.blade.php.
--}}
@php
    $brand = config('brand.name');
    $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: request()->getHost();
    $analytics = (bool) config('brand.ga_id');
    $emailCodeLogin = (bool) config('privy.web_login_enabled');
    $investorPage = (bool) config('investor.page_enabled');
    $logDays = (int) config('logging.channels.daily.days', 14);
    // Sessions kept in the database carry the IP address and the browser.
    $sessionsInDatabase = config('session.driver') === 'database';
    // The "log" and "array" mailers only write mail to the log; no delivery service gets it.
    $emailService = ! in_array(config('mail.default'), ['log', 'array'], true);
    // Telescope keeps failed requests and errors outside local (TelescopeServiceProvider), never pruned.
    $errorRecords = (bool) config('telescope.enabled');
    $privacyEmail = (string) config('brand.privacy_email');
    $operatorPlace = config('brand.legal_address') . ' ' . config('brand.legal_jurisdiction');
    $inLithuania = str_contains($operatorPlace, 'Lithuania');
    $usProviders = array_values(array_filter([
        'Cloudflare',
        $analytics ? 'Google' : null,
    ]));
@endphp
<x-guest-layout
    :title="'Privacy Policy - ' . $brand"
    :description="'This policy explains which personal data the ' . $brand . ' demo website collects, why, and for how long. It also explains how to delete your demo account.'">
    <div class="bg-white">
        <!-- Header -->
        <div class="bg-gray-50 border-b">
            <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
                <h1 class="text-4xl font-bold text-gray-900">Privacy Policy</h1>
                <p class="mt-4 text-lg text-gray-600">Last updated: December 17, 2026</p>
            </div>
        </div>

        <!-- Content -->
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
            <div class="prose prose-lg max-w-none">
                <h2>1. About this policy</h2>
                <p>This policy covers the {{ $brand }} website at {{ $host }} and the demonstration that runs on it.</p>
                <p>The demonstration shows open-source core banking software with test data. It is not a bank and it offers no financial service. That is why we collect only a little personal data.</p>
                <p>The data controller is {{ config('brand.legal_entity') }}. The contact details are at the end of this policy.</p>

                <h2>2. What we collect and why</h2>

                <h3>2.1 Your demo account</h3>
                <p>When you create a demo account, we store your name, your email address and your password. We store the password only as a secure hash, so nobody can read it.</p>
                <p>We also store whether you ticked the business account box. The software creates a personal team in your name, because it groups accounts in teams.</p>
                <p>We record the time of your last sign-in.</p>
                <p>If you turn on two-factor authentication, we store its secret key and recovery codes in encrypted form.</p>
                @if($emailCodeLogin)
                <p>If you sign in with an email code, our sign-in provider Privy sends the code to your email address. We store the identifier that Privy gives your sign-in. Privy handles your email address under its own privacy policy.</p>
                @endif
                <p>Everything you enter in the demonstration is stored with your account. This includes test accounts, test payments and the other test data you create.</p>
                <p>We use this data to run your demo account. The legal basis is the contract you make with us when you create the account.</p>

                <h3>2.2 Messages you send us</h3>
                <p>When you use the contact form, we store your name, your email address, the subject, your message, the priority you chose and any file you attach. We also store your IP address, which is the internet address of your connection, and the type of your browser.</p>
                @if($emailService)
                <p>We send a copy of the message to our support mailbox.</p>
                @endif
                <p>We use the message only to answer you. The legal basis is our legitimate interest in answering questions about the software.</p>

                <h3>2.3 News by email</h3>
                <p>When you ask for news by email, we store your email address, the page where you signed up, your IP address and the type of your browser.</p>
                @if($emailService)
                <p>We first send you an email with a link to confirm. We send news only after you confirm. Every news email has a link to unsubscribe.</p>
                @else
                <p>This website does not send email at the moment. Your address therefore stays unconfirmed, and we send you no news.</p>
                @endif
                <p>The legal basis is your consent. You can withdraw it at any time.</p>
                <p>When you unsubscribe, we stop sending news. We keep your email address with the note that you unsubscribed. An address that is never confirmed also stays in our list as unconfirmed. Nothing deletes these addresses automatically. If you want your address deleted, write to us at {{ $privacyEmail }}.</p>

                @if($investorPage)
                <h3>2.4 Investor enquiries</h3>
                <p>When you send the investor form, we store your name, your email address, your LinkedIn profile link, your answers to the form questions and any question you write. We also store the type of your browser. We keep a coded form of your IP address instead of the address itself.</p>
                @if($emailService)
                <p>We send the enquiry to our team by email.</p>
                @endif
                <p>We use the enquiry only to reply to you. The legal basis is the steps you asked us to take before a possible agreement.</p>
                @endif

                <h3>{{ $investorPage ? '2.5' : '2.4' }} Integration interest form</h3>
                <p>When you send the form for financial institutions, we do not store it in our database. We write the institution name, the country, your name and your email address to our application log, so that we can see the interest and reply.</p>

                <h3>{{ $investorPage ? '2.6' : '2.5' }} Technical logs and records</h3>
                <p>Our server records each request with the IP address, the time, the page and the type of browser. We use these records to keep the website running and to stop abuse. The legal basis is our legitimate interest in a safe and working website. The server deletes each of these records after at most 15 days.</p>
                @if($sessionsInDatabase)
                <p>While you are signed in, our server keeps a record of your session. The record holds your IP address and the type of your browser. Your profile page shows these sessions, so that you can end the ones you do not recognise.</p>
                @endif
                <p>Our application log keeps its entries for {{ $logDays }} days and then deletes them. The records below stay longer.</p>
                <p>Some actions also leave an audit record with your IP address and the type of your browser. These actions include uploading a document, linking your account to a sign-in from our sign-in provider Privy, and deleting your account.</p>
                <p>We keep audit records after you delete your account. They show what happened to the account. Nothing deletes them automatically.</p>
                @if($errorRecords)
                <p>Our error monitoring tool keeps a record of failed requests and errors. Such a record can hold the IP address, the page, the type of browser and the account that was signed in. Nothing deletes these records automatically.</p>
                @endif

                <h3>{{ $investorPage ? '2.7' : '2.6' }} Cookies and analytics</h3>
                <p>The website sets the cookies it needs to work. These cookies keep you signed in and protect forms.</p>
                @if($analytics)
                <p>We use Google Analytics to count visits and to see which pages people read. Google Analytics loads only if you allow it in the cookie banner. The legal basis is your consent, and you can withdraw it at any time on the <a href="{{ route('legal.cookies') }}">Cookie Policy</a> page.</p>
                @endif
                <p>The <a href="{{ route('legal.cookies') }}">Cookie Policy</a> lists every cookie.</p>

                <h2>3. Please use test data only</h2>
                <p>Some screens of the demonstration have forms for identity documents or bank details. They are there only to show what the software can do.</p>
                <p>Please do not upload real documents or enter real bank details there. Use made-up test data instead.</p>
                <p>If you upload a file anyway, we store it with your demo account. When you delete your account, we also delete the identity documents you uploaded.</p>
                <p>We do not sell personal data, and we do not use it for advertising.</p>

                <h2>4. Who else receives data</h2>
                <p>We use a few service providers to run the website. They handle the data only on our instructions.</p>
                <ul>
                    <li>Our hosting provider runs the server that stores the data.</li>
                    <li>Cloudflare carries the traffic to the website and protects it against attacks.</li>
                    @if($emailService)
                    <li>An email delivery service sends our emails, such as the confirmation of your email address.</li>
                    @endif
                    @if($emailCodeLogin)
                    <li>Privy sends the sign-in codes.</li>
                    @endif
                    @if($analytics)
                    <li>Google provides Google Analytics, but only after you allow it.</li>
                    @endif
                </ul>
                <p>{{ implode(' and ', $usProviders) }} {{ count($usProviders) > 1 ? 'are' : 'is' }} based in the United States and may handle data there. {{ count($usProviders) > 1 ? 'They take' : 'It takes' }} part in the European Union and United States Data Privacy Framework. The European Commission has decided that this framework protects personal data adequately.</p>
                @if($emailCodeLogin)
                <p>Privy is also based in the United States and handles the sign-in data there.</p>
                @endif
                <p>We share data with authorities only when the law requires it.</p>

                <h2>5. How long we keep data</h2>
                <ul>
                    <li>We keep your demo account until you delete it or until we reset the demonstration.</li>
                    <li>We keep contact messages and their attached files. Nothing deletes them automatically. If you want us to delete your message, write to us.</li>
                    @if($investorPage)
                    <li>We delete investor enquiries automatically 24 months after you send them.</li>
                    @endif
                    <li>We keep email addresses for news, also unsubscribed and unconfirmed ones, until you ask us to delete them.</li>
                    <li>We delete application log entries after {{ $logDays }} days.</li>
                    <li>We keep audit records{{ $errorRecords ? ' and error records' : '' }} without a fixed end date. Nothing deletes them automatically.</li>
                </ul>

                <h2 id="delete-account">6. How to delete your demo account</h2>
                <p>You can delete your demo account yourself. Sign in, open your profile page and use <strong>Delete Account</strong> at the bottom of the page. Our <a href="{{ route('legal.delete-account') }}">account deletion page</a> shows the steps one by one.</p>
                <p>The deletion replaces your name and email address with anonymous values and ends all your sign-ins. The test records you created stay in the database as anonymous entries.</p>
                <p>The profile page cannot delete an account while one of its test accounts still shows a balance. It also cannot delete an account while an identity check is in review or while money from a card is on its way to the wallet. In these cases, write to us and we will delete the account for you.</p>
                <p>If you cannot sign in, write to us at {{ config('brand.privacy_email') }} from the email address of your account. We will delete the account for you.</p>

                <h2>7. Your rights</h2>
                <p>The General Data Protection Regulation gives you rights over your personal data.</p>
                <ul>
                    <li>You can ask for a copy of your data.</li>
                    <li>You can ask us to correct data that is wrong.</li>
                    <li>You can ask us to delete your data.</li>
                    <li>You can ask us to limit how we use your data.</li>
                    <li>You can ask to receive your data in a format that a computer can read.</li>
                    <li>You can object to a use that is based on our legitimate interest.</li>
                    <li>You can withdraw your consent at any time.</li>
                </ul>
                <p>To use these rights, write to us at {{ config('brand.privacy_email') }}.</p>
                @if($inLithuania)
                <p>You can also complain to a data protection authority. In Lithuania this is the State Data Protection Inspectorate at <a href="https://vdai.lrv.lt" rel="noopener">vdai.lrv.lt</a>. You can also complain in the country where you live or work.</p>
                @else
                <p>You can also complain to the data protection authority in the country where you live or work.</p>
                @endif

                <h2>8. Children</h2>
                <p>The demonstration is not meant for people under 18. We do not knowingly collect data about children.</p>

                <h2>9. Changes to this policy</h2>
                <p>We may change this policy. The date at the top of this page shows when it last changed.</p>

                <h2>10. Contact</h2>
                <p>For questions about your data, please write to us.</p>
                <div class="bg-gray-50 p-6 rounded-lg mt-6">
                    <p><strong>Data protection contact</strong><br>
                    Data controller: {{ config('brand.legal_entity') }}<br>
                    Email: {{ config('brand.privacy_email') }}<br>
                    @include('legal.partials.operator')</p>
                </div>
            </div>
        </div>
    </div>
</x-guest-layout>
