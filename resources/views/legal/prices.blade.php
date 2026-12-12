{{-- zelta.app/prices: served only from the notice day (PricePage::isPublished()). The amounts come from the same PriceList the app and the fee code read; the Zelta Pro store prices are set in the store consoles, so they are written here. --}}
<x-guest-layout
    :title="config('brand.name') . ' prices'"
    :description="'What ' . config('brand.name') . ' costs: a free wallet, the virtual card, card top-ups and Zelta Pro. Every fee is shown in the app before you confirm.'">
    <div class="bg-white">
        <div class="bg-gray-50 border-b">
            <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
                <h1 class="text-4xl font-bold text-gray-900">{{ config('brand.name') }} prices</h1>
                <p class="mt-4 text-lg text-gray-600">These prices apply from {{ $start }}. All amounts are in US dollars. The app shows every fee before you confirm.</p>
            </div>
        </div>

        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
            <div class="prose prose-lg max-w-none">
                <h2>Free plan</h2>
                <table>
                    <thead><tr><th>What</th><th>Price</th></tr></thead>
                    <tbody>
                        <tr><td>Wallet, receiving money</td><td>Free</td></tr>
                        <tr><td>Virtual Visa card</td><td>{{ $prices['card_price'] }} once, paid with your first top-up</td></tr>
                        <tr><td>Monthly card fee</td><td>{{ $prices['card_monthly_fee'] }} a month, taken by the card partner from the card balance</td></tr>
                        <tr><td>Card top-up</td><td>{{ $prices['topup_percent'] }} of the amount: {{ $prices['partner_percent'] }} to the card partner and {{ $prices['zelta_percent'] }} to Zelta</td></tr>
                        <tr><td>Sending from the card back to your wallet</td><td>The card partner&rsquo;s fee, shown in the app</td></tr>
                    </tbody>
                </table>

                <h2>Zelta Pro</h2>
                <table>
                    <thead><tr><th>What</th><th>Price</th></tr></thead>
                    <tbody>
                        <tr><td>Virtual Visa card</td><td>{{ $prices['pro_card_is_free'] ? 'Free' : $prices['pro_card_price'] . ' once, paid with your first top-up' }}</td></tr>
                        <tr><td>Monthly card fee</td><td>{{ $prices['pro_monthly_is_free'] ? 'Free. Zelta pays it for you' : $prices['pro_card_monthly_fee'] . ' a month' }}</td></tr>
                        <tr><td>Card top-up</td><td>{{ $prices['pro_topup'] }}</td></tr>
                    </tbody>
                </table>

                <table>
                    <thead><tr><th>Plan</th><th>Price</th></tr></thead>
                    <tbody>
                        <tr><td>12 months</td><td>$47.90 a year</td></tr>
                        <tr><td>6 months</td><td>$35.95 every 6 months</td></tr>
                        <tr><td>1 month</td><td>$9.99 a month</td></tr>
                    </tbody>
                </table>
                <p>Zelta Pro is sold in the App Store and Google Play. Prices in other currencies are set by the store and shown before you buy. The monthly plan can start with a 7-day free trial for new subscribers, where the store offers it.</p>

                <h2>Good to know</h2>
                <ul>
                    <li>The exchange rate can change the amount your card receives a little.</li>
                    <li>The card partner may also take a small exchange fee when it changes USDC to US dollars. The app shows it before you confirm.</li>
                    <li>The card is issued by a licensed card partner under its own terms.</li>
                    <li>Zelta never takes money from your wallet without your confirmation.</li>
                    <li>We give at least 30 days&rsquo; notice of a new or higher fee.</li>
                </ul>
                <p>The <a href="{{ route('legal.terms') }}">Terms of Service</a> explain how fees work. Questions: <a href="mailto:{{ config('brand.support_email') }}">{{ config('brand.support_email') }}</a>.</p>
            </div>
        </div>
    </div>
</x-guest-layout>
