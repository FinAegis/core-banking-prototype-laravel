@extends('layouts.public')

@section('title', 'AI Agent Demo - ' . config('brand.name', 'Zelta'))

@push('styles')
<style>
    @media (prefers-reduced-motion: reduce) {
        #typing-indicator .animate-bounce { animation: none; }
    }
</style>
@endpush

@section('content')
<x-site.hero title="AI Agent Demo">
    <p>This demo lets you talk to the platform's AI agents. It uses test data only.</p>
</x-site.hero>

<section class="site-section bg-slate-50 border-b border-slate-200">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
            <!-- Demo Scenarios -->
            <div class="lg:col-span-1">
                <div class="card-feature p-6">
                    <h3 class="font-display text-lg font-semibold mb-4">Try These Scenarios</h3>
                    <div class="space-y-3">
                        <button onclick="sendPredefinedMessage('What is my account balance?')" class="w-full text-left px-4 py-3 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-lg transition">
                            <div class="font-medium">Account Balance</div>
                            <div class="text-sm text-slate-600">Ask for your balance</div>
                        </button>
                        <button onclick="sendPredefinedMessage('Show me my recent transactions')" class="w-full text-left px-4 py-3 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-lg transition">
                            <div class="font-medium">Transaction History</div>
                            <div class="text-sm text-slate-600">View recent activity</div>
                        </button>
                        <button onclick="sendPredefinedMessage('I want to transfer money')" class="w-full text-left px-4 py-3 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-lg transition">
                            <div class="font-medium">Transfer Money</div>
                            <div class="text-sm text-slate-600">Initiate a transfer</div>
                        </button>
                        <button onclick="sendPredefinedMessage('Get me a quote for BTC to USD')" class="w-full text-left px-4 py-3 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-lg transition">
                            <div class="font-medium">Trading Quote</div>
                            <div class="text-sm text-slate-600">Get exchange rates</div>
                        </button>
                        <button onclick="sendPredefinedMessage('Check my KYC compliance status')" class="w-full text-left px-4 py-3 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-lg transition">
                            <div class="font-medium">Compliance Status</div>
                            <div class="text-sm text-slate-600">Identity check status</div>
                        </button>
                        <button onclick="sendPredefinedMessage('What can you do?')" class="w-full text-left px-4 py-3 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-lg transition">
                            <div class="font-medium">Capabilities</div>
                            <div class="text-sm text-slate-600">See what the agent can do</div>
                        </button>
                    </div>
                </div>

                <div class="notice-demo !p-6 mt-6" role="note">
                    <h3 class="font-display text-lg font-semibold mb-4">Demo Mode Active</h3>
                    <p class="text-sm mb-4">
                        This is a simulated demo environment. It processes no real transactions.
                    </p>
                    <div class="space-y-2 text-sm">
                        <div class="flex items-center">
                            <svg class="w-4 h-4 text-amber-700 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Real agent routing and tool calls</span>
                        </div>
                        <div class="flex items-center">
                            <svg class="w-4 h-4 text-amber-700 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>No authentication required</span>
                        </div>
                        <div class="flex items-center">
                            <svg class="w-4 h-4 text-amber-700 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Test data only</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Chat Interface -->
            <div class="lg:col-span-2">
                <div class="card-elevated h-[600px] flex flex-col">
                    <!-- Chat Header -->
                    <div class="bg-fa-navy text-white px-6 py-4 rounded-t-xl">
                        <h2 class="font-display text-xl font-semibold">AI Financial Assistant</h2>
                        <p class="text-sm text-slate-300">The {{ config('brand.name', 'Zelta') }} AI framework sends each question to the right agent.</p>
                    </div>

                    <!-- Chat Messages -->
                    <div id="chat-messages" class="flex-1 overflow-y-auto p-6 space-y-4">
                        <div class="flex justify-start">
                            <div class="max-w-xs lg:max-w-md">
                                <div class="bg-slate-100 rounded-lg px-4 py-2">
                                    <p class="text-sm">Hello, I am the demo AI assistant. I send each question to a specialised agent for finance, trading, compliance or transfers. What would you like to know?</p>
                                </div>
                                <p class="text-xs text-slate-500 mt-1">General Assistant</p>
                            </div>
                        </div>
                    </div>

                    <!-- Chat Input -->
                    <div class="border-t border-slate-200 px-6 py-4">
                        <div class="flex space-x-2">
                            <input
                                type="text"
                                id="chat-input"
                                class="flex-1 border border-slate-300 rounded-lg px-4 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                placeholder="Type your message..."
                                onkeypress="if(event.key === 'Enter') sendMessage()"
                            >
                            <button
                                id="send-btn"
                                onclick="sendMessage()"
                                class="btn-primary disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                Send
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
let isSending = false;

function sendMessage() {
    const input = document.getElementById('chat-input');
    const message = input.value.trim();

    if (!message || isSending) return;

    addMessage(message, 'user');
    input.value = '';
    setLoading(true);

    fetch('/api/demo/ai-chat', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
        },
        body: JSON.stringify({ message: message }),
    })
    .then(response => {
        if (response.status === 429) {
            throw new Error('Rate limit exceeded. Please wait a moment before trying again.');
        }
        if (!response.ok) {
            throw new Error('Server error. Please try again.');
        }
        return response.json();
    })
    .then(data => {
        addMessage(data.content, 'assistant', {
            confidence: data.confidence,
            tools: data.tools_used || [],
            agents: data.agents_used || [],
            responseTime: data.response_time_ms,
        });
    })
    .catch(error => {
        addMessage(error.message || 'Something went wrong. Please try again.', 'assistant', { error: true });
    })
    .finally(() => {
        setLoading(false);
    });
}

function sendPredefinedMessage(message) {
    document.getElementById('chat-input').value = message;
    sendMessage();
}

function setLoading(loading) {
    isSending = loading;
    const btn = document.getElementById('send-btn');
    const input = document.getElementById('chat-input');
    btn.disabled = loading;
    input.disabled = loading;

    if (loading) {
        addTypingIndicator();
    } else {
        removeTypingIndicator();
    }
}

function addTypingIndicator() {
    const messagesDiv = document.getElementById('chat-messages');
    const indicator = document.createElement('div');
    indicator.id = 'typing-indicator';
    indicator.className = 'flex justify-start';
    indicator.innerHTML = `
        <div class="max-w-xs lg:max-w-md">
            <div class="bg-slate-100 rounded-lg px-4 py-3">
                <div class="flex space-x-1">
                    <div class="w-2 h-2 bg-slate-400 rounded-full animate-bounce" style="animation-delay: 0ms"></div>
                    <div class="w-2 h-2 bg-slate-400 rounded-full animate-bounce" style="animation-delay: 150ms"></div>
                    <div class="w-2 h-2 bg-slate-400 rounded-full animate-bounce" style="animation-delay: 300ms"></div>
                </div>
            </div>
            <p class="text-xs text-slate-500 mt-1">AI is thinking...</p>
        </div>
    `;
    messagesDiv.appendChild(indicator);
    messagesDiv.scrollTop = messagesDiv.scrollHeight;
}

function removeTypingIndicator() {
    const indicator = document.getElementById('typing-indicator');
    if (indicator) indicator.remove();
}

function addMessage(text, sender, metadata = {}) {
    const messagesDiv = document.getElementById('chat-messages');
    const messageDiv = document.createElement('div');
    messageDiv.className = sender === 'user' ? 'flex justify-end' : 'flex justify-start';

    const contentDiv = document.createElement('div');
    contentDiv.className = 'max-w-xs lg:max-w-md';

    const bubbleDiv = document.createElement('div');
    if (sender === 'user') {
        bubbleDiv.className = 'bg-blue-600 text-white rounded-lg px-4 py-2';
    } else if (metadata.error) {
        bubbleDiv.className = 'bg-red-50 border border-red-200 rounded-lg px-4 py-2';
    } else {
        bubbleDiv.className = 'bg-slate-100 rounded-lg px-4 py-2';
    }

    // Render markdown-style bold and line breaks
    const formattedText = text
        .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
        .replace(/\n/g, '<br>');

    const textP = document.createElement('div');
    textP.className = 'text-sm';
    textP.innerHTML = formattedText;

    bubbleDiv.appendChild(textP);
    contentDiv.appendChild(bubbleDiv);

    // Metadata line
    const metaP = document.createElement('p');
    metaP.className = 'text-xs text-slate-500 mt-1';

    if (sender === 'user') {
        metaP.textContent = 'You';
    } else {
        let metaText = (metadata.agents && metadata.agents.length > 0)
            ? metadata.agents.join(', ')
            : 'AI Assistant';

        if (metadata.confidence) {
            metaText += ` · ${(metadata.confidence * 100).toFixed(0)}% confidence`;
        }
        if (metadata.responseTime) {
            metaText += ` · ${metadata.responseTime}ms`;
        }
        metaP.textContent = metaText;
    }

    contentDiv.appendChild(metaP);

    // Tool chips
    if (metadata.tools && metadata.tools.length > 0) {
        const chipDiv = document.createElement('div');
        chipDiv.className = 'flex flex-wrap gap-1 mt-1';
        metadata.tools.forEach(tool => {
            const chip = document.createElement('span');
            chip.className = 'inline-block text-xs bg-slate-100 text-slate-700 px-2 py-0.5 rounded-full';
            chip.textContent = tool;
            chipDiv.appendChild(chip);
        });
        contentDiv.appendChild(chipDiv);
    }

    messageDiv.appendChild(contentDiv);
    messagesDiv.appendChild(messageDiv);
    messagesDiv.scrollTop = messagesDiv.scrollHeight;
}
</script>
@endsection
