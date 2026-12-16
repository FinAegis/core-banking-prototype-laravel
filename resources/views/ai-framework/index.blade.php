@extends('layouts.public')

@section('title', 'AI Agent Framework | ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'AI Agent Framework | ' . config('brand.name', 'Zelta'),
        'description' => 'The ' . config('brand.name', 'Zelta') . ' AI agent framework connects large language models to banking workflows. It includes agents, workflows, a tool registry and a Model Context Protocol server, and it records every agent action as an event.',
        'keywords' => 'AI agents, financial automation, large language models, Model Context Protocol, banking workflows, event sourcing, sagas, human approval',
    ])

    <script type="application/ld+json">
    {
        "@@context": "https://schema.org",
        "@@type": "SoftwareApplication",
        "name": "{{ config('brand.name', 'Zelta') }} AI Agent Framework",
        "applicationCategory": "FinancialApplication",
        "operatingSystem": "Web",
        "description": "Open-source AI agent framework that connects large language models to banking workflows, with event-sourced records of every agent action",
        "offers": {
            "@@type": "Offer",
            "availability": "https://schema.org/InStock",
            "price": "0",
            "priceCurrency": "USD"
        },
        "featureList": [
            "OpenAI and Anthropic Claude providers with fallback",
            "Event-Sourced Architecture",
            "Workflows with human approval and compensation",
            "Pinecone vector database adapter",
            "Multi-agent coordination",
            "Model Context Protocol tool server"
        ]
    }
    </script>
@endsection

@section('content')

    <x-site.hero title="AI Agent Framework">
        <p>
            The framework lets AI agents work with banking data and operations. It includes agents, workflows, a tool registry and a Model Context Protocol server. Every agent action is recorded as an event.
        </p>
        <x-slot:actions>
            <a href="{{ route('demo.ai-agent') }}" class="btn-primary btn-lg">
                Try the Demo
            </a>
            <a href="/api/documentation" class="btn-outline btn-lg">
                View API Docs
            </a>
        </x-slot:actions>
    </x-site.hero>

    <!-- Key Capabilities -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="What the Framework Includes">
                The framework connects large language models to banking workflows. Each step is recorded, and risky steps can wait for a person to approve them.
            </x-site.section-head>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
                <!-- Multi-LLM Support -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-3">Several Model Providers</h3>
                    <p class="text-slate-600 mb-4">
                        The framework has providers for OpenAI and Anthropic Claude. If the primary provider fails, the request goes to the fallback provider.
                    </p>
                    <p class="text-xs text-slate-500 mb-4">These are integration adapters for third-party APIs. No partnership or endorsement is implied.</p>
                    <div class="flex flex-wrap gap-2">
                        <span class="badge badge-neutral">OpenAI</span>
                        <span class="badge badge-neutral">Claude</span>
                        <span class="badge badge-neutral">Custom Providers</span>
                    </div>
                </div>

                <!-- Event Sourcing -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-3">Event-Sourced Architecture</h3>
                    <p class="text-slate-600 mb-4">
                        Every AI interaction is stored as an event. The record helps with audits, debugging and later analysis.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <span class="badge badge-neutral">Audit Trail</span>
                        <span class="badge badge-neutral">Compliance</span>
                        <span class="badge badge-neutral">Analytics</span>
                    </div>
                </div>

                <!-- Workflow Automation -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-3">Workflows</h3>
                    <p class="text-slate-600 mb-4">
                        A workflow runs several steps in order. A step can ask a model for a decision or wait for a person to approve it, and a failed step undoes the earlier ones.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <span class="badge badge-neutral">Sagas</span>
                        <span class="badge badge-neutral">Activities</span>
                        <span class="badge badge-neutral">Compensation</span>
                    </div>
                </div>

                <!-- Vector Search -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-3">Semantic Search</h3>
                    <p class="text-slate-600 mb-4">
                        The framework includes a Pinecone adapter for a vector database. It stores text embeddings and finds texts with a similar meaning.
                    </p>
                    <p class="text-xs text-slate-500 mb-4">This is an integration adapter for a third-party API. No partnership or endorsement is implied.</p>
                    <div class="flex flex-wrap gap-2">
                        <span class="badge badge-neutral">Pinecone</span>
                        <span class="badge badge-neutral">Embeddings</span>
                        <span class="badge badge-neutral">Similarity Search</span>
                    </div>
                </div>

                <!-- Real-time Processing -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-3">Streaming and Limits</h3>
                    <p class="text-slate-600 mb-4">
                        The Claude provider can stream an answer while the model writes it. Redis caching and rate limits keep the load on the model providers under control.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <span class="badge badge-neutral">Streaming</span>
                        <span class="badge badge-neutral">Redis Cache</span>
                        <span class="badge badge-neutral">Rate Limits</span>
                    </div>
                </div>

                <!-- Compliance Ready -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-3">Traceable Decisions</h3>
                    <p class="text-slate-600 mb-4">
                        Each AI decision is stored with its reasoning and a confidence score. A reviewer can see later how the decision was made.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <span class="badge badge-neutral">Reasoning</span>
                        <span class="badge badge-neutral">Explainable</span>
                        <span class="badge badge-neutral">Confidence Scores</span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Architecture Overview -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Architecture">
                The framework uses domain-driven design, event sourcing and sagas. These patterns keep long multi-step operations consistent.
            </x-site.section-head>

            <div class="card-feature p-8">
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-12">
                    <!-- Architecture Diagram -->
                    <div>
                        <h3 class="font-display text-2xl font-semibold mb-6">System Architecture</h3>
                        <div class="space-y-4">
                            <div>
                                <div class="flex items-start">
                                    <span class="step-num mr-4">1</span>
                                    <div>
                                        <h4 class="font-semibold mb-2">API Layer</h4>
                                        <p class="text-slate-600">Apps and agents reach the framework through the REST API.</p>
                                    </div>
                                </div>
                            </div>
                            <div>
                                <div class="flex items-start">
                                    <span class="step-num mr-4">2</span>
                                    <div>
                                        <h4 class="font-semibold mb-2">AI Orchestration Layer</h4>
                                        <p class="text-slate-600">This layer sends each request to the primary model provider. It switches to the fallback provider when the first one fails.</p>
                                    </div>
                                </div>
                            </div>
                            <div>
                                <div class="flex items-start">
                                    <span class="step-num mr-4">3</span>
                                    <div>
                                        <h4 class="font-semibold mb-2">Event Store</h4>
                                        <p class="text-slate-600">Every AI interaction and decision is stored as an event that cannot be changed.</p>
                                    </div>
                                </div>
                            </div>
                            <div>
                                <div class="flex items-start">
                                    <span class="step-num mr-4">4</span>
                                    <div>
                                        <h4 class="font-semibold mb-2">Vector Database</h4>
                                        <p class="text-slate-600">The vector database adapter stores embeddings for semantic search.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Key Technologies -->
                    <div>
                        <h3 class="font-display text-2xl font-semibold mb-6">Technology Stack</h3>
                        <div class="space-y-6">
                            <div>
                                <h4 class="font-semibold mb-3">AI & Machine Learning</h4>
                                <div class="flex flex-wrap gap-2">
                                    <span class="badge badge-neutral">OpenAI Integration</span>
                                    <span class="badge badge-neutral">Anthropic Claude</span>
                                    <span class="badge badge-neutral">Model Context Protocol</span>
                                    <span class="badge badge-neutral">Vector Store</span>
                                </div>
                            </div>
                            <div>
                                <h4 class="font-semibold mb-3">Infrastructure</h4>
                                <div class="flex flex-wrap gap-2">
                                    <span class="badge badge-neutral">Laravel</span>
                                    <span class="badge badge-neutral">Redis</span>
                                    <span class="badge badge-neutral">PostgreSQL</span>
                                    <span class="badge badge-neutral">Event Sourcing</span>
                                </div>
                            </div>
                            <div>
                                <h4 class="font-semibold mb-3">Orchestration</h4>
                                <div class="flex flex-wrap gap-2">
                                    <span class="badge badge-neutral">Laravel Workflow</span>
                                    <span class="badge badge-neutral">Sagas</span>
                                    <span class="badge badge-neutral">Activities</span>
                                    <span class="badge badge-neutral">Child Workflows</span>
                                </div>
                            </div>
                            <div>
                                <h4 class="font-semibold mb-3">Monitoring & Security</h4>
                                <div class="flex flex-wrap gap-2">
                                    <span class="badge badge-neutral">Horizon</span>
                                    <span class="badge badge-neutral">OpenTelemetry</span>
                                    <span class="badge badge-neutral">Encryption</span>
                                    <span class="badge badge-neutral">Rate Limiting</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Use Cases -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Implemented AI Workflows">
                These reference workflows use event sourcing, sagas and the tool registry.
            </x-site.section-head>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-12">
                <!-- Customer Service -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-6">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-4l-4 4z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-semibold">Customer Service Workflow</h3>
                    </div>
                    <p class="text-slate-600 mb-4">
                        CustomerServiceWorkflow answers banking questions with the help of the tools. When the model is not confident enough, it asks a person to approve the answer.
                    </p>
                    <ul class="space-y-2 text-slate-600">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Automated answers
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Intent recognition
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Hand-over to a person
                        </li>
                    </ul>
                </div>

                <!-- Risk Assessment -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-6">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-semibold">Risk Assessment Saga</h3>
                    </div>
                    <p class="text-slate-600 mb-4">
                        RiskAssessmentSaga runs FraudDetectionWorkflow and CreditRiskWorkflow. If a step fails, the saga undoes the earlier steps.
                    </p>
                    <ul class="space-y-2 text-slate-600">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Fraud detection workflows
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Identity and anti-money laundering checks
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Risk scoring models
                        </li>
                    </ul>
                </div>

                <!-- Document Processing -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-6">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-semibold">Trading Agent Workflow</h3>
                    </div>
                    <p class="text-slate-600 mb-4">
                        TradingAgentWorkflow analyses the market with technical indicators and generates a strategy. It executes a trade only when the confidence is high enough.
                    </p>
                    <ul class="space-y-2 text-slate-600">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Relative strength index and moving average convergence divergence
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Momentum and mean reversion strategies
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Value at risk calculation
                        </li>
                    </ul>
                </div>

                <!-- Trading Assistant -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-6">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18M4 4h16v12a1 1 0 01-1 1H5a1 1 0 01-1-1V4z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-semibold">Compliance Workflow</h3>
                    </div>
                    <p class="text-slate-600 mb-4">
                        ComplianceWorkflow runs identity checks and anti-money laundering screening through the tools. It records each step for the audit trail.
                    </p>
                    <ul class="space-y-2 text-slate-600">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            KycTool for identity checks
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            AmlScreeningTool for anti-money laundering screening
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Audit trail generation
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Interactive Demo -->
    <section id="demo" class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Try It Live">
                The demo shows an AI agent working on test data.
            </x-site.section-head>

            <div class="card-feature !p-8">
                <div>
                    <h3 class="font-display text-2xl font-semibold mb-4">Talk to the Demo Agent</h3>
                    <p class="text-slate-600 mb-8 max-w-2xl">
                        The demo shows how an AI agent handles common banking requests. You can ask about balances, transactions and transfers.
                    </p>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-8">
                        <div class="bg-slate-50 rounded-lg p-4">
                            <svg class="w-6 h-6 text-blue-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-4l-4 4z"></path>
                            </svg>
                            <h4 class="font-semibold">Natural Language</h4>
                            <p class="text-sm text-slate-600">You can write in plain language.</p>
                        </div>
                        <div class="bg-slate-50 rounded-lg p-4">
                            <svg class="w-6 h-6 text-blue-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                            </svg>
                            <h4 class="font-semibold">Context</h4>
                            <p class="text-sm text-slate-600">The agent recognises what you ask for.</p>
                        </div>
                        <div class="bg-slate-50 rounded-lg p-4">
                            <svg class="w-6 h-6 text-blue-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                            </svg>
                            <h4 class="font-semibold">Tools</h4>
                            <p class="text-sm text-slate-600">The agent answers with the banking tools.</p>
                        </div>
                    </div>
                    <a href="{{ route('demo.ai-agent') }}" class="btn-primary">
                        Open the Demo
                    </a>
                    <p class="text-sm text-slate-500 mt-4">
                        The demo uses test data. You do not need to sign in.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- Advanced Features -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="More Capabilities">
                These parts of the framework handle more complex operations.
            </x-site.section-head>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
                <!-- Multi-Agent Coordination -->
                <div class="card-feature p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-2">Multi-Agent Coordination</h3>
                    <p class="text-slate-600 mb-4">
                        The coordination service runs several agents on one task. When their answers differ, it settles the conflict with a vote weighted by each agent's confidence.
                    </p>
                    <ul class="text-sm text-slate-500 space-y-1">
                        <li>• Agent registry and discovery</li>
                        <li>• Task delegation</li>
                        <li>• Consensus building</li>
                    </ul>
                </div>

                <!-- Human-in-the-Loop -->
                <div class="card-feature p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-2">Human-in-the-Loop</h3>
                    <p class="text-slate-600 mb-4">
                        HumanInTheLoopWorkflow sends a decision to a person when the confidence is too low or the amount is too high. Both limits can be configured.
                    </p>
                    <ul class="text-sm text-slate-500 space-y-1">
                        <li>• Confidence thresholds</li>
                        <li>• Value-based escalation</li>
                        <li>• Approval workflows</li>
                    </ul>
                </div>

                <!-- MCP Tool Integration -->
                <div class="card-feature p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 4a2 2 0 114 0v1a1 1 0 001 1h3a1 1 0 011 1v3a1 1 0 01-1 1h-1a2 2 0 100 4h1a1 1 0 011 1v3a1 1 0 01-1 1h-3a1 1 0 01-1-1v-1a2 2 0 10-4 0v1a1 1 0 01-1 1H7a1 1 0 01-1-1v-3a1 1 0 00-1-1H4a2 2 0 110-4h1a1 1 0 001-1V7a1 1 0 011-1h3a1 1 0 001-1V4z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-2">Tool Registry</h3>
                    <p class="text-slate-600 mb-4">
                        The tool registry holds 24 banking tools for the platform's own agents. The public Model Context Protocol catalog has {{ count((array) config('mcp.tools')) }} tools for outside agents. On the public server at mcp.zelta.app, the tools that move money inside the platform are switched off.
                    </p>
                    <ul class="text-sm text-slate-500 space-y-1">
                        <li>• Account and balance tools</li>
                        <li>• Transaction tools</li>
                        <li>• Identity and anti-money laundering tools</li>
                    </ul>
                </div>

                <!-- Event Sourcing -->
                <div class="card-feature p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-2">AI Event Sourcing</h3>
                    <p class="text-slate-600 mb-4">
                        AIInteractionAggregate records every request to a language model and every answer. The records form an audit trail for reviews and analytics.
                    </p>
                    <p class="text-sm text-slate-500">Each request and answer is stored as an event. Reviewers can trace every decision later.</p>
                </div>

                <!-- Technical Analysis -->
                <div class="card-feature p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18M4 4h16v12a1 1 0 01-1 1H5a1 1 0 01-1-1V4z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-2">Technical Analysis</h3>
                    <p class="text-slate-600 mb-4">
                        Workflow activities calculate technical indicators and recognise price patterns. Other activities generate trading strategies from the results.
                    </p>
                    <ul class="text-sm text-slate-500 space-y-1">
                        <li>• CalculateRSIActivity</li>
                        <li>• CalculateMACDActivity</li>
                        <li>• CalculateVaRActivity</li>
                    </ul>
                </div>

                <!-- Saga Orchestration -->
                <div class="card-feature p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-2">Saga Pattern</h3>
                    <p class="text-slate-600 mb-4">
                        A saga runs a long operation as a series of steps. When a step fails, compensation handlers undo the earlier steps, so the data stays consistent.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- MCP Integration Section -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Model Context Protocol (MCP)">
                The Model Context Protocol is an open standard. It lets an AI model use banking tools through one common interface.
            </x-site.section-head>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-12">
                <!-- MCP Overview -->
                <div>
                    <h3 class="font-display text-2xl font-semibold mb-6">How MCP Works</h3>
                    <div class="space-y-4">
                        <div class="card-feature p-6">
                            <h4 class="font-semibold text-lg mb-2">1. Tool Discovery</h4>
                            <p class="text-slate-600">
                                An agent asks the server for its list of tools. The list covers account operations, payments, transactions and exchange quotes.
                            </p>
                        </div>
                        <div class="card-feature p-6">
                            <h4 class="font-semibold text-lg mb-2">2. Resources</h4>
                            <p class="text-slate-600">
                                The server also offers resources, such as the user's profile, balances and recent transactions. The agent sees only what the user's token allows.
                            </p>
                        </div>
                        <div class="card-feature p-6">
                            <h4 class="font-semibold text-lg mb-2">3. Tool Execution</h4>
                            <p class="text-slate-600">
                                The agent then calls a tool. The server checks the input, the token scope and the spending limit before it runs the tool, and it logs the call.
                            </p>
                        </div>
                        <div class="card-feature p-6">
                            <h4 class="font-semibold text-lg mb-2">4. Result</h4>
                            <p class="text-slate-600">
                                The tool returns a structured result. The agent uses it to answer the user.
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Available Tools -->
                <div>
                    <h3 class="font-display text-2xl font-semibold mb-6">Tools in the Registry</h3>
                    <div class="card-feature p-6">
                        <div class="grid grid-cols-1 gap-4">
                            <!-- Account Tools -->
                            <div>
                                <h4 class="font-semibold">Account Management</h4>
                                <p class="text-sm text-slate-600">account.balance, account.create, account.deposit, account.withdraw</p>
                            </div>
                            <!-- Transaction Tools -->
                            <div>
                                <h4 class="font-semibold">Payments and Transactions</h4>
                                <p class="text-sm text-slate-600">payment.transfer, payment.status, transactions.query, transactions.spending_analysis</p>
                            </div>
                            <!-- Compliance Tools -->
                            <div>
                                <h4 class="font-semibold">Compliance</h4>
                                <p class="text-sm text-slate-600">compliance.kyc, compliance.aml_screening</p>
                            </div>
                            <!-- Analytics Tools -->
                            <div>
                                <h4 class="font-semibold">Agent Payments</h4>
                                <p class="text-sm text-slate-600">agent_protocol.payment, agent_protocol.escrow, agent_protocol.mandate, x402.payment, mpp.payment</p>
                            </div>
                            <!-- Trading Tools -->
                            <div>
                                <h4 class="font-semibold">Exchange</h4>
                                <p class="text-sm text-slate-600">exchange.quote, exchange.trade, exchange.liquidity_pool</p>
                            </div>
                        </div>

                        <div class="mt-6 p-4 bg-slate-50 border border-slate-200 rounded-lg">
                            <p class="text-sm text-slate-700">
                                On the public server, every tool call needs an OAuth token with the right scope. Calls are rate limited and logged.
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Code Example -->
            <div class="card-feature mt-12 p-6">
                <h3 class="font-display text-xl font-semibold mb-4">MCP Tool Implementation Example</h3>
                <div class="bg-slate-900 rounded-xl p-4 overflow-x-auto">
                    <pre class="text-sm"><code class="language-json text-slate-300"><span class="text-slate-500">// MCP Tool Definition</span>
{
  <span class="text-yellow-400">"name"</span>: <span class="text-green-400">"account.balance"</span>,
  <span class="text-yellow-400">"description"</span>: <span class="text-green-400">"Retrieve the current balance for a user's account"</span>,
  <span class="text-yellow-400">"parameters"</span>: {
    <span class="text-yellow-400">"account_id"</span>: {
      <span class="text-yellow-400">"type"</span>: <span class="text-green-400">"string"</span>,
      <span class="text-yellow-400">"description"</span>: <span class="text-green-400">"The account identifier"</span>,
      <span class="text-yellow-400">"required"</span>: <span class="text-pink-400">true</span>
    },
    <span class="text-yellow-400">"currency"</span>: {
      <span class="text-yellow-400">"type"</span>: <span class="text-green-400">"string"</span>,
      <span class="text-yellow-400">"description"</span>: <span class="text-green-400">"Currency code (USD, EUR, GCU)"</span>,
      <span class="text-yellow-400">"default"</span>: <span class="text-green-400">"USD"</span>
    }
  },
  <span class="text-yellow-400">"returns"</span>: {
    <span class="text-yellow-400">"balance"</span>: <span class="text-green-400">"number"</span>,
    <span class="text-yellow-400">"currency"</span>: <span class="text-green-400">"string"</span>,
    <span class="text-yellow-400">"available"</span>: <span class="text-green-400">"number"</span>,
    <span class="text-yellow-400">"pending"</span>: <span class="text-green-400">"number"</span>
  }
}</code></pre>
                </div>
            </div>
        </div>
    </section>

    <!-- Integration Guide -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Integration">
                This example sends one message to the AI agent service.
            </x-site.section-head>

            <div class="max-w-4xl">
                <!-- Code Example -->
                <div class="bg-slate-900 rounded-xl p-6 overflow-x-auto">
                    <pre class="text-sm"><code class="language-php text-slate-300"><span class="text-slate-500">// Resolve the AI agent service</span>
<span class="text-purple-400">$agent</span> = <span class="text-cyan-400">app</span>(<span class="text-green-400">AIAgentService</span>::<span class="text-blue-400">class</span>);

<span class="text-slate-500">// Send a message to the AI agent</span>
<span class="text-purple-400">$response</span> = <span class="text-purple-400">$agent</span>-><span class="text-cyan-400">chat</span>(
    <span class="text-orange-400">message:</span> <span class="text-yellow-400">'Analyze my spending patterns'</span>,
    <span class="text-orange-400">conversationId:</span> (<span class="text-blue-400">string</span>) <span class="text-green-400">Str</span>::<span class="text-cyan-400">uuid</span>(),
    <span class="text-orange-400">userId:</span> <span class="text-cyan-400">auth</span>()-><span class="text-cyan-400">id</span>(),
);

<span class="text-slate-500">// The response holds the answer, a confidence score and the tools used</span>
<span class="text-blue-400">echo</span> <span class="text-purple-400">$response</span>[<span class="text-yellow-400">'content'</span>];
<span class="text-blue-400">echo</span> <span class="text-purple-400">$response</span>[<span class="text-yellow-400">'confidence'</span>];</code></pre>
                </div>

                <div class="mt-8 grid grid-cols-1 md:grid-cols-3 gap-6">
                    <a href="/api/documentation" class="card-feature p-6">
                        <div class="icon-box mb-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path>
                            </svg>
                        </div>
                        <h3 class="font-display font-semibold mb-2">API Documentation</h3>
                        <p class="text-sm text-slate-600">The API reference describes the endpoints.</p>
                    </a>

                    <a href="{{ route('developers.show', 'sdks') }}" class="card-feature p-6">
                        <div class="icon-box mb-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path>
                            </svg>
                        </div>
                        <h3 class="font-display font-semibold mb-2">Client Libraries</h3>
                        <p class="text-sm text-slate-600">Client libraries for JavaScript, PHP and Python.</p>
                    </a>

                    <a href="{{ route('support.guides') }}" class="card-feature p-6">
                        <div class="icon-box mb-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display font-semibold mb-2">Tutorials & Guides</h3>
                        <p class="text-sm text-slate-600">Guides for the sandbox and for local setup.</p>
                    </a>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Try the AI Framework">
        Create a free sandbox account to try the agents on test data. You can also email us with questions.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Create Sandbox Account
            </a>
            <a href="mailto:{{ config('brand.support_email') }}" class="btn-outline-dark btn-lg">
                Email Us
            </a>
        </x-slot:actions>
    </x-site.cta>

@endsection
