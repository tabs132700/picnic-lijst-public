@php($orders = [
    '' => [__('Aanbevolen'), __('volgorde van Picnic')],
    'price-up' => [__('Prijs'), __('laag → hoog')],
    'price-down' => [__('Prijs'), __('hoog → laag')],
    'size-down' => [__('Inhoud of gewicht'), __('groot → klein')],
    'size-up' => [__('Inhoud of gewicht'), __('klein → groot')],
    'unit' => [__('Prijs per kilo of liter'), __('goedkoopste eerst')],
    'deals' => [__('Aanbiedingen'), __('eerst')],
    'name' => [__('Naam'), __('A → Z')],
])
<div class="sort-row">
    <button type="button" class="sort-button" aria-haspopup="listbox" aria-expanded="false">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5v14M3.500 15.500 7 19l3.500-3.500M17 19V5M13.500 8.500 17 5l3.500 3.500"/></svg>
        <span class="sort-text"><span class="sort-label">{{ __('Sorteren op') }}</span> <span class="sort-now">{{ $orders[''][0] }}</span></span>
        <svg class="sort-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
    </button>
    <ul class="sort-menu" role="listbox" aria-label="{{ __('Sorteren op') }}" hidden>
        @foreach ($orders as $key => [$name, $direction])
            <li role="option" tabindex="-1" data-sort="{{ $key }}" aria-selected="{{ $key === '' ? 'true' : 'false' }}">
                <span><strong>{{ $name }}</strong> <small>{{ $direction }}</small></span>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.500 4.500 4.500L19 7.500"/></svg>
            </li>
        @endforeach
    </ul>
</div>
