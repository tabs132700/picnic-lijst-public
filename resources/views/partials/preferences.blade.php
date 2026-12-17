@php($other = app()->getLocale() === 'en' ? ['nl', 'Nederlands'] : ['en', 'English'])
<button type="button" id="switch-language" class="top-link top-tool" value="{{ $other[0] }}" lang="{{ $other[0] }}" title="{{ $other[1] }}" aria-label="{{ $other[1] }}">{{ strtoupper($other[0]) }}</button>
<button type="button" id="switch-theme" class="top-link top-tool" title="{{ __('Donker of licht') }}" aria-label="{{ __('Donker of licht') }}">
    <svg class="moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M19.500 14.500A8 8 0 0 1 9.500 4.500a8 8 0 1 0 10 10z"/></svg>
    <svg class="sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.600 5.600 7 7M17 17l1.400 1.400M18.400 5.600 17 7M7 17l-1.400 1.400"/></svg>
</button>
