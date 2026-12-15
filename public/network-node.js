'use strict';

(() => {
  const messages = JSON.parse(document.querySelector('#node-text').textContent);
  const message = document.querySelector('#node-message');
  const title = document.querySelector('#node-title');
  const call = new URLSearchParams(location.search).get('call')?.trim().toUpperCase();
  const dateFormat = new Intl.DateTimeFormat(document.documentElement.lang, {
    timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short',
  });
  const numberFormat = new Intl.NumberFormat(document.documentElement.lang);
  const formatDate = value => value == null ? null : dateFormat.format(value * 1000);
  const formatNumber = value => value == null ? null : numberFormat.format(value);

  function fillFields(attribute, values) {
    for (const field of document.querySelectorAll(`[${attribute}]`)) {
      const span = document.createElement('bdi');
      span.textContent = values[field.getAttribute(attribute)] ?? '—';
      field.replaceChildren(span);
    }
  }

  function renderLinks(snapshot, node) {
    const table = document.querySelector('#node-links');
    const knownNodes = new Set(snapshot.nodes.map(entry => entry.callsign));
    const links = snapshot.nodes.flatMap(peer => (peer.links ?? [])
      .filter(link => peer.callsign === node.callsign || link.observer === node.callsign)
      .map(link => ({...link, peer: peer.callsign})));

    for (const link of links) {
      const row = table.tBodies[0].insertRow();
      for (const callsign of [link.observer, link.peer]) {
        const cell = row.insertCell();
        const value = document.createElement('bdi');
        value.textContent = callsign;
        if (callsign !== node.callsign && knownNodes.has(callsign)) {
          const anchor = document.createElement('a');
          anchor.href = `?call=${encodeURIComponent(callsign)}`;
          anchor.append(value);
          cell.append(anchor);
        } else {
          cell.append(value);
        }
      }
      for (const value of [link.software, link.uptime, formatNumber(link.rtt_seconds)]) {
        row.insertCell().textContent = value ?? '—';
      }
    }
    table.hidden = links.length === 0;
    document.querySelector('#node-no-links').hidden = links.length !== 0;
  }

  if (!call) {
    message.textContent = messages.node_not_found;
    return;
  }

  for (const link of document.querySelectorAll('[data-language-page]')) {
    const url = new URL(link.href);
    url.searchParams.set('call', call);
    link.href = url.href;
  }

  fetch('network-activity.json', {cache: 'no-store'})
    .then(response => {
      if (!response.ok) throw new Error('Snapshot unavailable');
      return response.json();
    })
    .then(snapshot => {
      const node = snapshot.nodes.find(entry => entry.callsign === call);
      if (!node) {
        message.textContent = messages.node_not_found;
        return;
      }

      title.textContent = node.callsign;
      document.title = `${node.callsign} | ${messages.node} | DXSpider`;
      const captured = messages.captured.replace('{date}', formatDate(snapshot.generated_at));
      const stale = Date.now() / 1000 - snapshot.generated_at > snapshot.stale_after_seconds;
      message.textContent = stale ? `${messages.stale} ${captured}` : captured;

      fillFields('data-node-field', {
        ...node,
        status: messages[node.status] ?? messages.unknown,
        software_source: messages[`source_${node.software_source}`],
        seen_by: node.seen_by.join(', ') || null,
        missing_from: node.missing_from.join(', ') || null,
        users: formatNumber(node.users),
        users_observed_at: formatDate(node.users_observed_at),
        first_seen: formatDate(node.first_seen),
        last_seen: formatDate(node.last_seen),
        direct_check: node.direct_check === 'unreachable' ? messages.endpoint_unreachable : messages[node.direct_check],
      });
      const observer = snapshot.observers.find(entry => entry.callsign === call);
      if (observer) {
        fillFields('data-observer-field', {
          ...observer,
          responding: observer.responding ? messages.responding : messages.not_responding,
          last_success: formatDate(observer.last_success),
          visible_nodes: formatNumber(observer.visible_nodes),
        });
        document.querySelector('#node-observer').hidden = false;
      }
      renderLinks(snapshot, node);
      document.querySelector('#node-details').hidden = false;
    })
    .catch(() => { message.textContent = messages.unavailable; });
})();
