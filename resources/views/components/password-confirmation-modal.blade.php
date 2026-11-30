@props([
    'title',
    'description' => null,
    'submit' => null,
    'action' => null,
    'method' => 'POST',
    'passwordModel' => null,
    'passwordName' => null,
    'passwordErrorName' => null,
    'showPassword' => true,
    'errorName' => null,
    'cancelLabel' => 'Cancelar',
    'cancelAction' => null,
    'confirmLabel' => 'Confirmar',
    'confirmVariant' => 'danger',
    'confirmIcon' => null,
])

@php
    $cancelAttributes = new \Illuminate\View\ComponentAttributeBag([
        'type' => 'button',
        'variant' => 'outline',
    ]);

    if ($cancelAction) {
        $cancelAttributes = $cancelAttributes->merge(['wire:click' => $cancelAction]);
    }

    $confirmAttributes = new \Illuminate\View\ComponentAttributeBag([
        'type' => 'submit',
        'variant' => $confirmVariant,
    ]);

    if ($confirmIcon) {
        $confirmAttributes = $confirmAttributes->merge(['icon' => $confirmIcon]);
    }

    if ($submit) {
        $confirmAttributes = $confirmAttributes->merge([
            'wire:loading.attr' => 'disabled',
            'wire:target' => $submit,
        ]);
    }

    if ($action) {
        $confirmAttributes = $confirmAttributes->merge(['x-bind:disabled' => 'submitting']);
    }
@endphp

<flux:modal {{ $attributes->class(['md:w-md' => ! $attributes->has('class')]) }}>
    @if ($submit)
        <form wire:submit="{{ $submit }}" class="flex flex-col gap-6">
    @elseif ($action)
        <form method="POST" action="{{ $action }}" class="flex flex-col gap-5" x-data="{ submitting: false }" x-on:submit="submitting = true">
            @csrf
            @if ($method !== 'POST')
                @method($method)
            @endif
    @else
        <div class="flex flex-col gap-6">
    @endif
            <div>
                <flux:heading size="lg" level="2">{{ $title }}</flux:heading>
                @if ($description !== null)
                    <flux:text class="mt-2">{{ $description }}</flux:text>
                @endif
            </div>

            {{ $slot }}

            @if ($showPassword)
                @if ($passwordModel)
                    @php
                        $inputAttributes = new \Illuminate\View\ComponentAttributeBag([
                            'wire:model' => $passwordModel,
                            'label' => 'Sua senha atual',
                            'type' => 'password',
                            'autocomplete' => 'current-password',
                            'required' => true,
                            'autofocus' => true,
                            'viewable' => true,
                        ]);

                        if ($passwordErrorName) {
                            $inputAttributes = $inputAttributes->merge(['error:name' => $passwordErrorName]);
                        }
                    @endphp
                    <flux:input {{ $inputAttributes }} />
                    @if (! $passwordErrorName && $errors->has('current_password') && ! $errors->has($passwordModel))
                        <flux:error name="current_password" />
                    @endif
                @elseif ($passwordName)
                    <flux:input
                        required
                        autofocus
                        viewable
                        type="password"
                        :name="$passwordName"
                        label="Sua senha atual"
                        autocomplete="current-password"
                        :error:name="$passwordErrorName ?? $passwordName"
                    />
                @endif
            @endif

            @if ($errorName)
                <flux:error :name="$errorName" />
            @endif

            {{ $afterPassword ?? '' }}

            <div class="flex flex-wrap justify-end gap-3">
                <flux:modal.close>
                    <flux:button {{ $cancelAttributes }}>{{ $cancelLabel }}</flux:button>
                </flux:modal.close>
                <flux:button {{ $confirmAttributes }}>{{ $confirmLabel }}</flux:button>
            </div>
    @if ($submit || $action)
        </form>
    @else
        </div>
    @endif
</flux:modal>
