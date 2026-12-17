/*
 * Picnic bestellijsten – front-end (control-panel layout).
 * Talks only to this Laravel app; never to Picnic directly.
 */
(() => {
    'use strict';

    const app = document.getElementById('app');
    const SEARCH_URL = app.dataset.searchUrl;
    const LISTS_URL = app.dataset.listsUrl;
    const PRODUCTS_URL = app.dataset.productsUrl;
    const PICNIC_URL = app.dataset.picnicUrl;
    const LOW_URL = app.dataset.lowUrl;
    const FAVORITES_URL = app.dataset.favoritesUrl;
    const IS_ADMIN = app.dataset.admin === '1';
    const WISHES_URL = app.dataset.wishesUrl;
    const BUDGET_URL = app.dataset.budgetUrl;
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;
    const STORAGE_KEY = 'picnic.activeListId';
    const MIN_CHARS = 2;
    const DEBOUNCE_MS = 350;
    const GENERIC_ERROR = tr('Er ging iets mis, probeer het later opnieuw.');
    const OFFLINE_ERROR = tr('Geen verbinding met de server. Controleer je internetverbinding.');

    const euro = new Intl.NumberFormat(LOCALE, { style: 'currency', currency: 'EUR' });
    const formatPrice = (cents) => euro.format((cents || 0) / 100);
    // tr(), phrase() and LOCALE come from i18n.js.
    const tpl = (id) => document.getElementById(id).content.firstElementChild.cloneNode(true);

    // Static elements
    const els = {
        searchInput: document.getElementById('search-input'),
        listRows: document.getElementById('list-rows'),
        listCount: document.getElementById('list-count'),
        listMessage: document.getElementById('list-message'),
        listFilter: document.getElementById('list-filter'),
        newList: document.getElementById('new-list'),
        focusSearch: document.getElementById('focus-search'),
        navItems: [...document.querySelectorAll('[data-nav]')],
    };

    // The expanded panel is built once and moved under the open row.
    const detail = tpl('detail-template');
    const d = {
        preview: detail.querySelector('#preview'),
        statCount: detail.querySelector('#stat-count'),
        grandTotal: detail.querySelector('#grand-total'),
        tabs: [...detail.querySelectorAll('.tab')],
        panels: [...detail.querySelectorAll('.tab-panel')],
        listItems: detail.querySelector('#list-items'),
        listEmpty: detail.querySelector('#list-empty'),
        searchHeading: detail.querySelector('#search-heading'),
        searchStatus: detail.querySelector('#search-status'),
        results: detail.querySelector('#results'),
        saveForm: detail.querySelector('#save-form'),
        listName: detail.querySelector('#list-name'),
        deleteList: detail.querySelector('#delete-list'),
        copyList: detail.querySelector('#copy-list'),
        status: [...detail.querySelectorAll('#list-status button')], // only for the admin
        standard: detail.querySelector('#standard-list'), // only for the admin
        budget: detail.querySelector('#list-budget'),
        toCart: detail.querySelector('#to-cart'), // absent when the cart is disabled
    };

    // The barcode window; messages about adding a product are shown in it too.
    const s = {
        dialog: document.getElementById('scan-dialog'),
        file: document.getElementById('scan-file'),
        input: document.getElementById('scan-input'),
        status: document.getElementById('scan-status'),
        result: document.getElementById('scan-result'),
    };
    const cardProducts = new WeakMap(); // product card => its product

    const state = {
        list: null,        // open list (with items) or null = unsaved draft
        lists: [],         // summaries of saved lists
        expanded: true,
        tab: 'items',
        view: 'lists',
        filter: '',
        searchAbort: null,
        budget: null,      // cents, or null without a budget
    };

    function stored(key, fallback) {
        try {
            return JSON.parse(localStorage.getItem(key)) ?? fallback;
        } catch {
            return fallback;
        }
    }

    // What this device remembers: who uses it, what to hide, and the rest screen.
    const prefs = {
        name: stored('bestel.name', ''),
        allergens: stored('bestel.allergens', []),
        rest: stored('bestel.rest', /Tizen|Family ?Hub/i.test(navigator.userAgent)), // a fridge is always on
    };
    // Last known, for the reminder and the rest screen.
    const live = { cart: null, delivery: null, notes: [], wishes: [] };

    // ---------------------------------------------------------------- HTTP

    class ApiError extends Error {
        constructor(message, status = 0) {
            super(message);
            this.status = status;
        }
    }

    async function api(url, { method = 'GET', body, signal } = {}) {
        let response;
        try {
            response = await fetch(url, {
                method,
                signal,
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': CSRF,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: body === undefined ? undefined : JSON.stringify(body),
            });
        } catch (err) {
            if (err.name === 'AbortError') throw err;
            throw new ApiError(OFFLINE_ERROR);
        }

        // The PIN was changed or forgotten: reloading shows the PIN page.
        if (response.status === 401) window.location.reload();
        if (response.status === 204) return null;

        let data = null;
        try {
            data = await response.json();
        } catch {
            // Non-JSON response: generic message below.
        }

        if (!response.ok) {
            let message = data && typeof data.message === 'string' ? data.message : GENERIC_ERROR;
            if (response.status === 422 && data && data.errors) {
                const first = Object.values(data.errors)[0];
                if (Array.isArray(first) && first[0]) message = first[0];
            }
            if (response.status === 419) message = tr('Je sessie is verlopen. Vernieuw de pagina en probeer het opnieuw.');
            // Unhandled server errors: never show Laravel's (English) text or a trace.
            if (response.status === 500) message = GENERIC_ERROR;
            throw new ApiError(message, response.status);
        }

        return data;
    }

    const userMessage = (err) => (err instanceof ApiError ? err.message : GENERIC_ERROR);

    function setMessage(text, isError = false) {
        els.listMessage.textContent = text;
        els.listMessage.classList.toggle('error', isError);
        // That line is behind an open window, so say it there as well.
        if (text && s.dialog.open) showStatus(s.status, text, isError);
    }

    // ---------------------------------------------------------------- Tabs & nav

    function setTab(tab) {
        state.tab = tab;
        state.expanded = true;
        d.tabs.forEach((t) => t.setAttribute('aria-selected', String(t.dataset.tab === tab)));
        d.panels.forEach((p) => { p.hidden = p.dataset.panel !== tab; });
        setView('lists', tab === 'search' ? 'search' : 'lists');
        renderRows();
    }

    function setView(view, nav = view) {
        if (state.view !== view) {
            setMessage('');
            window.scrollTo({ top: 0 });
        }
        state.view = view;
        document.querySelectorAll('[data-view]').forEach((s) => { s.hidden = s.dataset.view !== view; });
        setNav(nav);
    }

    function setNav(key) {
        els.navItems.forEach((n) => n.classList.toggle('active', n.dataset.nav === key));
    }

    d.tabs.forEach((t) => t.addEventListener('click', () => setTab(t.dataset.tab)));

    els.navItems.forEach((n) => n.addEventListener('click', (e) => {
        e.preventDefault();
        const target = n.dataset.nav;
        if (target === 'lists') {
            setTab('items');
            window.scrollTo({ top: 0, behavior: 'smooth' });
        } else if (target === 'search') {
            setTab('search');
            els.searchInput.focus();
        } else {
            setView(target);
            openView[target]();
        }
    }));

    els.focusSearch.addEventListener('click', () => {
        setTab('search');
        els.searchInput.focus();
    });

    // ---------------------------------------------------------------- Search

    let debounceTimer = null;

    els.searchInput.addEventListener('input', () => {
        clearTimeout(debounceTimer);
        // Nothing to ask the server for a search we still have, so no need to wait either.
        debounceTimer = setTimeout(runSearch, searches.has(els.searchInput.value.trim().toLowerCase()) ? 0 : DEBOUNCE_MS);
    });

    els.searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            clearTimeout(debounceTimer);
            runSearch();
        }
    });

    const SEARCH_MEMORY_MS = 10 * 60 * 1000;
    const searches = new Map(); // term => { at, products }, so a repeated search shows at once

    function showProducts(products) {
        renderResults(products);
        setSearchStatus(products.length
            ? tr`${products.length} ${products.length === 1 ? tr('product') : tr('producten')} gevonden.`
            : tr('Geen producten gevonden.'));
    }

    async function runSearch() {
        const term = els.searchInput.value.trim();

        if (state.searchAbort) state.searchAbort.abort();
        if (state.tab !== 'search' || state.view !== 'lists') setTab('search');

        if (term.length < MIN_CHARS) {
            d.results.replaceChildren();
            d.searchHeading.textContent = tr('Zoekresultaten');
            setSearchStatus(tr('Typ bovenaan minstens 2 tekens om te zoeken.'));
            return;
        }

        d.searchHeading.textContent = tr`Zoekresultaten voor “${term}”`;
        const key = term.toLowerCase();
        const known = searches.get(key);
        if (known && Date.now() - known.at < SEARCH_MEMORY_MS) {
            showProducts(known.products);
            return;
        }

        const controller = new AbortController();
        state.searchAbort = controller;
        setSearchStatus(tr('Zoeken…'));

        try {
            const data = await api(`${SEARCH_URL}?q=${encodeURIComponent(term)}`, { signal: controller.signal });
            const products = data.products || [];
            searches.delete(key);
            searches.set(key, { at: Date.now(), products });
            if (searches.size > 50) searches.delete(searches.keys().next().value);
            showProducts(products);
        } catch (err) {
            if (err.name === 'AbortError') return;
            d.results.replaceChildren();
            setSearchStatus(userMessage(err), true);
        }
    }

    function setSearchStatus(text, isError = false) {
        d.searchStatus.textContent = text;
        d.searchStatus.classList.toggle('error', isError);
    }

    // Photos that come into view are fetched together: the server handles one
    // request at a time, so one by one the last photo would wait for all others.

    const PHOTO_BATCH = 12;
    const readyPhotos = new Set();
    const waiting = new WeakMap(); // img => { src, alt }
    let photoQueue = [];
    let photoTimer = null;

    const photoObserver = 'IntersectionObserver' in window
        ? new IntersectionObserver((entries) => entries.forEach(({ isIntersecting, target }) => {
            if (!isIntersecting) return;
            photoObserver.unobserve(target);
            photoQueue.push(target);
            photoTimer ??= setTimeout(loadPhotos, 20);
        }), { rootMargin: '300px' })
        : null;

    function queuePhoto(img, src, alt) {
        if (!photoObserver || readyPhotos.has(src)) {
            img.alt = alt;
            img.src = src;
            return;
        }
        waiting.set(img, { src, alt });
        photoObserver.observe(img);
    }

    async function loadPhotos() {
        while (photoQueue.length) {
            // Newest first: after a new search the old photos no longer matter.
            const batch = photoQueue.filter((img) => img.isConnected).slice(-PHOTO_BATCH);
            photoQueue = photoQueue.filter((img) => img.isConnected && !batch.includes(img));
            const sources = [...new Set(batch.map((img) => waiting.get(img).src))].filter((src) => !readyPhotos.has(src));
            const ids = (part) => sources.filter((src) => src.includes(part)).map((src) => src.split(part)[1].split('?')[0]);
            if (sources.length) {
                try {
                    await api(`${PICNIC_URL}/images`, { method: 'POST', body: { products: ids('/images/'), recipes: ids('/recipe-images/') } });
                } catch {
                    // Each photo is still fetched on its own below.
                }
            }
            batch.forEach((img) => {
                const { src, alt } = waiting.get(img);
                readyPhotos.add(src);
                img.alt = alt;
                img.src = src;
            });
        }
        photoTimer = null;
    }

    function fillIcon(iconEl, src, alt) {
        const img = iconEl.querySelector('img');
        img.addEventListener('error', () => {
            img.remove();
            iconEl.classList.add('noimg');
        });
        if (src) {
            queuePhoto(img, src, alt);
        } else {
            img.remove();
            iconEl.classList.add('noimg');
        }
    }

    // ---------------------------------------------------------------- Product window

    const p = {
        dialog: document.getElementById('product-dialog'),
        title: document.getElementById('product-title'),
        photo: document.getElementById('product-photo'),
        thumbs: document.getElementById('product-thumbs'),
        sub: document.getElementById('product-sub'),
        status: document.getElementById('product-status'),
        details: document.getElementById('product-details'),
    };
    let openProductId = null;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text) node.textContent = text;
        return node;
    }

    /** Double-click with a mouse, one tap on a touch screen, Enter on a keyboard. */
    function opensProduct(iconEl, product) {
        iconEl.setAttribute('aria-label', tr`Alle informatie over ${product.name}`);
        previewsProduct(iconEl, product);
        iconEl.addEventListener('dblclick', () => openProduct(product));
        iconEl.addEventListener('click', (e) => { if (e.pointerType === 'touch') openProduct(product); });
        iconEl.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                openProduct(product);
            }
        });
    }

    const infoCache = new Map();

    /** Product details, asked once per page visit and shared by preview and window. */
    function productInfo(id) {
        if (!infoCache.has(id)) {
            const request = api(`${PRODUCTS_URL}/${encodeURIComponent(id)}`).then((data) => data.product);
            request.catch(() => infoCache.delete(id));
            infoCache.set(id, request);
        }
        return infoCache.get(id);
    }

    // Preview while the mouse rests on a photo: large photo first, then the info.
    const PREVIEW_PHOTO_MS = 200;
    const PREVIEW_INFO_MS = 600; // resting this long means interest, so only then ask Picnic
    const preview = { card: el('div', 'peek'), anchor: null, timers: [], shown: false };
    preview.card.setAttribute('aria-hidden', 'true'); // the same facts are in the product window
    preview.card.popover = 'manual'; // top layer, so it also shows above the recipe window
    if (preview.card.showPopover) document.body.append(preview.card);

    function hidePreview() {
        preview.timers.forEach(clearTimeout);
        preview.timers = [];
        preview.anchor = null;
        if (preview.shown) preview.card.hidePopover();
        preview.shown = false;
    }

    /** Beside the photo, on the side with room, and always fully on screen. */
    function placePreview() {
        const gap = 12;
        const at = preview.anchor.getBoundingClientRect();
        const { offsetWidth: w, offsetHeight: h } = preview.card;
        const left = at.right + gap + w <= window.innerWidth ? at.right + gap : at.left - gap - w;
        const clamp = (value, size, room) => Math.max(gap, Math.min(value, room - size - gap));
        preview.card.style.left = `${clamp(left, w, window.innerWidth)}px`;
        preview.card.style.top = `${clamp(at.top + at.height / 2 - h / 2, h, window.innerHeight)}px`;
    }

    function previewsProduct(node, product) {
        if (!preview.card.showPopover) return; // older browsers, such as a fridge's
        node.removeAttribute('title'); // the browser's own tooltip would cover the preview
        node.addEventListener('pointerenter', (e) => {
            if (e.pointerType !== 'mouse') return;
            hidePreview();
            preview.anchor = node;
            preview.timers = [
                setTimeout(() => showPreview(node, product), PREVIEW_PHOTO_MS),
                setTimeout(() => fillPreview(node, product), PREVIEW_INFO_MS),
            ];
        });
        node.addEventListener('pointerleave', hidePreview);
    }

    function showPreview(node, product) {
        if (!node.isConnected) return hidePreview();
        const body = el('div', 'peek-info');
        body.append(el('strong', 'peek-name', product.name), el('span', 'peek-sub', [product.unit_quantity, formatPrice(product.price_cents)].filter(Boolean).join(' · ')));
        if (product.promotion) body.append(el('span', 'deal', phrase(product.promotion)));
        const nodes = [body];
        if (product.image_src) {
            const img = el('img');
            img.alt = '';
            img.addEventListener('error', () => img.remove());
            img.src = product.image_src;
            nodes.unshift(img);
        }
        preview.card.replaceChildren(...nodes);
        preview.card.showPopover();
        preview.shown = true;
        placePreview();
    }

    async function fillPreview(node, product) {
        let info;
        try {
            info = await productInfo(product.id);
        } catch {
            return; // photo, name and price stay; the product window explains the error
        }
        if (preview.anchor !== node || !node.isConnected) return;

        const more = el('div', 'peek-more');
        const diet = el('ul', 'peek-diet');
        diet.append(...info.diet.map((fact) => el('li', `diet-${fact.tone}`, fact.title)));
        more.append(diet);
        if (info.ingredients) more.append(el('p', 'peek-ingredients', tr`Ingrediënten: ${info.ingredients}`));
        else if (info.highlights.length) more.append(el('p', 'peek-ingredients', info.highlights.slice(0, 3).join(' · ')));
        more.append(el('p', 'peek-hint', tr`Controleer altijd de verpakking.${node.matches('.tile-icon') ? tr(' Dubbelklik voor alles.') : ''}`));
        preview.card.querySelector('.peek-info').append(more);
        placePreview();

        const img = preview.card.querySelector('img');
        if (img && info.images.length) {
            const large = new Image();
            large.onload = () => { if (img.isConnected) img.src = large.src; };
            large.src = info.images[0].large;
        }
    }

    window.addEventListener('scroll', hidePreview, { capture: true, passive: true });
    document.addEventListener('pointerdown', hidePreview, true);
    document.addEventListener('keydown', hidePreview, true);
    // A photo that is re-rendered away never sends pointerleave.
    document.addEventListener('pointermove', () => { if (preview.anchor && !preview.anchor.isConnected) hidePreview(); }, { passive: true });

    async function openProduct(product) {
        if (openProductId === product.id) return;
        hidePreview();
        openProductId = product.id;
        p.title.textContent = product.name;
        p.sub.textContent = [product.unit_quantity, formatPrice(product.price_cents)].filter(Boolean).join(' · ');
        p.photo.alt = product.name;
        lowFor = product;
        showLowButton();
        showFavoriteButton();
        w.button.textContent = tr('Vraag aan');
        p.photo.hidden = !product.image_src;
        if (product.image_src) p.photo.src = product.image_src; else p.photo.removeAttribute('src');
        p.thumbs.replaceChildren();
        p.details.replaceChildren();
        p.status.textContent = tr('Informatie ophalen…');
        p.status.classList.remove('error');
        if (!p.dialog.open) p.dialog.showModal();
        p.dialog.scrollTop = 0;

        try {
            const info = await productInfo(product.id);
            if (openProductId !== product.id) return;
            p.status.textContent = '';
            renderProduct(info);
        } catch (err) {
            if (openProductId !== product.id) return;
            p.status.textContent = userMessage(err);
            p.status.classList.add('error');
        }
    }

    /** Keep the small photo visible until the large one has loaded. */
    function showPhoto(image, button) {
        p.thumbs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(b === button)));
        p.photo.dataset.wanted = image.large;
        const large = new Image();
        const id = openProductId;
        large.onload = () => {
            if (openProductId !== id || p.photo.dataset.wanted !== image.large) return;
            p.photo.src = image.large;
            p.photo.hidden = false;
        };
        large.src = image.large;
    }

    function renderProduct(info) {
        const buttons = info.images.map((image, i) => {
            const button = el('button');
            button.type = 'button';
            button.setAttribute('aria-label', tr`Foto ${i + 1}`);
            const img = el('img');
            img.src = image.thumb;
            img.alt = '';
            button.append(img);
            button.addEventListener('click', () => showPhoto(image, button));
            return button;
        });
        if (buttons.length > 1) p.thumbs.replaceChildren(...buttons);
        if (info.images.length) showPhoto(info.images[0], buttons[0]);

        const nodes = [];
        const section = (title, ...content) => nodes.push(el('h3', '', title), ...content);

        const diet = el('ul', 'diet');
        diet.append(...info.diet.map((fact) => {
            const item = el('li', `diet-${fact.tone}`);
            item.append(el('strong', '', fact.title), el('span', '', fact.text));
            return item;
        }));
        nodes.push(diet, el('p', 'note', tr('Automatisch afgeleid uit de tekst van Picnic. Controleer altijd de verpakking.')));

        section(tr('Ingrediënten'), el('p', '', info.ingredients || tr('Picnic geeft geen ingrediënten voor dit product.')));

        if (info.contains.length || info.may_contain.length) {
            const lines = [];
            if (info.contains.length) lines.push(el('p', '', tr`Bevat: ${info.contains.map((name) => tr(name)).join(', ')}`));
            if (info.may_contain.length) lines.push(el('p', '', tr`Bevat mogelijk: ${info.may_contain.map((name) => tr(name)).join(', ')}`));
            section(tr('Allergenen'), ...lines);
        }

        if (info.nutrition.length) {
            const table = el('table', 'nutrition');
            table.append(...info.nutrition.map(({ label, value }) => {
                const row = el('tr', label.toLowerCase().startsWith('waarvan') ? 'sub' : '');
                const th = el('th', '', tr(label));
                th.scope = 'row';
                row.append(th, el('td', '', value));
                return row;
            }));
            section(tr`Voedingswaarde${info.nutrition_basis ? ` (${info.nutrition_basis.toLowerCase()})` : ''}`, table);
        }

        if (info.description || info.highlights.length) {
            const list = el('ul', 'highlights');
            list.append(...info.highlights.map((h) => el('li', '', h)));
            section(tr('Over dit product'), ...(info.description ? [el('p', '', info.description)] : []), ...(info.highlights.length ? [list] : []));
        }

        info.sections.forEach(({ title, text }) => section(tr(title), el('p', '', text)));
        p.details.replaceChildren(...nodes);
    }

    document.getElementById('product-close').addEventListener('click', () => p.dialog.close());
    p.dialog.addEventListener('click', (e) => { if (e.target === p.dialog) p.dialog.close(); });
    p.dialog.addEventListener('close', () => { openProductId = null; });

    function renderResults(products) {
        showCards(d.results, products.map(productCard));
    }

    // One choice for every page with products; kept until the page is reloaded.
    let sortBy = '';
    const sortMenus = [...document.querySelectorAll('.sort-row'), ...detail.querySelectorAll('.sort-row')].map((row) => ({
        row,
        button: row.querySelector('.sort-button'),
        now: row.querySelector('.sort-now'),
        menu: row.querySelector('.sort-menu'),
        options: [...row.querySelectorAll('[data-sort]')],
    }));
    const sortedLists = new Set();

    function showCards(list, cards) {
        cards.forEach((card, i) => { card.dataset.place = i; }); // Picnic's own order, to go back to
        list.replaceChildren(...cards);
        sortedLists.add(list);
        sortCards(list);
    }

    function sortCards(list) {
        const order = productOrder(sortBy);
        const place = (card) => Number(card.dataset.place);
        list.classList.toggle('by-unit', sortBy === 'unit');
        list.append(...[...list.children].sort((a, b) => (order ? order(cardProducts.get(a), cardProducts.get(b)) : 0) || place(a) - place(b)));
    }

    function chooseSort(key) {
        sortBy = key;
        sortMenus.forEach(({ button, now, options }) => {
            options.forEach((option) => {
                const chosen = option.dataset.sort === key;
                option.setAttribute('aria-selected', String(chosen));
                if (chosen) now.textContent = option.querySelector('span').textContent.trim().replace(/\s+/g, ' ');
            });
            button.classList.toggle('on', key !== '');
        });
        sortedLists.forEach(sortCards);
    }

    sortMenus.forEach(({ row, button, menu, options }) => {
        const toggle = (open) => {
            menu.hidden = !open;
            button.setAttribute('aria-expanded', String(open));
            if (open) options.find((option) => option.dataset.sort === sortBy).focus({ preventScroll: true });
        };
        button.addEventListener('click', () => toggle(menu.hidden));
        menu.addEventListener('click', (e) => {
            const option = e.target.closest('[data-sort]');
            if (!option) return;
            chooseSort(option.dataset.sort);
            toggle(false);
            button.focus({ preventScroll: true });
        });
        menu.addEventListener('keydown', (e) => {
            const at = options.indexOf(document.activeElement);
            const next = { ArrowDown: at + 1, ArrowUp: at - 1, Home: 0, End: options.length - 1 }[e.key];
            if (next !== undefined) options[Math.min(options.length - 1, Math.max(0, next))].focus();
            else if (e.key === 'Enter' || e.key === ' ') options[at]?.click();
            else if (e.key === 'Escape') {
                toggle(false);
                button.focus();
            } else return;
            e.preventDefault();
        });
        // A tap next to it, or tabbing on, closes it.
        document.addEventListener('pointerdown', (e) => { if (!menu.hidden && !row.contains(e.target)) toggle(false); });
        row.addEventListener('focusout', (e) => { if (e.relatedTarget && !row.contains(e.relatedTarget)) toggle(false); });
    });

    function productCard(product) {
        const node = tpl('result-template');
        node.dataset.product = product.id;
        cardProducts.set(node, product);
        fillIcon(node.querySelector('.tile-icon'), product.image_src, product.name);
        opensProduct(node.querySelector('.tile-icon'), product);
        node.querySelector('.tile-title').textContent = product.name;
        const sub = node.querySelector('.tile-sub');
        const price = document.createElement('span');
        price.className = 'price';
        price.textContent = formatPrice(product.price_cents);
        sub.append(price);
        if (product.original_price_cents) {
            const old = document.createElement('s');
            old.textContent = formatPrice(product.original_price_cents);
            sub.append(' ', old);
        }
        if (product.unit_quantity) sub.append(` · ${product.unit_quantity}`);
        const per = unitPrice(product);
        if (per) {
            const unit = { kilo: tr('per kilo'), liter: tr('per liter'), piece: tr('per stuk') }[per.unit];
            sub.after(el('span', 'tile-unit', `${formatPrice(per.cents)} ${unit}`));
        }
        if (product.promotion) {
            const deal = document.createElement('span');
            deal.className = 'deal';
            deal.textContent = phrase(product.promotion);
            sub.after(deal);
        }
        if (product.saved_cents > product.price_cents) {
            sub.after(el('span', 'deal', tr`${formatPrice(product.saved_cents - product.price_cents)} goedkoper dan eerst`));
        }
        if (product.gone) sub.after(el('span', 'deal warn', tr('Nu niet gevonden bij Picnic')));
        filterCard(node);

        const heart = node.querySelector('.heart');
        heart.dataset.product = product.id;
        heart.dataset.name = product.name;
        markHeart(heart);
        heart.addEventListener('click', () => toggleFavorite(product, heart));

        const button = node.querySelector('.tile-add');
        button.setAttribute('aria-label', tr`${product.name} toevoegen`);
        const amount = node.querySelector('.qty-input');
        amount.setAttribute('aria-label', tr`Aantal ${product.name}`);
        amount.addEventListener('focus', () => amount.select());
        amount.addEventListener('keydown', (e) => { if (e.key === 'Enter') button.click(); });
        button.addEventListener('click', async () => {
            const quantity = typedQuantity(amount);
            if (quantity !== null && await addProduct(product, button, quantity)) amount.value = 1;
        });
        return node;
    }

    // ---------------------------------------------------------------- Lists

    function defaultListName() {
        const now = new Date();
        return tr`Nieuwe lijst ${now.toLocaleDateString(LOCALE)} ${now.toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' })}`;
    }

    const isFinished = (list) => list.status === 'done' || list.status === 'cancelled';
    const STATUS_NAMES = { done: tr('Klaar'), cancelled: tr('Geannuleerd') };

    /** The open list; a new one when there is none or when it is finished. */
    async function ensureList(name = defaultListName()) {
        if (state.list && !isFinished(state.list)) return state.list;
        const data = await api(LISTS_URL, { method: 'POST', body: { name } });
        state.list = data.list;
        localStorage.setItem(STORAGE_KEY, String(data.list.id));
        await loadLists();
        return state.list;
    }

    const MAX_QUANTITY = 999;

    /** The typed amount, or null (with a message) when it is not a whole number from 1 to the maximum. */
    function typedQuantity(input) {
        const quantity = Number(input.value);
        if (Number.isInteger(quantity) && quantity >= 1 && quantity <= MAX_QUANTITY) return quantity;
        setMessage(tr`Typ een heel aantal van 1 tot ${MAX_QUANTITY}.`, true);
        return null;
    }

    const askBox = {
        dialog: document.getElementById('ask-dialog'),
        title: document.getElementById('ask-title'),
        text: document.getElementById('ask-text'),
        items: document.getElementById('ask-items'),
        note: document.getElementById('ask-note'),
        yes: document.getElementById('ask-yes'),
        no: document.getElementById('ask-no'),
    };

    /**
     * Our own "are you sure?". True only for the yes button; Escape or a tap next to it is no.
     * `items` are products with `facts`: what is already known about each.
     */
    function ask({ title, text = '', items = [], note = '', yes, no = tr('Annuleren'), danger = false }) {
        const { dialog } = askBox;
        if (dialog.open) return Promise.resolve(false);
        askBox.title.textContent = title;
        askBox.text.textContent = text;
        askBox.note.textContent = note;
        askBox.yes.textContent = yes;
        askBox.no.textContent = no;
        dialog.classList.toggle('danger', danger);
        askBox.items.replaceChildren(...items.map(({ name, image_src: src, facts }) => {
            const item = el('li');
            const icon = el('span', 'tile-icon');
            icon.append(photo(src));
            const about = el('span', 'ask-about');
            about.append(el('strong', '', name), ...facts.map((fact) => el('span', '', fact)));
            item.append(icon, about);
            return item;
        }));
        return new Promise((resolve) => {
            let answer = false;
            askBox.yes.onclick = () => { answer = true; dialog.close(); };
            askBox.no.onclick = () => dialog.close();
            dialog.onclick = (e) => { if (e.target === dialog) dialog.close(); };
            dialog.onclose = () => resolve(answer);
            dialog.showModal();
            (danger || items.length ? askBox.no : askBox.yes).focus({ preventScroll: true });
        });
    }

    const BOUGHT_MEMORY_MS = 2 * 60 * 1000;
    let bought = null; // { at, data }: what is in the Picnic cart and what was ordered in the last two weeks

    /** Never keeps anyone waiting: without an answer in time, nothing is asked. */
    function boughtBefore() {
        if (!bought || Date.now() - bought.at > BOUGHT_MEMORY_MS) {
            bought = { at: Date.now(), data: api(`${PICNIC_URL}/bought`).catch(() => ({ cart: {}, ordered: {} })) };
        }
        return Promise.race([bought.data, new Promise((resolve) => { setTimeout(resolve, 5000, { cart: {}, ordered: {} }); })]);
    }

    /** What is known about a product: on this list, in the cart, ordered lately. */
    function knownAbout(id, known, list) {
        const onList = list?.items.find((item) => item.picnic_product_id === id);
        const order = known.ordered[id];
        return [
            onList && tr`${onList.quantity}× op de lijst “${list.name}”`,
            known.cart[id] && tr`${known.cart[id]}× in de Picnic-winkelmand`,
            order && tr`${order.quantity}× besteld, bezorging ${day(order.at)}`,
        ].filter(Boolean);
    }

    /** The admin is asked before adding what is already there. */
    async function sureToAdd(products) {
        if (!IS_ADMIN) return true;
        const known = await boughtBefore();
        const list = state.list && !isFinished(state.list) ? state.list : null;
        const items = products
            .map((product) => ({ name: product.name, image_src: product.image_src, facts: knownAbout(product.id, known, list) }))
            .filter(({ facts }) => facts.length);
        return !items.length || ask({
            title: tr('Nog een keer toevoegen?'),
            text: items.length === 1 ? tr('Dit product heb je al toegevoegd of besteld.') : tr('Deze producten heb je al toegevoegd of besteld.'),
            items,
            yes: tr('Ja, toevoegen'),
            no: tr('Nee'),
        });
    }

    async function addProduct(product, button, quantity = 1) {
        button.disabled = true;
        try {
            if (!await sureToAdd([product])) return false;
            const list = await ensureList();
            const data = await api(`${LISTS_URL}/${list.id}/items`, {
                method: 'POST',
                body: {
                    picnic_product_id: product.id,
                    name: product.name,
                    price_cents: product.price_cents,
                    unit_quantity: product.unit_quantity,
                    image_id: product.image_id,
                    quantity,
                    added_by: prefs.name || null,
                },
            });
            setList(data.list);
            const onList = data.list.items.find((i) => i.picnic_product_id === product.id);
            if (product.max_count && onList && onList.quantity > product.max_count) {
                setMessage(tr`Let op: Picnic levert er maximaal ${product.max_count} van ${product.name} per bestelling. Er staan er nu ${onList.quantity} op je lijst.`, true);
            }
            button.textContent = quantity > 1 ? `${quantity}× ✓` : tr('Toegevoegd ✓');
            button.classList.add('done');
            setTimeout(() => { button.textContent = tr('Toevoegen'); button.classList.remove('done'); }, 1200);
            return true;
        } catch (err) {
            setMessage(userMessage(err), true);
            return false;
        } finally {
            button.disabled = false;
        }
    }

    /** What leaves a list also leaves the Picnic cart, as far as that list put it there. */
    function tellCart(cart) {
        if (!cart) return;
        bought = null;
        if (cart.kept) setMessage(tr('Van de lijst gehaald. Het zit nog in de Picnic-winkelmand: alleen de beheerder kan het daar weghalen.'));
        else if (cart.failed) setMessage(tr('Van de lijst gehaald, maar niet alles is uit je Picnic-winkelmand. Kijk bij Winkelmand.'), true);
        else setMessage(tr`Ook uit je Picnic-winkelmand gehaald: ${cart.removed}×.`);
        if (cart.removed) loadOverview(true);
    }

    async function changeQuantity(item, quantity) {
        const url = `${LISTS_URL}/${state.list.id}/items/${item.id}`;
        try {
            const data = quantity < 1
                ? await api(url, { method: 'DELETE' })
                : await api(url, { method: 'PATCH', body: { quantity } });
            setList(data.list);
            tellCart(data.cart);
        } catch (err) {
            setMessage(userMessage(err), true);
        }
    }

    async function removeItem(item) {
        try {
            const data = await api(`${LISTS_URL}/${state.list.id}/items/${item.id}`, { method: 'DELETE' });
            setList(data.list);
            tellCart(data.cart);
        } catch (err) {
            setMessage(userMessage(err), true);
        }
    }

    /** Make `list` the open list and keep the summaries in sync. */
    function setList(list) {
        state.list = list;
        if (list) {
            localStorage.setItem(STORAGE_KEY, String(list.id));
            const summary = state.lists.find((l) => l.id === list.id);
            if (summary) Object.assign(summary, { name: list.name, item_count: list.item_count, total_cents: list.total_cents, is_standard: list.is_standard, status: list.status });
        } else {
            localStorage.removeItem(STORAGE_KEY);
        }
        d.listName.value = list ? list.name : '';
        document.querySelectorAll('[data-target-list]').forEach((n) => {
            n.textContent = list && !isFinished(list) ? tr`Toevoegen aan: ${list.name}` : tr('Toevoegen aan: een nieuwe lijst');
        });
        renderDetail();
        renderRows();
        renderStandard();
    }

    function renderDetail() {
        const items = state.list ? state.list.items : [];

        d.listItems.replaceChildren(...items.map((item) => {
            const node = tpl('item-template');
            fillIcon(node.querySelector('.tile-icon'), item.image_src, item.name);
            opensProduct(node.querySelector('.tile-icon'), { ...item, id: item.picnic_product_id });
            node.querySelector('.tile-title').textContent = item.name;
            node.querySelector('.tile-sub').textContent =
                [item.unit_quantity, tr`${formatPrice(item.price_cents)} per stuk`, item.added_by && tr`door ${item.added_by}`].filter(Boolean).join(' · ');
            const amount = node.querySelector('.item-qty');
            amount.value = item.quantity;
            amount.setAttribute('aria-label', tr`Aantal ${item.name}`);
            amount.addEventListener('focus', () => amount.select());
            amount.addEventListener('keydown', (e) => { if (e.key === 'Enter') amount.blur(); });
            amount.addEventListener('change', () => {
                const quantity = typedQuantity(amount);
                if (quantity === null) amount.value = item.quantity;
                else if (quantity !== item.quantity) changeQuantity(item, quantity);
            });
            node.querySelector('.item-total').textContent = formatPrice(item.line_total_cents);
            node.querySelector('.stepper').setAttribute('aria-label', tr`Aantal ${item.name}`);

            const inc = node.querySelector('.item-inc');
            inc.disabled = item.quantity >= MAX_QUANTITY;
            inc.addEventListener('click', () => changeQuantity(item, item.quantity + 1));
            node.querySelector('.item-dec').addEventListener('click', () => changeQuantity(item, item.quantity - 1));
            const remove = node.querySelector('.item-remove');
            remove.setAttribute('aria-label', tr`${item.name} verwijderen`);
            remove.addEventListener('click', () => removeItem(item));
            return node;
        }));

        d.listEmpty.hidden = items.length > 0;
        d.statCount.textContent = state.list ? state.list.item_count : 0;
        d.grandTotal.textContent = formatPrice(state.list ? state.list.total_cents : 0);
        if (d.deleteList) d.deleteList.disabled = !state.list; // only the admin has it
        d.copyList.disabled = !state.list;
        showBudget(d.budget, state.list ? state.list.total_cents : 0);
        if (d.standard) {
            d.standard.disabled = !state.list;
            d.standard.textContent = state.list?.is_standard ? tr('Niet meer de standaardbestelling') : tr('Maak standaardbestelling');
        }
        d.status.forEach((button) => {
            const current = state.list?.status ?? 'open';
            button.setAttribute('aria-pressed', String(button.dataset.status === current));
            button.disabled = !state.list || (state.list.is_standard && button.dataset.status !== 'open');
        });
        if (d.toCart && !state.sending) d.toCart.disabled = items.length === 0 || isFinished(state.list);

        // Preview: a "screenshot" of the list made of its product images.
        const images = items.filter((i) => i.image_src).slice(0, 6);
        if (images.length) {
            d.preview.replaceChildren(...images.map((i) => {
                const img = document.createElement('img');
                img.src = i.image_src;
                img.alt = '';
                return img;
            }), ...Array.from({ length: Math.max(0, 3 - images.length) }, () => {
                const ph = document.createElement('span');
                ph.className = 'placeholder';
                return ph;
            }));
        } else {
            const empty = document.createElement('div');
            empty.className = 'preview-empty';
            const em = document.createElement('em');
            em.textContent = tr('overzichtelijk');
            const text = document.createElement('p');
            text.append(tr('Je boodschappen, '), document.createElement('br'), em, '.');
            empty.append(text);
            d.preview.replaceChildren(empty);
        }
    }

    function makeRow({ id, name, itemCount, totalCents, draft, status }) {
        const row = tpl('row-template');
        const isOpen = draft ? !state.list : state.list && state.list.id === id;
        row.classList.toggle('open', Boolean(isOpen && state.expanded));
        row.classList.toggle('draft', draft);
        row.setAttribute('aria-expanded', String(Boolean(isOpen && state.expanded)));
        row.querySelector('.row-name').textContent = name;
        row.querySelector('.row-status').textContent = STATUS_NAMES[status] ?? (draft ? tr('Niet bewaard') : isOpen ? tr('Geopend') : tr('Bewaard'));
        row.querySelector('.row-flag').textContent = STATUS_NAMES[status] ?? '';
        if (STATUS_NAMES[status]) row.classList.add('finished', status);
        row.querySelector('.row-count').textContent = itemCount;
        row.querySelector('.row-total').textContent = formatPrice(totalCents);

        const open = async (tab) => {
            if (isOpen) {
                state.expanded = tab ? true : !state.expanded;
                if (tab) setTab(tab); else renderRows();
                return;
            }
            state.expanded = true;
            if (draft) setList(null); else await openList(id);
            if (tab) setTab(tab);
        };

        row.addEventListener('click', () => open());
        row.addEventListener('keydown', (e) => {
            if (e.target === row && (e.key === 'Enter' || e.key === ' ')) {
                e.preventDefault();
                open();
            }
        });
        row.querySelector('.row-search').addEventListener('click', async (e) => {
            e.stopPropagation();
            await open('search');
            els.searchInput.focus();
        });
        row.querySelector('.row-settings').addEventListener('click', (e) => {
            e.stopPropagation();
            open('settings');
        });
        return { row, isOpen };
    }

    function renderRows() {
        const filter = state.filter.toLowerCase();
        const rows = [];

        if (!state.list) {
            rows.push(makeRow({ name: tr('Nieuwe lijst'), itemCount: 0, totalCents: 0, draft: true }));
        }

        // Finished lists at the bottom.
        [...state.lists].sort((a, b) => isFinished(a) - isFinished(b))
            .filter((l) => !filter || l.name.toLowerCase().includes(filter) || (state.list && state.list.id === l.id))
            .forEach((l) => rows.push(makeRow({
                id: l.id, name: l.name, itemCount: l.item_count, totalCents: l.total_cents, draft: false, status: l.status,
            })));

        const nodes = [];
        rows.forEach(({ row, isOpen }) => {
            nodes.push(row);
            if (isOpen && state.expanded) nodes.push(detail);
        });

        if (state.lists.length === 0 && !state.list) {
            const hint = document.createElement('div');
            hint.className = 'empty-row';
            hint.textContent = tr('Nog geen bewaarde lijsten.');
            nodes.push(hint);
        }

        els.listRows.replaceChildren(...nodes);
        const n = state.lists.length;
        els.listCount.textContent = tr`${n} ${n === 1 ? tr('lijst') : tr('lijsten')} totaal`;
    }

    async function loadLists() {
        try {
            const data = await api(LISTS_URL);
            state.lists = data.lists || [];
            state.budget = data.budget_cents;
        } catch (err) {
            setMessage(userMessage(err), true);
        }
        renderRows();
        renderStandard();
    }

    async function openList(id) {
        try {
            const data = await api(`${LISTS_URL}/${id}`);
            setList(data.list);
            setMessage('');
        } catch (err) {
            setMessage(userMessage(err), true);
        }
    }

    els.listFilter.addEventListener('input', () => {
        state.filter = els.listFilter.value.trim();
        renderRows();
    });

    els.newList.addEventListener('click', () => {
        state.expanded = true;
        setList(null);
        setTab('search');
        setMessage(tr('Nieuwe, lege lijst. Zoek bovenaan een product en klik op “Toevoegen”.'));
        els.searchInput.focus();
    });

    d.saveForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const name = d.listName.value.trim();
        if (!name) {
            setMessage(tr('Geef de lijst een naam.'), true);
            return;
        }
        try {
            const data = state.list
                ? await api(`${LISTS_URL}/${state.list.id}`, { method: 'PATCH', body: { name } })
                : await api(LISTS_URL, { method: 'POST', body: { name } });
            await loadLists();
            setList(data.list);
            setMessage(tr`Lijst “${data.list.name}” is bewaard.`);
        } catch (err) {
            setMessage(userMessage(err), true);
        }
    });

    d.copyList.addEventListener('click', async () => {
        if (!state.list) return;
        try {
            const data = await api(`${LISTS_URL}/${state.list.id}/copy`, { method: 'POST' });
            await loadLists();
            setList(data.list);
            setTab('items');
            setMessage(tr`Kopie gemaakt: “${data.list.name}”. De prijzen zijn overgenomen van de oude lijst.`);
        } catch (err) {
            setMessage(userMessage(err), true);
        }
    });

    if (d.toCart) d.toCart.addEventListener('click', () => sendToCart(state.list, d.toCart));

    async function sendToCart(list, button) {
        if (!list || state.sending) return;
        let items = [];
        if (IS_ADMIN) {
            button.disabled = true;
            bought = null;
            const known = await boughtBefore();
            button.disabled = false;
            items = (list.items ?? [])
                .map((item) => ({ name: item.name, image_src: item.image_src, facts: knownAbout(item.picnic_product_id, known) }))
                .filter(({ facts }) => facts.length);
        }
        const sure = await ask({
            title: tr('In je Picnic-winkelmand zetten?'),
            text: tr`${list.item_count} producten van “${list.name}” komen bij wat er al in zit.` + (items.length ? ` ${tr('Let op, dit heb je al:')}` : ''),
            items,
            note: tr('Bestellen en betalen doe je zelf in de Picnic-app.'),
            yes: tr('In winkelmand'),
        });
        if (!sure) return;

        const label = button.textContent;
        state.sending = true;
        button.disabled = true;
        button.textContent = tr('Bezig…');
        try {
            const { added, missing } = await api(`${LISTS_URL}/${list.id}/cart`, { method: 'POST' });
            const names = missing.map((m) => `${m.quantity}× ${m.name}`).join(', ');
            setMessage(missing.length
                ? tr`${added} van ${list.item_count} producten staan in je Picnic-winkelmand. Niet gelukt: ${names}.`
                : tr`Gelukt: ${added} producten staan in je Picnic-winkelmand. Rond de bestelling af in de Picnic-app.`, missing.length > 0);
        } catch (err) {
            setMessage(userMessage(err), true);
        } finally {
            state.sending = false;
            bought = null;
            button.textContent = label;
            renderDetail();
            renderStandard();
            els.listMessage.scrollIntoView({ block: 'nearest' });
            loadOverview(true);
        }
    }

    d.status.forEach((button) => button.addEventListener('click', async () => {
        const { status } = button.dataset;
        if (!state.list || state.list.status === status) return;
        try {
            const { list } = await api(`${LISTS_URL}/${state.list.id}/status`, { method: 'PUT', body: { status } });
            setList(list);
            const inCart = status === 'cancelled' && list.items.some((item) => item.in_cart > 0);
            setMessage(status === 'open'
                ? tr`“${list.name}” staat weer open.`
                : tr`“${list.name}” is gemarkeerd als ${STATUS_NAMES[status].toLowerCase()}.`
                    + (inCart ? ` ${tr('Let op: producten van deze lijst kunnen nog in je Picnic-winkelmand zitten.')}` : ''));
        } catch (err) {
            setMessage(userMessage(err), true);
        }
    }));

    d.standard?.addEventListener('click', async () => {
        try {
            const { list } = await api(`${LISTS_URL}/${state.list.id}/standard`, { method: 'PUT', body: { on: !state.list.is_standard } });
            await loadLists();
            setList(list);
            setMessage(list.is_standard
                ? tr`“${list.name}” is nu de standaardbestelling. Op het overzicht zet je hem met één knop in de winkelmand.`
                : tr`“${list.name}” is niet meer de standaardbestelling.`);
        } catch (err) {
            setMessage(userMessage(err), true);
        }
    });

    d.deleteList?.addEventListener('click', async () => {
        if (!state.list || !await ask({
            title: tr('Lijst verwijderen?'),
            text: tr`“${state.list.name}” wordt voorgoed verwijderd.`,
            note: state.list.items.some((item) => item.in_cart > 0) ? tr('Wat deze lijst in je Picnic-winkelmand heeft gezet, gaat er ook uit.') : '',
            yes: tr('Verwijderen'),
            danger: true,
        })) return;
        try {
            const gone = await api(`${LISTS_URL}/${state.list.id}`, { method: 'DELETE' });
            const name = state.list.name;
            state.list = null;
            await loadLists();
            setList(null);
            setTab('items');
            setMessage(tr`Lijst “${name}” is verwijderd.`);
            tellCart(gone?.cart);
        } catch (err) {
            setMessage(userMessage(err), true);
        }
    });

    // ---------------------------------------------------------------- Categories

    const b = {
        title: document.getElementById('browse-title'),
        back: document.getElementById('browse-back'),
        status: document.getElementById('browse-status'),
        tiles: document.getElementById('browse-tiles'),
        products: document.getElementById('browse-products'),
    };
    let trail = null; // opened categories, or null before the first visit
    let browseRequest = 0;

    function showStatus(node, text, isError = false) {
        node.textContent = text;
        node.classList.toggle('error', isError);
    }

    function photo(src, alt = '') {
        const img = el('img');
        img.loading = 'lazy';
        img.addEventListener('error', () => { img.style.visibility = 'hidden'; });
        if (src) queuePhoto(img, src, alt); else img.style.visibility = 'hidden';
        return img;
    }

    /** No category: main ones. One: its subcategories (halal: products). Two: products. */
    async function openCategory(next) {
        trail = next;
        const current = trail[trail.length - 1];
        const request = ++browseRequest;
        b.title.textContent = current ? tr(current.name) : tr('Categorieën');
        b.back.hidden = !current;
        b.tiles.replaceChildren();
        b.products.replaceChildren();
        showStatus(b.status, tr('Laden…'));
        window.scrollTo({ top: 0 });

        try {
            const path = current ? `/${encodeURIComponent(current.id)}` : '';
            const wantsProducts = trail.length === 2 || (current && current.has_products);
            const data = await api(`${PICNIC_URL}/categories${path}${wantsProducts ? '/products' : ''}`);
            if (request !== browseRequest) return;
            const found = data.products || data.categories;
            const halal = current && current.id === 'halal';
            showStatus(b.status, !found.length ? tr('Hier staat nu niets.')
                : halal ? tr`${found.length} producten met “halal” in de naam. Controleer altijd de verpakking.` : '');
            if (data.products) {
                showCards(b.products, data.products.map(productCard));
                return;
            }
            b.tiles.replaceChildren(...data.categories.map((category) => {
                const item = el('li');
                const button = el('button', 'cat');
                button.type = 'button';
                let picture = photo(category.image_src);
                if (category.id === 'halal') {
                    picture = el('span', 'cat-halal', 'حلال');
                    picture.lang = 'ar';
                    picture.setAttribute('aria-hidden', 'true');
                }
                button.append(picture, el('span', '', tr(category.name)));
                button.addEventListener('click', () => openCategory([...trail, category]));
                item.append(button);
                return item;
            }));
        } catch (err) {
            if (request === browseRequest) showStatus(b.status, userMessage(err), true);
        }
    }

    b.back.addEventListener('click', () => openCategory(trail.slice(0, -1)));

    // ---------------------------------------------------------------- Recipes

    const r = {
        form: document.getElementById('recipe-search'),
        input: document.getElementById('recipe-input'),
        filters: document.getElementById('recipe-filters'),
        maxTime: document.getElementById('recipe-time-max'),
        status: document.getElementById('recipes-status'),
        list: document.getElementById('recipes'),
        dialog: document.getElementById('recipe-dialog'),
        title: document.getElementById('recipe-title'),
        photo: document.getElementById('recipe-photo'),
        description: document.getElementById('recipe-description'),
        time: document.getElementById('recipe-time'),
        portions: document.getElementById('portions'),
        dec: document.getElementById('portions-dec'),
        inc: document.getElementById('portions-inc'),
        dialogStatus: document.getElementById('recipe-status'),
        body: document.getElementById('recipe-body'),
        total: document.getElementById('recipe-total'),
        add: document.getElementById('recipe-add'),
    };
    let recipesLoaded = false;
    let recipesRequest = 0;
    let recipe = null;      // { id, name, portions, chosen: [{ item, box }] }
    let recipeRequest = 0;
    let portionsTimer = null;

    let recipeList = [];   // what Picnic returned, before the time filter
    let recipeLabel = '';

    /** Filters are Picnic searches; it has no labels of its own to filter on. */
    const RECIPE_FILTERS = [
        [tr('Populair'), ''], [tr('Airfryer'), 'airfryer'], [tr('Kip'), 'kip'], [tr('Vis'), 'vis'], [tr('Vegetarisch'), 'vegetarisch'], [tr('Pasta'), 'pasta'],
        [tr('Rijst'), 'rijst'], [tr('Salade'), 'salade'], [tr('Soep'), 'soep'], [tr('Wraps'), 'wraps'], [tr('Ontbijt'), 'ontbijt'],
    ];

    r.filters.append(...RECIPE_FILTERS.map(([name, term]) => {
        const chip = el('button', 'chip', name);
        chip.type = 'button';
        chip.dataset.term = term;
        chip.addEventListener('click', () => {
            r.input.value = '';
            loadRecipes(term);
        });
        return chip;
    }));

    r.maxTime.addEventListener('change', renderRecipes);

    /** Total minutes of "20 min", "1 uur 10 min" or "15 min bereiden | 1 u 5 min totaal"; null when unknown. */
    function totalMinutes(text) {
        const total = (text ?? '').split('|').pop();
        const hours = total.match(/(\d+)\s*u/);
        const minutes = total.match(/(\d+)\s*min/);
        return hours || minutes ? Number(hours?.[1] ?? 0) * 60 + Number(minutes?.[1] ?? 0) : null;
    }

    async function loadRecipes(term = '') {
        const request = ++recipesRequest;
        r.filters.querySelectorAll('button').forEach((c) => c.setAttribute('aria-pressed', String(c.dataset.term === term.toLowerCase())));
        recipeList = [];
        r.list.replaceChildren();
        showStatus(r.status, tr('Recepten laden…'));
        try {
            const data = await api(`${PICNIC_URL}/recipes${term ? `/search?q=${encodeURIComponent(term)}` : ''}`);
            if (request !== recipesRequest) return;
            recipesLoaded = true;
            recipeList = data.recipes;
            recipeLabel = term ? tr`voor “${term}”` : tr('nu populair');
            renderRecipes();
        } catch (err) {
            if (request === recipesRequest) showStatus(r.status, userMessage(err), true);
        }
    }

    function renderRecipes() {
        if (!recipesLoaded) return;
        const max = Number(r.maxTime.value);
        const shown = recipeList.filter((item) => {
            const minutes = totalMinutes(item.time);
            return !max || (minutes !== null && minutes <= max);
        });
        if (shown.length) showStatus(r.status, `${shown.length} ${shown.length === 1 ? tr('recept') : tr('recepten')} ${recipeLabel}`);
        else showStatus(r.status, recipeList.length ? tr('Geen recepten binnen deze tijd. Kies een langere tijd.') : tr('Geen recepten gevonden.'));
        r.list.replaceChildren(...shown.map((item) => {
            const li = el('li');
            const button = el('button', 'recipe');
            button.type = 'button';
            const text = el('span', 'recipe-text');
            text.append(el('strong', '', item.name), el('span', '', [phrase(item.time), item.tagline].filter(Boolean).join(' · ')));
            button.append(photo(item.image_src), text);
            button.addEventListener('click', () => openRecipe(item));
            li.append(button);
            return li;
        }));
    }

    r.form.addEventListener('submit', (e) => {
        e.preventDefault();
        const term = r.input.value.trim();
        if (term.length === 1) showStatus(r.status, tr('Typ minstens 2 tekens om te zoeken.'), true);
        else loadRecipes(term);
    });

    function openRecipe(item) {
        recipe = { id: item.id, name: item.name, portions: 4, chosen: [] };
        r.title.textContent = item.name;
        r.time.textContent = phrase(item.time) || '';
        r.description.textContent = '';
        r.photo.hidden = !item.image_src;
        if (item.image_src) r.photo.src = item.image_src;
        r.dialog.showModal();
        r.dialog.scrollTop = 0;
        loadRecipe();
    }

    function setPortions(portions) {
        recipe.portions = portions;
        r.portions.textContent = portions;
        r.dec.disabled = portions <= 1;
        r.inc.disabled = portions >= 12;
    }

    async function loadRecipe() {
        const request = ++recipeRequest;
        const wanted = recipe.portions;
        setPortions(wanted);
        recipe.chosen = [];
        r.body.replaceChildren();
        updateRecipeTotal();
        showStatus(r.dialogStatus, tr('Ingrediënten laden…'));
        try {
            const data = await api(`${PICNIC_URL}/recipes/${recipe.id}?portions=${wanted}`);
            if (request !== recipeRequest || !r.dialog.open) return;
            renderRecipe(data.recipe);
            const actual = data.recipe.portions || wanted;
            setPortions(actual);
            showStatus(r.dialogStatus, actual === wanted ? '' : tr`Picnic heeft dit recept niet voor ${wanted} personen. Dit is voor ${actual}.`);
        } catch (err) {
            if (request === recipeRequest) showStatus(r.dialogStatus, userMessage(err), true);
        }
    }

    function changePortions(delta) {
        setPortions(Math.min(12, Math.max(1, recipe.portions + delta)));
        recipe.chosen = [];
        updateRecipeTotal();
        clearTimeout(portionsTimer);
        portionsTimer = setTimeout(loadRecipe, 450); // one request after a few quick taps
    }

    r.dec.addEventListener('click', () => changePortions(-1));
    r.inc.addEventListener('click', () => changePortions(1));

    function renderRecipe(data) {
        r.description.textContent = data.description || '';
        if (data.time) r.time.textContent = phrase(data.time);
        if (data.image_src) { r.photo.src = data.image_src; r.photo.hidden = false; }

        const list = (items) => {
            const ul = el('ul', 'ingredients');
            ul.append(...items.map((item) => {
                const li = el('li');
                const label = el('label');
                const box = el('input');
                box.type = 'checkbox';
                box.checked = item.available && !item.cupboard;
                box.disabled = !item.available;
                box.addEventListener('change', updateRecipeTotal);
                const text = el('span', 'ingredient-text');
                const info = item.available
                    ? [item.unit_quantity, item.needed && tr`nodig: ${item.needed}`].filter(Boolean).join(' · ')
                    : tr('Nu niet leverbaar');
                text.append(el('strong', '', `${item.quantity}× ${item.name}`), el('span', '', info));
                const picture = photo(item.image_src);
                previewsProduct(picture, item);
                label.append(box, picture, text, el('span', 'ingredient-price', formatPrice(item.price_cents * item.quantity)));
                li.append(label);
                recipe.chosen.push({ item, box });
                return li;
            }));
            return ul;
        };

        recipe.chosen = [];
        const nodes = [];
        const buy = data.ingredients.filter((i) => !i.cupboard);
        const home = data.ingredients.filter((i) => i.cupboard);
        if (buy.length) nodes.push(el('h3', '', tr('Ingrediënten')), list(buy));
        if (home.length) nodes.push(el('h3', '', tr('Heb je dit nog in huis?')), list(home));
        if (data.steps.length) {
            const steps = el('ol', 'steps');
            steps.append(...data.steps.map((step) => el('li', '', step)));
            nodes.push(el('h3', '', tr('Zo maak je het')), steps);
        }
        r.body.replaceChildren(...nodes);
        updateRecipeTotal();
    }

    const chosenItems = () => recipe.chosen.filter(({ box }) => box.checked).map(({ item }) => item);

    function updateRecipeTotal() {
        const items = chosenItems();
        r.total.textContent = formatPrice(items.reduce((sum, i) => sum + i.price_cents * i.quantity, 0));
        r.add.disabled = items.length === 0;
        r.add.textContent = items.length ? tr`${items.length} op lijst zetten` : tr('Op lijst zetten');
    }

    r.add.addEventListener('click', async () => {
        const items = chosenItems();
        const name = recipe.name;
        const added = [];
        r.add.disabled = true;
        r.add.textContent = tr('Bezig…');
        let list = null;
        try {
            if (!await sureToAdd(items)) {
                updateRecipeTotal();
                return;
            }
            list = await ensureList(name.slice(0, 100));
            for (const item of items) {
                const data = await api(`${LISTS_URL}/${list.id}/items`, {
                    method: 'POST',
                    body: {
                        picnic_product_id: item.id,
                        name: item.name,
                        price_cents: item.price_cents,
                        unit_quantity: item.unit_quantity,
                        image_id: item.image_id,
                        quantity: item.quantity,
                        added_by: prefs.name || null,
                    },
                });
                list = data.list;
                added.push(item);
            }
            setList(list);
            r.dialog.close();
            setMessage(tr`“${name}” staat op je lijst “${list.name}”.`);
        } catch (err) {
            // Untick what did arrive, so trying again does not add it twice.
            recipe.chosen.forEach(({ item, box }) => { if (added.includes(item)) box.checked = false; });
            if (added.length) setList(list);
            showStatus(r.dialogStatus, tr`${added.length} van ${items.length} toegevoegd. ${userMessage(err)}`, true);
            updateRecipeTotal();
        }
    });

    document.getElementById('recipe-close').addEventListener('click', () => r.dialog.close());
    r.dialog.addEventListener('click', (e) => { if (e.target === r.dialog) r.dialog.close(); });
    r.dialog.addEventListener('close', () => { clearTimeout(portionsTimer); recipeRequest++; });

    // ---------------------------------------------------------------- Live cart (look and remove)

    const cartEls = {
        refresh: document.getElementById('cart-refresh'), // absent when the cart is disabled
        status: document.getElementById('cart-status'),
        body: document.getElementById('cart'),
    };

    const day = (iso) => new Date(iso).toLocaleDateString(LOCALE, { weekday: 'long', day: 'numeric', month: 'long' });
    const time = (iso) => new Date(iso).toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' });

    async function loadCart() {
        cartEls.refresh.disabled = true;
        showStatus(cartEls.status, tr('Winkelmand ophalen…'));
        try {
            const { cart } = await api(`${PICNIC_URL}/cart`);
            showStatus(cartEls.status, '');
            renderCart(cart);
        } catch (err) {
            cartEls.body.replaceChildren();
            showStatus(cartEls.status, userMessage(err), true);
        } finally {
            cartEls.refresh.disabled = false;
        }
    }

    function renderCart(cart) {
        live.cart = cart;
        bought = null;
        renderReminder();
        const side = el('aside', 'cart-side');
        side.append(el('span', '', `${cart.count} ${cart.count === 1 ? tr('product') : tr('producten')}`), el('strong', 'cart-total', formatPrice(cart.total_cents)));
        if (cart.missing_cents > 0) side.append(el('p', 'cart-missing', tr`Nog ${formatPrice(cart.missing_cents)} tot het minimumbedrag.`));
        const budget = el('p', 'budget');
        if (showBudget(budget, cart.total_cents)) side.append(budget);
        if (cart.slot) {
            side.append(el('p', '', tr`Bezorgmoment: ${day(cart.slot.start)}, ${time(cart.slot.start)}–${time(cart.slot.end)}. Dit staat pas vast als je bestelt.`));
            if (cart.slot.order_before) side.append(el('p', '', tr`Bestel vóór ${day(cart.slot.order_before)}, ${time(cart.slot.order_before)}.`));
        }
        side.append(el('p', 'note', tr('Bestellen en betalen doe je in de Picnic-app.')));

        const list = el('ul', 'tiles tiles-items');
        list.append(...cart.items.map((item) => {
            const node = el('li', 'tile tile-item');
            const icon = el('span', 'tile-icon');
            icon.setAttribute('role', 'button');
            icon.tabIndex = 0;
            icon.title = tr('Dubbelklik (of tik) voor alle informatie');
            icon.append(photo(item.image_src));
            opensProduct(icon, item);
            const text = el('span', 'tile-text');
            text.append(el('span', 'tile-title', item.name), el('span', 'tile-sub', item.unit_quantity || ''));

            const less = el('button', '', '−');
            less.type = 'button';
            less.disabled = item.quantity <= 1; // the last one goes with the remove button
            less.setAttribute('aria-label', tr`Eén ${item.name} minder`);
            less.addEventListener('click', () => removeFromCart(item, 1));
            const stepper = el('span', 'stepper');
            stepper.append(...(IS_ADMIN ? [less] : []), el('span', 'item-qty', `${item.quantity}${IS_ADMIN ? '' : '×'}`));

            const remove = el('button', 'cart-remove', '×');
            remove.type = 'button';
            remove.setAttribute('aria-label', tr`${item.name} verwijderen`);
            remove.addEventListener('click', () => {
                if (remove.classList.contains('sure')) {
                    removeFromCart(item, item.quantity);
                    return;
                }
                // Ask once more: on a touch screen it is easy to hit the wrong row.
                remove.classList.add('sure');
                remove.textContent = tr('Verwijderen?');
                remove.setAttribute('aria-label', tr`${item.name} echt verwijderen?`);
                setTimeout(() => {
                    if (remove.disabled) return;
                    remove.classList.remove('sure');
                    remove.textContent = '×';
                    remove.setAttribute('aria-label', tr`${item.name} verwijderen`);
                }, 4000);
            });
            node.append(icon, text, stepper, el('span', 'item-total', formatPrice(item.line_total_cents)), ...(IS_ADMIN ? [remove] : []));
            return node;
        }));
        cartEls.body.replaceChildren(side, cart.items.length ? list : el('p', 'empty', tr('Je winkelmand bij Picnic is leeg.')));
    }

    async function removeFromCart(item, count) {
        const buttons = [cartEls.refresh, ...cartEls.body.querySelectorAll('button')];
        const wasDisabled = buttons.map((button) => button.disabled);
        buttons.forEach((button) => { button.disabled = true; });
        showStatus(cartEls.status, tr('Verwijderen…'));
        try {
            const { cart } = await api(`${PICNIC_URL}/cart/items/${encodeURIComponent(item.id)}`, { method: 'DELETE', body: { count } });
            renderCart(cart);
            const left = cart.items.filter((i) => i.id === item.id).reduce((sum, i) => sum + i.quantity, 0);
            const done = left < item.quantity;
            showStatus(cartEls.status, done ? tr`${count}× ${item.name} verwijderd.` : tr`Picnic heeft ${item.name} niet verwijderd.`, !done);
        } catch (err) {
            buttons.forEach((button, i) => { button.disabled = wasDisabled[i]; });
            showStatus(cartEls.status, tr`${userMessage(err)} Tik op Vernieuwen om te zien wat er nu in je winkelmand zit.`, true);
        } finally {
            cartEls.refresh.disabled = false;
        }
    }

    if (cartEls.refresh) cartEls.refresh.addEventListener('click', loadCart);

    // ---------------------------------------------------------------- Running low (marked by hand)

    const lowButton = document.getElementById('product-low');
    const ov = {
        delivery: document.getElementById('ov-delivery'),
        cart: document.getElementById('ov-cart'),
        low: document.getElementById('ov-low'),
        food: { product: document.getElementById('ov-food-product'), recipe: document.getElementById('ov-food-recipe') },
        deals: document.getElementById('ov-deals'),
        dealsStatus: document.getElementById('ov-deals-status'),
    };
    let low = [];
    let lowFor = null; // the product in the product window

    /** What the server keeps of a product. */
    const savedProduct = (product) => ({
        picnic_product_id: product.id,
        name: product.name,
        price_cents: product.price_cents,
        unit_quantity: product.unit_quantity,
        // Products on a list only carry the address of their photo, which ends in its id.
        image_id: product.image_id || (product.image_src ? product.image_src.split('/').pop() : null),
    });

    // ---------------------------------------------------------------- Favourites

    let favorites = [];
    const favoriteButton = document.getElementById('product-favorite');
    const fav = {
        list: document.getElementById('favorites'),
        status: document.getElementById('favorites-status'),
        card: document.getElementById('ov-favorites'),
    };

    const isFavorite = (id) => favorites.some((product) => product.id === id);

    function markHeart(heart) {
        const on = isFavorite(heart.dataset.product);
        heart.setAttribute('aria-pressed', String(on));
        heart.setAttribute('aria-label', on ? tr`${heart.dataset.name} uit favorieten halen` : tr`${heart.dataset.name} bij favorieten zetten`);
    }

    function setFavorites(products) {
        favorites = products;
        renderFavorites();
        document.querySelectorAll('.heart').forEach(markHeart);
        if (lowFor) showFavoriteButton();
    }

    function showFavoriteButton(text) {
        const on = isFavorite(lowFor.id);
        favoriteButton.setAttribute('aria-pressed', String(on));
        favoriteButton.textContent = text || (on ? tr('Favoriet ✓') : tr('Bij favorieten'));
    }

    async function toggleFavorite(product, button) {
        button.disabled = true;
        try {
            const data = isFavorite(product.id)
                ? await api(`${FAVORITES_URL}/${encodeURIComponent(product.id)}`, { method: 'DELETE' })
                : await api(FAVORITES_URL, { method: 'POST', body: savedProduct(product) });
            setFavorites(data.products);
        } catch (err) {
            setMessage(userMessage(err), true);
            if (button === favoriteButton) showFavoriteButton(userMessage(err));
        } finally {
            button.disabled = false;
        }
    }

    favoriteButton.addEventListener('click', () => toggleFavorite(lowFor, favoriteButton));

    function renderFavorites() {
        const none = tr('Nog geen favorieten. Tik bij een product op het hartje.');
        showStatus(fav.status, favorites.length
            ? favoriteCount()
            : none);
        showCards(fav.list, favorites.map(favoriteCard));

        if (!favorites.length) {
            fav.card.replaceChildren(el('p', 'card-empty', none));
            return;
        }
        const tiles = el('ul', 'tiles');
        tiles.append(...favorites.slice(-4).reverse().map(favoriteCard));
        const all = cardButton(tr('Alle favorieten'), 'favorites');
        all.classList.add('card-more');
        fav.card.replaceChildren(tiles, all);
    }

    function loadFavorites() {
        api(FAVORITES_URL).then((data) => {
            setFavorites(data.products);
            checkPrices();
        }).catch((err) => {
            showStatus(fav.status, userMessage(err), true);
            fav.card.replaceChildren(el('p', 'card-empty', userMessage(err)));
        });
    }

    const isLow = (id) => low.some((product) => product.id === id);

    function showLowButton(text) {
        const on = isLow(lowFor.id);
        lowButton.setAttribute('aria-pressed', String(on));
        lowButton.textContent = text || (on ? tr('Bijna op ✓') : tr('Bijna op?'));
    }

    async function setLow(product, on) {
        const data = on
            ? await api(LOW_URL, {
                method: 'POST',
                body: savedProduct(product),
            })
            : await api(`${LOW_URL}/${encodeURIComponent(product.id)}`, { method: 'DELETE' });
        low = data.products;
        renderLow();
    }

    lowButton.addEventListener('click', async () => {
        const product = lowFor;
        lowButton.disabled = true;
        let problem;
        try {
            await setLow(product, !isLow(product.id));
        } catch (err) {
            problem = userMessage(err);
        } finally {
            lowButton.disabled = false;
            if (lowFor === product) showLowButton(problem);
        }
    });

    function renderLow() {
        if (!low.length) {
            ov.low.replaceChildren(el('p', 'card-empty', tr('Niets gemarkeerd. Is iets bijna op? Open het product en druk op “Bijna op?”.')));
            return;
        }
        const list = el('ul', 'mini');
        list.append(...low.map((product) => {
            const item = el('li');
            const icon = el('span', 'tile-icon');
            icon.setAttribute('role', 'button');
            icon.tabIndex = 0;
            icon.append(photo(product.image_src));
            opensProduct(icon, product);
            const text = el('span', 'mini-text');
            text.append(el('strong', '', product.name), el('span', '', [product.unit_quantity, formatPrice(product.price_cents)].filter(Boolean).join(' · ')));
            const add = el('button', 'btn btn-primary', tr('Op lijst'));
            add.type = 'button';
            add.setAttribute('aria-label', tr`${product.name} op lijst zetten`);
            add.addEventListener('click', async () => {
                if (!await addProduct(product, add)) return;
                setMessage(tr`${product.name} staat op je lijst “${state.list.name}”.`);
                setLow(product, false).catch((err) => setMessage(userMessage(err), true));
            });
            const remove = el('button', 'cart-remove', '×');
            remove.type = 'button';
            remove.setAttribute('aria-label', tr`${product.name} is niet bijna op`);
            remove.addEventListener('click', () => {
                remove.disabled = true;
                setLow(product, false).catch((err) => { remove.disabled = false; setMessage(userMessage(err), true); });
            });
            item.append(icon, text, add, remove);
            return item;
        }));
        ov.low.replaceChildren(list);
    }

    // ---------------------------------------------------------------- Overview

    let overviewRequest = 0;

    function cardButton(text, view) {
        const button = el('button', 'btn', text);
        button.type = 'button';
        button.addEventListener('click', () => { setView(view); openView[view](); });
        return button;
    }

    function showDelivery(when, notes) {
        ov.delivery.replaceChildren(
            el('strong', 'card-big', day(when.start)),
            el('p', 'card-time', `${time(when.start)}–${time(when.end)}`),
            ...notes.map((note) => el('p', '', note)),
        );
    }

    /** Each card has its own request, so one that fails leaves the others alone. Quiet: refresh what is there. */
    function loadOverview(quiet = false) {
        const request = ++overviewRequest;
        const current = () => request === overviewRequest;
        const problem = (node) => (err) => { if (current() && (!quiet || node.querySelector('.card-empty'))) node.replaceChildren(el('p', 'card-empty', userMessage(err))); };
        if (!quiet) [ov.delivery, ov.cart].forEach((node) => node.replaceChildren(el('p', 'card-empty', tr('Laden…'))));

        api(LOW_URL).then((data) => { low = data.products; renderLow(); }).catch(problem(ov.low));

        const cart = cartEls.refresh
            ? api(`${PICNIC_URL}/cart`).then((data) => data.cart)
            : Promise.reject(new Error(tr('De Picnic-winkelmand staat uit.')));
        cart.then((c) => {
            live.cart = c;
            renderReminder();
            if (current()) renderCartCard(c);
        }).catch(problem(ov.cart));

        api(`${PICNIC_URL}/delivery`).then(async ({ delivery }) => {
            live.delivery = delivery;
            renderReminder();
            if (delivery) {
                if (current()) showDelivery(delivery, [tr('Besteld bij Picnic.')]);
                return;
            }
            const { slot } = await cart.catch(() => ({ slot: null }));
            if (!current()) return;
            if (slot) {
                showDelivery(slot, [tr('Nog niet besteld. Dit moment is alleen gekozen.'),
                    ...(slot.order_before ? [tr`Bestel vóór ${day(slot.order_before)}, ${time(slot.order_before)}.`] : [])]);
            } else {
                ov.delivery.replaceChildren(el('p', 'card-empty', tr('Er is nog geen bezorging gepland.')));
            }
        }).catch(problem(ov.delivery));

        loadNotes();
        loadWishes();
        if (quiet) return;
        loadFavorites();
        Object.keys(ov.food).forEach((type) => { if (!ov.food[type].children.length) loadFood(type); });
        if (!ov.deals.children.length) loadDeals();
    }

    // Notes: shared by every device.

    const NOTES_URL = document.getElementById('app').dataset.notesUrl;
    const notes = {
        form: document.getElementById('note-form'),
        input: document.getElementById('note-input'),
        status: document.getElementById('notes-status'),
        list: document.getElementById('ov-notes'),
    };

    async function loadNotes(url = NOTES_URL, options = {}) {
        try {
            const data = await api(url, options);
            live.notes = data.notes;
            showStatus(notes.status, data.notes.length ? '' : tr('Nog geen notities. Iedereen met de pincode kan ze lezen.'));
            notes.list.replaceChildren(...data.notes.map((note) => {
                const li = el('li');
                const text = el('span', 'note-text', note.body);
                const remove = el('button', 'cart-remove', '×');
                remove.type = 'button';
                remove.setAttribute('aria-label', tr`Notitie verwijderen: ${note.body}`);
                remove.addEventListener('click', async () => {
                    if (await ask({ title: tr('Notitie verwijderen?'), text: note.body, yes: tr('Verwijderen'), danger: true })) loadNotes(`${NOTES_URL}/${note.id}`, { method: 'DELETE' });
                });
                li.append(text, remove);
                return li;
            }));
            return true;
        } catch (err) {
            showStatus(notes.status, userMessage(err), true);
            return false;
        }
    }

    notes.form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const body = notes.input.value.trim();
        const button = notes.form.querySelector('button');
        if (!body || button.disabled) return;
        button.disabled = true;
        if (await loadNotes(NOTES_URL, { method: 'POST', body: { body } })) notes.input.value = '';
        button.disabled = false;
    });

    // Something new to eat: ready to eat, or made with only an airfryer.

    const foodTurn = { product: 0, recipe: 0 };

    async function loadFood(type) {
        const box = ov.food[type];
        box.replaceChildren(el('p', 'card-empty', tr('Laden…')));
        const next = el('button', 'btn', tr('Iets anders'));
        next.type = 'button';
        next.addEventListener('click', () => { foodTurn[type] = (foodTurn[type] + 1) % 1000; loadFood(type); });
        try {
            const { suggestion } = await api(`${PICNIC_URL}/suggestion?type=${type}&turn=${foodTurn[type]}`);
            if (!suggestion) {
                box.replaceChildren(el('p', 'card-empty', tr('Er is nu geen idee gevonden.')), next);
                return;
            }
            const { place, item } = suggestion;
            const isProduct = type === 'product';
            const main = el('button', 'btn btn-primary', isProduct ? tr('Op lijst') : tr('Bekijk recept'));
            main.type = 'button';
            main.addEventListener('click', () => (isProduct ? addProduct(item, main) : openRecipe(item)));
            const picture = el('span', 'tile-icon food-photo');
            picture.append(photo(item.image_src, item.name));
            if (isProduct) {
                picture.tabIndex = 0;
                picture.setAttribute('role', 'button');
                opensProduct(picture, item);
            }
            const text = el('div', 'food-text');
            const actions = el('div', 'account-actions');
            actions.append(main, next);
            text.append(
                el('span', 'deal', place === 'ready' ? tr('Klaar om te eten') : isProduct ? tr('Product voor de airfryer') : tr('Recept voor de airfryer')),
                el('strong', 'food-name', item.name),
                el('p', '', isProduct ? [formatPrice(item.price_cents), item.unit_quantity].filter(Boolean).join(' · ') : phrase(item.time)),
                actions,
            );
            const row = el('div', 'food');
            row.append(picture, text);
            box.replaceChildren(row);
            if (isProduct) warnAllergens(text, item);
        } catch (err) {
            next.textContent = tr('Probeer opnieuw');
            box.replaceChildren(el('p', 'card-empty', userMessage(err)), next);
        }
    }

    function renderCartCard(cart) {
        if (!cart.items.length) {
            ov.cart.replaceChildren(el('p', 'card-empty', tr('Je winkelmand bij Picnic is leeg.')));
            return;
        }
        const photos = el('div', 'card-photos');
        photos.append(...cart.items.slice(0, 5).map((item) => {
            const icon = el('span', 'tile-icon');
            icon.setAttribute('role', 'button');
            icon.tabIndex = 0;
            icon.append(photo(item.image_src));
            opensProduct(icon, item);
            return icon;
        }));
        if (cart.items.length > 5) photos.append(el('span', '', `+${cart.items.length - 5}`));
        const nodes = [el('strong', 'card-big', formatPrice(cart.total_cents)), el('p', '', `${cart.count} ${cart.count === 1 ? tr('product') : tr('producten')}`), photos];
        if (cart.missing_cents > 0) {
            const bar = el('progress');
            bar.max = cart.total_cents + cart.missing_cents;
            bar.value = cart.total_cents;
            bar.setAttribute('aria-label', tr('Tot het minimumbedrag'));
            nodes.push(bar, el('p', '', tr`Nog ${formatPrice(cart.missing_cents)} tot het minimumbedrag.`));
        }
        const budget = el('p', 'budget');
        if (showBudget(budget, cart.total_cents)) nodes.push(budget);
        ov.cart.replaceChildren(...nodes, cardButton(tr('Bekijk winkelmand'), 'cart'));
    }

    async function loadDeals() {
        showStatus(ov.dealsStatus, tr('Aanbiedingen laden…'));
        try {
            const { products } = await api(`${PICNIC_URL}/deals`);
            showStatus(ov.dealsStatus, products.length ? '' : tr('Er zijn nu geen aanbiedingen.'));
            ov.deals.replaceChildren(...products.slice(0, 8).map(productCard));
        } catch (err) {
            showStatus(ov.dealsStatus, userMessage(err), true);
        }
    }

    // ---------------------------------------------------------------- Deals

    const deals = {
        cats: document.getElementById('deal-cats'),
        status: document.getElementById('deals-status'),
        list: document.getElementById('deals'),
    };
    let dealsRequest = 0;

    document.getElementById('ov-all-deals').addEventListener('click', () => { setView('deals'); openDeals(); });

    /** The categories once; after that only the deals of the one that is tapped. */
    async function openDeals() {
        if (deals.cats.children.length) return;
        const highlights = dealChip(tr('Uitgelicht'), null);
        deals.cats.append(highlights);
        showDeals(highlights, null);
        try {
            const { categories } = await api(`${PICNIC_URL}/categories`);
            // Picnic's temporary themes have letters in their id and no deals page.
            deals.cats.append(...categories.filter((c) => /^\d+$/.test(c.id)).map((c) => dealChip(tr(c.name), c.id)));
        } catch (err) {
            deals.cats.replaceChildren(); // so opening the page again tries once more
            showStatus(deals.status, userMessage(err), true);
        }
    }

    function dealChip(name, id) {
        const chip = el('button', 'chip', name);
        chip.type = 'button';
        chip.setAttribute('aria-pressed', 'false');
        chip.addEventListener('click', () => showDeals(chip, id));
        return chip;
    }

    async function showDeals(chip, id) {
        const request = ++dealsRequest;
        deals.cats.querySelectorAll('button').forEach((c) => c.setAttribute('aria-pressed', String(c === chip)));
        deals.list.replaceChildren();
        showStatus(deals.status, tr('Acties laden…'));
        try {
            const { products } = await api(`${PICNIC_URL}/deals${id ? `?category=${id}` : ''}`);
            if (request !== dealsRequest) return;
            showStatus(deals.status, products.length ? `${products.length} ${products.length === 1 ? tr('actie') : tr('acties')}` : tr('Hier zijn nu geen acties.'));
            showCards(deals.list, products.map(productCard));
        } catch (err) {
            if (request === dealsRequest) showStatus(deals.status, userMessage(err), true);
        }
    }

    // ---------------------------------------------------------------- Standard order and budget

    /** Shows how a total compares to the budget; false when there is nothing to say. */
    function showBudget(node, cents) {
        const left = state.budget === null ? null : state.budget - cents;
        node.hidden = left === null || cents === 0;
        node.classList.toggle('over', left < 0);
        if (!node.hidden) {
            node.textContent = left < 0
                ? tr`${formatPrice(-left)} boven het budget van ${formatPrice(state.budget)}.`
                : tr`Binnen het budget: nog ${formatPrice(left)} over.`;
        }
        return !node.hidden;
    }

    function renderStandard() {
        const box = document.getElementById('ov-standard');
        const list = state.lists.find((l) => l.is_standard);
        if (!list) {
            box.replaceChildren(el('p', 'card-empty', IS_ADMIN
                ? tr('Nog geen standaardbestelling. Open een lijst, kies Instellingen en druk op “Maak standaardbestelling”.')
                : tr('De beheerder heeft nog geen standaardbestelling gekozen.')));
            return;
        }
        const actions = el('div', 'account-actions');
        if (d.toCart) {
            const send = el('button', 'btn btn-primary', tr('In winkelmand'));
            send.type = 'button';
            send.disabled = list.item_count === 0 || Boolean(state.sending);
            send.addEventListener('click', () => sendToCart(list, send));
            actions.append(send);
        }
        const view = el('button', 'btn', tr('Bekijk lijst'));
        view.type = 'button';
        view.addEventListener('click', async () => {
            await openList(list.id);
            setTab('items');
        });
        actions.append(view);
        box.replaceChildren(
            el('strong', 'card-name', list.name),
            el('p', '', `${list.item_count} ${list.item_count === 1 ? tr('product') : tr('producten')} · ${formatPrice(list.total_cents)}`),
            actions,
        );
    }

    // ---------------------------------------------------------------- Requests from colleagues

    const w = {
        form: document.getElementById('wish-form'),
        input: document.getElementById('wish-input'),
        status: document.getElementById('wishes-status'),
        list: document.getElementById('ov-wishes'),
        button: document.getElementById('product-wish'),
    };

    async function loadWishes(url = WISHES_URL, options = {}) {
        try {
            live.wishes = (await api(url, options)).wishes;
            renderWishes();
            return true;
        } catch (err) {
            showStatus(w.status, userMessage(err), true);
            return false;
        }
    }

    function renderWishes() {
        document.getElementById('wish-name').hidden = prefs.name !== '';
        showStatus(w.status, live.wishes.length ? '' : tr('Nog geen aanvragen.'));
        const answer = { open: tr('Wacht op de beheerder'), approved: tr('Goedgekeurd ✓'), declined: tr('Afgewezen') };
        w.list.replaceChildren(...live.wishes.map((wish) => {
            const item = el('li', wish.status === 'open' ? '' : 'done');
            const text = el('span', 'mini-text');
            text.append(
                el('strong', '', wish.product ? `${wish.quantity}× ${wish.body}` : wish.body),
                el('span', '', [wish.requested_by && tr`door ${wish.requested_by}`, answer[wish.status]].filter(Boolean).join(' · ')),
            );
            item.append(text);
            if (IS_ADMIN && wish.status === 'open') {
                const yes = el('button', 'btn btn-primary', tr('Goed'));
                const no = el('button', 'cart-remove', '×');
                yes.type = 'button';
                no.type = 'button';
                yes.setAttribute('aria-label', tr`${wish.body} goedkeuren`);
                no.setAttribute('aria-label', tr`${wish.body} afwijzen`);
                yes.addEventListener('click', () => answerWish(wish, 'approved', [yes, no]));
                no.addEventListener('click', async () => { if (await ask({ title: tr('Aanvraag afwijzen?'), text: wish.body, yes: tr('Afwijzen'), danger: true })) answerWish(wish, 'declined', [yes, no]); });
                item.append(yes, no);
            }
            return item;
        }));
    }

    async function answerWish(wish, status, buttons) {
        buttons.forEach((button) => { button.disabled = true; });
        try {
            if (status === 'approved' && wish.product && !await sureToAdd([wish.product])) return;
            const list = status === 'approved' && wish.product ? await ensureList() : null;
            const done = await loadWishes(`${WISHES_URL}/${wish.id}`, { method: 'PATCH', body: { status, ...(list && { list_id: list.id }) } });
            if (!done || status !== 'approved') return;
            if (list) {
                await openList(list.id);
                setMessage(tr`${wish.body} staat op je lijst “${list.name}”.`);
            } else {
                // Only words were asked for: the admin picks the product.
                els.searchInput.value = wish.body.slice(0, 100);
                runSearch();
            }
        } catch (err) {
            showStatus(w.status, userMessage(err), true);
        } finally {
            buttons.forEach((button) => { button.disabled = false; });
        }
    }

    w.form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const body = w.input.value.trim();
        const button = w.form.querySelector('button');
        if (!body || button.disabled) return;
        button.disabled = true;
        if (await loadWishes(WISHES_URL, { method: 'POST', body: { body, requested_by: prefs.name || null } })) w.input.value = '';
        button.disabled = false;
    });

    w.button.addEventListener('click', async () => {
        const { picnic_product_id: id, name, price_cents, unit_quantity, image_id } = savedProduct(lowFor);
        w.button.disabled = true;
        const done = await loadWishes(WISHES_URL, {
            method: 'POST',
            body: { body: name, requested_by: prefs.name || null, product: { id, name, price_cents, unit_quantity, image_id } },
        });
        w.button.disabled = false;
        if (lowFor.id === id) w.button.textContent = done ? tr('Aangevraagd ✓') : w.status.textContent;
    });

    // ---------------------------------------------------------------- What favourites cost today

    const PRICE_MEMORY_MS = 60 * 60 * 1000;
    const prices = new Map(); // product id => { at, product }
    let pricesRun = 0;

    const favoriteCount = () => `${favorites.length} ${favorites.length === 1 ? tr('favoriet') : tr('favorieten')}`;

    function favoriteCard(saved) {
        const known = prices.get(saved.id);
        if (!known) return productCard(saved);
        return productCard(known.product ? { ...saved, ...known.product, saved_cents: saved.price_cents } : { ...saved, gone: true });
    }

    /** One at a time, and only the favourites on the open page. */
    async function checkPrices() {
        const run = ++pricesRun;
        const wanted = (state.view === 'favorites' ? favorites : favorites.slice(-4))
            .filter(({ id }) => !prices.has(id) || Date.now() - prices.get(id).at > PRICE_MEMORY_MS);
        if (wanted.length) showStatus(fav.status, tr`${favoriteCount()}. De prijzen van nu worden opgehaald…`);
        try {
            for (const saved of wanted) {
                const { product } = await api(`${FAVORITES_URL}/${encodeURIComponent(saved.id)}/price`);
                if (run !== pricesRun) return;
                prices.set(saved.id, { at: Date.now(), product });
                document.querySelectorAll(`:is(#favorites, #ov-favorites) .tile-result[data-product="${CSS.escape(saved.id)}"]`).forEach((card) => {
                    if (card.contains(document.activeElement)) return;
                    const fresh = favoriteCard(saved);
                    fresh.dataset.place = card.dataset.place;
                    card.replaceWith(fresh);
                });
            }
            if (wanted.length && sortBy) sortCards(fav.list); // the prices of now may change the order
            if (favorites.length && favorites.every(({ id }) => prices.has(id))) showStatus(fav.status, tr`${favoriteCount()}. Dit zijn de prijzen van nu.`);
        } catch {
            if (run === pricesRun) showStatus(fav.status, tr`${favoriteCount()}. Niet alle prijzen konden worden opgehaald, dus een prijs kan oud zijn.`);
        }
    }

    // ---------------------------------------------------------------- Allergies

    const ALLERGENS = {
        gluten: tr('Gluten'), melk: tr('Melk'), ei: tr('Ei'), noten: tr('Noten'), pinda: tr('Pinda'), soja: tr('Soja'), vis: tr('Vis'), schaaldieren: tr('Schaaldieren'),
        weekdieren: tr('Weekdieren'), sesam: tr('Sesam'), mosterd: tr('Mosterd'), selderij: tr('Selderij'), lupine: tr('Lupine'), sulfiet: tr('Sulfiet'), varken: tr('Varkensvlees'),
    };
    const allergenNames = (keys) => keys.map((key) => ALLERGENS[key].toLowerCase()).join(', ');
    let checks = [];
    let checking = false;

    const cardObserver = 'IntersectionObserver' in window
        ? new IntersectionObserver((entries) => entries.forEach(({ isIntersecting, target }) => {
            if (!isIntersecting) return;
            cardObserver.unobserve(target);
            checks.push(target);
            checkCards();
        }), { rootMargin: '100px' })
        : null;

    function allergyBadge(node, text, busy = false) {
        let mark = node.querySelector('.allergy');
        if (!text) {
            mark?.remove();
            return;
        }
        if (!mark) {
            mark = el('span', 'deal allergy');
            (node.querySelector('.tile-sub') || node.lastElementChild).after(mark);
        }
        mark.classList.toggle('warn', !busy);
        mark.classList.toggle('busy', busy);
        mark.textContent = text;
    }

    /** Until its ingredients are checked, a card says so. */
    function filterCard(node) {
        node.hidden = false;
        allergyBadge(node, prefs.allergens.length ? tr('Wordt gecontroleerd…') : '', true);
        if (!prefs.allergens.length) return;
        if (cardObserver) {
            cardObserver.unobserve(node);
            cardObserver.observe(node);
        } else {
            checks.push(node);
            checkCards();
        }
    }

    /** One product at a time, so a tap on something else never waits long. */
    async function checkCards() {
        if (checking) return;
        checking = true;
        while (checks.length) {
            await new Promise((done) => { setTimeout(done, 0); }); // a card is made first and put on the page right after
            const node = checks.shift();
            if (!node || !node.isConnected || !prefs.allergens.length) continue;
            // On a page that was left meanwhile: check it when somebody looks at it again.
            if (cardObserver && node.getClientRects().length === 0) {
                cardObserver.observe(node);
                continue;
            }
            try {
                const [level, text] = verdict((await productInfo(cardProducts.get(node).id)).allergens);
                // What was scanned is in somebody's hand: warn, do not hide.
                node.hidden = level === 'yes' && !s.result.contains(node);
                allergyBadge(node, text);
                showFilterNotes();
            } catch (err) {
                if (err.status === 429) {
                    checks.unshift(node);
                    await new Promise((done) => { setTimeout(done, 15000); });
                } else {
                    allergyBadge(node, tr('Allergenen onbekend'));
                }
            }
        }
        checking = false;
    }

    function verdict(levels) {
        const at = (level) => prefs.allergens.filter((key) => levels[key] === level);
        if (at('yes').length) return ['yes', tr`Bevat ${allergenNames(at('yes'))}`];
        if (at('maybe').length) return ['maybe', tr`Kan bevatten: ${allergenNames(at('maybe'))}`];
        if (at('unknown').length) return ['unknown', tr`Onbekend: ${allergenNames(at('unknown'))}`];
        return ['no', ''];
    }

    /** For the one suggestion on the overview: say it, but do not leave a hole. */
    async function warnAllergens(node, product) {
        if (!prefs.allergens.length) return;
        try {
            allergyBadge(node, verdict((await productInfo(product.id)).allergens)[1]);
        } catch {
            allergyBadge(node, tr('Allergenen onbekend'));
        }
    }

    /** The panel with search results is sometimes not on the page, so look there as well. */
    const everywhere = (selector) => [...new Set([...document.querySelectorAll(selector), ...detail.querySelectorAll(selector)])];

    function showFilterNotes() {
        everywhere('[data-filter-note]').forEach((note) => {
            const hidden = note.nextElementSibling.querySelectorAll('.tile-result[hidden]').length;
            note.textContent = prefs.allergens.length
                ? tr`Allergiefilter: ${allergenNames(prefs.allergens)} (${hidden} verborgen)`
                : tr('Allergiefilter: uit');
        });
    }

    // ---------------------------------------------------------------- Name and preferences

    const prefsDialog = document.getElementById('prefs-dialog');
    const prefName = document.getElementById('pref-name');
    const prefRest = document.getElementById('pref-rest');
    const prefBoxes = Object.entries(ALLERGENS).map(([key, name]) => {
        const label = el('label');
        const box = el('input');
        box.type = 'checkbox';
        box.value = key;
        label.append(box, ` ${name}`);
        document.getElementById('pref-allergens').append(label);
        return box;
    });

    everywhere('[data-open-prefs]').forEach((button) => button.addEventListener('click', () => {
        prefName.value = prefs.name;
        prefRest.checked = prefs.rest;
        prefBoxes.forEach((box) => { box.checked = prefs.allergens.includes(box.value); });
        prefsDialog.showModal();
        prefsDialog.scrollTop = 0;
    }));

    document.getElementById('prefs-form').addEventListener('submit', (e) => {
        e.preventDefault();
        prefs.name = prefName.value.replace(/[,\s]+/g, ' ').trim(); // names on a product are separated by commas
        prefs.rest = prefRest.checked;
        prefs.allergens = prefBoxes.filter((box) => box.checked).map((box) => box.value);
        ['name', 'rest', 'allergens'].forEach((key) => localStorage.setItem(`bestel.${key}`, JSON.stringify(prefs[key])));
        checks = [];
        everywhere('.tile-result').forEach(filterCard);
        showFilterNotes();
        renderWishes();
        restartIdle();
        prefsDialog.close();
        setMessage(tr('Je voorkeuren zijn bewaard op dit apparaat.'));
    });

    document.querySelectorAll('[data-close]').forEach((button) => button.addEventListener('click', () => button.closest('dialog').close()));
    [prefsDialog, s.dialog].forEach((dialog) => dialog.addEventListener('click', (e) => { if (e.target === dialog) dialog.close(); }));

    // ---------------------------------------------------------------- Barcode

    let scanRequest = 0;

    document.getElementById('open-scan').addEventListener('click', () => {
        scanRequest++;
        s.input.value = '';
        s.result.replaceChildren();
        showStatus(s.status, '');
        s.dialog.showModal();
    });
    document.getElementById('scan-photo').addEventListener('click', () => s.file.click());

    s.file.addEventListener('change', async () => {
        const [file] = s.file.files;
        if (!file) return;
        s.result.replaceChildren();
        showStatus(s.status, tr('Streepjescode zoeken…'));
        await new Promise((done) => { setTimeout(done, 50); }); // show that line before the work starts
        const digits = await window.readBarcode(file).catch(() => null);
        s.file.value = ''; // so the same photo can be chosen again
        if (!digits) {
            showStatus(s.status, tr('Geen streepjescode gevonden. Maak een scherpere foto van dichtbij, of typ het nummer.'), true);
            return;
        }
        s.input.value = digits;
        findBarcode(digits);
    });

    document.getElementById('scan-form').addEventListener('submit', (e) => {
        e.preventDefault();
        findBarcode(s.input.value.replace(/\D/g, ''));
    });

    async function findBarcode(digits) {
        const request = ++scanRequest;
        s.result.replaceChildren();
        if (!window.validBarcode(digits)) {
            showStatus(s.status, tr('Dit nummer klopt niet. Typ alle cijfers onder de streepjescode.'), true);
            return;
        }
        showStatus(s.status, tr('Product opzoeken…'));
        try {
            const { product } = await api(`${PICNIC_URL}/barcode/${digits}`);
            if (request !== scanRequest) return;
            showStatus(s.status, '');
            s.result.replaceChildren(productCard(product));
        } catch (err) {
            if (request === scanRequest) showStatus(s.status, userMessage(err), true);
        }
    }

    // ---------------------------------------------------------------- Reminder and rest screen

    const REFRESH_MS = 15 * 60 * 1000;
    const REST_MS = 5 * 60 * 1000;
    const REMIND_MS = 24 * 60 * 60 * 1000;
    const URGENT_MS = 3 * 60 * 60 * 1000;
    const reminder = document.getElementById('reminder');
    const rest = { dialog: document.getElementById('rest'), content: document.getElementById('rest-content'), timer: null };

    /** The moment to order before, unless that delivery is already ordered. */
    function deadline() {
        const slot = live.cart?.slot;
        if (!slot?.order_before) return null;
        const left = new Date(slot.order_before) - Date.now();
        const ordered = live.delivery && new Date(live.delivery.start).toDateString() === new Date(slot.start).toDateString();
        return left > 0 && left < REMIND_MS && !ordered ? { at: slot.order_before, left } : null;
    }

    function reminderText() {
        const until = deadline();
        if (!until) return '';
        const today = new Date(until.at).toDateString() === new Date().toDateString();
        const parts = [today ? tr`Bestel vandaag vóór ${time(until.at)}.` : tr`Bestel vóór ${day(until.at)}, ${time(until.at)}.`];
        if (!live.cart.items.length) parts.push(tr('Je winkelmand is nog leeg.'));
        else if (live.cart.missing_cents > 0) parts.push(tr`Nog ${formatPrice(live.cart.missing_cents)} tot het minimumbedrag.`);
        return parts.join(' ');
    }

    function renderReminder() {
        const text = reminderText();
        reminder.classList.toggle('urgent', text !== '' && deadline()?.left < URGENT_MS);
        if ((reminder.firstChild?.textContent ?? '') === text) return; // do not read it aloud again
        reminder.hidden = !text;
        reminder.replaceChildren(...(text ? [el('strong', '', text), el('span', '', tr('Bestellen doe je in de Picnic-app.'))] : []));
    }

    function renderRest() {
        const now = new Date();
        const when = live.delivery || live.cart?.slot;
        const block = (title, ...content) => {
            const part = el('span', 'rest-block');
            part.append(el('span', 'rest-title', title), ...content);
            return part;
        };
        const lines = (texts, most) => [
            ...texts.slice(0, most).map((text) => el('span', 'rest-line', text)),
            ...(texts.length > most ? [el('span', 'rest-small', tr`en nog ${texts.length - most}`)] : []),
        ];
        const nodes = [el('span', 'rest-clock', time(now)), el('span', 'rest-date', day(now))];
        const text = reminderText();
        if (text) nodes.push(el('span', 'rest-remind', text));
        if (when) {
            nodes.push(block(
                tr('Volgende bezorging'),
                el('span', 'rest-line', `${day(when.start)}, ${time(when.start)}–${time(when.end)}`),
                ...(live.delivery ? [] : [el('span', 'rest-small', tr('Nog niet besteld.'))]),
            ));
        }
        if (low.length) nodes.push(block(tr('Bijna op'), ...lines(low.map(({ name }) => name), 6)));
        if (live.notes.length) nodes.push(block(tr('Notities'), ...lines(live.notes.map(({ body }) => body), 5)));
        const open = live.wishes.filter(({ status }) => status === 'open');
        if (open.length) nodes.push(block(tr('Aanvragen'), ...lines(open.map(({ body }) => body), 4)));
        rest.content.replaceChildren(...nodes);
    }

    function showRest() {
        if (rest.dialog.open) return;
        renderRest();
        rest.dialog.showModal();
    }

    function restartIdle() {
        clearTimeout(rest.timer);
        if (prefs.rest) rest.timer = setTimeout(showRest, REST_MS);
    }

    // The whole screen is one button, so waking it up never presses anything below.
    document.getElementById('rest-close').addEventListener('click', () => {
        rest.dialog.close();
        restartIdle();
    });
    document.getElementById('rest-now').addEventListener('click', () => {
        prefsDialog.close();
        showRest();
    });
    ['pointerdown', 'pointermove', 'keydown', 'scroll'].forEach((type) => document.addEventListener(type, restartIdle, { capture: true, passive: true }));

    let refreshedAt = Date.now();
    setInterval(() => {
        if (document.hidden) return;
        if (Date.now() - refreshedAt >= REFRESH_MS) {
            refreshedAt = Date.now();
            loadOverview(true);
        }
        renderReminder();
        if (rest.dialog.open) renderRest();
    }, 30000);

    // ---------------------------------------------------------------- Account

    const PIN_URL = app.dataset.pinUrl;
    async function loadSpending() {
        const status = document.getElementById('spending-status');
        const box = document.getElementById('spending');
        if (!box.children.length) showStatus(status, tr('Laden…'));
        try {
            const { spending } = await api(`${app.dataset.accountUrl}/spending`);
            showStatus(status, !spending.deliveries ? tr('Nog geen bestellingen op dit Picnic-account. Na de eerste bestelling zie je hier wat je uitgeeft.')
                : spending.unknown ? tr`Van ${spending.unknown} bestellingen is het bedrag onbekend. Die tellen niet mee in de bedragen.` : '');
            const facts = el('dl', 'spending-facts');
            [
                [tr('Bestellingen'), spending.deliveries],
                [tr('Totaal uitgegeven'), formatPrice(spending.total_cents)],
                [tr('Gemiddeld per bestelling'), spending.average_cents === null ? '–' : formatPrice(spending.average_cents), tr('laatste 12 maanden')],
                [tr('Je bestelt elke'), spending.every_days === null ? '–' : spending.every_days === 1 ? tr('dag') : tr`${spending.every_days} dagen`, tr('laatste 12 maanden')],
            ].forEach(([name, value, note]) => {
                const fact = el('div');
                fact.append(el('dt', '', name), el('dd', '', String(value)));
                if (note) fact.append(el('dd', 'spending-note', note));
                facts.append(fact);
            });
            if (!spending.deliveries) {
                box.replaceChildren(facts);
                return;
            }
            const most = Math.max(...spending.months.map(({ cents }) => cents), 1);
            const months = el('ul', 'spending-months');
            months.append(...spending.months.map(({ month, cents }) => {
                const row = el('li');
                const track = el('span', 'spending-track');
                const bar = el('span', 'spending-bar');
                bar.style.width = `${(cents / most) * 100}%`;
                track.append(bar);
                const name = new Date(`${month}-15T12:00`).toLocaleDateString(LOCALE, { month: 'short', year: 'numeric' });
                row.append(el('span', '', name), track, el('strong', '', formatPrice(cents)));
                return row;
            }));
            box.replaceChildren(facts, el('h3', '', tr('Uitgaven per maand')), months);
        } catch (err) {
            showStatus(status, userMessage(err), true);
        }
    }

    let openAccount = null; // only the admin has this page

    async function signOut() {
        const response = await fetch(PIN_URL, { method: 'DELETE', redirect: 'manual', headers: { 'X-CSRF-TOKEN': CSRF } });
        if (response.type !== 'opaqueredirect') throw new ApiError(tr('Afmelden is niet gelukt. Probeer het opnieuw.'));
        window.location.assign(PIN_URL);
    }

    document.getElementById('worker-sign-out')?.addEventListener('click', () => {
        signOut().catch((err) => setMessage(userMessage(err), true));
    });

    if (IS_ADMIN) {
        const ACCOUNT_URL = document.getElementById('app').dataset.accountUrl;
        const acc = Object.fromEntries([
            'account-status', 'account-state', 'account-email', 'account-address', 'account-device', 'code-send', 'code-verify',
            'code-input', 'picnic-disconnect', 'copy-address', 'install-app', 'sign-out',
        ].map((id) => [id, document.getElementById(id)]));

        function renderAccount(data) {
            acc['account-state'].textContent = data.connected ? tr('Ingelogd bij Picnic') : tr('Niet ingelogd bij Picnic');
            acc['account-state'].classList.toggle('off', !data.connected);
            acc['account-email'].textContent = data.email ? `${data.email} (${data.country})` : tr('Er is nog geen Picnic-account ingesteld.');
            acc['code-send'].hidden = data.connected || !data.email;
            acc['code-verify'].hidden = true;
            acc['picnic-disconnect'].hidden = !data.connected;
            acc['account-address'].textContent = data.address ?? tr('Geen netwerk gevonden.');
            acc['copy-address'].hidden = !data.address;
            acc['sign-out'].hidden = !data.pin_set;
            document.getElementById('new-worker-pin').placeholder = data.worker_pin_set ? tr('Blijft hetzelfde') : tr('Nog niet ingesteld');
            const origin = window.location.origin;
            document.querySelectorAll('[data-address]').forEach((node) => { node.textContent = origin; });
            document.getElementById('mcp-address').textContent = `${origin}/mcp`;
            document.getElementById('mcp-code').textContent = tr`claude mcp add --transport http bestel-system ${origin}/mcp --header "Authorization: Bearer JOUW_SLEUTEL"`;
            acc['account-device'].textContent = data.pin_set
                ? tr`Na de pincode blijft een apparaat ${data.remember_days} dagen aangemeld.`
                : tr('Er is geen pincode ingesteld. Alleen deze computer kan de app openen.');
        }

        /** Runs one account action with its buttons off, and shows what went wrong. */
        async function accountAction(busy, action) {
            const buttons = document.querySelectorAll('[data-view="account"] button');
            buttons.forEach((b) => { b.disabled = true; });
            showStatus(acc['account-status'], busy);
            try {
                showStatus(acc['account-status'], (await action()) ?? '');
            } catch (err) {
                showStatus(acc['account-status'], userMessage(err), true);
            } finally {
                buttons.forEach((b) => { b.disabled = false; });
            }
        }

        openAccount = () => accountAction(tr('Account laden…'), async () => {
            const [account, keys] = await Promise.all([api(ACCOUNT_URL), api(`${ACCOUNT_URL}/keys`)]);
            renderAccount(account);
            renderKeys(keys);
            showBudgetSetting();
        });

        acc['code-send'].addEventListener('submit', (e) => {
            e.preventDefault();
            const channel = e.submitter?.value || 'SMS';
            accountAction(tr('Code aanvragen…'), async () => {
                const { code_needed: codeNeeded } = await api(`${ACCOUNT_URL}/picnic/code`, { method: 'POST', body: { channel } });
                if (!codeNeeded) {
                    renderAccount(await api(ACCOUNT_URL));
                    return tr('Je bent ingelogd bij Picnic.');
                }
                acc['code-verify'].hidden = false;
                acc['code-input'].value = '';
                acc['code-input'].focus();
                return tr`Picnic heeft een code gestuurd via ${channel === 'SMS' ? tr('sms') : tr('e-mail')}.`;
            });
        });

        acc['code-verify'].addEventListener('submit', (e) => {
            e.preventDefault();
            accountAction(tr('Inloggen…'), async () => {
                renderAccount(await api(`${ACCOUNT_URL}/picnic/verify`, { method: 'POST', body: { code: acc['code-input'].value.trim() } }));
                return tr('Je bent ingelogd bij Picnic.');
            });
        });

        acc['picnic-disconnect'].addEventListener('click', async () => {
            if (!await ask({
                title: tr('Uitloggen bij Picnic?'),
                text: tr('Zoeken, acties en de winkelmand werken dan niet meer, op geen enkel apparaat, tot je opnieuw inlogt met een code.'),
                note: tr('Je lijsten blijven bewaard.'),
                yes: tr('Uitloggen'),
                danger: true,
            })) return;
            accountAction(tr('Uitloggen…'), async () => {
                renderAccount(await api(`${ACCOUNT_URL}/picnic`, { method: 'DELETE' }));
                return tr('Uitgelogd bij Picnic.');
            });
        });

        async function copyText(node) {
            try {
                await navigator.clipboard.writeText(node.textContent);
                showStatus(acc['account-status'], tr('Gekopieerd.'));
                return true;
            } catch {
                // Browsers only allow copying on this computer or over https.
                window.getSelection().selectAllChildren(node);
                showStatus(acc['account-status'], tr('Kopiëren lukt hier niet. De tekst is geselecteerd, kopieer hem zelf.'));
                return false;
            }
        }

        acc['copy-address'].addEventListener('click', () => copyText(acc['account-address']));
        document.querySelectorAll('[data-copy]').forEach((button) => button.addEventListener('click', async () => {
            if (!await copyText(document.getElementById(button.dataset.copy))) return;
            button.textContent = tr('Gekopieerd ✓');
            setTimeout(() => { button.textContent = tr('Kopiëren'); }, 1500);
        }));

        const pinsForm = document.getElementById('pins-form');
        pinsForm.addEventListener('submit', (e) => {
            e.preventDefault();
            const [admin, worker] = ['new-admin-pin', 'new-worker-pin'].map((id) => document.getElementById(id).value);
            accountAction(tr('Pincodes bewaren…'), async () => {
                renderAccount(await api(`${ACCOUNT_URL}/pins`, { method: 'POST', body: { ...(admin && { admin_pin: admin }), ...(worker && { worker_pin: worker }) } }));
                pinsForm.reset();
                return tr('De pincode is gewijzigd.');
            });
        });

        const budgetInput = document.getElementById('budget-input');

        function showBudgetSetting() {
            const amount = (state.budget ?? 0) / 100;
            budgetInput.value = amount ? amount.toLocaleString(LOCALE, { useGrouping: false, minimumFractionDigits: Number.isInteger(amount) ? 0 : 2 }) : '';
        }

        document.getElementById('budget-form').addEventListener('submit', (e) => {
            e.preventDefault();
            accountAction(tr('Bewaren…'), async () => {
                const typed = budgetInput.value.replace('€', '').trim().replace(',', '.');
                if (typed !== '' && !/^\d{1,5}(\.\d{1,2})?$/.test(typed)) throw new ApiError(tr('Typ een bedrag, bijvoorbeeld 75.'));
                state.budget = (await api(BUDGET_URL, { method: 'PUT', body: { budget_cents: Math.round(Number(typed) * 100) } })).budget_cents;
                showBudgetSetting();
                renderDetail();
                return state.budget === null ? tr('Er is nu geen budget.') : tr`Het budget is ${formatPrice(state.budget)} per bestelling.`;
            });
        });

        const keyForm = document.getElementById('key-form');
        const keyName = document.getElementById('key-name');

        function renderKeys({ keys, new_key: newKey }) {
            document.getElementById('key-new').hidden = !newKey;
            document.getElementById('key-value').textContent = newKey ?? '';
            document.getElementById('key-list').replaceChildren(...keys.map((key) => {
                const item = el('li');
                const text = el('span', 'mini-text');
                const date = (value) => new Date(value).toLocaleDateString(LOCALE, { day: 'numeric', month: 'long' });
                text.append(el('strong', '', key.name), el('span', '', tr`Gemaakt op ${date(key.created_at)} · ${key.last_used_at ? tr`laatst gebruikt op ${date(key.last_used_at)}` : tr('nog niet gebruikt')}`));
                const remove = el('button', 'cart-remove', '×');
                remove.type = 'button';
                remove.setAttribute('aria-label', tr`Sleutel ${key.name} verwijderen`);
                remove.addEventListener('click', async () => {
                    if (!await ask({ title: tr('Sleutel verwijderen?'), text: tr`De app die “${key.name}” gebruikt, werkt dan niet meer.`, yes: tr('Verwijderen'), danger: true })) return;
                    accountAction(tr('Verwijderen…'), async () => renderKeys(await api(`${ACCOUNT_URL}/keys/${key.id}`, { method: 'DELETE' })));
                });
                item.append(text, remove);
                return item;
            }));
        }

        keyForm.addEventListener('submit', (e) => {
            e.preventDefault();
            accountAction(tr('Sleutel maken…'), async () => {
                renderKeys(await api(`${ACCOUNT_URL}/keys`, { method: 'POST', body: { name: keyName.value.trim() } }));
                keyName.value = '';
            });
        });

        acc['sign-out'].addEventListener('click', () => accountAction(tr('Afmelden…'), signOut));

        // Chrome and Edge offer this on the computer itself; elsewhere the button stays away.
        let installPrompt = null;
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            installPrompt = e;
            acc['install-app'].hidden = false;
        });
        acc['install-app'].addEventListener('click', () => {
            installPrompt?.prompt();
            installPrompt = null;
            acc['install-app'].hidden = true;
        });
    }

    // Each page loads when it is opened, never in advance.
    const openView = {
        browse: () => openCategory([]),
        recipes: () => { if (!recipesLoaded) loadRecipes(); },
        cart: loadCart,
        overview: loadOverview,
        deals: openDeals,
        favorites: loadFavorites,
        account: openAccount && (() => { openAccount(); loadSpending(); }),
    };

    // ---------------------------------------------------------------- Sidebar

    const SIDEBAR_KEY = 'picnic.sidebarCollapsed';
    const sidebarToggle = document.getElementById('sidebar-toggle');

    function setSidebar(collapsed) {
        app.classList.toggle('collapsed', collapsed);
        sidebarToggle.setAttribute('aria-expanded', String(!collapsed));
        sidebarToggle.title = collapsed ? tr('Menu uitklappen') : tr('Menu inklappen');
        els.navItems.forEach((n) => {
            n.title = collapsed ? n.textContent.trim() : '';
        });
        localStorage.setItem(SIDEBAR_KEY, collapsed ? '1' : '0');
    }

    sidebarToggle.addEventListener('click', () => setSidebar(!app.classList.contains('collapsed')));
    setSidebar(localStorage.getItem(SIDEBAR_KEY) === '1');

    // ---------------------------------------------------------------- Boot

    (async () => {
        showFilterNotes();
        restartIdle();
        setTab('items');
        setView('overview');
        loadOverview();
        renderDetail();
        await loadLists();
        const storedId = localStorage.getItem(STORAGE_KEY);
        if (storedId && state.lists.some((l) => String(l.id) === storedId)) {
            await openList(storedId);
        } else {
            setList(null);
        }
    })();
})();
