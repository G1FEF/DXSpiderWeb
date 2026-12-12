'use strict';

function renderNetworkMap(snapshot) {
  const links = new Map();
  const select = document.querySelector('#network-map-node');
  const diagram = document.querySelector('#network-map');
  const empty = document.querySelector('#network-map-empty');
  const focus = diagram.querySelector('.network-map-focus bdi');
  const peers = diagram.querySelector('.network-map-peers');
  const canvas = diagram.querySelector('canvas');
  const context = canvas.getContext('2d');
  const order = new Intl.Collator(document.documentElement.lang, {numeric: true});

  for (const observer of snapshot.observers) {
    links.set(observer.callsign, new Set());
  }
  for (const node of snapshot.nodes) {
    for (const {observer} of node.links ?? []) {
      if (observer === node.callsign) continue;
      if (!links.has(observer)) links.set(observer, new Set());
      if (!links.has(node.callsign)) links.set(node.callsign, new Set());
      links.get(observer).add(node.callsign);
      links.get(node.callsign).add(observer);
    }
  }

  for (const callsign of [...links.keys()].sort(order.compare)) {
    select.add(new Option(callsign, callsign));
  }
  select.disabled = links.size === 0;
  select.value = snapshot.observers.find(observer => links.get(observer.callsign).size)?.callsign
    ?? select.value;

  function drawLinks() {
    if (!context || diagram.hidden) return;
    const bounds = diagram.getBoundingClientRect();
    if (!bounds.width || !bounds.height) return;
    const scale = Math.min(window.devicePixelRatio || 1, 2);
    canvas.width = Math.ceil(bounds.width * scale);
    canvas.height = Math.ceil(bounds.height * scale);
    context.scale(scale, scale);
    context.strokeStyle = getComputedStyle(diagram).getPropertyValue('--network-map-link').trim();
    context.lineWidth = 1.5;
    context.lineJoin = 'round';

    const root = focus.parentElement.getBoundingClientRect();
    const rootX = root.left - bounds.left + root.width / 2;
    const rootY = root.bottom - bounds.top;
    const railX = getComputedStyle(diagram).direction === 'rtl' ? bounds.width - 13 : 13;
    const points = [...peers.querySelectorAll('button')].map(button => {
      const rect = button.getBoundingClientRect();
      return {x: rect.left - bounds.left + rect.width / 2, y: rect.top - bounds.top};
    });
    if (!points.length) return;
    context.beginPath();
    context.moveTo(rootX, rootY);
    context.lineTo(rootX, rootY + 10);
    context.lineTo(railX, rootY + 10);
    context.lineTo(railX, Math.max(...points.map(point => point.y)) - 8);
    for (const {x, y} of points) {
      context.moveTo(railX, y - 8);
      context.lineTo(x, y - 8);
      context.lineTo(x, y);
    }
    context.stroke();
  }

  function showNode() {
    const connected = [...(links.get(select.value) ?? [])].sort(order.compare);
    focus.textContent = select.value;
    peers.replaceChildren();
    for (const callsign of connected) {
      const item = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      button.dir = 'ltr';
      button.textContent = callsign;
      button.addEventListener('click', () => {
        select.value = callsign;
        select.focus();
        showNode();
      });
      item.append(button);
      peers.append(item);
    }
    diagram.hidden = connected.length === 0;
    empty.hidden = connected.length > 0;
    drawLinks();
  }

  select.addEventListener('change', showNode);
  new ResizeObserver(drawLinks).observe(diagram);
  showNode();
}
