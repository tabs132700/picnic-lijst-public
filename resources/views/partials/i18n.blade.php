@if (app()->getLocale() === 'en')
    <script type="application/json" id="i18n">@json(json_decode(file_get_contents(lang_path('en.json')), true))</script>
@endif
<script src="{{ asset('js/i18n.js') }}?v={{ filemtime(public_path('js/i18n.js')) }}" defer></script>
