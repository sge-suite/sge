@props([
    'sidebar' => false,
])

@if($sidebar)
    <flux:sidebar.brand name="Gestão de Estágios" {{ $attributes->class('px-0! [&>div:last-child]:overflow-visible [&>div:last-child]:text-[13px]') }}>
        <x-slot name="logo" class="flex size-8 items-center justify-center rounded-md!">
            <x-app-logo-icon class="size-8" />
        </x-slot>
    </flux:sidebar.brand>
@else
    <flux:brand :name="config('app.name', 'SGE')" {{ $attributes }}>
        <x-slot name="logo" class="flex size-8 items-center justify-center rounded-md!">
            <x-app-logo-icon class="size-8" />
        </x-slot>
    </flux:brand>
@endif
