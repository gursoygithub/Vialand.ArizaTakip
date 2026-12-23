{{--
    Look of the panel. Plain CSS (no build step); colours come from
    Filament's --primary-* / --gray-* variables, so light and dark follow.
--}}
<style>
    .ty-brand{display:flex;align-items:center;gap:.65rem;height:100%;white-space:nowrap}
    .ty-brand-mark{height:2.25rem;width:2.25rem;flex:none}
    .ty-brand-text{display:flex;flex-direction:column;line-height:1.15}
    .ty-brand-name{font-size:1.05rem;font-weight:750;letter-spacing:-.01em;color:rgb(var(--gray-900))}
    .ty-brand-sub{font-size:.68rem;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:#5B6770}
    .dark .ty-brand-name{color:#fff}.dark .ty-brand-sub{color:rgb(var(--gray-400))}

    .fi-section,.fi-ta-ctn,.fi-wi-stats-overview-stat{border-radius:1rem;box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 24px -18px rgba(15,23,42,.22)}
    a.fi-wi-stats-overview-stat{transition:transform .15s ease,box-shadow .15s ease}
    a.fi-wi-stats-overview-stat:hover{transform:translateY(-2px);box-shadow:0 1px 2px rgba(15,23,42,.06),0 16px 28px -18px rgba(15,23,42,.34)}
    .fi-ta-row{transition:background-color .12s ease}
    .fi-sidebar-item-active>.fi-sidebar-item-button{background-color:rgba(var(--primary-500),.12)}

    @media(prefers-reduced-motion:reduce){a.fi-wi-stats-overview-stat,.fi-ta-row{transition:none}a.fi-wi-stats-overview-stat:hover{transform:none}}
</style>
