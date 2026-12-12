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
  ).map(([name, count], index) => ({name, count, swatch: index % 8}));
  if (other > 0) groups.push({name: softwareMessages.software_other, count: other, swatch: 'other'});
  return groups;
}

function drawSoftwarePie(canvas, groups, swatches, total) {
  const context = canvas.getContext('2d');
  if (!context) return;
  const center = canvas.width / 2;
  const radius = center - 130;
  const start = -Math.PI / 2;
  const labels = [];
  let counted = 0;
  for (const [index, {count}] of groups.entries()) {
    const from = start + 2 * Math.PI * counted / total;
    counted += count;
    const to = start + 2 * Math.PI * counted / total;
    context.beginPath();
    context.moveTo(center, center);
    context.arc(center, center, radius, from, to);
    context.closePath();
    context.fillStyle = getComputedStyle(swatches[index]).backgroundColor;
    context.fill();
    labels.push({share: count / total, angle: (from + to) / 2});
  }
  drawSoftwareLabels(context, center, radius, labels);
  canvas.hidden = false;
}

function drawSoftwareLabels(context, center, radius, labels) {
  const outside = [[], []];
  context.font = '600 30px system-ui, sans-serif';
  context.textBaseline = 'middle';
  for (const {share, angle} of labels) {
    const x = Math.cos(angle);
    const y = Math.sin(angle);
    const text = softwareShare.format(share);
    if (share >= .12) {
      const distance = share === 1 ? 0 : radius * .64;
      context.fillStyle = '#fff';
      context.textAlign = 'center';
      context.fillText(text, center + distance * x, center + distance * y);
    } else {
      outside[x < 0 ? 0 : 1].push({x, y, text});
    }
  }

  // Narrow slices use leader lines, with labels spaced vertically on each side.
  for (const [index, side] of outside.entries()) {
    const direction = index === 0 ? -1 : 1;
    const elbow = center + direction * (radius + 15);
    const edge = elbow + direction * 12;
    let previous = 0;
    context.fillStyle = '#24362d';
    context.strokeStyle = '#4d6156';
    context.lineWidth = 2;
    context.textAlign = direction < 0 ? 'right' : 'left';
    side.sort((a, b) => a.y - b.y);
    for (const [position, {x, y, text}] of side.entries()) {
      const bottom = center * 2 - 30 - (side.length - position - 1) * 36;
      const height = Math.min(bottom, Math.max(previous + 36, center + (radius + 24) * y));
      context.beginPath();
      context.moveTo(center + radius * x, center + radius * y);
      context.lineTo(elbow, height);
      context.lineTo(edge, height);
      context.stroke();
      context.fillText(text, edge + direction * 7, height, 90);
      previous = height;
    }
  }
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
