<x-filament-widgets::widget>
<style>
    .mr{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,330px),1fr));gap:14px}
    .mr-card{display:block;padding:16px;border-radius:14px;border:1px solid rgba(148,163,184,.3);transition:transform .15s,border-color .15s}
    .mr-card:hover{transform:translateY(-2px);border-color:#3b82f6}.dark .mr-card{border-color:rgba(255,255,255,.1)}
    .mr-no{display:flex;align-items:center;gap:8px;font-size:.76rem;font-weight:600;color:rgb(var(--gray-500))}.dark .mr-no{color:rgb(var(--gray-400))}
    .mr-title{font-weight:650;margin:3px 0 12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .mr-steps{display:grid;grid-template-columns:repeat(4,1fr);gap:5px}
    .mr-step{font-size:.7rem;color:rgb(var(--gray-500));text-align:center}.dark .mr-step{color:rgb(var(--gray-400))}
    .mr-step i{display:block;height:5px;border-radius:99px;background:rgba(148,163,184,.3);margin-bottom:5px}
    .mr-step.on i{background:#3b82f6}.mr-step.now{font-weight:700;color:#1d4ed8}.dark .mr-step.now{color:#93c5fd}
    .mr-card.hold .mr-step.now{color:#b45309}.mr-card.hold .mr-step.now i{background:#f59e0b}.dark .mr-card.hold .mr-step.now{color:#fbbf24}
    .mr-card.done .mr-step.on i{background:#22c55e}.mr-card.done .mr-step.now{color:#15803d}.dark .mr-card.done .mr-step.now{color:#4ade80}
    .mr-where{font-size:.8rem;color:rgb(var(--gray-600));margin-top:11px}.dark .mr-where{color:rgb(var(--gray-300))}
    .mr-new{margin-left:auto;background:rgba(37,99,235,.12);color:#1d4ed8;border-radius:99px;padding:1px 9px}.dark .mr-new{background:rgba(96,165,250,.18);color:#93c5fd}
    .mr-all{font-size:.85rem;font-weight:650;color:#2563eb}.mr-all:hover{text-decoration:underline}.dark .mr-all{color:#93c5fd}
    .mr-how{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px}
    .mr-how div{padding:16px;border-radius:14px;background:rgba(148,163,184,.1);font-size:.86rem}
    .mr-how b{display:block;font-size:.95rem;margin-bottom:2px}
    @media(prefers-reduced-motion:reduce){.mr-card{transition:none}.mr-card:hover{transform:none}}
</style>
<x-filament::section :heading="__('ui.my_requests_heading')" :description="$total > 0 ? __('ui.my_requests_desc') : __('ui.my_requests_empty')">
    @if ($total > 0)
        <x-slot name="headerEnd">
            <a href="{{ $allUrl }}" class="mr-all">{{ __('ui.my_requests_all', ['count' => $total]) }} →</a>
        </x-slot>
    @endif
    <div wire:poll.60s>
        @if ($total === 0)
            <div class="mr-how">
                @foreach ([1, 2, 3] as $n)
                    <div><b>{{ $n }}. {{ __("ui.how_{$n}_title") }}</b>{{ __("ui.how_{$n}_text") }}</div>
                @endforeach
            </div>
        @else
            <div class="mr">
                @foreach ($requests as $row)
                    @php $ticket = $row['ticket']; @endphp
                    <a href="{{ $ticket->panelUrl() }}" wire:key="my-{{ $ticket->id }}" @class(['mr-card', 'hold' => $ticket->status === \App\Enums\TaskStatusEnum::ON_HOLD, 'done' => $row['step'] === 4])>
                        <div class="mr-no">
                            {{ $ticket->ticket_no }} · {{ $ticket->ticketType?->name }}
                            @if ($ticket->new_notes_count > 0)<span class="mr-new">{{ __('ui.my_requests_notes', ['count' => $ticket->new_notes_count]) }}</span>@endif
                        </div>
                        <div class="mr-title">{{ $ticket->title ?: \Illuminate\Support\Str::limit(\App\Support\RichText::plain($ticket->description), 80) }}</div>
                        <div class="mr-steps">
                            @foreach ($row['steps'] as $i => $step)
                                <div @class(['mr-step', 'on' => $i < $row['step'], 'now' => $i === $row['step'] - 1])><i></i>{{ $i === $row['step'] - 1 && $ticket->status === \App\Enums\TaskStatusEnum::ON_HOLD ? $ticket->status->getLabel() : $step }}</div>
                            @endforeach
                        </div>
                        <div class="mr-where">{{ $row['where'] }}</div>
                    </a>
                @endforeach
            </div>
        @endif
    </div>
</x-filament::section>
</x-filament-widgets::widget>
