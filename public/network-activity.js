'use strict';

const statusNote = document.querySelector('#snapshot-status');
const nodesTable = document.querySelector('#node-rows');
const headings = [...document.querySelectorAll('.activity-table th[scope="col"]')];
const columnLabels = headings.map(heading => heading.textContent);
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
const collator = new Intl.Collator(locale, {numeric: true});
const linkSoftware = {
  DXSP: 'DXSpider', CLX: 'CLX', DXNT: 'DXNet', 'AR-C': 'AR-Cluster', AK1A: 'AK1A', CCCL: 'CC Cluster',
};
const sortValues = [
  node => node.callsign, statusLabel, softwareLabel,
  node => node.seen_by.length,
  node => node.missing_from.length,
  node => node.users, node => node.first_seen, node => node.last_seen,
];

let nodes = [];
let page = 1;
let sortColumn = 0;
let sortDirection = 'ascending';

function translate(key, values = {}) {
  return messages[key].replace(/\{(\w+)\}/g, (_, name) => {
    const value = values[name];
    return typeof value === 'number' ? prettyNumber.format(value) : value;
  });
}

function time(timestamp) {
  return timestamp == null ? '—' : prettyTime.format(new Date(timestamp * 1000));
}

function statusLabel(node) {
  return messages[node.status] ?? messages.unknown;
}

function softwareLabel(node) {
  const software = node.software
    ?? (node.version ? 'DXSpider' : linkSoftware[node.links[0]?.software]);
  return [software, node.version].filter(Boolean).join(' ') || null;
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

function compareNodes(a, b) {
  const value = sortValues[sortColumn];
  const first = value(a);
  const second = value(b);
  const callsigns = collator.compare(a.callsign, b.callsign);
  if (first == null) return second == null ? callsigns : 1;
  if (second == null) return -1;
  const order = typeof first === 'number' ? first - second : collator.compare(first, second);
  return (sortDirection === 'ascending' ? order : -order) || callsigns;
}

function renderRows() {
  const needle = search.value.trim().toUpperCase();
  const matches = nodes.filter(node => node.callsign.includes(needle)
    && (!filter.value || node.status === filter.value));
  matches.sort(compareNodes);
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
    const details = document.createElement('a');
    details.href = `${nodesTable.dataset.nodeDetails}?call=${encodeURIComponent(node.callsign)}`;
    details.textContent = node.callsign;
    heading.append(details);
    row.append(heading);

    const values = [
      statusLabel(node),
      softwareLabel(node) ?? messages.unknown,
      prettyNumber.format(node.seen_by.length),
      prettyNumber.format(node.missing_from.length), reportedUsers(node),
      time(node.first_seen), time(node.last_seen),
    ];
    for (const [index, value] of values.entries()) {
      const cell = document.createElement('td');
      cell.setAttribute('role', 'cell');
      const label = document.createElement('span');
      label.className = 'activity-cell-label';
      label.setAttribute('aria-hidden', 'true');
      label.append(spaceWrappedText(columnLabels[index + 1]));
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
  const newestFirst = [...snapshot.history].sort((a, b) => b.observed_at - a.observed_at);
  for (const sample of newestFirst) {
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
  renderNetworkMap(snapshot);
  document.querySelector('#network-data').hidden = false;
}

const sortHeader = headings[0].closest('thead');
sortHeader.classList.add('activity-sort-header');
sortHeader.setAttribute('role', 'rowgroup');
headings[0].parentElement.setAttribute('role', 'row');
headings[0].setAttribute('aria-sort', sortDirection);
for (const [index, heading] of headings.entries()) {
  heading.setAttribute('role', 'columnheader');
  const button = document.createElement('button');
  button.type = 'button';
  const label = document.createElement('span');
  label.append(spaceWrappedText(columnLabels[index]));
  const arrow = document.createElement('span');
  arrow.className = 'activity-sort-arrow';
  arrow.setAttribute('aria-hidden', 'true');
  button.append(label, arrow);
  button.addEventListener('click', () => {
    headings[sortColumn].removeAttribute('aria-sort');
    sortDirection = sortColumn === index && sortDirection === 'ascending' ? 'descending' : 'ascending';
    sortColumn = index;
    heading.setAttribute('aria-sort', sortDirection);
    page = 1;
    renderRows();
  });
  heading.replaceChildren(button);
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
