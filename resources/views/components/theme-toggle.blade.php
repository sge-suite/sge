@props([
    'position' => 'bottom',
    'align' => 'end',
])

<flux:tooltip :position="$position" :align="$align" x-data="{
    order: ['light', 'dark', 'system'],
    labels: { light: 'Claro', dark: 'Escuro', system: 'Sistema' },
    get current() {
        return this.order.includes($flux.appearance) ? $flux.appearance : 'system';
    },
    cycle() {
        const idx = this.order.indexOf(this.current);
        const next = this.order[(idx + 1) % this.order.length];
        document.documentElement.dataset.theme = next;
        $flux.appearance = next;
    }
}">
    <button
        type="button"
        data-theme-toggle
        x-on:click="cycle()"
        x-bind:aria-label="'Alternar tema (atual: ' + labels[current] + ')'"
        {{ $attributes->class('relative inline-flex size-8 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-zinc-200 bg-white text-zinc-500 shadow-2xs hover:border-zinc-300 hover:bg-zinc-50 hover:text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-400 dark:hover:border-zinc-600 dark:hover:bg-zinc-700/60 dark:hover:text-zinc-100') }}
    >
        <flux:icon.sun variant="outline" data-theme-icon="light" class="absolute size-4" aria-hidden="true" />
        <flux:icon.moon variant="outline" data-theme-icon="dark" class="absolute size-4" aria-hidden="true" />
        <flux:icon.computer-desktop variant="outline" data-theme-icon="system" class="absolute size-4" aria-hidden="true" />
    </button>

    <flux:tooltip.content x-text="'Tema: ' + labels[current]" />
</flux:tooltip>
