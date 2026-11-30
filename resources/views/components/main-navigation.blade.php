<!-- Navigation -->
<nav class="bg-white/95 backdrop-blur-sm border-b border-gray-100">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between h-16">
            <div class="flex items-center">
                <a href="/" class="flex items-center">
                    <span class="text-2xl font-bold">
                        @if(config('brand.show_promo_pages'))
                            <span class="text-indigo-600">Fin</span><span class="text-purple-600">Aegis</span>
                        @else
                            <span class="text-indigo-600">{{ config('brand.name', 'Zelta') }}</span>
                        @endif
                    </span>
                </a>
            </div>
            
            <div class="hidden md:flex items-center space-x-8">
                <a href="/" class="text-gray-600 hover:text-gray-900 font-medium {{ request()->is('/') ? 'text-gray-900' : '' }}">Home</a>
                <a href="/platform" class="text-gray-600 hover:text-gray-900 font-medium {{ request()->is('platform*') ? 'text-gray-900' : '' }}">Platform</a>
                @if(config('brand.show_promo_pages'))
                <a href="/gcu" class="text-gray-600 hover:text-gray-900 font-medium {{ request()->is('gcu*') ? 'text-gray-900' : '' }}">GCU demo</a>
                @endif
                <a href="/developers" class="text-gray-600 hover:text-gray-900 font-medium {{ request()->is('developers*') ? 'text-gray-900' : '' }}">Developers</a>
                <a href="/pricing" class="text-gray-600 hover:text-gray-900 font-medium {{ request()->is('pricing') ? 'text-gray-900' : '' }}">Pricing</a>
            </div>
            
            <div class="flex items-center space-x-4">
                @if (Route::has('login'))
                    @auth
                        <a href="{{ url('/dashboard') }}" class="text-gray-600 hover:text-gray-900 font-medium">Dashboard</a>
                    @else
                        <a href="{{ route('login') }}" class="text-gray-600 hover:text-gray-900 font-medium">Log in</a>
                        @if (Route::has('register'))
                            <a href="{{ route('register') }}" class="bg-indigo-600 text-white px-4 py-2 rounded-lg font-medium hover:bg-indigo-700 transition">Get Started</a>
                        @endif
                    @endauth
                @endif
            </div>
        </div>
    </div>
</nav>