'use strict';

const statusNote = document.querySelector('#snapshot-status');
const nodesTable = document.querySelector('#node-rows');
const search = document.querySelector('#node-search');
const filter = document.querySelector('#node-status');
const more = document.querySelector('#show-more');
const prettyTime = new Intl.DateTimeFormat('en-GB', {
  timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short',
});
const statusLabels = {
  visible: 'Visible',
  missing_route: 'Missing route',
  not_seen: 'Not seen',
  endpoint_unreachable: 'Endpoint unreachable',
};

let nodes = [];
let limit = 50;

function time(timestamp) {
  return timestamp == null ? '—' : prettyTime.format(new Date(timestamp * 1000));
}

function renderRows() {
  const needle = search.value.trim().toUpperCase();
  const matches = nodes.filter(node => node.callsign.includes(needle)
    && (!filter.value || node.status === filter.value));
  nodesTable.replaceChildren();
  for (const node of matches.slice(0, limit)) {
    const row = document.createElement('tr');
    const heading = document.createElement('th');
    heading.scope = 'row';
    heading.textContent = node.callsign;
    row.append(heading);
    const direct = [];
    if (node.version) direct.push(node.version);
    if (node.direct_check) direct.push(`Endpoint: ${node.direct_check}`);
    for (const link of node.links) {
      const uptime = link.uptime ? `, link up ${link.uptime}` : '';
      const rtt = link.rtt_seconds == null ? '' : `, RTT ${link.rtt_seconds} s`;
      direct.push(`${link.observer}: ${link.software}${uptime}${rtt}`);
    }
    for (const value of [
      statusLabels[node.status] ?? 'Unknown', node.seen_by.join(', ') || '—',
      node.missing_from.join(', ') || '—', node.users ?? '—',
      time(node.first_seen), time(node.last_seen), direct.join(' · ') || '—',
    ]) {
      const cell = document.createElement('td');
      cell.textContent = value;
      row.append(cell);
    }
    nodesTable.append(row);
  }
  document.querySelector('#results-count').textContent =
    `Showing ${Math.min(limit, matches.length)} of ${matches.length} nodes.`;
  more.hidden = matches.length <= limit;
}

function renderSnapshot(snapshot) {
  const responding = snapshot.observers.filter(observer => observer.responding).length;
  const stale = Date.now() / 1000 - snapshot.generated_at > snapshot.stale_after_seconds;
  statusNote.textContent = `${stale ? 'Stale snapshot. ' : ''}Last successful capture: ${time(snapshot.generated_at)} UTC.`;
  if (responding < snapshot.observers.length) {
    statusNote.textContent += ' Some observers did not respond.';
  }
  document.querySelector('#network-summary').textContent =
    `${snapshot.visible_nodes} distinct nodes seen in routing tables by ${responding} of ${snapshot.observers.length} configured observers.`;

  const observers = document.querySelector('#observer-list');
  for (const observer of snapshot.observers) {
    const item = document.createElement('li');
    const label = document.createElement('strong');
    label.textContent = observer.callsign;
    const description = observer.responding
      ? `${observer.visible_nodes} visible nodes${observer.version ? ` · ${observer.version}` : ''}`
      : `Unavailable · last successful poll: ${observer.last_success ? `${time(observer.last_success)} UTC` : 'none yet'}`;
    item.append(label, document.createTextNode(` — ${description}`));
    observers.append(item);
  }

  const history = document.querySelector('#network-history');
  const peak = Math.max(1, ...snapshot.history.map(sample => sample.visible_nodes));
  for (const sample of snapshot.history) {
    const item = document.createElement('li');
    const label = `${time(sample.observed_at)} UTC · ${sample.visible_nodes} nodes · ${sample.responding_observers}/${sample.configured_observers} observers`;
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

for (const field of [search, filter]) {
  field.addEventListener('input', () => {
    limit = 50;
    renderRows();
  });
}
more.addEventListener('click', () => {
  limit += 50;
  renderRows();
});

fetch('network-activity.json', {cache: 'no-store'})
  .then(response => {
    if (!response.ok) throw new Error('Snapshot unavailable');
    return response.json();
  })
  .then(renderSnapshot)
  .catch(() => {
    statusNote.textContent = 'Network observations are temporarily unavailable.';
  });
