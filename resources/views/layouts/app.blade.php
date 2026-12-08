<x-layouts::app.sidebar :title="$title ?? null">
    <flux:main id="main-content" tabindex="-1" class="min-w-0 focus:outline-none">
        {{ $slot }}
    </flux:main>
</x-layouts::app.sidebar>
