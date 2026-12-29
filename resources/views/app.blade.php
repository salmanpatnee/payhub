<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" style="color-scheme: light">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Light mode is forced: the app has no dark theme in use. --}}
        <meta name="color-scheme" content="light only">

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: oklch(0.145 0 0);
            }
        </style>

        {{-- The folder PayHub is served from ("/payhub"), empty at the top of a domain. A meta tag, not an inline script, because the production CSP blocks inline scripts. Read by resources/js/lib/basePath.ts. --}}
        <meta name="app-base" content="{{ request()->getBasePath() }}">

        {{-- No page shows the PayHub name or icon in the browser tab. The blank icon also stops the browser asking for /favicon.ico. --}}
        <link rel="icon" href="data:,">

        {!! \App\Support\GuestFonts::tags($page) !!}

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ \App\Support\GuestPage::matches($page['component']) ? \App\Support\GuestPage::title($page) : 'Loading' }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
