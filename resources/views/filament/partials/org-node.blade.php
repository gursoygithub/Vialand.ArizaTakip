{{--
    One unit of the organization chart and, when opened, the units below.
    Inline/`oc-` styles live in the page view (Filament's prebuilt CSS does
    not scan partials).

    @var array{node: string, name: string, managers: array<int, string>, people: int, total: int, teams: array<int, string>, children: array<int, mixed>} $unit
    @var int $depth
--}}
<li>
    <div class="oc-card" :class="{ 'oc-hit': hits['{{ $unit['node'] }}'], 'oc-selected': $wire.selectedNode === '{{ $unit['node'] }}' }"
         wire:click="selectUnit('{{ $unit['node'] }}')" role="button" tabindex="0" title="{{ __('ui.org_show_people') }}">
        <div class="oc-name">{{ $unit['name'] }}</div>
        <div class="oc-manager {{ $unit['managers'] === [] ? 'oc-muted' : '' }}">
            {{ $unit['managers'] === [] ? __('ui.org_no_manager') : implode(', ', $unit['managers']) }}
        </div>
        <div class="oc-meta">
            {{ __('ui.org_people', ['count' => $unit['people']]) }}@if ($unit['total'] > $unit['people']) · {{ __('ui.org_total', ['count' => $unit['total']]) }}@endif
        </div>
        @foreach ($unit['teams'] as $team)
            <span class="oc-team">{{ $team }}</span>
        @endforeach
    </div>
    @if ($unit['children'] !== [])
        <button type="button" class="oc-toggle" x-on:click.stop="toggle('{{ $unit['node'] }}')">
            <span x-text="open['{{ $unit['node'] }}'] ? '−' : '+ {{ count($unit['children']) }}'"></span>
        </button>
        <ul x-show="open['{{ $unit['node'] }}']" x-cloak>
            @foreach ($unit['children'] as $child)
                @include('filament.partials.org-node', ['unit' => $child, 'depth' => $depth + 1])
            @endforeach
        </ul>
    @endif
</li>
