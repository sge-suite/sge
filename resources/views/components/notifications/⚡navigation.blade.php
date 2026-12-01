<?php

use App\Support\NotificationInbox;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $affiliationId;

    #[Locked]
    public string $placement = 'sidebar';

    #[Locked]
    public bool $current;

    public function mount(NotificationInbox $inbox, string $placement = 'sidebar'): void
    {
        $this->affiliationId = $inbox->affiliation(auth()->user())->id;
        $this->placement = $placement;
        $this->current = request()->routeIs('notifications.*');
    }

    public function hydrate(NotificationInbox $inbox): void
    {
        $inbox->affiliation(auth()->user(), $this->affiliationId);
    }

    #[On('notifications-updated')]
    public function refreshCount(NotificationInbox $inbox): void
    {
        $inbox->affiliation(auth()->user(), $this->affiliationId);
        unset($this->unreadCount);
    }

    #[Computed]
    public function unreadCount(): int
    {
        return app(NotificationInbox::class)->query(auth()->user(), $this->affiliationId)->unread()->count();
    }
}; ?>

<div>
    @if ($placement === 'navbar')
        <flux:navbar.item :href="route('notifications.index')" :current="$current" :badge="$this->unreadCount ?: null" :aria-label="'Notificações: '.$this->unreadCount.' não lidas'" wire:navigate.hover>
            <x-slot:icon>
                <flux:icon.bell variant="outline" class="size-5" />
                @if ($this->unreadCount > 0)
                    <span aria-hidden="true" class="absolute -top-0.5 -end-0.5 size-1.5 rounded-full bg-red-500"></span>
                @endif
            </x-slot:icon>
            Notificações
        </flux:navbar.item>
    @else
        <flux:sidebar.item :href="route('notifications.index')" :current="$current" :badge="$this->unreadCount ?: null" :aria-label="'Notificações: '.$this->unreadCount.' não lidas'" wire:navigate.hover>
            <x-slot:icon>
                <flux:icon.bell variant="outline" class="size-4" />
                @if ($this->unreadCount > 0)
                    <span aria-hidden="true" class="absolute -top-0.5 -end-0.5 size-1.5 rounded-full bg-red-500"></span>
                @endif
            </x-slot:icon>
            Notificações
        </flux:sidebar.item>
    @endif
</div>
