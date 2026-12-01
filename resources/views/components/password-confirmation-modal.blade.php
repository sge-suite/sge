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
                    @if ($passwordErrorName)
                        <flux:input
                            wire:model="{{ $passwordModel }}"
                            label="Sua senha atual"
                            type="password"
                            autocomplete="current-password"
                            required
                            autofocus
                            viewable
                            :error:name="$passwordErrorName"
                        />
                    @else
                        <flux:input
                            wire:model="{{ $passwordModel }}"
                            label="Sua senha atual"
                            type="password"
                            autocomplete="current-password"
                            required
                            autofocus
                            viewable
                        />
                    @endif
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
                    @if ($cancelAction)
                        <flux:button type="button" variant="outline" wire:click="{{ $cancelAction }}">{{ $cancelLabel }}</flux:button>
                    @else
                        <flux:button type="button" variant="outline">{{ $cancelLabel }}</flux:button>
                    @endif
                </flux:modal.close>
                @if ($submit)
                    <flux:button
                        type="submit"
                        :variant="$confirmVariant"
                        :icon="$confirmIcon"
                        wire:loading.attr="disabled"
                        wire:target="{{ $submit }}"
                    >{{ $confirmLabel }}</flux:button>
                @elseif ($action)
                    <flux:button
                        type="submit"
                        :variant="$confirmVariant"
                        :icon="$confirmIcon"
                        x-bind:disabled="submitting"
                    >{{ $confirmLabel }}</flux:button>
                @else
                    <flux:button
                        type="submit"
                        :variant="$confirmVariant"
                        :icon="$confirmIcon"
                    >{{ $confirmLabel }}</flux:button>
                @endif
            </div>
    @if ($submit || $action)
        </form>
    @else
        </div>
    @endif
</flux:modal>
