@blaze(memo: true)

@props(['label', 'value', 'icon', 'description' => null, 'href' => null])

<flux:card {{ $attributes->class(['relative flex min-w-0 items-center justify-between gap-3 p-4', 'hover:border-zinc-300 hover:bg-white/95 focus-within:ring-2 focus-within:ring-brand dark:hover:border-zinc-600 dark:hover:bg-zinc-800/90' => $href !== null]) }}>
    <div class="min-w-0">
        <flux:text size="sm">
            @if ($href)
                <a href="{{ $href }}" wire:navigate class="focus-visible:outline-none">{{ $label }}<span aria-hidden="true" class="absolute inset-0 rounded-xl"></span></a>
            @else
                {{ $label }}
            @endif
        </flux:text>
        <flux:heading size="xl" class="tabular-nums">{{ $value }}</flux:heading>
        @if ($description)
            <flux:text size="sm" class="mt-1">{{ $description }}</flux:text>
        @endif
    </div>
    <div class="flex size-10 shrink-0 items-center justify-center rounded-lg border border-zinc-200/80 bg-brand/10 text-brand dark:border-zinc-700/80">
        <flux:icon :name="$icon" variant="outline" class="size-5" />
    </div>
</flux:card>
