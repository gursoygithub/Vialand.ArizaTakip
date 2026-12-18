{{--
    "Görüntüleyenler" of a request (supervisor, delegates, administrators,
    holders of ticket.viewers.view
    only): who opened it, first and last time, how often. Kept 90 days.
    Inline styles on purpose: Filament's prebuilt CSS does not scan this
    partial (see app/Filament/CLAUDE.md).

    @var \Illuminate\Support\Collection<int, \App\Models\TicketView> $views
--}}
@php
    $initials = fn (?string $name): string => collect(preg_split('/\s+/u', trim((string) $name)))->filter()->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
@endphp
<div style="display:flex;flex-direction:column;">
    @forelse ($views as $view)
        @php $name = $view->user?->employee?->name ?? $view->user?->name ?? '—'; @endphp
        <div style="display:grid;grid-template-columns:30px 1fr;gap:10px;padding:8px 0;{{ $loop->first ? 'padding-top:0;' : 'border-top:1px solid rgba(148,163,184,.18);' }}" wire:key="viewer-{{ $view->id }}">
            <span style="width:30px;height:30px;border-radius:9999px;display:flex;align-items:center;justify-content:center;font-size:.68rem;font-weight:700;background:rgba(148,163,184,.16);">{{ $initials($name) }}</span>
            <div style="min-width:0;">
                <div style="font-weight:600;font-size:.875rem;overflow-wrap:anywhere;">{{ $name }}</div>
                <div style="font-size:.75rem;opacity:.6;">
                    {{ __('ui.viewer_line', ['first' => $view->first_viewed_at->translatedFormat('d M H:i'), 'last' => $view->last_viewed_at->diffForHumans(), 'count' => $view->view_count]) }}
                </div>
            </div>
        </div>
    @empty
        <div style="font-size:.875rem;opacity:.6;">—</div>
    @endforelse
    <div style="margin-top:8px;font-size:.72rem;opacity:.5;">{{ __('ui.viewers_note') }}</div>
</div>
