/*
 * Language and theme, for every page. The texts in the code are Dutch; in
 * English the page carries lang/en.json. Both choices are kept per device.
 */
(() => {
    const root = document.documentElement;
    const source = document.getElementById('i18n');
    const english = source ? JSON.parse(source.textContent) : {};

    window.LOCALE = root.lang === 'en' ? 'en-GB' : 'nl-NL';

    /** tr('Tekst') or tr`Tekst met ${waarde}`, whose key is "Tekst met {0}". */
    window.tr = (text, ...values) => {
        const key = typeof text === 'string' ? text : text.reduce((all, part, i) => `${all}{${i - 1}}${part}`);
        const found = Object.hasOwn(english, key) ? english[key] : key;
        return typeof text === 'string' ? found : found.replace(/\{(\d)\}/g, (_, i) => values[i]);
    };

    /** Picnic's own short phrases: deals, cooking times and units. Product names stay as they are. */
    const PHRASES = [
        [/^2e halve prijs$/i, '2nd half price'], [/^2e gratis$/i, '2nd free'], [/^2e = (\d+)% korting$/i, '2nd = $1% off'],
        [/^(\d+)% korting$/i, '$1% off'], [/^(\d+) ?\+ ?(\d+) gratis$/i, '$1+$2 free'], [/^(\d+) voor (.+)$/i, '$1 for $2'], [/^nu (€.+)$/i, 'now $1'],
        [/\bbereiden\b/g, 'to prepare'], [/\btotaal\b/g, 'in total'], [/(\d) (?:u|uur)\b/g, '$1 h'],
    ];
    window.phrase = (text) => (root.lang === 'en' && text ? PHRASES.reduce((all, [dutch, en]) => all.replace(dutch, en), text) : text);

    const remember = (name, value) => {
        document.cookie = `${name}=${value}; path=/; max-age=${365 * 24 * 3600}; samesite=lax`;
    };

    document.getElementById('switch-language')?.addEventListener('click', (e) => {
        remember('lang', e.currentTarget.value);
        window.location.reload();
    });

    document.getElementById('switch-theme')?.addEventListener('click', () => {
        const dark = root.dataset.theme !== 'dark';
        if (dark) root.dataset.theme = 'dark'; else delete root.dataset.theme;
        remember('theme', dark ? 'dark' : 'light');
    });
})();
