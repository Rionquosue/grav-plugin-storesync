// Admin2 dashboard widget: when Store Sync last called Jinxxy, itch.io and the exchange rates, what each
// said, and a Sync now button that calls them straight away. The scheduler calls them at most once an hour.
// Admin2 sets window.__GRAV_WIDGET_TAG to the element name it mounts, and provides the signed-in API
// client (window.__GRAV_API) and toasts (window.__GRAV_TOAST).

const TAG = window.__GRAV_WIDGET_TAG;

const STYLE = `
  :host { display: block; height: 100%; }
  .card {
    box-sizing: border-box; height: 100%; overflow: auto; display: flex; flex-direction: column; gap: .75rem;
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
  .analytics { display: grid; gap: .6rem; border-top: 1px solid var(--border); padding-top: .6rem; }
  .analytics.dark {
    --card: #151e2d; --foreground: #eef3ff; --border: #42516a;
    --muted-foreground: #bdcbe0; --primary: #8bb9ff; --primary-foreground: #101a29;
    color-scheme: dark; background: var(--card); color: var(--foreground);
    border: 1px solid var(--border); border-radius: .55rem; padding: .75rem;
  }
  .tools { display: flex; align-items: center; gap: .4rem; flex-wrap: wrap; }
  .tools select, .key { font: inherit; color: inherit; background: var(--card); max-width: 100%; }
  .bar-list li { display: grid; gap: .2rem; }
  .bar-label { display: flex; align-items: baseline; justify-content: space-between; gap: .5rem; }
  .bar-label strong { flex: none; }
  .track { height: .4rem; background: var(--border); border-radius: 10px; }
  .bar { display: block; height: 100%; border-radius: inherit; background: var(--primary); }
  .candle-chart { display: grid; gap: .3rem; grid-auto-columns: minmax(2.25rem, 1fr); grid-auto-flow: column; overflow-x: auto; }
  .candle-column { display: grid; gap: .25rem; text-align: center; }
  .candle { height: 7rem; position: relative; border-bottom: 1px solid var(--border); }
  .candle-wick, .candle-body { position: absolute; left: 50%; transform: translateX(-50%); }
  .candle-wick { width: 2px; background: var(--foreground); }
  .candle-body { width: .8rem; background: var(--primary); border: 1px solid var(--primary); box-sizing: border-box; min-height: 2px; }
  .candle-body.down { background: var(--card); }
  .candle-date { font-size: .68rem; white-space: nowrap; }
  .key { box-sizing: border-box; width: 100%; font-family: monospace; }

`;

const ago = (seconds) => {
  const s = Math.max(0, Math.round(Date.now() / 1000 - seconds));
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.round(s / 60)} min ago`;
  if (s < 86400) return `${Math.round(s / 3600)} h ago`;
  return `${Math.round(s / 86400)} d ago`;
};

const element = (tag, className, text) => {
  const node = document.createElement(tag);
  node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
};

const rate = (converted, clicks) => clicks ? 100 * converted / clicks : 0;
const percent = (value) => `${value.toFixed(1)}%`;

function groupRows(report, group, currency) {
  const rows = new Map();
  const rowFor = (item) => {
    const label = item[group];
    if (!rows.has(label)) rows.set(label, { label, clicks: 0, trackable: 0, converted: 0, sales: 0, gross: 0 });
    return rows.get(label);
  };
  for (const item of report.links) {
    const row = rowFor(item);
    row.clicks += Number(item.clicks);
    row.trackable += Number(item.trackable_clicks);
    row.converted += Number(item.converted_clicks);
  }
  for (const item of report.sales) {
    const row = rowFor(item);
    row.sales += Number(item.sales);
    if (item.currency === currency) row.gross += Number(item.gross_minor);
  }
  return [...rows.values()];
}

function barChart(report, group, metric, currency) {
  const formatter = currency && currency !== 'UNKNOWN'
    ? new Intl.NumberFormat(undefined, { style: 'currency', currency })
    : null;
  const divisor = formatter ? 10 ** formatter.resolvedOptions().maximumFractionDigits : 1;
  const value = (row) => metric === 'rate' ? rate(row.converted, row.trackable) : row[metric];
  const units = (number) => {
    if (metric === 'rate') return percent(number);
    if (metric === 'gross' && formatter) return formatter.format(number / divisor);
    return String(number);
  };
  const rows = groupRows(report, group, currency)
    .filter((row) => metric === 'clicks' ? row.clicks : row.trackable)
    .sort((a, b) => value(b) - value(a) || b.trackable - a.trackable || a.label.localeCompare(b.label))
    .slice(0, 10);
  if (!rows.length) return element('p', 'note', 'No data for this view yet.');
  const chart = element('ul', 'bar-list');
  const max = metric === 'rate' ? 100 : Math.max(1, value(rows[0]));
  for (const row of rows) {
    const item = element('li', '');
    const label = element('div', 'bar-label');
    label.append(element('span', '', row.label), element('strong', '', units(value(row))));
    const track = element('div', 'track');
    track.setAttribute('aria-hidden', 'true');
    const bar = element('span', 'bar');
    bar.style.width = `${100 * value(row) / max}%`;
    track.append(bar);
    item.append(label, track);
    if (metric === 'rate') item.append(element('span', 'note', `${row.converted} of ${row.trackable} tracked clicks`));
    chart.append(item);
  }
  return chart;
}

function candleChart(report, group, selected) {
  const daily = new Map();
  for (const row of report.links) {
    if (selected && row[group] !== selected) continue;
    if (!daily.has(row.day)) daily.set(row.day, { clicks: 0, converted: 0 });
    const day = daily.get(row.day);
    day.clicks += Number(row.trackable_clicks);
    day.converted += Number(row.converted_clicks);
  }
  const weeks = new Map();
  for (const [day, values] of [...daily].sort(([a], [b]) => a.localeCompare(b))) {
    if (!values.clicks) continue;
    const date = new Date(`${day}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() - (date.getUTCDay() + 6) % 7);
    const monday = date.toISOString().slice(0, 10);
    if (!weeks.has(monday)) weeks.set(monday, []);
    weeks.get(monday).push(rate(values.converted, values.clicks));
  }
  if (!weeks.size) return element('p', 'note', 'No trackable clicks for this view yet.');
  const chart = element('div', 'candle-chart');
  chart.setAttribute('role', 'group');
  chart.setAttribute('aria-label', 'Weekly conversion rate candlesticks');
  const ceiling = Math.max(10, ...[...weeks.values()].flat());
  const position = (value) => `${100 * value / ceiling}%`;
  for (const [week, values] of weeks) {
    const open = values[0], close = values[values.length - 1];
    const low = Math.min(...values), high = Math.max(...values);
    const column = element('div', 'candle-column');
    const candle = element('div', 'candle');
    const label = `Week of ${week}. Open ${percent(open)}, high ${percent(high)}, low ${percent(low)}, close ${percent(close)}.`;
    candle.title = label;
    candle.setAttribute('role', 'img');
    candle.setAttribute('aria-label', label);
    const wick = element('span', 'candle-wick');
    wick.style.bottom = position(low);
    wick.style.height = position(high - low);
    const body = element('span', close < open ? 'candle-body down' : 'candle-body');
    body.style.bottom = position(Math.min(open, close));
    body.style.height = position(Math.abs(close - open));
    candle.append(wick, body);
    column.append(candle, element('span', 'candle-date', week.slice(5)), element('span', 'note', percent(close)));
    chart.append(column);
  }
  return chart;
}

class StoreSyncWidget extends HTMLElement {
  #status = null;
  #error = '';
  #busy = false;
  #report = null;
  #key = '';
  #view = 'bars';
  #group = 'referral';
  #metric = 'rate';
  #currency = '';
  #series = '';
  #theme = 'admin';

  connectedCallback() {
    if (!this.shadowRoot) {
      this.attachShadow({ mode: 'open' });
    }
    try {
      this.#theme = localStorage.getItem('storesync.analytics.theme') === 'dark' ? 'dark' : 'admin';
    } catch {
      // The Admin2 theme is the fallback when storage is unavailable.
    }
    this.#render();
    this.#load();
  }

  async #load() {
    try {
      this.#status = await window.__GRAV_API.get('/storesync/status');
      this.#report = this.#status.signalcraft_api && this.#status.analytics_available
        ? await window.__GRAV_API.get('/storesync/analytics/dashboard?days=30')
        : null;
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
      await this.#load();
      window.__GRAV_TOAST?.success('Store Sync: stores called');
    } catch (e) {
      this.#error = e?.message ?? String(e);
      window.__GRAV_TOAST?.error(this.#error);
    }
    this.#busy = false;
    this.#render();
  }

  async #rotateKey() {
    if (this.#status.analytics_key_configured && !window.confirm('Replace the current SignalCraft API key?')) return;
    try {
      const result = await window.__GRAV_API.post('/storesync/analytics/key');
      this.#key = result.key;
      this.#status.analytics_key_configured = true;
      this.#error = '';
    } catch (error) {
      this.#error = error?.message ?? String(error);
    }
    this.#render();
  }

  #selection(label, choices, value, change) {
    const select = element('select', '');
    select.setAttribute('aria-label', label);
    for (const [key, title] of choices) {
      const option = element('option', '', title);
      option.value = key;
      option.selected = key === value;
      select.append(option);
    }
    select.addEventListener('change', () => {
      change(select.value);
      this.#render();
      this.shadowRoot.querySelector(`select[aria-label="${label}"]`)?.focus();
    });
    return select;
  }

  #analytics() {
    const section = element('section', this.#theme === 'dark' ? 'analytics dark' : 'analytics');
    section.append(element('h3', '', 'Referral analytics'));
    if (!this.#status.analytics_available) {
      section.append(element('p', 'note', 'PHP PDO SQLite is required.'));
      return section;
    }
    const keyButton = element('button', '', this.#status.analytics_key_configured ? 'Rotate SignalCraft key' : 'Generate SignalCraft key');
    keyButton.type = 'button';
    keyButton.addEventListener('click', () => this.#rotateKey());
    const tools = element('div', 'tools');
    tools.append(keyButton, this.#selection('Theme', [['admin', 'Admin theme'], ['dark', 'Dark theme']], this.#theme,
      (value) => {
        this.#theme = value;
        try { localStorage.setItem('storesync.analytics.theme', value); } catch { /* Optional preference. */ }
      }));
    section.append(tools);
    if (this.#key) {
      const key = element('input', 'key');
      key.type = 'text';
      key.setAttribute('aria-label', 'New SignalCraft API key');
      key.readOnly = true;
      key.value = this.#key;
      section.append(key, element('p', 'note', 'Copy this key now. It is shown once.'));
    }
    if (!this.#report) return section;

    const report = this.#report;
    const conversionsReady = report.gumroad_configured && report.gumroad_synced_at;
    const controls = element('div', 'tools');
    controls.append(
      this.#selection('Chart', [['bars', 'Bars'], ['candles', 'Candlesticks']], this.#view, (value) => { this.#view = value; }),
      this.#selection('Group by', [['referral', 'Referrals'], ['destination', 'Links']], this.#group, (value) => { this.#group = value; this.#series = ''; }),
    );
    const views = report.views.reduce((total, row) => total + Number(row.page_views), 0);
    section.append(element('p', 'note', `Last 30 days · ${views} page views · UTC`), controls);
    if (this.#view === 'bars') {
      controls.append(this.#selection('Metric', [['rate', 'Conversion rate'], ['sales', 'Sales'], ['gross', 'Gross sales'], ['clicks', 'Clicks']],
        this.#metric, (value) => { this.#metric = value; }));
      const currencies = [...new Set(report.sales.map((row) => row.currency))].sort();
      if (!currencies.includes(this.#currency)) this.#currency = currencies[0] || '';
      if (this.#metric === 'gross' && currencies.length) {
        controls.append(this.#selection('Currency', currencies.map((currency) => [currency, currency]),
          this.#currency, (value) => { this.#currency = value; }));
      }
      section.append(this.#metric === 'clicks' || conversionsReady
        ? barChart(report, this.#group, this.#metric, this.#currency)
        : element('p', 'note', 'Conversion data appears after Gumroad sales have synced.'));
    } else {
      const labels = groupRows(report, this.#group, '').filter((row) => row.trackable)
        .map((row) => row.label).sort((a, b) => a.localeCompare(b));
      controls.append(this.#selection('Series', [['', 'All'], ...labels.map((label) => [label, label])],
        this.#series, (value) => { this.#series = value; }));
      section.append(conversionsReady ? candleChart(report, this.#group, this.#series)
        : element('p', 'note', 'Conversion data appears after Gumroad sales have synced.'));
      section.append(element('p', 'note', 'Each week spans its first, highest, lowest and last daily conversion rates.'));
    }
    section.append(element('p', 'note', 'Conversion uses matched paid Gumroad sales and trackable Gumroad clicks. All destinations contribute to click totals.'));
    return section;
  }

  #render() {
    const el = element;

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

    if (status?.signalcraft_api) card.append(this.#analytics());

    this.shadowRoot.replaceChildren(el('style', '', STYLE), card);
  }
}

if (TAG && !customElements.get(TAG)) {
  customElements.define(TAG, StoreSyncWidget);
}
