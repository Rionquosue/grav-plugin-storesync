// Tag public links and collect first-party activity when the export is enabled.
(() => {
  const config = window.StoreSyncReferrals;
  if (!config) return;

  const hostname = location.hostname;
  const code = config.code || hostname;
  const parameter = 'storesync_ref';
  const selector = 'a[href], area[href]';
  const analytics = config.collect;
  const gumroad = (host) => host === 'gum.co' || host === 'gumroad.com' || host.endsWith('.gumroad.com');

  function external(link) {
    try {
      const url = new URL(link.getAttribute('href'), document.baseURI);
      return ['https:', 'http:'].includes(url.protocol) && url.hostname !== hostname ? url : null;
    } catch {
      return null;
    }
  }

  function append(url, name, value) {
    if (!url.searchParams.has(name)) {
      url.search += (url.search ? '&' : '?') + name + '=' + encodeURIComponent(value);
    }
  }

  function tag(link) {
    const url = external(link);
    if (!url || url.searchParams.has(parameter)) return;
    append(url, parameter, code);
    link.setAttribute('href', url.href);
  }

  function scan(node) {
    if (node.nodeType !== Node.ELEMENT_NODE) return;
    if (node.matches(selector)) tag(node);
    node.querySelectorAll(selector).forEach(tag);
  }

  function referrer() {
    const params = new URL(location.href).searchParams;
    const source = params.get('utm_source') || params.get(parameter);
    let inbound = '';
    try {
      const from = new URL(document.referrer);
      if (from.hostname !== hostname) inbound = from.hostname;
    } catch {
      // A direct visit may have no referrer.
    }
    const value = (source || inbound).toLowerCase().replace(/[^a-z0-9._-]/g, '-').slice(0, 100);
    try {
      if (value) sessionStorage.setItem('storesync.referral', value);
      return sessionStorage.getItem('storesync.referral') || 'direct';
    } catch {
      return value || 'direct';
    }
  }

  let referral = analytics ? referrer() : 'direct';
  let lastPage;

  function send(event) {
    fetch(analytics, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-StoreSync-Event': '1' },
      body: JSON.stringify({ ...event, referral }),
      keepalive: true,
    }).catch(() => {});
  }

  function view() {
    if (lastPage === location.href) return;
    lastPage = location.href;
    referral = referrer();
    send({ type: 'view' });
  }

  function activated(event) {
    if (event.type === 'auxclick' && event.button !== 1) return;
    const link = event.target.closest?.(selector);
    if (!link || event.defaultPrevented) return;
    tag(link);
    if (!analytics) return;
    const url = external(link);
    if (!url || link.hasAttribute('download')) return;
    const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
    if (gumroad(url.hostname)) {
      if (url.searchParams.has('storesync_click')) url.searchParams.set('storesync_click', id);
      else append(url, 'storesync_click', id);
      link.setAttribute('href', url.href);
    }
    send({ type: 'click', id, destination: url.host + url.pathname });
  }

  scan(document.documentElement);
  new MutationObserver((mutations) => {
    for (const mutation of mutations) {
      if (mutation.type === 'attributes') tag(mutation.target);
      else mutation.addedNodes.forEach(scan);
    }
  }).observe(document.documentElement, { subtree: true, childList: true, attributes: true, attributeFilter: ['href'] });
  document.addEventListener('click', activated, true);
  document.addEventListener('auxclick', activated, true);
  if (analytics) {
    view();
    document.addEventListener('wingspread:navigate', view);
    window.addEventListener('pageshow', view);
  }
})();
