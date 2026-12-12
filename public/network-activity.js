'use strict';

const statusNote = document.querySelector('#snapshot-status');
const nodesTable = document.querySelector('#node-rows');
const columnLabels = Array.from(document.querySelectorAll('.activity-table th[scope="col"]'), cell => {
  const label = cell.textContent;
  cell.replaceChildren(spaceWrappedText(label));
  return label;
}).slice(1);
const search = document.querySelector('#node-search');
const filter = document.querySelector('#node-status');
const pageSize = document.querySelector('#page-size');
const previous = document.querySelector('#previous-page');
const next = document.querySelector('#next-page');
const messages = JSON.parse(document.querySelector('#activity-text').textContent);
const locale = document.documentElement.lang;
const prettyTime = new Intl.DateTimeFormat(locale, {
  timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short',
});
const prettyNumber = new Intl.NumberFormat(locale);
const linkSoftware = {
  DXSP: 'DXSpider', CLX: 'CLX', DXNT: 'DXNet', 'AR-C': 'AR-Cluster', AK1A: 'AK1A', CCCL: 'CC Cluster',
};

let nodes = [];
let page = 1;

function translate(key, values = {}) {
  return messages[key].replace(/\{(\w+)\}/g, (_, name) => {
    const value = values[name];
    return typeof value === 'number' ? prettyNumber.format(value) : value;
  });
}

function time(timestamp) {
  return timestamp == null ? '—' : prettyTime.format(new Date(timestamp * 1000));
}

function spaceWrappedText(text) {
  const value = document.createDocumentFragment();
  for (const [index, word] of text.split(' ').entries()) {
    if (index > 0) value.append(' ');
    const token = document.createElement('span');
    token.className = 'activity-word';
    token.textContent = word;
    value.append(token);
  }
  return value;
}

function reportedUsers(node) {
  if (node.users == null) return '—';
  const count = prettyNumber.format(node.users);
  if (node.users_observed_at == null) return count;

  const timestamp = document.createElement('time');
  timestamp.className = 'activity-count-time';
  timestamp.dateTime = new Date(node.users_observed_at * 1000).toISOString();
  timestamp.append(spaceWrappedText(`${time(node.users_observed_at)} UTC`));
  const value = document.createDocumentFragment();
  value.append(count, timestamp);
  return value;
}

function renderRows() {
  const needle = search.value.trim().toUpperCase();
  const matches = nodes.filter(node => node.callsign.includes(needle)
    && (!filter.value || node.status === filter.value));
  const size = Number(pageSize.value);
  const pages = Math.max(1, Math.ceil(matches.length / size));
  page = Math.min(page, pages);
  const offset = (page - 1) * size;
  const end = Math.min(offset + size, matches.length);

  nodesTable.replaceChildren();
  for (const node of matches.slice(offset, end)) {
    const row = document.createElement('tr');
    row.setAttribute('role', 'row');
    const heading = document.createElement('th');
    heading.scope = 'row';
    heading.setAttribute('role', 'rowheader');
    heading.textContent = node.callsign;
    row.append(heading);

    const software = node.software
      ?? (node.version ? 'DXSpider' : linkSoftware[node.links[0]?.software]);
    const values = [
      messages[node.status] ?? messages.unknown,
      [software, node.version].filter(Boolean).join(' ') || messages.unknown,
      node.seen_by.join(', ') || '—',
      node.missing_from.join(', ') || '—', reportedUsers(node),
      time(node.first_seen), time(node.last_seen),
    ];
    for (const [index, value] of values.entries()) {
      const cell = document.createElement('td');
      cell.setAttribute('role', 'cell');
      const label = document.createElement('span');
      label.className = 'activity-cell-label';
      label.setAttribute('aria-hidden', 'true');
      label.append(spaceWrappedText(columnLabels[index]));
      cell.append(label, typeof value === 'string' ? spaceWrappedText(value) : value);
      row.append(cell);
    }
    nodesTable.append(row);
  }
  document.querySelector('#results-count').textContent = matches.length
    ? translate('results', {start: offset + 1, end, total: matches.length}) : messages.no_results;
  document.querySelector('#current-page').textContent = translate('page', {page, total: pages});
  previous.disabled = page === 1;
  next.disabled = page === pages;
}

function renderSnapshot(snapshot) {
  const responding = snapshot.observers.filter(observer => observer.responding).length;
  const stale = Date.now() / 1000 - snapshot.generated_at > snapshot.stale_after_seconds;
  statusNote.textContent = [
    stale ? messages.stale : '',
    translate('captured', {date: time(snapshot.generated_at)}),
    responding < snapshot.observers.length ? messages.partial : '',
  ].filter(Boolean).join(' ');
  document.querySelector('#network-summary').textContent = translate('overview', {
    nodes: snapshot.visible_nodes, responding, total: snapshot.observers.length,
  });

  const observers = document.querySelector('#observer-list');
  for (const observer of snapshot.observers) {
    const item = document.createElement('li');
    const label = document.createElement('strong');
    label.textContent = observer.callsign;
    const description = observer.responding
      ? [translate('observer_count', {nodes: observer.visible_nodes}), observer.version].filter(Boolean).join(' · ')
      : translate('observer_down', {date: observer.last_success ? `${time(observer.last_success)} UTC` : messages.never});
    item.append(label, document.createTextNode(` — ${description}`));
    observers.append(item);
  }

  const history = document.querySelector('#network-history');
  const peak = Math.max(1, ...snapshot.history.map(sample => sample.visible_nodes));
  for (const sample of snapshot.history) {
    const item = document.createElement('li');
    const label = translate('history_sample', {
      date: time(sample.observed_at), nodes: sample.visible_nodes,
      responding: sample.responding_observers, total: sample.configured_observers,
    });
    const meter = document.createElement('meter');
    meter.max = peak;
    meter.value = sample.visible_nodes;
    meter.setAttribute('aria-label', label);
    item.append(document.createTextNode(label), meter);
    history.append(item);
  }

  nodes = snapshot.nodes;
  renderRows();
  document.querySelector('#network-data').hidden = false;
}

search.addEventListener('input', () => { page = 1; renderRows(); });
for (const select of [filter, pageSize]) {
  select.addEventListener('change', () => { page = 1; renderRows(); });
}
previous.addEventListener('click', () => { page = Math.max(1, page - 1); renderRows(); });
next.addEventListener('click', () => { page += 1; renderRows(); });

fetch('network-activity.json', {cache: 'no-store'})
  .then(response => {
    if (!response.ok) throw new Error('Snapshot unavailable');
    return response.json();
  })
  .then(renderSnapshot)
  .catch(() => { statusNote.textContent = messages.unavailable; });
