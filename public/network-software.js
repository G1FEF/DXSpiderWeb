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

function softwareName(node) {
  return typeof node.software === 'string' ? node.software.trim() : '';
}

function buildName(node) {
  const match = typeof node.version === 'string'
    ? /^(?:v?(\d+(?:\.\d+)+)\s+)?build\s+(\d+)$/i.exec(node.version.trim()) : null;
  if (!match) return null;
  return match[1] ? `v${match[1]} · ${match[2]}` : match[2];
}

function countGroups(nodes, labelFor, unknownLabel) {
  const counts = new Map();
  let unknown = 0;
  for (const node of nodes) {
    const label = labelFor(node);
    if (label == null) {
      unknown++;
    } else {
      counts.set(label, (counts.get(label) ?? 0) + 1);
    }
  }

  const groups = [...counts].sort(([left, leftCount], [right, rightCount]) =>
    rightCount - leftCount || left.localeCompare(right, softwareLocale, {numeric: true})
  ).map(([name, count], swatch) => ({name, count, swatch}));
  if (unknown > 0) groups.push({name: unknownLabel, count: unknown, swatch: 'other'});
  return groups;
}

function drawSoftwarePie(canvas, groups, swatches, total) {
  const context = canvas.getContext('2d');
  if (!context) return;
  const centerX = canvas.width / 2;
  const centerY = canvas.height / 2;
  const radius = centerX - 130;
  const start = -Math.PI / 2;
  const labels = [];
  let counted = 0;
  for (const [index, {count}] of groups.entries()) {
    const from = start + 2 * Math.PI * counted / total;
    counted += count;
    const to = start + 2 * Math.PI * counted / total;
    context.beginPath();
    context.moveTo(centerX, centerY);
    context.arc(centerX, centerY, radius, from, to);
    context.closePath();
    context.fillStyle = getComputedStyle(swatches[index]).backgroundColor;
    context.fill();
    labels.push({share: count / total, angle: (from + to) / 2});
  }
  drawSoftwareLabels(context, centerX, centerY, radius, labels);
  canvas.hidden = false;
}

function drawSoftwareLabels(context, centerX, centerY, radius, labels) {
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
      context.fillText(text, centerX + distance * x, centerY + distance * y);
    } else {
      outside[x < 0 ? 0 : 1].push({x, y, text, share});
    }
  }

  // Narrow slices use leader lines, with labels spaced vertically on each side.
  for (const [index, side] of outside.entries()) {
    const direction = index === 0 ? -1 : 1;
    const elbow = centerX + direction * (radius + 15);
    const edge = elbow + direction * 12;
    let previous = 0;
    context.fillStyle = '#24362d';
    context.strokeStyle = '#4d6156';
    context.lineWidth = 2;
    context.textAlign = direction < 0 ? 'right' : 'left';
    // Keep the larger labels when there are more builds than the canvas can label legibly.
    // The table lists the percentage for every build.
    const capacity = Math.floor((centerY * 2 - 60) / 36) + 1;
    const visible = side.sort((a, b) => b.share - a.share).slice(0, capacity).sort((a, b) => a.y - b.y);
    for (const [position, {x, y, text}] of visible.entries()) {
      const bottom = centerY * 2 - 30 - (visible.length - position - 1) * 36;
      const height = Math.min(bottom, Math.max(previous + 36, centerY + (radius + 24) * y));
      context.beginPath();
      context.moveTo(centerX + radius * x, centerY + radius * y);
      context.lineTo(elbow, height);
      context.lineTo(edge, height);
      context.stroke();
      context.fillText(text, edge + direction * 7, height, 90);
      previous = height;
    }
  }
}

function renderBreakdown(prefix, groups, total) {
  const section = document.querySelector(`#${prefix}-breakdown`);
  const table = document.querySelector(`#${prefix}-rows`);
  section.querySelector('table').hidden = false;
  const swatches = [];
  for (const {name, count, swatch: colorIndex} of groups) {
    const row = table.insertRow();
    const label = document.createElement('th');
    label.scope = 'row';
    const swatch = document.createElement('span');
    swatch.className = 'software-swatch';
    swatch.setAttribute('aria-hidden', 'true');
    swatch.dataset.color = colorIndex;
    if (colorIndex >= 8) {
      swatch.style.backgroundColor = `hsl(${(colorIndex * 137.508) % 360} 52% ${colorIndex % 2 ? 42 : 33}%)`;
    }
    swatches.push(swatch);
    const type = document.createElement('bdi');
    type.textContent = name;
    label.append(swatch, type);
    row.append(label);
    row.insertCell().textContent = softwareNumber.format(count);
    row.insertCell().textContent = softwareShare.format(count / total);
  }
  document.querySelector(`#${prefix}-total`).textContent = softwareNumber.format(total);
  document.querySelector(`#${prefix}-total-share`).textContent = softwareShare.format(1);
  section.hidden = false;
  drawSoftwarePie(document.querySelector(`#${prefix}-chart`), groups, swatches, total);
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

  const types = countGroups(snapshot.nodes, node => {
    const name = softwareName(node);
    return name && name.toLowerCase() !== 'unknown' ? name : null;
  }, softwareMessages.software_other);
  renderBreakdown('software', types, total);

  const spiderNodes = snapshot.nodes.filter(node => softwareName(node).toLowerCase() === 'dxspider');
  if (spiderNodes.length > 0) {
    const builds = countGroups(spiderNodes, buildName, softwareMessages.build_unknown);
    renderBreakdown('build', builds, spiderNodes.length);
  } else {
    const empty = document.querySelector('#build-empty');
    empty.textContent = softwareMessages.builds_empty;
    empty.hidden = false;
    document.querySelector('#build-breakdown').hidden = false;
  }
}

fetch('network-activity.json', {cache: 'no-store'})
  .then(response => {
    if (!response.ok) throw new Error('Snapshot unavailable');
    return response.json();
  })
  .then(renderSoftware)
  .catch(() => { softwareStatus.textContent = softwareMessages.unavailable; });
