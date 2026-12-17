(() => {
    const $ = (id) => document.getElementById(id);
    const { accountUrl, doneUrl, homeUrl } = $('setup').dataset;
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;

    async function api(url, method = 'GET', body = undefined) {
        let response;
        try {
            response = await fetch(url, {
                method,
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: body === undefined ? undefined : JSON.stringify(body),
            });
        } catch {
            throw new Error(tr('Geen verbinding met de app. Staat hij nog aan?'));
        }
        if (response.status === 204) return null;
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.errors ? Object.values(data.errors)[0][0] : data.message || tr('Er ging iets mis. Probeer het opnieuw.'));
        return data;
    }

    function status(text, isError = false) {
        $('setup-status').textContent = text;
        $('setup-status').classList.toggle('error', isError);
    }

    async function run(busy, action) {
        const buttons = document.querySelectorAll('#setup button');
        buttons.forEach((b) => { b.disabled = true; });
        status(busy);
        try {
            status((await action()) ?? '');
        } catch (err) {
            status(err.message, true);
        } finally {
            buttons.forEach((b) => { b.disabled = false; });
        }
    }

    function show(step) {
        document.querySelectorAll('[data-step]').forEach((s) => { s.hidden = Number(s.dataset.step) !== step; });
        document.querySelectorAll('.setup-steps li').forEach((li, i) => {
            li.classList.toggle('done', i + 1 < step);
            if (i + 1 === step) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
        });
        window.scrollTo({ top: 0 });
    }

    function render(account) {
        $('setup-state').textContent = account.connected ? tr('Ingelogd bij Picnic') : tr('Nog niet ingelogd bij Picnic');
        $('setup-state').classList.toggle('off', !account.connected);
        $('setup-email').textContent = account.email ? tr`Account: ${account.email}` : '';
        $('setup-link').hidden = Boolean(account.email) || !account.can_link;
        $('setup-blocked').hidden = Boolean(account.email) || account.can_link;
        $('setup-send').hidden = account.connected || !account.email;
        $('setup-verify').hidden = true;
        $('setup-other').hidden = !account.email || !account.can_link;
        $('setup-next').textContent = account.connected ? tr('Volgende') : tr('Overslaan');
        $('setup-next').classList.toggle('btn-primary', account.connected);
        $('setup-address').textContent = account.address ?? tr('Geen netwerk gevonden.');
    }

    $('show-pins').addEventListener('change', (e) => {
        [$('admin-pin'), $('worker-pin')].forEach((input) => { input.type = e.target.checked ? 'text' : 'password'; });
    });

    $('setup-pins').addEventListener('submit', (e) => {
        e.preventDefault();
        const body = {};
        if ($('admin-pin').value) body.admin_pin = $('admin-pin').value;
        if ($('worker-pin').value) body.worker_pin = $('worker-pin').value;
        run(tr('Bewaren…'), async () => {
            render(Object.keys(body).length ? await api(`${accountUrl}/pins`, 'POST', body) : await api(accountUrl));
            show(2);
        });
    });

    $('setup-link').addEventListener('submit', (e) => {
        e.preventDefault();
        run(tr('Koppelen…'), async () => {
            render(await api(`${accountUrl}/picnic`, 'POST', { email: $('picnic-email').value.trim(), password: $('picnic-password').value }));
            $('picnic-password').value = '';
            return tr('Bewaard. Vraag nu een code aan om in te loggen.');
        });
    });

    $('setup-other').addEventListener('click', () => {
        $('setup-link').hidden = false;
        $('setup-send').hidden = true;
        $('setup-verify').hidden = true;
        $('setup-other').hidden = true;
        $('picnic-email').focus();
    });

    $('setup-send').addEventListener('submit', (e) => {
        e.preventDefault();
        const channel = e.submitter?.value || 'SMS';
        run(tr('Code aanvragen…'), async () => {
            const { code_needed: codeNeeded } = await api(`${accountUrl}/picnic/code`, 'POST', { channel });
            if (!codeNeeded) {
                render(await api(accountUrl));
                return tr('Je bent ingelogd bij Picnic.');
            }
            $('setup-verify').hidden = false;
            $('setup-code').value = '';
            $('setup-code').focus();
            return tr`Picnic heeft een code gestuurd via ${channel === 'SMS' ? tr('sms') : tr('e-mail')}.`;
        });
    });

    $('setup-verify').addEventListener('submit', (e) => {
        e.preventDefault();
        run(tr('Inloggen…'), async () => {
            render(await api(`${accountUrl}/picnic/verify`, 'POST', { code: $('setup-code').value.trim() }));
            return tr('Je bent ingelogd bij Picnic.');
        });
    });

    $('setup-next').addEventListener('click', () => { status(''); show(3); });

    let installPrompt = null;
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        installPrompt = e;
        $('setup-install').hidden = false;
    });
    $('setup-install').addEventListener('click', () => {
        installPrompt?.prompt();
        installPrompt = null;
        $('setup-install').hidden = true;
    });

    $('setup-done').addEventListener('click', () => run(tr('App openen…'), async () => {
        await api(doneUrl, 'POST');
        window.location.assign(homeUrl);
    }));
})();
