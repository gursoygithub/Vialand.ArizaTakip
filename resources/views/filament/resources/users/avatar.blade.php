{{-- Initials of a person, with a green dot while they are online. --}}
@props(['user', 'size' => 38])
@once
    <style>
        .ua{position:relative;flex:none;display:inline-flex;align-items:center;justify-content:center;border-radius:99px;font-weight:700;letter-spacing:.01em;color:hsl(var(--h) 55% 32%);background:hsl(var(--h) 70% 91%)}
        .dark .ua{color:hsl(var(--h) 75% 82%);background:hsl(var(--h) 35% 25%)}
        .ua.off{filter:saturate(.35)}
        .ua-dot{position:absolute;right:-1px;bottom:-1px;width:30%;height:30%;min-width:10px;min-height:10px;border-radius:99px;background:#22c55e;border:2px solid #fff}
        .dark .ua-dot{border-color:rgb(var(--gray-900))}
    </style>
@endonce
<span @class(['ua', 'off' => ! $user->isOnline()]) aria-hidden="true"
      style="--h:{{ crc32((string) $user->name) % 360 }};width:{{ $size }}px;height:{{ $size }}px;font-size:{{ round($size * .36) }}px;">{{ $user->initials() }}@if ($user->isOnline())<span class="ua-dot"></span>@endif</span>
