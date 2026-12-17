<x-guest-layout
    :title="'Privacy Policy - ' . config('brand.name')"
    :description="'This privacy policy explains which personal data ' . config('brand.name') . ' collects and why. It also explains how long the data is kept and what your rights are.'">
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
                @php $isFinAegisSite = app()->environment('demo') || config('brand.show_promo_pages'); @endphp

                <h2>1. Introduction</h2>
                <p>{{ config('brand.legal_entity') }} ("we," "our," or "us") is committed to protecting your privacy. This Privacy Policy explains how we collect, use, disclose, and safeguard your information when you use our platform and services.</p>

                <h2>2. Information We Collect</h2>
                <h3>2.1 Personal Information</h3>
                @if($isFinAegisSite)
                <p>We collect personal information that you provide directly to us, including:</p>
                <ul>
                    <li><strong>Identity Information:</strong> Full name, date of birth, nationality, government-issued ID</li>
                    <li><strong>Contact Information:</strong> Email address, phone number, physical address</li>
                    <li><strong>Financial Information:</strong> Bank account details, transaction history, source of funds</li>
                    <li><strong>Verification Documents:</strong> Passport, driver's license, utility bills, employment verification</li>
                </ul>
                @else
                <p>We keep the following personal information:</p>
                <ul>
                    <li><strong>Account:</strong> Your email address, which you use to sign in, and the name on your account.</li>
                    <li><strong>Wallet:</strong> The public addresses of your wallets and the transactions on them. Your wallet keys stay on your device, and we never see them.</li>
                    <li><strong>Notifications:</strong> Your device model and the token we use to send notifications to your device.</li>
                    <li><strong>Card application details:</strong> When you apply for a virtual card, your name, email, phone number, country of residence, nationality, occupation, yearly income, main use of the card, expected monthly spending and identity document issue date. If you applied before December 17, 2026, we also keep the date of birth and the address that the form asked for then.</li>
                </ul>
                <p>We do not collect copies of identity documents. When a partner needs to check your identity for a card or a bank transfer, the partner collects the documents and keeps them under its own privacy notice.</p>
                @endif

                <h3>2.2 Automatically Collected Information</h3>
                <p>We automatically collect certain information when you use our Service:</p>
                <ul>
                    <li><strong>Device Information:</strong> IP address, browser type, operating system, device identifiers</li>
                    <li><strong>Usage Data:</strong> Pages visited, features used, time spent, click patterns</li>
                    <li><strong>Transaction Data:</strong> Transaction amounts, timestamps, counterparties, references</li>
                    <li><strong>Location Data:</strong> General geographic location based on IP address</li>
                </ul>

                <h3>2.3 Information from Third Parties</h3>
                <p>We may receive information about you from:</p>
                @if($isFinAegisSite)
                <ul>
                    <li>Third-party service providers you choose to use</li>
                    <li>Identity verification and KYC service providers</li>
                    <li>Credit bureaus and fraud prevention services</li>
                    <li>Public databases and government registries</li>
                </ul>
                @else
                <ul>
                    <li>Our card partner and our bank-transfer partner, which tell us whether your identity check passed</li>
                    <li>Public blockchains, which show the transactions on your wallet addresses</li>
                </ul>
                @endif

                <h2>3. How We Use Your Information</h2>
                <p>We use your information for the following purposes:</p>

                <h3>3.1 Service Provision</h3>
                <ul>
                    <li>Creating and managing your account</li>
                    <li>Processing transactions and transfers</li>
                    <li>Providing customer support</li>
                    <li>Facilitating currency exchanges</li>
                </ul>

                <h3>3.2 Security and fraud prevention</h3>
                <ul>
                    <li>Verifying your identity</li>
                    <li>Monitoring for fraud and suspicious activity</li>
                    <li>Detecting and preventing fraudulent activities</li>
                    <li>Securing our platform and systems</li>
                    <li>Investigating security incidents</li>
                </ul>

                <h3>3.3 Legal Obligations</h3>
                <ul>
                    <li>Complying with legal obligations that apply to us</li>
                    <li>Responding to lawful requests from authorities</li>
                    <li>Maintaining transaction records for audit purposes</li>
                </ul>

                <h3>3.4 Communication and Marketing</h3>
                <ul>
                    <li>Sending transaction confirmations and account updates</li>
                    <li>Providing important service announcements</li>
                    <li>Sending promotional materials (with your consent)</li>
                    <li>Responding to your inquiries and requests</li>
                </ul>

                <h2>4. Information Sharing and Disclosure</h2>
                <h3>4.1 Service Providers</h3>
                <p>We may share your information with trusted third-party service providers who assist us in operating our platform, including:</p>
                <ul>
                    <li>Payment processors for transaction handling</li>
                    <li>Identity-verification service providers</li>
                    <li>Cloud infrastructure providers for data storage</li>
                    <li>Customer support and communication platforms</li>
                    @unless($isFinAegisSite)
                    <li>Our bank-transfer partner, when you start adding money by bank transfer. It receives your name and email address and runs its own identity check.</li>
                    <li>Our licensed card-issuing partner, the card issuer it works with and the identity-verification service they use, when you apply for or use a virtual card. They receive your card application details and run the identity check under their own privacy notices.</li>
                    @endunless
                </ul>

                @unless($isFinAegisSite)
                <h3>4.4 Virtual Cards</h3>
                <p>The card partner sends us your card&rsquo;s status, balance and transactions so that we can show them in the app. We do not receive or store your full card number or security code.</p>
                <p>One-time verification codes for online payments are kept encrypted for at most ten minutes so that the app can show them to you. They are never written to our database or logs.</p>
                <p>When you add money to a card, we keep a record of the top-up: the amount, the network, the transaction hash and its status.</p>
                @endunless

                <h3>4.2 Legal Requirements</h3>
                <p>We may disclose your information when required by law or in response to:</p>
                <ul>
                    <li>Court orders, subpoenas, or other legal processes</li>
                    <li>Regulatory inquiries or investigations</li>
                    <li>Law enforcement requests</li>
                </ul>

                <h3>4.3 Business Transfers</h3>
                <p>In the event of a merger, acquisition, or sale of assets, your information may be transferred to the new entity, subject to the same privacy protections.</p>

                <h2>5. Data Security</h2>
                <p>We implement robust security measures to protect your information:</p>
                <ul>
                    <li><strong>Encryption:</strong> All data is encrypted in transit and at rest using industry-standard algorithms</li>
                    <li><strong>Access Controls:</strong> Strict access controls limit who can view your information</li>
                    @if($isFinAegisSite)
                    <li><strong>Multi-Factor Authentication:</strong> Required for all sensitive operations</li>
                    <li><strong>Regular Audits:</strong> Security assessments and penetration testing</li>
                    @else
                    <li><strong>Device signing:</strong> Every payment from your wallet is signed on your device</li>
                    @endif
                    <li><strong>Incident Response:</strong> Procedures for detecting and responding to breaches</li>
                </ul>

                <h2>6. Data Retention</h2>
                <p>We retain your information for as long as necessary to:</p>
                <ul>
                    <li>Provide our services to you</li>
                    <li>Comply with legal and regulatory requirements</li>
                    <li>Resolve disputes and enforce our agreements</li>
                    <li>Maintain business records for audit purposes</li>
                </ul>
                <p>Typically, we retain transaction records for as long as necessary for these purposes and as required by applicable law.</p>
                <p>Our web server records each request with the IP address, the time, the page and the type of browser. It deletes each record after at most 15 days.</p>

                <h2>7. Your Rights (GDPR)</h2>
                <p>If you are in the European Economic Area, you have the following rights:</p>
                <ul>
                    <li><strong>Access:</strong> Request copies of your personal data</li>
                    <li><strong>Rectification:</strong> Request correction of inaccurate data</li>
                    <li><strong>Erasure:</strong> Request deletion of your data (subject to legal requirements)</li>
                    <li><strong>Restriction:</strong> Request limitation of processing</li>
                    <li><strong>Portability:</strong> Request transfer of your data</li>
                    <li><strong>Objection:</strong> Object to certain types of processing</li>
                    <li><strong>Withdraw Consent:</strong> Withdraw consent for consent-based processing</li>
                </ul>
                <p>You can also lodge a complaint with a data protection supervisory authority: in Lithuania the State Data Protection Inspectorate (<a href="https://vdai.lrv.lt" rel="noopener">vdai.lrv.lt</a>), or the authority in the country where you live or work.</p>

                <h2>8. International Transfers</h2>
                <p>Your information may be processed in countries other than your own. We ensure adequate protection through:</p>
                <ul>
                    <li>Standard Contractual Clauses approved by the European Commission</li>
                    <li>Adequacy decisions recognizing equivalent protection levels</li>
                    <li>Certification schemes and codes of conduct</li>
                </ul>
                @unless($isFinAegisSite)
                <p>If you apply for a virtual card, the card partner and its service providers may process your data outside the European Economic Area. Those transfers rely on the safeguards listed above.</p>
                @endunless

                <h2>9. Cookies and Tracking Technologies</h2>
                <p>We use cookies and similar technologies to:</p>
                <ul>
                    <li>Remember your preferences and settings</li>
                    <li>Authenticate your identity and maintain sessions</li>
                    <li>Analyze usage patterns and improve our service</li>
                    <li>Prevent fraud and enhance security</li>
                </ul>
                <p>You can control cookie settings through your browser preferences.</p>

                <h2>10. Children's Privacy</h2>
                <p>Our Service is not intended for individuals under 18 years of age. We do not knowingly collect personal information from children under 18. If you become aware that a child has provided us with personal information, please contact us.</p>

                <h2>11. Changes to This Privacy Policy</h2>
                <p>We may update this Privacy Policy from time to time. We will notify you of any material changes by:</p>
                <ul>
                    <li>Posting the new Privacy Policy on our website</li>
                    <li>Sending you an email notification</li>
                    <li>Displaying a prominent notice on our platform</li>
                </ul>

                <h2>12. Contact Information</h2>
                <p>For privacy-related questions or to exercise your rights, contact us at:</p>
                <div class="bg-gray-50 p-6 rounded-lg mt-6">
                    <p><strong>Data protection contact</strong><br>
                    Data controller: {{ config('brand.legal_entity') }}<br>
                    Email: {{ config('brand.privacy_email') }}<br>
                    @include('legal.partials.operator')</p>
                </div>
                @unless($isFinAegisSite)
                <p>We have not appointed a Data Protection Officer. Our management handles questions about your data directly.</p>
                @endunless

                <h2>13. Data Processing Legal Bases</h2>
                <p>We process your personal data based on the following legal grounds:</p>
                <ul>
                    <li><strong>Contract Performance:</strong> Processing necessary to provide our services</li>
                    <li><strong>Legal Obligation:</strong> Compliance with legal obligations that apply to us</li>
                    <li><strong>Legitimate Interest:</strong> Fraud prevention, security, and service improvement</li>
                    <li><strong>Consent:</strong> Marketing communications and optional features</li>
                </ul>

                <div class="bg-blue-50 border border-blue-200 rounded-lg p-6 mt-8">
                    <p class="text-sm text-blue-800">
                        <strong>Questions about Privacy?</strong> We're committed to transparency about our data practices. If you have any questions or concerns about how we handle your personal information, please don't hesitate to contact us.
                    </p>
                </div>
            </div>
        </div>
    </div>
</x-guest-layout>