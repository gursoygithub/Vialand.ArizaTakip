{{-- Below Filament's windows (z-40): it never covers a form being filled in.
     It fades in late: a note already on the screen needs no telling. --}}
<div wire:poll.5s role="status" aria-live="polite" data-request-news="{{ $newIds }}">
    @if ($text !== null)
        <style>
            .rq-news{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:30;display:flex;align-items:center;gap:12px;max-width:calc(100vw - 32px);padding:8px 8px 8px 18px;border-radius:99px;background:#1d4ed8;color:#fff;font-size:.88rem;font-weight:600;box-shadow:0 10px 30px rgba(0,0,0,.3);animation:rq-news-in .35s ease-out 1.5s both}
            .rq-news button{background:#fff;color:#1d4ed8;border-radius:99px;padding:6px 16px;font-weight:700;flex:none}
            .rq-news button:hover{background:#dbeafe}
            @keyframes rq-news-in{from{opacity:0;visibility:hidden}to{opacity:1;visibility:visible}}
        </style>
        <div class="rq-news">
            {{ svg('heroicon-o-chat-bubble-left-right', '', ['style' => 'width:19px;height:19px;flex:none;']) }}
            <span>{{ $text }}</span>
            <button type="button" x-data x-on:click="window.dispatchEvent(new CustomEvent('request-show-news'))">{{ __('ui.news_show') }}</button>
        </div>
    @endif
</div>
