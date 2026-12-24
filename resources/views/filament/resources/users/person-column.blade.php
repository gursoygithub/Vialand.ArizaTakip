@php($user = $getRecord())
<div style="padding:10px 12px;display:flex;align-items:center;gap:12px;min-width:220px;">
    @include('filament.resources.users.avatar', ['user' => $user, 'size' => 38])
    <span style="min-width:0;line-height:1.35;">
        <span class="text-gray-950 dark:text-white" style="display:block;font-size:.9rem;font-weight:650;">{{ $user->name }}</span>
        @if (filled($user->title))
            <span class="text-gray-500 dark:text-gray-400" style="display:block;font-size:.78rem;">{{ $user->title }}</span>
        @endif
    </span>
</div>
