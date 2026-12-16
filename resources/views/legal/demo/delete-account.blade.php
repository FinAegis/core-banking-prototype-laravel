{{--
    Account deletion page of the FinAegis demo website (finaegis.org:
    APP_ENV=demo or SHOW_PROMO_PAGES=true). The /legal/delete-account route
    picks this view on the demo and resources/views/legal/delete-account.blade.php
    on zelta.app, which describes the Zelta app.

    Keep it in line with legal/demo/privacy.blade.php section 6 and with the
    code. Profile page: profile/delete-user-form (password, or the word DELETE
    and a sign-in within 15 minutes for an account without a password).
    Deletion: App\Actions\Jetstream\DeleteUser through AccountClosureService.
    Blocks: GdprService::canDeleteUserData().
--}}
@php
    $brand = config('brand.name');
    $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: request()->getHost();
    $privacyEmail = (string) config('brand.privacy_email');
@endphp
<x-guest-layout
    :title="'Delete Your Account - ' . $brand"
    :description="'This page explains how to delete your account on the ' . $brand . ' demo website. It also says what the deletion removes and what stays.'">
    <div class="bg-white">
        <!-- Header -->
        <div class="bg-gray-50 border-b">
            <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
                <h1 class="text-4xl font-bold text-gray-900">Delete Your Account</h1>
                <p class="mt-4 text-lg text-gray-600">This page explains how to delete your account on the {{ $brand }} demo website. The website is run by <strong>{{ config('brand.legal_entity') }}</strong>.</p>
                <p class="mt-2 text-sm text-gray-500">Last updated on December 16, 2026.</p>
            </div>
        </div>

        <!-- Content -->
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
            <div class="prose prose-lg max-w-none">

                <p>You can delete your demo account at any time. The demonstration uses test data only, so the deletion removes no real money.</p>

                <h2>Delete your account on the website</h2>
                <p>This is the fastest way.</p>
                <ol>
                    <li>Sign in on {{ $host }}.</li>
                    <li>Open the menu under your name and choose <strong>Profile</strong>.</li>
                    <li>Scroll to the bottom of the page and choose <strong>Delete Account</strong>.</li>
                    <li>Confirm with your password. If your account has no password, type the word DELETE instead.</li>
                </ol>
                <p>An account without a password must have signed in within the last 15 minutes. If it has not, the page asks you to sign in again first.</p>
                <p>The deletion cannot be undone. It ends all your sign-ins straight away.</p>

                <h2>When the profile page cannot delete your account</h2>
                <p>The profile page cannot delete an account while one of its test accounts still shows a balance. It also cannot delete an account while an identity check is in review or while money from a card is on its way to the wallet.</p>
                <p>In these cases, write to us and we will delete the account for you.</p>

                <h2>Delete your account by email</h2>
                <p>If you cannot sign in, write to <a href="mailto:{{ $privacyEmail }}?subject=Delete%20my%20account">{{ $privacyEmail }}</a> from the email address of your account. Use the subject line <strong>&ldquo;Delete my account&rdquo;</strong>. We will delete the account for you.</p>

                <h2>What the deletion removes</h2>
                <ul>
                    <li>We replace your name and email address with anonymous values.</li>
                    <li>We delete the identity documents you uploaded in the demonstration.</li>
                    <li>We end all your sign-ins and remove your API keys.</li>
                </ul>

                <h2>What stays</h2>
                <ul>
                    <li>The test records you created stay in the database as anonymous entries.</li>
                    <li>Audit records stay. They show what happened to the account, and they hold the IP address and the type of browser of each recorded action.</li>
                </ul>
                <p>We may reset the demonstration at any time. A reset can delete these records too.</p>

                <h2>Questions</h2>
                <p>Write to <a href="mailto:{{ $privacyEmail }}">{{ $privacyEmail }}</a> with any question. Our <a href="{{ route('legal.privacy') }}">Privacy Policy</a> explains in more detail how we handle your data.</p>

            </div>
        </div>
    </div>
</x-guest-layout>
