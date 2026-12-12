'use strict';

const softwareMessages = JSON.parse(document.querySelector('#software-text').textContent);
const softwareLocale = document.documentElement.lang;
const softwareNumber = new Intl.NumberFormat(softwareLocale);
const softwareShare = new Intl.NumberFormat(softwareLocale, {
  style: 'percent', maximumFractionDigits: 2,
});
const softwareTime = new Intl.DateTimeFormat(softwareLocale, {
  timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short',
});
const softwareStatus = document.querySelector('#snapshot-status');

function countSoftware(nodes) {
  const counts = new Map();
  let other = 0;
  for (const node of nodes) {
    const name = typeof node.software === 'string' ? node.software.trim() : '';
    if (!name || name.toLowerCase() === 'unknown') {
      other++;
    } else {
      counts.set(name, (counts.get(name) ?? 0) + 1);
    }
  }

  const groups = [...counts].sort(([left, leftCount], [right, rightCount]) =>
    rightCount - leftCount || left.localeCompare(right, softwareLocale)
  ).map(([name, count], index) => ({name, count, swatch: index % 6}));
  if (other > 0) groups.push({name: softwareMessages.software_other, count: other, swatch: 'other'});
  return groups;
}

function drawSoftwarePie(canvas, groups, swatches, total) {
  const context = canvas.getContext('2d');
  if (!context) return;
  const center = canvas.width / 2;
  const start = -Math.PI / 2;
  let counted = 0;
  for (const [index, {count}] of groups.entries()) {
    const from = start + 2 * Math.PI * counted / total;
    counted += count;
    const to = start + 2 * Math.PI * counted / total;
    context.beginPath();
    context.moveTo(center, center);
    context.arc(center, center, center - 2, from, to);
    context.closePath();
    context.fillStyle = getComputedStyle(swatches[index]).backgroundColor;
    context.fill();
  }
  canvas.hidden = false;
}

function renderSoftware(snapshot) {
  const date = softwareTime.format(new Date(snapshot.generated_at * 1000));
  const stale = Date.now() / 1000 - snapshot.generated_at > snapshot.stale_after_seconds;
  const total = snapshot.nodes.length;
  softwareStatus.textContent = [
    stale ? softwareMessages.stale : '',
    softwareMessages.captured.replace('{date}', date),
    snapshot.observers.some(observer => !observer.responding) ? softwareMessages.partial : '',
    total === 0 ? softwareMessages.software_empty : '',
  ].filter(Boolean).join(' ');
  if (total === 0) return;

  const groups = countSoftware(snapshot.nodes);
  const table = document.querySelector('#software-rows');
  const swatches = [];
  for (const {name, count, swatch: colorIndex} of groups) {
    const row = table.insertRow();
    const label = document.createElement('th');
    label.scope = 'row';
    const swatch = document.createElement('span');
    swatch.className = 'software-swatch';
    swatch.setAttribute('aria-hidden', 'true');
    swatch.dataset.color = colorIndex;
    swatches.push(swatch);
    const type = document.createElement('bdi');
    type.textContent = name;
    label.append(swatch, type);
    row.append(label);
    row.insertCell().textContent = softwareNumber.format(count);
    row.insertCell().textContent = softwareShare.format(count / total);
  }
  document.querySelector('#software-total').textContent = softwareNumber.format(total);
  document.querySelector('#software-total-share').textContent = softwareShare.format(1);
  document.querySelector('#software-breakdown').hidden = false;
  drawSoftwarePie(document.querySelector('#software-chart'), groups, swatches, total);
}

fetch('network-activity.json', {cache: 'no-store'})
  .then(response => {
    if (!response.ok) throw new Error('Snapshot unavailable');
    return response.json();
  })
  .then(renderSoftware)
  .catch(() => { softwareStatus.textContent = softwareMessages.unavailable; });
