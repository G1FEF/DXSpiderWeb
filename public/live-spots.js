'use strict';

const spotStatus = document.querySelector('#spots-status');
const spotTable = document.querySelector('#spots-table');
const spotRows = document.querySelector('#spot-rows');
const spotLimit = document.querySelector('#spot-limit');
const spotLabels = [...spotTable.querySelectorAll('th[scope="col"]')].slice(1);
const spotMessages = JSON.parse(document.querySelector('#spots-text').textContent);
const spotLocale = document.documentElement.lang;
const spotFrequency = new Intl.NumberFormat(spotLocale, {
  useGrouping: false, minimumFractionDigits: 1, maximumFractionDigits: 5,
});
const spotTime = new Intl.DateTimeFormat(spotLocale, {
  timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short',
});

let spotSnapshot = null;

function renderSpots() {
  if (spotSnapshot === null) return;
  const rows = document.createDocumentFragment();
  const now = Date.now();
  for (const spot of spotSnapshot.spots.slice(0, Number(spotLimit.value))) {
    const row = document.createElement('tr');
    row.setAttribute('role', 'row');
    const age = Math.max(0, now - (spot.received_at ?? spot.spotted_at) * 1000);
    if (age < 60_000) {
      row.classList.add('recent-spot');
      row.style.setProperty('--spot-fade-delay', `${-age}ms`);
    }
    const dx = document.createElement('th');
    dx.scope = 'row';
    dx.setAttribute('role', 'rowheader');
    const callsign = document.createElement('bdi');
    callsign.dir = 'ltr';
    callsign.textContent = spot.dx;
    dx.append(callsign);
    row.append(dx);

    const date = new Date(spot.spotted_at * 1000);
    const time = document.createElement('time');
    time.dateTime = date.toISOString();
    time.textContent = spotTime.format(date);
    const spotter = document.createElement('bdi');
    spotter.dir = 'ltr';
    spotter.textContent = spot.spotter;
    const comment = document.createElement('bdi');
    comment.textContent = spot.comment || '—';
    const values = [spotFrequency.format(spot.frequency_khz), time, spotter, comment];
    for (const [index, value] of values.entries()) {
      const cell = row.insertCell();
      cell.setAttribute('role', 'cell');
      const label = document.createElement('span');
      label.className = 'activity-cell-label';
      label.setAttribute('aria-hidden', 'true');
      label.textContent = spotLabels[index].textContent;
      cell.append(label, value);
    }
    rows.append(row);
  }
  spotRows.replaceChildren(rows);
  spotTable.hidden = spotSnapshot.spots.length === 0;
}

function showSpotStatus(stale) {
  if (spotSnapshot === null) {
    spotStatus.textContent = spotMessages.spots_unavailable;
    return;
  }
  const title = typeof spotSnapshot.title === 'string' ? spotSnapshot.title.trim() : '';
  // Isolate the source label so the title stays to the left of the callsign on RTL pages.
  const source = title ? `\u2066\u2068${title}\u2069 · ${spotSnapshot.node}\u2069` : spotSnapshot.node;
  const latest = spotMessages.spots_from.replace(/\{(node|date)\}/g, (_, key) =>
    key === 'node' ? source : spotTime.format(new Date(spotSnapshot.captured_at * 1000)));
  const status = [
    latest,
    stale ? spotMessages.spots_stale : '',
    spotSnapshot.spots.length === 0 ? spotMessages.spots_empty : '',
  ].filter(Boolean).join(' ');
  if (spotStatus.textContent !== status) spotStatus.textContent = status;
}

spotLimit.addEventListener('change', renderSpots);
const spotStream = new EventSource('live-spots-stream.php');
let rotatingStream = false;
spotStream.addEventListener('snapshot', event => {
  let snapshot;
  try {
    snapshot = JSON.parse(event.data);
  } catch {
    showSpotStatus(true);
    return;
  }
  if (snapshot.captured_at === null) {
    showSpotStatus(true);
    return;
  }
  spotSnapshot = snapshot;
  renderSpots();
  showSpotStatus(snapshot.stale);
});
spotStream.addEventListener('unavailable', () => showSpotStatus(true));
spotStream.addEventListener('reconnect', () => { rotatingStream = true; });
spotStream.addEventListener('error', () => {
  if (!rotatingStream) showSpotStatus(true);
  rotatingStream = false;
});
