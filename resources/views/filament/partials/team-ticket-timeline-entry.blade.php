{{--
    One row of "Hareketler" (a step or a note) with its own buttons:
    Cevap Ver (the hold question, requester), Yanıtla, Düzenle.

    @var array<string, mixed> $entry
    @var string $tone
    @var string $icon
    @var string $link
--}}
<div @if (! empty($entry['id'])) id="{{ \App\Models\Ticket::noteAnchor((int) $entry['id']) }}" @endif style="border-radius:10px;">
<div style="display:flex;flex-wrap:wrap;align-items:baseline;gap:4px 8px;font-size:.875rem;line-height:1.4;">
    <strong style="font-weight:600;">{{ $entry['by'] ?? __('ui.system') }}</strong>
    <span style="opacity:.55;font-size:.8rem;" title="{{ $entry['at']?->translatedFormat('d M Y H:i') }}">
        {{ $entry['at']?->diffForHumans() }} · {{ $entry['at']?->translatedFormat('d M Y H:i') }}
    </span>
    @if (! empty($entry['edited_at']))
        <span style="font-size:.72rem;font-style:italic;opacity:.6;"
              @if (! empty($entry['revisions'])) title="{{ implode("\n", $entry['revisions']) }}" @endif>
            ({{ __('ui.note_edited') }})
        </span>
    @endif
</div>
@if (($entry['kind'] ?? 'note') !== 'note')
    <div style="margin-top:4px;">
        <span style="display:inline-flex;align-items:center;gap:5px;padding:2px 9px;border-radius:9999px;font-size:.78rem;font-weight:600;color:{{ $tone }};background:{{ $tone }}14;">
            {{ svg($icon, '', ['style' => 'width:13px;height:13px;flex:none']) }}{{ $entry['title'] }}
        </span>
    </div>
@endif
@if (filled($entry['note']))
    <div style="margin-top:6px;padding:10px 14px;border-radius:4px 14px 14px 14px;font-size:.875rem;line-height:1.55;white-space:pre-line;overflow-wrap:anywhere;background:{{ ! empty($entry['answers_hold']) ? 'rgba(217,119,6,.1);border:1px solid rgba(217,119,6,.35)' : 'rgba(148,163,184,.1)' }};">{{ $entry['note'] }}</div>
@endif
@if (! empty($entry['answers_hold']) || ! empty($entry['can_reply']) || ! empty($entry['can_edit']))
    <div style="display:flex;gap:14px;margin-top:6px;">
        @if (! empty($entry['answers_hold']))
            <button type="button" wire:click="mountAction('answerHold')" style="{{ $link }}color:#d97706;">{{ __('ui.hold_answer') }}</button>
        @elseif (! empty($entry['can_reply']))
            <button type="button" wire:click="mountAction('replyNote', { history: {{ (int) $entry['id'] }} })" style="{{ $link }}color:#2563eb;">{{ __('ui.note_reply') }}</button>
        @endif
        @if (! empty($entry['can_edit']))
            <button type="button" wire:click="mountAction('editNote', { history: {{ (int) $entry['id'] }} })" style="{{ $link }}opacity:.7;">{{ __('ui.note_edit') }}</button>
        @endif
    </div>
@endif
</div>
