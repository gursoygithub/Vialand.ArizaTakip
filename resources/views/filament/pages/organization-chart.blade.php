@php
    $chart = $this->chart;
    // Flat index for search: node, name, managers, ancestors.
    $index = [];
    $walk = function (array $units, array $ancestors) use (&$walk, &$index): void {
        foreach ($units as $unit) {
            $index[] = ['n' => $unit['node'], 't' => $unit['name'].' '.implode(' ', $unit['managers']), 'a' => $ancestors];
            $walk($unit['children'], [...$ancestors, $unit['node']]);
        }
    };
    $walk($chart, []);
    $initiallyOpen = collect($index)->filter(fn ($row) => count($row['a']) < 1)->mapWithKeys(fn ($row) => [$row['n'] => true])->all();
    $everyone = array_sum(array_column($chart, 'total'));
@endphp

<x-filament-panels::page>
    <style>
        .oc-wrap{overflow:auto;padding:16px;border:1px solid rgba(148,163,184,.25);border-radius:12px;height:calc(100vh - 260px);min-height:420px;cursor:grab;user-select:none}
        .oc-wrap.oc-dragging{cursor:grabbing}
        .oc-zoom{width:max-content;margin:0 auto}
        .oc-tree ul{display:flex;justify-content:center;padding-top:18px;position:relative;margin:0;padding-left:0}
        .oc-tree li{list-style:none;text-align:center;position:relative;padding:18px 6px 0;display:flex;flex-direction:column;align-items:center}
        .oc-tree li::before,.oc-tree li::after{content:'';position:absolute;top:0;right:50%;border-top:1px solid rgba(148,163,184,.55);width:50%;height:18px}
        .oc-tree li::after{right:auto;left:50%;border-left:1px solid rgba(148,163,184,.55)}
        .oc-tree li:only-child::before,.oc-tree li:only-child::after{display:none}
        .oc-tree li:only-child{padding-top:0}
        .oc-tree li:first-child::before,.oc-tree li:last-child::after{border:0 none}
        .oc-tree li:last-child::before{border-right:1px solid rgba(148,163,184,.55);border-radius:0 6px 0 0}
        .oc-tree li:first-child::after{border-radius:6px 0 0 0}
        .oc-tree ul ul::before{content:'';position:absolute;top:0;left:50%;border-left:1px solid rgba(148,163,184,.55);height:18px}
        .oc-tree > ul{padding-top:0}
        .oc-card{min-width:170px;max-width:220px;padding:10px 12px;border-radius:10px;border:1px solid rgba(148,163,184,.35);background:#fff;cursor:pointer;text-align:left;box-shadow:0 1px 2px rgba(0,0,0,.05)}
        .dark .oc-card{background:rgb(24 24 27)}
        .oc-card:hover{border-color:#3b82f6}
        .oc-root{cursor:default;background:#1e3a8a;color:#fff;border-color:#1e3a8a;text-align:center}
        .dark .oc-root{background:#1e3a8a}
        .oc-root .oc-meta{opacity:.85}
        .oc-hit{outline:3px solid #f59e0b;outline-offset:2px}
        .oc-selected{border-color:#3b82f6;box-shadow:0 0 0 2px rgba(59,130,246,.35)}
        .oc-name{font-weight:600;font-size:.85rem;line-height:1.2}
        .oc-manager{font-size:.78rem;margin-top:4px;color:#2563eb}
        .dark .oc-manager{color:#93c5fd}
        .oc-muted{color:inherit;opacity:.55}
        .oc-meta{font-size:.72rem;opacity:.65;margin-top:4px}
        .oc-team{display:inline-block;margin-top:6px;margin-right:4px;font-size:.68rem;padding:1px 7px;border-radius:9999px;background:rgba(16,185,129,.15);color:#047857}
        .dark .oc-team{color:#6ee7b7}
        .oc-toggle{margin-top:6px;font-size:.72rem;padding:0 8px;border-radius:9999px;border:1px solid rgba(148,163,184,.45);background:transparent;cursor:pointer;line-height:18px}
        .oc-side{border:1px solid rgba(148,163,184,.25);border-radius:12px;padding:14px;position:sticky;top:80px}
        .oc-row{display:flex;justify-content:space-between;gap:8px;padding:6px 0;border-top:1px solid rgba(148,163,184,.2);font-size:.85rem}
        .oc-badge{font-size:.7rem;padding:1px 7px;border-radius:9999px;background:rgba(59,130,246,.15);color:#2563eb}
        .oc-level{font-size:.75rem;opacity:.65;margin-top:10px}
        .oc-results{border:1px solid rgba(148,163,184,.3);border-radius:8px;margin-top:4px;max-height:260px;overflow:auto;background:#fff}
        .dark .oc-results{background:rgb(24 24 27)}
        .oc-results button{display:block;width:100%;text-align:left;padding:6px 10px;font-size:.85rem}
        .oc-results button:hover{background:rgba(59,130,246,.1)}
        [x-cloak]{display:none!important}
    </style>

    <div wire:key="org-chart-{{ $this->showEmpty ? 'all' : 'staffed' }}" x-data="{
            open: @js($initiallyOpen),
            index: @js($index),
            hits: {},
            q: '',
            zoom: 1,
            drag: { active: false, moved: false, x: 0, y: 0, left: 0, top: 0 },
            init() { this.index.forEach(row => row.t = row.t.toLocaleLowerCase('tr')); this.$nextTick(() => this.center()) },
            toggle(node) { this.open[node] = ! this.open[node] },
            expandAll(value) { this.index.forEach(row => this.open[row.n] = value); this.$nextTick(() => value ? this.fit() : this.center()) },
            setZoom(value) { this.zoom = Math.min(1.5, Math.max(0.2, Math.round(value * 10) / 10)) },
            center() { const w = this.$refs.wrap; if (w) { w.scrollLeft = (w.scrollWidth - w.clientWidth) / 2; w.scrollTop = 0 } },
            fit() {
                this.zoom = 1;
                this.$nextTick(() => {
                    const w = this.$refs.wrap, t = this.$refs.tree;
                    if (! w || ! t) return;
                    this.setZoom(Math.min(1, (w.clientWidth - 32) / t.scrollWidth));
                    this.$nextTick(() => this.center());
                });
            },
            startDrag(e) {
                if (e.button !== 0 || e.target.closest('button, input, a')) return;
                const w = this.$refs.wrap;
                this.drag = { active: true, moved: false, x: e.clientX, y: e.clientY, left: w.scrollLeft, top: w.scrollTop };
            },
            moveDrag(e) {
                if (! this.drag.active) return;
                const dx = e.clientX - this.drag.x, dy = e.clientY - this.drag.y;
                if (Math.abs(dx) + Math.abs(dy) > 4) this.drag.moved = true;
                this.$refs.wrap.scrollLeft = this.drag.left - dx;
                this.$refs.wrap.scrollTop = this.drag.top - dy;
            },
            endDrag() { this.drag.active = false },
            search() {
                const q = this.q.trim().toLocaleLowerCase('tr');
                this.hits = {};
                if (q.length < 2) return;
                this.index.filter(row => row.t.includes(q)).forEach(row => {
                    this.hits[row.n] = true;
                    row.a.forEach(node => this.open[node] = true);
                });
                this.$nextTick(() => document.querySelector('.oc-hit')?.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' }));
            },
        }">
        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:12px">
            <x-filament::input.wrapper style="flex:1;min-width:220px">
                <x-filament::input type="search" x-model="q" x-on:input.debounce.300ms="search()" placeholder="{{ __('ui.org_search_unit') }}" />
            </x-filament::input.wrapper>
            <div style="flex:1;min-width:220px;position:relative">
                <x-filament::input.wrapper>
                    <x-filament::input type="search" wire:model.live.debounce.300ms="personSearch" placeholder="{{ __('ui.org_search_person') }}" />
                </x-filament::input.wrapper>
                @if ($this->personResults !== [])
                    <div class="oc-results" style="position:absolute;z-index:20;left:0;right:0">
                        @foreach ($this->personResults as $result)
                            <button type="button" wire:click="selectPerson({{ $result['id'] }})" wire:key="r-{{ $result['id'] }}">
                                {{ $result['name'] }} <span style="opacity:.6">· {{ $result['company'] }}</span>
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>
            @if ($this->emptyUnits > 0)
                <label style="display:flex;align-items:center;gap:6px;font-size:.8rem;white-space:nowrap">
                    <input type="checkbox" wire:model.live="showEmpty"> {{ __('ui.org_show_empty', ['count' => $this->emptyUnits]) }}
                </label>
            @endif
            <x-filament::button color="gray" size="sm" x-on:click="expandAll(true)">{{ __('ui.org_expand_all') }}</x-filament::button>
            <x-filament::button color="gray" size="sm" x-on:click="expandAll(false)">{{ __('ui.org_collapse_all') }}</x-filament::button>
            <x-filament::button color="gray" size="sm" x-on:click="setZoom(zoom - 0.1)" title="{{ __('ui.org_zoom_out') }}">−</x-filament::button>
            <span style="font-size:.8rem;min-width:3em;text-align:center" x-text="Math.round(zoom * 100) + '%'"></span>
            <x-filament::button color="gray" size="sm" x-on:click="setZoom(zoom + 0.1)" title="{{ __('ui.org_zoom_in') }}">+</x-filament::button>
            <x-filament::button color="gray" size="sm" x-on:click="fit()">{{ __('ui.org_fit') }}</x-filament::button>
            <x-filament::button color="gray" size="sm" x-on:click="center()">{{ __('ui.org_center') }}</x-filament::button>
        </div>

        <p style="font-size:.75rem;opacity:.6;margin:-4px 0 8px">{{ __('ui.org_drag_hint') }}</p>

        <div style="display:grid;gap:14px;grid-template-columns:{{ ($this->unit || $this->person) ? 'minmax(0,1fr) 320px' : 'minmax(0,1fr)' }}">
            <div class="oc-wrap" x-ref="wrap"
                 :class="{ 'oc-dragging': drag.active }"
                 x-on:mousedown="startDrag($event)"
                 x-on:mousemove.window="moveDrag($event)"
                 x-on:mouseup.window="endDrag()"
                 x-on:click.capture="if (drag.moved) { $event.stopPropagation(); $event.preventDefault(); drag.moved = false }"
                 x-on:wheel="if ($event.ctrlKey) { $event.preventDefault(); setZoom(zoom + ($event.deltaY < 0 ? 0.1 : -0.1)) }">
                @if ($chart === [])
                    <p style="opacity:.6;padding:20px">{{ __('ui.org_empty') }}</p>
                @else
                    <div class="oc-zoom oc-tree" x-ref="tree" :style="`zoom: ${zoom}`">
                        <ul>
                            <li>
                                <div class="oc-card oc-root">
                                    <div class="oc-name">{{ __('ui.org_root') }}</div>
                                    <div class="oc-meta">{{ __('ui.org_people', ['count' => $everyone]) }}</div>
                                </div>
                                <ul>
                                    @foreach ($chart as $unit)
                                        @include('filament.partials.org-node', ['unit' => $unit, 'depth' => 0])
                                    @endforeach
                                </ul>
                            </li>
                        </ul>
                    </div>
                @endif
            </div>

            @if ($this->unit || $this->person)
                <aside class="oc-side">
                    <div style="display:flex;justify-content:space-between;align-items:start;gap:8px">
                        <strong style="font-size:.95rem">{{ $this->unit['name'] ?? $this->person['name'] }}</strong>
                        <button type="button" wire:click="closePanel" style="opacity:.6" aria-label="{{ __('ui.close') }}">✕</button>
                    </div>

                    @if ($this->unit)
                        <div class="oc-level">{{ __('ui.org_people', ['count' => count($this->unit['people'])]) }}</div>
                        @foreach ($this->unit['people'] as $person)
                            <div class="oc-row" wire:key="p-{{ $person['id'] }}">
                                <a href="#" wire:click.prevent="selectPerson({{ $person['id'] }})" style="color:inherit">{{ $person['name'] }}</a>
                                @if ($person['manager'])<span class="oc-badge">{{ __('ui.org_manager') }}</span>@endif
                            </div>
                        @endforeach
                    @else
                        @if ($this->person['url'])
                            <a href="{{ $this->person['url'] }}" style="font-size:.8rem;color:#2563eb">{{ __('ui.org_open_person') }}</a>
                        @endif
                        <div class="oc-level">{{ __('ui.org_units_of_person') }}</div>
                        @forelse ($this->person['units'] as $path)
                            <div class="oc-row">{{ $path }}</div>
                        @empty
                            <div class="oc-row" style="opacity:.6">{{ __('ui.org_no_unit') }}</div>
                        @endforelse
                        @foreach ([1, 2] as $level)
                            <div class="oc-level">{{ __('ui.org_approver_level', ['level' => $level]) }}</div>
                            @forelse ($this->person['chain'][$level] ?? [] as $manager)
                                <div class="oc-row">@if ($manager['url'])<a href="{{ $manager['url'] }}" style="color:inherit">{{ $manager['name'] }}</a>@else{{ $manager['name'] }}@endif</div>
                            @empty
                                <div class="oc-row" style="opacity:.6">{{ __('ui.org_no_manager') }}</div>
                            @endforelse
                        @endforeach
                        <p style="font-size:.72rem;opacity:.6;margin-top:10px">{{ __('ui.org_chain_hint') }}</p>
                    @endif
                </aside>
            @endif
        </div>
    </div>
</x-filament-panels::page>
