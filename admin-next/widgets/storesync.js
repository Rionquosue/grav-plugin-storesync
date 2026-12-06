// Admin2 dashboard widget: when Store Sync last called Jinxxy, itch.io and the exchange rates, what each
// said, and a Sync now button that calls them straight away. The scheduler calls them at most once an hour.
// Admin2 sets window.__GRAV_WIDGET_TAG to the element name it mounts, and provides the signed-in API
// client (window.__GRAV_API) and toasts (window.__GRAV_TOAST).

const TAG = window.__GRAV_WIDGET_TAG;

const STYLE = `
  :host { display: block; height: 100%; }
  .card {
    box-sizing: border-box; height: 100%; display: flex; flex-direction: column; gap: .75rem;
    padding: 1rem; border: 1px solid var(--border); border-radius: var(--radius, .5rem);
    background: var(--card); color: var(--foreground); font-size: .8125rem;
  }
  .head { display: flex; align-items: center; justify-content: space-between; gap: .5rem; }
  h3 { margin: 0; font-size: .875rem; font-weight: 600; }
  button {
    font: inherit; font-size: .75rem; font-weight: 500; cursor: pointer; padding: .375rem .75rem;
    border: 0; border-radius: calc(var(--radius, .5rem) - 2px);
    background: var(--primary); color: var(--primary-foreground);
  }
  button:disabled { opacity: .5; cursor: default; }
  ul { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: .375rem; }
  li { overflow-wrap: anywhere; }
  .note { margin: 0; color: var(--muted-foreground); }
  .error { color: var(--destructive); }
`;

const ago = (seconds) => {
  const s = Math.max(0, Math.round(Date.now() / 1000 - seconds));
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.round(s / 60)} min ago`;
  if (s < 86400) return `${Math.round(s / 3600)} h ago`;
  return `${Math.round(s / 86400)} d ago`;
};

class StoreSyncWidget extends HTMLElement {
  #status = null;
  #error = '';
  #busy = false;

  connectedCallback() {
    if (!this.shadowRoot) {
      this.attachShadow({ mode: 'open' });
    }
    this.#render();
    this.#load();
  }

  async #load() {
    try {
      this.#status = await window.__GRAV_API.get('/storesync/status');
      this.#error = '';
    } catch (e) {
      this.#error = e?.message ?? String(e);
    }
    this.#render();
  }

  async #sync() {
    this.#busy = true;
    this.#render();
    try {
      const result = await window.__GRAV_API.post('/storesync/sync');
      this.#status = result;
      this.#error = '';
      window.__GRAV_TOAST?.success('Store Sync: stores called');
    } catch (e) {
      this.#error = e?.message ?? String(e);
      window.__GRAV_TOAST?.error(this.#error);
    }
    this.#busy = false;
    this.#render();
  }

  #render() {
    const el = (tag, className, text) => {
      const node = document.createElement(tag);
      if (className) node.className = className;
      if (text !== undefined) node.textContent = text;
      return node;
    };

    const card = el('div', 'card');
    const head = el('div', 'head');
    head.append(el('h3', '', 'Store Sync'));
    const sync = el('button', '', this.#busy ? 'Syncing…' : 'Sync now');
    sync.type = 'button';
    sync.title = 'Call Jinxxy, itch.io and the exchange rates now';
    sync.disabled = this.#busy || this.#status === null;
    sync.addEventListener('click', () => this.#sync());
    head.append(sync);
    card.append(head);

    const status = this.#status;
    if (this.#error) {
      card.append(el('p', 'note error', this.#error));
    }
    if (status === null) {
      if (!this.#error) card.append(el('p', 'note', 'Loading…'));
    } else {
      card.append(el('p', 'note', status.started_at
        ? `Stores last called ${ago(status.started_at)}. The scheduler calls them at most once an hour.`
        : 'The stores haven’t been called yet.'));
      if (status.results.length) {
        const list = el('ul');
        for (const line of status.results) list.append(el('li', /failed/.test(line) ? 'error' : '', line));
        card.append(list);
      }
      if (status.convert) {
        card.append(el('p', 'note', status.geoip
          ? `Prices are converted to each visitor’s currency (DB-IP Lite ${status.geoip}${status.rates_date ? `, ECB rates of ${status.rates_date}` : ''}).`
          : 'Prices aren’t converted yet: the DB-IP Lite database hasn’t been downloaded. Sync now downloads it.'));
      }
    }

    this.shadowRoot.replaceChildren(el('style', '', STYLE), card);
  }
}

if (TAG && !customElements.get(TAG)) {
  customElements.define(TAG, StoreSyncWidget);
}
