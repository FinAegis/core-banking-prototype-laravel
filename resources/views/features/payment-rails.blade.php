@extends('layouts.public')

@section('title', 'SEPA and Other Payment Rails - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'SEPA and Other Payment Rails - ' . config('brand.name', 'Zelta'),
        'description' => 'A SEPA connector for CENTROlink, the Bank of Lithuania payment system, tested against a simulator. The page also covers United States payment rails and how a rail is picked. No real money moves.',
        'keywords' => 'payment rails, ACH, Fedwire, RTP, FedNow, SEPA, NACHA, ISO 8583, rail routing, same-day ACH, SEPA Instant, payment processing, reference implementation',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'SEPA and Other Payment Rails', 'url' => url('/features/payment-rails')]
    ]" />
@endsection

@section('content')

    <x-site.hero title="SEPA and Other Payment Rails">
        <x-slot:before>
            <p class="text-sm text-slate-400">Reference implementation</p>
        </x-slot:before>
        <p>
            {{ config('brand.name', 'Zelta') }} has a SEPA connector for CENTROlink, the payment system of the Bank of Lithuania. SEPA, the Single Euro Payments Area, is how banks send euro transfers across Europe. The connector sends and receives euro payments through a built-in simulator and moves no real money.
        </p>
        <p>
            Other modules model United States payment rails and card messages in ISO 8583, and a scoring engine picks the rail for each payment. They work at the message and logic layer, are switched off on the production site and settle nothing in a live scheme.
        </p>
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Get Started
            </a>
            <a href="#sepa" class="btn-outline btn-lg">
                See SEPA Payments
            </a>
        </x-slot:actions>
    </x-site.hero>

    <!-- SEPA -->
    <section id="sepa" class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">SEPA Payments Through the Bank of Lithuania</h2>
            <p class="site-lead max-w-3xl mb-12">
                FinAegis has a SEPA connector for CENTROlink, the payment system of the Bank of Lithuania. The connector sends and receives euro payments and books each one in the ledger. It works against a built-in simulator of CENTROlink. It has no live connection to the Bank of Lithuania.
            </p>

            @php($sepaCheck = '<svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>')

            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div class="card-feature !p-8">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    </div>
                    <h3 class="font-display text-lg font-bold mb-2">SEPA Credit Transfer</h3>
                    <p class="text-slate-500 text-sm mb-4">A SEPA credit transfer sends euros between accounts in Europe. The connector sends the payment, follows its status and books the money in the ledger. Each customer account gets its own Lithuanian IBAN.</p>
                    <ul class="space-y-1 text-xs text-slate-500">
                        <li class="flex items-center">{!! $sepaCheck !!}Payments sent and received</li>
                        <li class="flex items-center">{!! $sepaCheck !!}Returns and recalls</li>
                        <li class="flex items-center">{!! $sepaCheck !!}Daily check against the bank statement</li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path></svg>
                    </div>
                    <h3 class="font-display text-lg font-bold mb-2">SEPA Instant Credit Transfer</h3>
                    <p class="text-slate-500 text-sm mb-4">A SEPA instant credit transfer gets its answer within ten seconds. When no answer comes in time, the connector asks for the status. It never shows the payment as failed while the outcome is unknown.</p>
                    <ul class="space-y-1 text-xs text-slate-500">
                        <li class="flex items-center">{!! $sepaCheck !!}Answer within ten seconds</li>
                        <li class="flex items-center">{!! $sepaCheck !!}Status question when the answer is late</li>
                        <li class="flex items-center">{!! $sepaCheck !!}An optional amount limit set by the company</li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4"></path></svg>
                    </div>
                    <h3 class="font-display text-lg font-bold mb-2">SEPA Direct Debit</h3>
                    <p class="text-slate-500 text-sm mb-4">A SEPA direct debit collects euros under a mandate. The module builds the pain.008 message for the core scheme and the business scheme. The connector does not send direct debits yet.</p>
                    <ul class="space-y-1 text-xs text-slate-500">
                        <li class="flex items-center">{!! $sepaCheck !!}pain.008 mandate collection</li>
                        <li class="flex items-center">{!! $sepaCheck !!}Core and business schemes</li>
                        <li class="flex items-center">{!! $sepaCheck !!}Mandates can be created, suspended, cancelled and reactivated</li>
                    </ul>
                </div>
            </div>

            <!-- Status of each part -->
            <div class="mt-16">
                <h3 class="font-display text-2xl font-bold text-slate-900 mb-4">What Each Part Has Been Tested Against</h3>
                <p class="text-slate-600 max-w-2xl mb-8">The connector has been tested only against the CENTROlink simulator. No part of it has run against the real system of the Bank of Lithuania.</p>
                <div class="card-elevated overflow-x-auto">
                    <table class="w-full text-left text-sm border-collapse">
                        <thead>
                            <tr class="border-b border-slate-100 bg-slate-50">
                                <th scope="col" class="p-4 font-semibold text-slate-900">Part</th>
                                <th scope="col" class="p-4 font-semibold text-slate-900">What it does</th>
                                <th scope="col" class="p-4 font-semibold text-slate-900">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-slate-600">
                            @foreach ([
                                ['Ordinary credit transfers', 'Sends and receives euro payments and books each one in the ledger.', 'Tested against the simulator'],
                                ['Instant credit transfers', 'Sends and receives payments that get their answer within ten seconds.', 'Tested against the simulator'],
                                ['Returns', 'Gives the money back to the customer when the other bank returns a payment.', 'Tested against the simulator'],
                                ['Recalls', 'Asks the other bank to send back a settled payment, and answers the same request from other banks.', 'Tested against the simulator'],
                                ['Daily reconciliation', 'Compares the day\'s bookings with the bank statement and opens a case for every difference.', 'Tested against the simulator'],
                                ['Payee name check', 'Checks the payee\'s name against the IBAN before a payment leaves, and answers the same check from other banks. The demo uses a made-up directory.', 'Tested against the simulator'],
                                ['Sanctions screening', 'Checks every customer against the sanctions lists every day. Ordinary payments are also checked one by one, by the payee\'s name and the purpose text. Instant payments within the European Union are not, and those to or from a bank outside it are. A payment to a listed name is held until an operator decides. The demo uses a made-up list.', 'Tested against the simulator'],
                                ['Direct debits', 'Builds the messages. Nothing is sent.', 'Message only'],
                                ['Connection to the Bank of Lithuania', 'The company adds its own connection and certificates.', 'Not included'],
                            ] as [$sepaPart, $sepaWhat, $sepaStatus])
                                <tr>
                                    <th scope="row" class="p-4 font-medium text-slate-900">{{ $sepaPart }}</th>
                                    <td class="p-4">{{ $sepaWhat }}</td>
                                    <td class="p-4 sm:whitespace-nowrap">
                                        <span class="inline-block rounded-full px-3 py-1 text-xs font-medium {{ $sepaStatus === 'Tested against the simulator' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-700' }}">{{ $sepaStatus }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="mt-16 grid grid-cols-1 lg:grid-cols-2 gap-8">
                <!-- What a company needs -->
                <div class="card-feature !p-8">
                    <h3 class="font-display text-xl font-bold mb-4">What a Company Needs Besides FinAegis</h3>
                    <p class="text-slate-500 text-sm mb-4">FinAegis is software. A company that wants to send real SEPA payments with it needs four more things.</p>
                    <ol class="space-y-3 text-sm text-slate-600 list-decimal list-inside">
                        <li>A licence. The company must be a bank, an electronic money institution or a payment institution.</li>
                        <li>A participant agreement with the Bank of Lithuania. It gives the company access to CENTROlink.</li>
                        <li>Adherence to the SEPA schemes. The company signs up to the rulebooks of the European Payments Council.</li>
                        <li>The technical connection and its tests. The company sets up its own connection to CENTROlink and passes the tests of the Bank of Lithuania.</li>
                    </ol>
                </div>

                <!-- Screening -->
                <div class="card-feature !p-8">
                    <h3 class="font-display text-xl font-bold mb-4">Screening Stays the Company's Duty</h3>
                    <p class="text-slate-500 text-sm mb-4">FinAegis checks every customer against the sanctions lists every day, as the SEPA Regulation requires. A business customer is checked by its company name and by the people who own, manage and represent it. A match on any of them holds the business. Ordinary payments are also checked one by one, by the payee's name and the purpose text. Instant payments between banks in the European Union are not, because each bank checks its own customers instead. An instant payment to or from a bank outside the European Union is checked like an ordinary one. The company connects its own sanctions lists. Adapters for the European Union, United Nations and Lithuanian lists are included and switched off by default. An adapter for the OpenSanctions data is included too. It adds the companies that the people and companies on those lists own or control. It needs a licence from OpenSanctions.</p>
                    <p class="text-slate-500 text-sm mb-4">An ordinary payment to a person on the list is taken from the account and held. An operator then sends it or refuses it, and a refused payment goes back to the customer. Sending it, or releasing frozen money, takes two people. One operator asks, and a second person with the compliance officer role approves it. A name that an operator cleared is checked again when its list entry changes, and at least once a year. While a check is open, the customer sees only that the payment is held for a compliance check. When a check takes longer than three working days, the case is escalated and the customer is told. Every payment or customer held for a sanctions check gets a task to report it to the Financial Crime Investigation Service within two working days. Money that stays frozen after a confirmed match is released only with an authorisation from that service. When a customer matches the sanctions list, the person on call is alerted at once. The sanctions lists of the European Union and of the United Nations Security Council are imported every hour. The list of the Financial Crime Investigation Service of companies that sanctioned persons own or control is imported every hour too. The person on call is alerted when an import fails. The Lithuanian national list and the terrorism list of that service are entered by hand, because they are not published as files. When the European Union puts a new person under sanctions, an operator can enter that person by hand on the same day. Every customer is then checked against that entry within a minute. A customer can ask the data protection officer for the records of their sanctions checks. The data protection officer and a compliance officer decide each request together.</p>
                    <p class="text-slate-500 text-sm mb-4">When an operator confirms that a customer is the listed person, all of their accounts are frozen and their access is blocked. Money sent to them is frozen too, and it is not sent back. The accounts of every business they own are frozen with them. A wallet send to their address is refused as well, because the platform pays the network fee of every send.</p>
                    <p class="text-slate-500 text-sm mb-4">When a payment from a person on the list arrives, FinAegis freezes the money and opens a case. It does not send the money back, because European Union sanctions rules require such money to be frozen.</p>
                    <p class="text-slate-500 text-sm mb-4">Some companies are under a ban on transactions instead of a freeze. A payment with one of them is refused, and the money stays with the sender.</p>
                    <p class="text-slate-500 text-sm mb-4">SEPA stays closed to citizens and residents of Russia, as European Union rules require. Each customer states the country where they live before the account opens. Citizens of the European Union, the European Economic Area or Switzerland and people with a residence permit there are exempt once a compliance officer has seen the document.</p>
                    <p class="text-slate-500 text-sm">The company stays responsible for reporting it to the authorities and for deciding when the money may be released.</p>
                </div>
            </div>

            @if (config('sepa.enabled'))
                <div class="mt-12">
                    <p class="text-slate-600 mb-6">You can try it in the demo wallet. Sign in, open SEPA payments, and send or receive a payment through the simulator.</p>
                    <a href="{{ route('wallet.sepa.index') }}" class="btn-primary">Try SEPA Payments in the Demo</a>
                </div>
            @endif
        </div>
    </section>

    <!-- US Rails -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">United States Payment Rails</h2>
            <p class="site-lead max-w-2xl mb-12">
                The modules cover four payment rails in the United States, from batch Automated Clearing House payments to instant FedNow payments. They build NACHA files for the Automated Clearing House network and ISO 20022 messages for FedNow.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <!-- ACH -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-5">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                            </svg>
                        </div>
                        <div>
                            <h3 class="font-display text-xl font-bold">ACH</h3>
                            <span class="text-xs text-slate-500">Automated Clearing House</span>
                        </div>
                    </div>
                    <p class="text-slate-500 mb-4">The module builds NACHA files for standard and same-day ACH batches. It also reads return files and notification of change files.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>NACHA fixed-width files</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Same-day and standard batches</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Standard entry class codes PPD, CCD, WEB and TEL</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Return and notification of change files</li>
                    </ul>
                </div>

                <!-- Fedwire -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-5">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"></path>
                            </svg>
                        </div>
                        <div>
                            <h3 class="font-display text-xl font-bold">Fedwire</h3>
                            <span class="text-xs text-slate-500">Federal Reserve wire transfers</span>
                        </div>
                    </div>
                    <p class="text-slate-500 mb-4">Fedwire is the Federal Reserve's same-day system for large payments. The module records a transfer request and tracks its status. It does not build the Fedwire message format and has no connection to the Federal Reserve.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Transfer request with the beneficiary's routing number</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Sender routing number from the settings</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Status lookup for each transfer</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Status updates through callbacks</li>
                    </ul>
                </div>

                <!-- RTP -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-5">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                            </svg>
                        </div>
                        <div>
                            <h3 class="font-display text-xl font-bold">RTP</h3>
                            <span class="text-xs text-slate-500">The Clearing House Real-Time Payments</span>
                        </div>
                    </div>
                    <p class="text-slate-500 mb-4">RTP is the instant payment rail of The Clearing House. The module models instant credit transfers with an amount limit. It also models requests for payment.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Instant credit transfers</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Request for payment</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>A configurable maximum amount</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Status for each payment</li>
                    </ul>
                </div>

                <!-- FedNow -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-5">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"></path>
                            </svg>
                        </div>
                        <div>
                            <h3 class="font-display text-xl font-bold">FedNow</h3>
                            <span class="text-xs text-slate-500">Federal Reserve Instant Payments</span>
                        </div>
                    </div>
                    <p class="text-slate-500 mb-4">FedNow is the Federal Reserve's instant payment service, and it uses ISO 20022 messages. The module builds pacs.008 credit transfers and reads pacs.002 status reports.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>pacs.008 credit transfer messages</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>pacs.002 status reports update the transaction</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Available at any time of day in the routing rules</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>No connection to the Federal Reserve</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Intelligent Routing -->
    <section id="routing" class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Rail Routing</h2>
            <p class="site-lead max-w-2xl mb-12">
                The router gives every possible rail a score and picks the highest one. The score weighs past success, speed, cost, opening hours and how urgent the payment is. The router returns the reasons for its choice together with the other rails.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <h3 class="font-display text-xl font-bold mb-4">Weight of each factor</h3>
                    <div class="space-y-4">
                        <div class="flex items-center justify-between p-3 bg-slate-50 rounded-lg">
                            <span class="font-medium text-sm">Success Rate</span>
                            <div class="flex items-center gap-2">
                                <div class="w-24 h-2 bg-slate-200 rounded-full overflow-hidden"><div class="h-2 bg-blue-600 rounded-full" style="width:30%"></div></div>
                                <span class="text-xs text-slate-500">30%</span>
                            </div>
                        </div>
                        <div class="flex items-center justify-between p-3 bg-slate-50 rounded-lg">
                            <span class="font-medium text-sm">Latency</span>
                            <div class="flex items-center gap-2">
                                <div class="w-24 h-2 bg-slate-200 rounded-full overflow-hidden"><div class="h-2 bg-blue-600 rounded-full" style="width:20%"></div></div>
                                <span class="text-xs text-slate-500">20%</span>
                            </div>
                        </div>
                        <div class="flex items-center justify-between p-3 bg-slate-50 rounded-lg">
                            <span class="font-medium text-sm">Transaction Cost</span>
                            <div class="flex items-center gap-2">
                                <div class="w-24 h-2 bg-slate-200 rounded-full overflow-hidden"><div class="h-2 bg-blue-600 rounded-full" style="width:25%"></div></div>
                                <span class="text-xs text-slate-500">25%</span>
                            </div>
                        </div>
                        <div class="flex items-center justify-between p-3 bg-slate-50 rounded-lg">
                            <span class="font-medium text-sm">Opening Hours</span>
                            <div class="flex items-center gap-2">
                                <div class="w-24 h-2 bg-slate-200 rounded-full overflow-hidden"><div class="h-2 bg-blue-600 rounded-full" style="width:15%"></div></div>
                                <span class="text-xs text-slate-500">15%</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card-feature !p-8">
                    <h3 class="font-display text-xl font-bold mb-4">Alternatives and Audit</h3>
                    <p class="text-slate-500 mb-5">Urgency makes up the remaining 10% of the score. Each decision comes back with its scores and the ranked alternatives. A fallback order is defined for each rail, but the router does not yet retry on another rail by itself.</p>
                    <ul class="space-y-3 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Fallback order defined for each rail</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Decision factors returned with every choice</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Ranked list of the other rails</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Opening hours checked for each rail</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- ISO 8583 -->
    <section id="iso8583" class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="max-w-4xl">
                <h2 class="site-h2 mb-4">ISO 8583 Message Processing</h2>
                <p class="site-lead mb-10">ISO 8583 is the message format of card networks. The module encodes and decodes these messages with their bitmaps. It routes authorisation, reversal and settlement messages by their message type indicator.</p>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                    <div class="card-feature p-6">
                        <div class="icon-box mb-4"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg></div>
                        <h3 class="font-display font-semibold mb-2">Authorization</h3>
                        <p class="text-sm text-slate-500">Message types 0100 and 0110 carry the authorisation request and the response. The module maps the data elements and encodes the bitmap.</p>
                    </div>
                    <div class="card-feature p-6">
                        <div class="icon-box mb-4"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6"></path></svg></div>
                        <h3 class="font-display font-semibold mb-2">Reversal</h3>
                        <p class="text-sm text-slate-500">Message types 0400 and 0410 reverse an earlier authorisation.</p>
                    </div>
                    <div class="card-feature p-6">
                        <div class="icon-box mb-4"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path></svg></div>
                        <h3 class="font-display font-semibold mb-2">Settlement</h3>
                        <p class="text-sm text-slate-500">Message types 0500 and 0510 carry settlement. In this reference implementation the module approves a settlement request that has an amount.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="One API for Several Payment Rails">
        One API lets you model routing across ACH, Fedwire, RTP, FedNow and SEPA. This is a reference implementation, and nothing is settled in a live scheme.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">Create a Sandbox Account</a>
            <a href="{{ route('developers') }}" class="btn-outline-dark btn-lg">View API Docs</a>
        </x-slot:actions>
    </x-site.cta>

@endsection
