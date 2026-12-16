/*
 * Picnic boodschappenlijst – front-end.
 * Talks only to this Laravel app; never to Picnic directly.
 */
(() => {
    'use strict';

    const app = document.getElementById('app');
    const SEARCH_URL = app.dataset.searchUrl;
    const LISTS_URL = app.dataset.listsUrl;
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;
    const STORAGE_KEY = 'picnic.activeListId';
    const MIN_CHARS = 2;
    const DEBOUNCE_MS = 350;
    const GENERIC_ERROR = 'Er ging iets mis, probeer het later opnieuw.';
    const OFFLINE_ERROR = 'Geen verbinding met de server. Controleer je internetverbinding.';

    const euro = new Intl.NumberFormat('nl-NL', { style: 'currency', currency: 'EUR' });
    const formatPrice = (cents) => euro.format((cents || 0) / 100);

    const $ = (id) => document.getElementById(id);
    const els = {
        searchInput: $('search-input'),
        searchStatus: $('search-status'),
        results: $('results'),
        listSelect: $('list-select'),
        newList: $('new-list'),
        listMessage: $('list-message'),
        listItems: $('list-items'),
        listEmpty: $('list-empty'),
        grandTotal: $('grand-total'),
        saveForm: $('save-form'),
        listName: $('list-name'),
        deleteList: $('delete-list'),
        resultTemplate: $('result-template'),
        itemTemplate: $('item-template'),
    };

    const state = {
        list: null,       // active list (with items) or null
        lists: [],        // saved lists summary for the picker
        searchAbort: null,
        busy: false,
    };

    // ---------------------------------------------------------------- HTTP

    class ApiError extends Error {}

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

        if (response.status === 204) return null;

        let data = null;
        try {
            data = await response.json();
        } catch {
            // Non-JSON response: fall through to generic message.
        }

        if (!response.ok) {
            let message = data && typeof data.message === 'string' ? data.message : GENERIC_ERROR;
            if (response.status === 422 && data && data.errors) {
                const first = Object.values(data.errors)[0];
                if (Array.isArray(first) && first[0]) message = first[0];
            }
            if (response.status === 419) message = 'Je sessie is verlopen. Vernieuw de pagina en probeer het opnieuw.';
            // Unhandled server errors: never show Laravel's (English) text or a trace.
            if (response.status === 500) message = GENERIC_ERROR;
            throw new ApiError(message);
        }

        return data;
    }

    const userMessage = (err) => (err instanceof ApiError ? err.message : GENERIC_ERROR);

    // -------------------------------------------------------------- Search

    let debounceTimer = null;

    els.searchInput.addEventListener('input', () => {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(runSearch, DEBOUNCE_MS);
    });

    els.searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            clearTimeout(debounceTimer);
            runSearch();
        }
    });

    async function runSearch() {
        const term = els.searchInput.value.trim();

        if (state.searchAbort) state.searchAbort.abort();

        if (term.length < MIN_CHARS) {
            els.results.replaceChildren();
            setSearchStatus('Typ minstens 2 tekens om te zoeken.');
            return;
        }

        const controller = new AbortController();
        state.searchAbort = controller;
        setSearchStatus('Zoeken…');

        try {
            const data = await api(`${SEARCH_URL}?q=${encodeURIComponent(term)}`, { signal: controller.signal });
            renderResults(data.products || []);
            setSearchStatus(
                data.products.length
                    ? `${data.products.length} ${data.products.length === 1 ? 'product' : 'producten'} gevonden voor “${term}”.`
                    : `Geen producten gevonden voor “${term}”.`
            );
        } catch (err) {
            if (err.name === 'AbortError') return;
            els.results.replaceChildren();
            setSearchStatus(userMessage(err), true);
        }
    }

    function setSearchStatus(text, isError = false) {
        els.searchStatus.textContent = text;
        els.searchStatus.classList.toggle('error', isError);
    }

    function renderResults(products) {
        const nodes = products.map((product) => {
            const node = els.resultTemplate.content.firstElementChild.cloneNode(true);
            const img = node.querySelector('img');
            if (product.image_src) {
                img.src = product.image_src;
                img.alt = product.name;
            } else {
                img.remove();
            }
            node.querySelector('.card-name').textContent = product.name;
            node.querySelector('.card-unit').textContent = product.unit_quantity || '';
            node.querySelector('.card-price').textContent = formatPrice(product.price_cents);

            const button = node.querySelector('.card-add');
            button.setAttribute('aria-label', `${product.name} toevoegen`);
            button.addEventListener('click', () => addProduct(product, button));
            return node;
        });
        els.results.replaceChildren(...nodes);
    }

    // --------------------------------------------------------------- Lists

    function defaultListName() {
        const now = new Date();
        return `Nieuwe lijst ${now.toLocaleDateString('nl-NL')} ${now.toLocaleTimeString('nl-NL', { hour: '2-digit', minute: '2-digit' })}`;
    }

    async function ensureList() {
        if (state.list) return state.list;
        const data = await api(LISTS_URL, { method: 'POST', body: { name: defaultListName() } });
        setList(data.list);
        await loadLists();
        return state.list;
    }

    async function addProduct(product, button) {
        button.disabled = true;
        try {
            const list = await ensureList();
            const data = await api(`${LISTS_URL}/${list.id}/items`, {
                method: 'POST',
                body: {
                    picnic_product_id: product.id,
                    name: product.name,
                    price_cents: product.price_cents,
                    unit_quantity: product.unit_quantity,
                    image_id: product.image_id,
                },
            });
            setList(data.list);
            refreshListSummary();
            button.textContent = 'Toegevoegd ✓';
            setTimeout(() => { button.textContent = 'Toevoegen'; }, 1200);
        } catch (err) {
            setListMessage(userMessage(err), true);
        } finally {
            button.disabled = false;
        }
    }

    async function changeQuantity(item, delta) {
        const quantity = item.quantity + delta;
        try {
            const url = `${LISTS_URL}/${state.list.id}/items/${item.id}`;
            const data = quantity < 1
                ? await api(url, { method: 'DELETE' })
                : await api(url, { method: 'PATCH', body: { quantity } });
            setList(data.list);
            refreshListSummary();
        } catch (err) {
            setListMessage(userMessage(err), true);
        }
    }

    async function removeItem(item) {
        try {
            const data = await api(`${LISTS_URL}/${state.list.id}/items/${item.id}`, { method: 'DELETE' });
            setList(data.list);
            refreshListSummary();
        } catch (err) {
            setListMessage(userMessage(err), true);
        }
    }

    function setList(list) {
        state.list = list;
        if (list) {
            localStorage.setItem(STORAGE_KEY, String(list.id));
            els.listName.value = list.name;
        } else {
            localStorage.removeItem(STORAGE_KEY);
            els.listName.value = '';
        }
        renderList();
    }

    function renderList() {
        const items = state.list ? state.list.items : [];

        els.listItems.replaceChildren(...items.map((item) => {
            const node = els.itemTemplate.content.firstElementChild.cloneNode(true);
            const img = node.querySelector('.item-image');
            if (item.image_src) img.src = item.image_src; else img.remove();
            node.querySelector('.item-name').textContent = item.name;
            node.querySelector('.item-meta').textContent =
                [item.unit_quantity, `${formatPrice(item.price_cents)} per stuk`].filter(Boolean).join(' · ');
            node.querySelector('.item-qty').textContent = item.quantity;
            node.querySelector('.item-total').textContent = formatPrice(item.line_total_cents);
            node.querySelector('.stepper').setAttribute('aria-label', `Aantal ${item.name}`);

            const inc = node.querySelector('.item-inc');
            inc.disabled = item.quantity >= 99;
            inc.addEventListener('click', () => changeQuantity(item, 1));
            node.querySelector('.item-dec').addEventListener('click', () => changeQuantity(item, -1));
            const remove = node.querySelector('.item-remove');
            remove.setAttribute('aria-label', `${item.name} verwijderen`);
            remove.addEventListener('click', () => removeItem(item));
            return node;
        }));

        els.listEmpty.hidden = items.length > 0;
        els.grandTotal.textContent = formatPrice(state.list ? state.list.total_cents : 0);
        els.deleteList.hidden = !state.list;
        els.listSelect.value = state.list ? String(state.list.id) : '';
    }

    async function loadLists() {
        try {
            const data = await api(LISTS_URL);
            state.lists = data.lists || [];
            renderPicker();
        } catch (err) {
            setListMessage(userMessage(err), true);
        }
    }

    function refreshListSummary() {
        if (!state.list) return;
        const summary = state.lists.find((l) => l.id === state.list.id);
        if (summary) {
            summary.name = state.list.name;
            summary.item_count = state.list.item_count;
            summary.total_cents = state.list.total_cents;
            renderPicker();
        } else {
            loadLists();
        }
    }

    function renderPicker() {
        const placeholder = new Option('Opgeslagen lijsten…', '');
        const options = state.lists.map((l) =>
            new Option(`${l.name} (${l.item_count} st. · ${formatPrice(l.total_cents)})`, String(l.id)));
        els.listSelect.replaceChildren(placeholder, ...options);
        els.listSelect.value = state.list ? String(state.list.id) : '';
    }

    async function openList(id) {
        try {
            const data = await api(`${LISTS_URL}/${id}`);
            setList(data.list);
            setListMessage('');
        } catch (err) {
            setListMessage(userMessage(err), true);
            renderPicker();
        }
    }

    function setListMessage(text, isError = false) {
        els.listMessage.textContent = text;
        els.listMessage.classList.toggle('error', isError);
    }

    els.listSelect.addEventListener('change', () => {
        const id = els.listSelect.value;
        if (id) openList(id);
    });

    els.newList.addEventListener('click', () => {
        setList(null);
        setListMessage('Nieuwe, lege lijst. Voeg producten toe en bewaar hem met een naam.');
        els.searchInput.focus();
    });

    els.saveForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const name = els.listName.value.trim();
        if (!name) {
            setListMessage('Geef de lijst een naam.', true);
            return;
        }
        try {
            const data = state.list
                ? await api(`${LISTS_URL}/${state.list.id}`, { method: 'PATCH', body: { name } })
                : await api(LISTS_URL, { method: 'POST', body: { name } });
            setList(data.list);
            await loadLists();
            setListMessage(`Lijst “${data.list.name}” is bewaard.`);
        } catch (err) {
            setListMessage(userMessage(err), true);
        }
    });

    els.deleteList.addEventListener('click', async () => {
        if (!state.list || !confirm(`Lijst “${state.list.name}” verwijderen?`)) return;
        try {
            await api(`${LISTS_URL}/${state.list.id}`, { method: 'DELETE' });
            setList(null);
            await loadLists();
            setListMessage('De lijst is verwijderd.');
        } catch (err) {
            setListMessage(userMessage(err), true);
        }
    });

    // ---------------------------------------------------------------- Boot

    (async () => {
        await loadLists();
        const storedId = localStorage.getItem(STORAGE_KEY);
        if (storedId && state.lists.some((l) => String(l.id) === storedId)) {
            await openList(storedId);
        } else {
            setList(null);
        }
    })();
})();
