{{-- Project override: the unread count is red, like the bell's. --}}
@props([
    'unreadNotificationsCount',
])

<x-filament::modal.heading>
    <span class="relative">
        {{ __('filament-notifications::database.modal.heading') }}

        @if ($unreadNotificationsCount)
            <x-filament::badge
                color="danger"
                size="xs"
                class="absolute -top-1 start-full ms-1 w-max"
            >
                {{ $unreadNotificationsCount }}
            </x-filament::badge>
        @endif
    </span>
</x-filament::modal.heading>
