<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow, noarchive"><meta name="referrer" content="no-referrer"><title>{{ __('sharing.week.title') }}</title><style>body{font:16px system-ui,sans-serif;max-width:48rem;margin:2rem auto;padding:0 1rem;line-height:1.6;color:#243b35}h1,h2{line-height:1.2}section{border:1px solid #ccd5cf;border-radius:.75rem;padding:1rem;margin:1.5rem 0}a{color:#165f4d}[role=status]{min-height:2rem}@media print{body{max-width:none;margin:0}button,[role=status]{display:none!important}section{break-inside:avoid}}</style></head>
<body>
<main data-private-share data-endpoint="{{ route('sharing.week.content') }}">
    <h1 data-heading>{{ __('sharing.week.heading') }}</h1>
    <p role="status" aria-live="polite" data-status>{{ __('sharing.week.loading') }}</p>
    <button type="button" data-print hidden>{{ __('sharing.week.print') }}</button>
    <div data-content hidden></div>
</main>
<script>
(() => {
    const root = document.querySelector('[data-private-share]');
    const token = location.hash.slice(1);
    history.replaceState(null, '', location.pathname);
    const status = root.querySelector('[data-status]');
    if (!/^[A-Za-z0-9]{64}$/.test(token)) { status.textContent = @json(__('sharing.week.invalid')); return; }
    fetch(root.dataset.endpoint, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' }, cache: 'no-store', credentials: 'omit' })
        .then(response => { if (!response.ok) throw new Error('unavailable'); return response.json(); })
        .then(data => {
            document.documentElement.lang = data.locale;
            document.title = data.page_title;
            root.querySelector('[data-heading]').textContent = data.heading;
            status.textContent = data.expiry_message.replace('{date}', data.expires_at);
            const content = root.querySelector('[data-content]');
            const days = data.snapshot.days;
            for (const [date, entries] of Object.entries(days)) {
                const section = document.createElement('section');
                const heading = document.createElement('h2');
                heading.textContent = new Intl.DateTimeFormat(data.locale, { weekday: 'long', day: 'numeric', month: 'long' }).format(new Date(`${date}T12:00:00Z`));
                section.append(heading);
                const list = document.createElement('ul');
                for (const item of entries) {
                    const li = document.createElement('li');
                    li.append(document.createTextNode(`${data.meal_labels[item.meal] || item.meal}: `));
                    if (item.url) { const link = document.createElement('a'); link.href = item.url; link.textContent = item.name; link.rel = 'noopener noreferrer'; li.append(link); }
                    else li.append(document.createTextNode(item.name));
                    if (item.servings) li.append(document.createTextNode(` · ${data.servings_label}: ${item.servings}`));
                    list.append(li);
                }
                section.append(list); content.append(section);
            }
            content.hidden = false;
            root.querySelector('[data-print]').hidden = false;
            root.querySelector('[data-print]').textContent = data.print_label;
            status.textContent += ' ' + data.copy_warning;
        })
        .catch(() => { status.textContent = @json(__('sharing.week.unavailable')); });
})();
document.querySelector('[data-print]').addEventListener('click', () => window.print());
</script>
</body></html>
