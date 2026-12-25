@php
    use App\Filament\Resources\EmployeeResource;
    use App\Support\CompanyEmail;

    /** @var \App\Models\User $user */
    $user = $getRecord();
    /** @var \App\Filament\Resources\UserResource\Pages\ViewUser $page */
    $page = $getLivewire();
    $viewer = auth()->user();
    $employee = $user->employee;
    $personUrl = EmployeeResource::personUrl($employee);
    $teams = $personUrl ? EmployeeResource::teamLabels($employee) : [];
    $corporate = CompanyEmail::isCorporate($user->realEmail());
    $seesAll = $viewer?->hasRole('super_admin') || $viewer?->can('ticket.view.all');
    $exact = fn ($at): ?string => $at?->translatedFormat('j F Y, H:i');

    $tiles = [
        [__('ui.user_last_seen'), $user->isOnline() ? __('ui.user_online') : ($user->last_seen_at?->diffForHumans() ?? __('ui.user_never_seen')), $user->last_seen_at ? $exact($user->last_seen_at).' · '.$user->lastSeenViaLabel() : null, 'heroicon-o-eye'],
        [__('ui.user_last_login'), $user->last_login_at?->diffForHumans() ?? __('ui.user_never_seen'), $exact($user->last_login_at), 'heroicon-o-arrow-right-end-on-rectangle'],
        [__('ui.user_account_opened'), $user->created_at?->translatedFormat('j F Y'), $user->created_at?->diffForHumans(), 'heroicon-o-calendar-days'],
    ];

    if ($seesAll) {
        $tiles[] = [__('ui.user_requests_opened'), $user->tickets()->whereNotNull('team_id')->count(), null, 'heroicon-o-inbox-stack'];
    }
@endphp

<div class="up" wire:poll.60s>
<style>
    .up{display:grid;gap:16px}
    .up-card{border-radius:1.15rem;background:#fff;border:1px solid rgba(148,163,184,.25);box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 24px -18px rgba(15,23,42,.22)}
    .dark .up-card{background:rgb(var(--gray-900));border-color:rgba(255,255,255,.08)}
    .up-hero{padding:26px 28px;display:flex;flex-wrap:wrap;align-items:center;gap:20px;background:linear-gradient(120deg,#eff6ff 0%,#fff 60%)}
    .dark .up-hero{background:linear-gradient(120deg,rgba(37,99,235,.22) 0%,rgb(var(--gray-900)) 60%)}
    .up h2{font-size:1.4rem;font-weight:750;letter-spacing:-.02em;line-height:1.25}
    .up-mute{color:rgb(var(--gray-600));font-size:.9rem}.dark .up-mute{color:rgb(var(--gray-300))}
    .up-tags{display:flex;flex-wrap:wrap;gap:7px;margin-top:10px}
    .up-tag{font-size:.76rem;font-weight:650;padding:4px 11px;border-radius:99px;background:rgba(148,163,184,.18)}
    .up-tag.role{background:rgba(37,99,235,.12);color:#1d4ed8}.dark .up-tag.role{background:rgba(96,165,250,.18);color:#93c5fd}
    .up-tag.on{background:rgba(34,197,94,.15);color:#15803d}.dark .up-tag.on{color:#4ade80}
    .up-tag.bad{background:rgba(220,38,38,.12);color:#b91c1c}.dark .up-tag.bad{color:#fca5a5}
    .up-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px}
    .up-tile{padding:16px 18px}
    .up-lbl{display:flex;align-items:center;gap:7px;font-size:.8rem;font-weight:600;color:rgb(var(--gray-500))}.dark .up-lbl{color:rgb(var(--gray-400))}
    .up-val{font-size:1.12rem;font-weight:700;margin-top:6px}
    .up-sub{font-size:.8rem;color:rgb(var(--gray-500));margin-top:2px}.dark .up-sub{color:rgb(var(--gray-400))}
    .up-two{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px}
    .up-box{padding:20px 22px}.up-box h3{font-size:.98rem;font-weight:700;margin-bottom:12px}
    .up-line{display:flex;gap:12px;padding:9px 0;border-top:1px solid rgba(148,163,184,.2);font-size:.9rem}.up-line:first-of-type{border-top:0}
    .up-line dt{flex:none;width:92px;color:rgb(var(--gray-500))}.dark .up-line dt{color:rgb(var(--gray-400))}
    .up-line dd{min-width:0;overflow-wrap:anywhere;font-weight:550}
    .up-warn{font-size:.8rem;font-weight:500;color:#b45309;margin-top:3px}.dark .up-warn{color:#fbbf24}
    .up-eye{display:inline-flex;align-items:center;gap:4px;margin-left:8px;font-size:.8rem;font-weight:650;vertical-align:middle;color:rgb(var(--primary-600))}.dark .up-eye{color:rgb(var(--primary-400))}
    .up-link{display:inline-block;margin-top:12px;font-size:.86rem;font-weight:650;color:rgb(var(--primary-600))}.dark .up-link{color:rgb(var(--primary-400))}
    @media(max-width:640px){.up-hero{padding:20px 18px;gap:14px}}
</style>

<div class="up-card up-hero">
    @include('filament.resources.users.avatar', ['user' => $user, 'size' => 76])
    <div style="min-width:0;">
        <h2>{{ $user->name }}</h2>
        @if (filled($user->title))<p class="up-mute">{{ $user->title }}</p>@endif
        <div class="up-tags">
            @if ($user->isOnline())<span class="up-tag on">{{ __('ui.user_online') }} · {{ $user->lastSeenViaLabel() }}</span>@endif
            @unless ($user->status?->is(\App\Enums\UserStatusEnum::ACTIVE))<span class="up-tag bad">{{ $user->status?->getLabel() }}</span>@endunless
            @forelse ($user->roles as $role)
                <span class="up-tag role">{{ $role->name }}</span>
            @empty
                <span class="up-tag">{{ __('ui.no_roles_assigned') }}</span>
            @endforelse
        </div>
    </div>
</div>

<div class="up-tiles">
    @foreach ($tiles as [$label, $value, $sub, $icon])
        <div class="up-card up-tile">
            <div class="up-lbl">{{ svg($icon, '', ['style' => 'width:17px;height:17px;flex:none']) }}{{ $label }}</div>
            <div class="up-val">{{ $value }}</div>
            @if (filled($sub))<div class="up-sub">{{ $sub }}</div>@endif
        </div>
    @endforeach
</div>

<div class="up-two">
    <div class="up-card up-box">
        <h3>{{ __('ui.user_contact') }}</h3>
        <dl>
            <div class="up-line"><dt>{{ __('ui.email') }}</dt><dd>
                {{ $user->realEmail() ?? __('ui.email_status_missing') }}
                @unless ($corporate)<div class="up-warn">{{ __('ui.user_email_not_company_hint') }}</div>@endunless
            </dd></div>
            @if ($page::maySeePhones())
                <div class="up-line"><dt>{{ __('ui.phone') }}</dt><dd>
                    {{ $page->phoneText($user) ?? '—' }}
                    @if (filled($user->phone))
                        <button type="button" class="up-eye" wire:click="togglePhone({{ $user->id }})">
                            {{ svg($page->isPhoneRevealed($user) ? 'heroicon-m-eye-slash' : 'heroicon-m-eye', '', ['style' => 'width:16px;height:16px']) }}
                            {{ $page->isPhoneRevealed($user) ? __('ui.phone_hide') : __('ui.phone_show') }}
                        </button>
                    @endif
                </dd></div>
            @endif
        </dl>
    </div>

    {{-- HR data only for those who may open the person's own page. --}}
    @if ($personUrl)
        <div class="up-card up-box">
            <h3>{{ __('ui.user_person') }}</h3>
            <dl>
                <div class="up-line"><dt>{{ __('ui.company') }}</dt><dd>{{ $employee->company?->name ?? $employee->company_name ?? '—' }}</dd></div>
                <div class="up-line"><dt>{{ __('ui.teams') }}</dt><dd>{{ $teams === [] ? '—' : implode(', ', $teams) }}</dd></div>
            </dl>
            <a class="up-link" href="{{ $personUrl }}">{{ __('ui.user_open_person') }} →</a>
        </div>
    @endif
</div>
</div>
