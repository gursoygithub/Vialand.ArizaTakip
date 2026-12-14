{{-- Project override of filament-notifications::components.database.modal.index:
     unread notifications are tinted with a thick bar, not only a thin line. --}}
@props([
    'notifications',
    'unreadNotificationsCount',
])

<style>
    .tps-notification-unread { background-color: rgba(var(--primary-500), 0.08); }
    .dark .tps-notification-unread { background-color: rgba(var(--primary-400), 0.12); }
    .tps-notification-unread::before { content: ''; position: absolute; inset-inline-start: 0; top: 0; height: 100%; width: 4px; background-color: rgb(var(--primary-600)); }
    .tps-notification-read { opacity: 0.7; }
</style>

@php
    use Filament\Support\Enums\Alignment;

    $hasNotifications = $notifications->count();
    $isPaginated = $notifications instanceof \Illuminate\Contracts\Pagination\Paginator && $notifications->hasPages();
@endphp

<x-filament::modal
    :alignment="$hasNotifications ? null : Alignment::Center"
    close-button
    :description="$hasNotifications ? null : __('filament-notifications::database.modal.empty.description')"
    :heading="$hasNotifications ? null : __('filament-notifications::database.modal.empty.heading')"
    :icon="$hasNotifications ? null : 'heroicon-o-bell-slash'"
    :icon-alias="$hasNotifications ? null : 'notifications::database.modal.empty-state'"
    :icon-color="$hasNotifications ? null : 'gray'"
    id="database-notifications"
    slide-over
    :sticky-header="$hasNotifications"
    width="md"
>
    @if ($hasNotifications)
        <x-slot name="header">
            <div>
                <x-filament-notifications::database.modal.heading
                    :unread-notifications-count="$unreadNotificationsCount"
                />

                <x-filament-notifications::database.modal.actions
                    :notifications="$notifications"
                    :unread-notifications-count="$unreadNotificationsCount"
                />
            </div>
        </x-slot>

        <div
            @class([
                '-mx-6 -mt-6 divide-y divide-gray-200 dark:divide-white/10',
                '-mb-6' => ! $isPaginated,
                'border-b border-gray-200 dark:border-white/10' => $isPaginated,
            ])
        >
            @foreach ($notifications as $notification)
                {{-- Unread ones stand out (tinted, thick bar); read ones step back. --}}
                <div @class(['relative', 'tps-notification-unread' => $notification->unread(), 'tps-notification-read' => ! $notification->unread()])>
                    {{ $this->getNotification($notification)->inline() }}
                </div>
            @endforeach
        </div>

        @if ($isPaginated)
            <x-slot name="footer">
                <x-filament::pagination :paginator="$notifications" />
            </x-slot>
        @endif
    @endif
</x-filament::modal>
