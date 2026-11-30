<?php

use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;

use App\Models\UserNotification;
use App\Events\NotificationEvent;

new class extends Component
{

    public function markAllAsRead() {
        UserNotification::where('user_id', auth()->user()->id)->update(['is_read' => 1]);

        unset($this->getNotification);

        event(new NotificationEvent());
    }

    #[Computed]
    public function getNotification() {
        return UserNotification::with('notification')
            ->where('user_id', auth()->user()->id)
            ->latest()
            ->get();

    }

    #[Computed]
    public function unreadTotal(): int {
        // Truthiness check instead of `=== 0`, which fails when is_read
        // is cast to boolean or returned as a string.
        return $this->getNotification->reject(fn ($n) => $n->is_read)->count();
    }

    #[On('echo:notification-event,.NotificationEvent')]
    public function reloadNotification() {
        unset($this->getNotification);
        unset($this->unreadTotal);
    }

    public function render() {
        $role = auth()->user()->role;

        return $this->view()->layout('layouts.' . $role . '-layout');
    }
};
?>

<div wire:poll.60s>
    <div class="flex items-center mb-6">
        <div class="flex-1 flex items-center gap-2">
            <flux:heading size="xl" class="font-primary">Notifications</flux:heading>

            @if ($this->unreadTotal > 0)
                <flux:badge color="blue" size="sm" class="font-secondary">{{ $this->unreadTotal }} Unread</flux:badge>
            @elseif ($this->getNotification->isEmpty())
            @else
                <flux:badge color="zinc" size="sm" class="font-secondary">All read</flux:badge>
            @endif
        </div>

        <div>
            @if ($this->getNotification->isNotEmpty())
                <x-button size="sm" wire:click="markAllAsRead">Mark all as read </x-button>
            @endif
        </div>

    </div>

    <div>
        @forelse ($this->getNotification as $notification)

            <x-notification-container :notification_id="$notification->id" href="/notification/{{ $notification->id }}" wire:key="notification-{{ $notification->id }}">
                <div class="relative inline-block shrink-0">
                    {{-- Red dot on the top-left corner of the icon: unread only --}}
                    @unless ($notification->is_read)
                        <span class="absolute -top-1 -left-1 z-10 block h-2.5 w-2.5 rounded-full bg-danger dark:bg-dark-danger ring-2 ring-white dark:ring-dark-surface" aria-label="Unread"></span>
                    @endunless

                    @if ($notification->notification?->type === 'Rental')
                        <flux:icon.truck class="h-5 w-5 text-primary dark:text-white {{ $notification->is_read ? 'opacity-60' : '' }}" />
                    @elseif ($notification->is_read)
                        {{-- Read: open envelope --}}
                        <flux:icon.envelope-open class="h-5 w-5 text-primary dark:text-white opacity-60" />
                    @else
                        {{-- Unread: closed envelope --}}
                        <flux:icon.envelope class="h-5 w-5 text-primary dark:text-white" />
                    @endif
                </div>

                <div class="flex-1 min-w-0">
                    <x-text color="blue" variant="strong" class="font-secondary text-light-txt-primary dark:text-dark-txt-primary">
                        {{ $notification->notification?->title ?? 'No Title' }}
                    </x-text>

                    <div class="flex items-center" >
                        <x-text class="flex-1 font-secondary text-xs text-light-txt-muted dark:text-dark-txt-muted mt-0.5 leading-snug truncate">
                            {{ $notification->notification?->message ?? 'No message content available.' }}
                        </x-text>

                        <div class="flex items-center gap-2 mt-1.5">
                            <span class="font-secondary text-xs text-light-txt-muted dark:text-dark-txt-muted flex items-center gap-1">
                                {{ $notification->created_at->format('F d, Y') }}
                            </span>
                        </div>
                    </div>
                </div>
            </x-notification-container>
        @empty

        <flux:card>
            <flux:text class="font-secondary text-light-txt-muted dark:text-dark-txt-muted">There's no notification yet.</flux:text>
        </flux:card>

        @endforelse

    </div>
</div>