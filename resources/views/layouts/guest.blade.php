<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $title ?? config('brand.name') }}</title>
        @if($description)
        <meta name="description" content="{{ $description }}">
        @endif
        <link rel="canonical" href="{{ $canonical ?? url()->current() }}">

        @stack('meta')
        @include('partials.favicon')

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])

        <!-- Styles -->
        @livewireStyles

        @include('partials.analytics-consent')
    </head>
    <body class="font-sans text-gray-900 antialiased">
        
        <div class="min-h-screen">
            {{ $slot }}
        </div>

        @if(config('brand.ga_id'))
        <footer class="py-6 text-center text-sm text-gray-500">
            <a href="{{ route('legal.cookies') }}#cookie-settings" data-cookie-settings class="underline hover:text-gray-700">Cookie settings</a>
        </footer>
        @endif

        @livewireScripts
        @stack('scripts')
    </body>
</html>