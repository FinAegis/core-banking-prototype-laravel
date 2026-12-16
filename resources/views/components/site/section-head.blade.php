{{--
    Heading of a page section: an h2 and an optional lead, left-aligned as
    on the home page.

    <x-site.section-head title="How it works">
        One or two sentences that introduce the section.
    </x-site.section-head>

    Props: title (plain text, write "&" not "&amp;"), dark (true on a navy
    band), id (optional anchor on the h2). Extra classes, such as a
    different bottom margin, go on the wrapper.
--}}
@props(['title' => null, 'dark' => false, 'id' => null])

<div {{ $attributes->class(['site-section-head']) }}>
    <h2 @if ($id) id="{{ $id }}" @endif @class(['site-h2', 'text-white' => $dark])>{{ $title }}</h2>
    @if (trim((string) $slot) !== '')
        <div @class(['mt-5 site-lead space-y-4', 'text-slate-300' => $dark])>{{ $slot }}</div>
    @endif
</div>
