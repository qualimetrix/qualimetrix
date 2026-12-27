/**
 * Qualimetrix HTML Report — Main Entry Point
 *
 * Reads embedded JSON data and renders the interactive report.
 * Supports two views: Treemap and Martin Diagram (Instability/Abstractness scatter).
 */

import { hierarchy, treemap, treemapSquarify } from 'd3-hierarchy';

import { buildTreeData, findNode, getLoc, aggregateSmallNodes } from './tree.js';
import { createColorScale, getHealthColor } from './color.js';
import { parseHash, generateHash, initHashNavigation } from './hash.js';
import { createSearchHandler } from './search.js';
import { renderDetail, setNavigateTo } from './detail.js';
import { initHints } from './hints.js';
import { renderMartinDiagram, cleanupTooltip as cleanupMartinTooltip } from './martin-diagram.js';

/** @type {import('./types').ReportData} */
let DATA;

/** @type {string} */
let currentMetric = 'health.overall';

/** @type {import('./types').TreeNode|null} */
let currentNode = null;

/** @type {import('./types').TreeNode|null} The node whose children populate the treemap */
let treemapNode = null;

/** @type {function} Color scale function */
let colorScale;

/** @type {HTMLElement|null} Tooltip element */
let tooltip = null;

/** @type {string} Current view: 'treemap' or 'martin' */
let currentView = 'treemap';

/** Debounce timer for resize */
let resizeTimer = null;

/**
 * Initialize the report application.
 */
export function init() {
  const el = document.getElementById('report-data');
  if (!el || !el.textContent) {
    console.error('No report data found');
    return;
  }

  DATA = JSON.parse(el.textContent);

  // Initialize hint data from embedded JSON (PHP is the single source of truth)
  if (DATA.hints) {
    initHints(DATA.hints);
  }

  // Detect neutral color from CSS variable (adapts to dark/light mode)
  const neutralColor = getComputedStyle(document.documentElement)
    .getPropertyValue('--color-neutral').trim() || '#ffffff';
  colorScale = createColorScale(neutralColor);

  // Show scoped reporting notice if needed
  if (DATA.project.scopedReporting) {
    const warning = document.getElementById('partial-warning');
    if (warning) {
      const fileCount = DATA.summary.totalFiles;
      warning.textContent = `Scoped analysis: ${fileCount} files analyzed. Violations filtered to changed files only.`;
      warning.style.display = 'block';
    }
  }

  const baseline = document.getElementById('baseline-summary');
  if (baseline && DATA.baseline) {
    const { withinAccepted, worsened, stale, unmeasured, outsideCoverage, notCompared, inert, reasons } = DATA.baseline;
    const details = Object.entries(reasons).map(([reason, count]) => `${reason}: ${count}`);
    baseline.textContent = `Baseline entries: ${withinAccepted} within accepted levels, ${worsened} worsened, ${stale} stale, ` +
      `${unmeasured} unmeasured, ${outsideCoverage} outside coverage, ${notCompared} not compared, ${inert} inert.` +
      (details.length ? ` Reasons: ${details.join(', ')}.` : '');
    baseline.hidden = false;
  }

  // Build tree data for D3
  const treeData = buildTreeData(DATA.tree);

  // Auto-drill into single-child namespaces to skip unhelpful single-rectangle views
  // e.g., <project> → Qualimetrix (single root ns) → show Qualimetrix's children directly
  let initialNode = treeData;
  while (initialNode.children && initialNode.children.length === 1
    && initialNode.children[0].children && initialNode.children[0].children.length > 0
    && initialNode.children[0].type === 'namespace') {
    initialNode = initialNode.children[0];
  }

  currentNode = initialNode;
  treemapNode = initialNode;

  // Create tooltip element
  createTooltip();

  // Initialize components
  initMetricSelector(DATA.computedMetricDefinitions);
  initBreadcrumb();
  initSearch();
  initViewTabs();
  initHashNavigation(treeData, navigateTo, initialNode, switchView);
  setNavigateTo(navigateTo);
  renderTreemap(currentNode);
  updateBreadcrumb(currentNode);
  renderDetail(currentNode, DATA.summary, currentMetric);
  renderFooter(DATA.project);

  // Resizable split panel
  initResizeHandle();

  // Resize handler with debounce
  window.addEventListener('resize', () => {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(() => {
      if (treemapNode) {
        renderActiveView(treemapNode);
      }
    }, 150);
  });
}

function initMetricSelector(definitions) {
  const sel = document.getElementById('metric-selector');
  if (!sel) return;

  // Always include 'health.overall' first
  const metrics = Object.keys(definitions);
  if (!metrics.includes('health.overall')) {
    metrics.unshift('health.overall');
  }

  sel.innerHTML = '';
  for (const metric of metrics) {
    const option = document.createElement('option');
    option.value = metric;
    option.textContent = definitions[metric]?.description || metric;
    sel.appendChild(option);
  }

  sel.addEventListener('change', (e) => {
    const previousMetric = currentMetric;
    currentMetric = e.target.value;

    if (previousMetric !== currentMetric) {
      animateColorTransition();
    }

    renderDetail(currentNode, DATA.summary, currentMetric);
  });
}

function initBreadcrumb() {
  const nav = document.getElementById('breadcrumb');
  if (!nav) return;

  // Click handler delegated to nav for breadcrumb links
  nav.addEventListener('click', (e) => {
    const link = e.target.closest('a[data-id]');
    if (!link) return;

    e.preventDefault();
    const path = link.getAttribute('data-id');
    const treeData = buildTreeData(DATA.tree);
    const target = path === '' ? treeData : findNode(treeData, path);
    if (target) {
      navigateTo(target);
      const hash = generateHash(target, currentView);
      if (hash) {
        window.location.hash = hash;
      } else {
        // Clear hash for root node — assignment to '' leaves '#', so use pushState
        history.pushState(null, '', window.location.pathname + window.location.search);
      }
    }
  });
}

function initSearch() {
  const input = document.getElementById('search');
  if (!input) return;

  const handler = createSearchHandler(DATA.tree);
  input.addEventListener('input', (e) => {
    handler(e.target.value);
  });
}

// ---------------------------------------------------------------------------
// Treemap rendering
// ---------------------------------------------------------------------------

/**
 * Renders the D3 treemap for the given node.
 *
 * Shows only direct children of the current node (single-level).
 * Namespaces appear as rectangles with their aggregated LOC.
 * Click a namespace to drill down. Click a class to select it.
 *
 * @param {object} node - Tree node to render
 */
function renderTreemap(node) {
  const container = document.getElementById('treemap');
  if (!container) return;

  const width = container.clientWidth;
  const height = container.clientHeight;

  if (width <= 0 || height <= 0) return;

  // Clear existing content
  container.innerHTML = '';

  const children = node.children || [];

  // If this is a leaf node (class), show a single colored rectangle
  if (!children.length) {
    renderLeafNode(container, node, width, height);
    return;
  }

  // Prepare children with small-node aggregation
  const totalArea = width * height;
  const totalLoc = children.reduce((sum, c) => sum + getLoc(c), 0);
  const visibleChildren = aggregateSmallNodes(children, totalArea, totalLoc);

  // Build single-level hierarchy: root + direct children only (no recursion)
  const treeRoot = {
    name: node.name,
    children: visibleChildren.map(child => ({
      name: child.name,
      _loc: Math.max(getLoc(child), 1), // D3 needs > 0
      _sourceNode: child,
    })),
  };

  // Create D3 hierarchy
  const root = hierarchy(treeRoot)
    .sum(d => d._loc || 0)
    .sort((a, b) => b.value - a.value);

  // Apply treemap layout
  treemap()
    .size([width, height])
    .paddingInner(2)
    .paddingOuter(1)
    .tile(treemapSquarify)
    (root);

  // Render each direct child
  for (const child of root.children || []) {
    const d = child.data;
    const sourceNode = d._sourceNode;
    if (!sourceNode) continue;

    const nodeWidth = child.x1 - child.x0;
    const nodeHeight = child.y1 - child.y0;

    if (nodeWidth < 1 || nodeHeight < 1) continue;

    const div = document.createElement('div');
    div.className = 'node';
    div.setAttribute('data-path', sourceNode.path || '');
    div.setAttribute('data-id', sourceNode.id ?? sourceNode.path ?? '');
    div.setAttribute('data-testid', `treemap-node-${sourceNode.name}`);
    div.setAttribute('data-type', sourceNode.type || '');
    div.setAttribute('data-name', sourceNode.name || '');
    div.setAttribute('role', 'button');
    div.setAttribute('aria-label', sourceNode.name);

    // Position
    div.style.left = child.x0 + 'px';
    div.style.top = child.y0 + 'px';
    div.style.width = nodeWidth + 'px';
    div.style.height = nodeHeight + 'px';

    // Color from health score
    const bgColor = getHealthColor(sourceNode, currentMetric, colorScale);
    div.style.backgroundColor = bgColor;

    // Red border only for nodes with their own error-severity violations
    if (hasOwnErrorViolations(sourceNode)) {
      div.classList.add('has-violations');
    }

    // Label and sub-info
    if (nodeWidth > 40 && nodeHeight > 18) {
      const label = document.createElement('div');
      label.className = 'node-label';
      if (sourceNode.type === 'class' && nodeWidth > 60) {
        const badge = document.createElement('span');
        badge.className = 'type-badge';
        badge.textContent = 'C';
        label.appendChild(badge);
        label.appendChild(document.createTextNode(sourceNode.name));
      } else {
        label.textContent = sourceNode.name;
      }
      label.style.maxWidth = (nodeWidth - 8) + 'px';
      div.appendChild(label);

      // Show health score + LOC on larger rectangles
      const healthScore = sourceNode.metrics?.[currentMetric];
      const nodeLoc = getLoc(sourceNode);
      if (nodeWidth > 80 && nodeHeight > 36 && (healthScore != null || nodeLoc > 0)) {
        const sub = document.createElement('div');
        sub.className = 'node-sub';
        const parts = [];
        if (healthScore != null) parts.push(Math.round(healthScore));
        if (nodeLoc > 0) parts.push(nodeLoc.toLocaleString() + ' LOC');
        sub.textContent = parts.join(' · ');
        sub.style.maxWidth = (nodeWidth - 8) + 'px';
        div.appendChild(sub);
      }

      // Show violation count badge on nodes with violations
      if (sourceNode.violationCountTotal > 0 && nodeWidth > 50 && nodeHeight > 28) {
        const badge = document.createElement('span');
        badge.className = 'node-badge';
        badge.textContent = sourceNode.violationCountTotal;
        div.appendChild(badge);
      }
    }

    // Click handler
    div.addEventListener('click', () => {
      if (sourceNode._isOther) return;

      if (sourceNode.children && sourceNode.children.length > 0 && sourceNode.type !== 'class') {
        // Drill down into namespace
        navigateTo(sourceNode);
        window.location.hash = generateHash(sourceNode, currentView);
      } else {
        // Select class — show detail
        selectNode(sourceNode);
        window.location.hash = generateHash(sourceNode, currentView);
      }
    });

    // Tooltip handlers
    div.addEventListener('mouseenter', (e) => showTooltip(e, sourceNode));
    div.addEventListener('mousemove', (e) => moveTooltip(e));
    div.addEventListener('mouseleave', () => hideTooltip());

    container.appendChild(div);
  }
}

/**
 * Renders a single leaf node filling the entire container.
 */
function renderLeafNode(container, node, width, height) {
  const div = document.createElement('div');
  div.className = 'node';
  div.setAttribute('data-path', node.path || '');
  div.setAttribute('data-id', node.id ?? node.path ?? '');
  div.setAttribute('data-testid', `treemap-node-${node.name}`);
  div.setAttribute('data-type', node.type || '');
  div.setAttribute('data-name', node.name || '');
  div.style.left = '0px';
  div.style.top = '0px';
  div.style.width = width + 'px';
  div.style.height = height + 'px';

  const bgColor = getHealthColor(node, currentMetric, colorScale);
  div.style.backgroundColor = bgColor;

  if (hasOwnErrorViolations(node)) {
    div.classList.add('has-violations');
  }

  const label = document.createElement('div');
  label.className = 'node-label';
  label.textContent = node.name;
  label.style.fontSize = '16px';
  div.appendChild(label);

  div.addEventListener('mouseenter', (e) => showTooltip(e, node));
  div.addEventListener('mousemove', (e) => moveTooltip(e));
  div.addEventListener('mouseleave', () => hideTooltip());

  container.appendChild(div);
}

/**
 * Checks if a node has its own error-severity violations (not descendants).
 */
function hasOwnErrorViolations(node) {
  return node.violations && node.violations.some(v => v.severity === 'error');
}

/**
 * Selects a node (shows detail) without drilling down.
 */
function selectNode(node) {
  hideTooltip();
  currentNode = node;
  renderDetail(node, DATA.summary, currentMetric);
  updateBreadcrumb(node);

  // Highlight the selected node
  const container = document.getElementById('treemap');
  if (container) {
    container.querySelectorAll('.node.selected').forEach(el => el.classList.remove('selected'));
    const el = container.querySelector(`[data-id="${CSS.escape(node.id ?? node.path)}"]`);
    if (el) el.classList.add('selected');
  }
}

// ---------------------------------------------------------------------------
// Breadcrumb
// ---------------------------------------------------------------------------

function navigateTo(node) {
  hideTooltip();
  if (currentNode === node) return;
  currentNode = node;
  treemapNode = node;
  renderActiveView(node);
  renderDetail(node, DATA.summary, currentMetric);
  updateBreadcrumb(node);
}

function updateBreadcrumb(node) {
  const nav = document.getElementById('breadcrumb');
  if (!nav) return;

  // Build the path from root to current node
  const segments = buildBreadcrumbPath(node);
  nav.innerHTML = '';

  for (let i = 0; i < segments.length; i++) {
    const seg = segments[i];
    const isLast = i === segments.length - 1;

    if (i > 0) {
      const sep = document.createElement('span');
      sep.className = 'separator';
      sep.textContent = ' > ';
      nav.appendChild(sep);
    }

    if (isLast) {
      const span = document.createElement('span');
      span.className = 'current';
      if (seg.type === 'class') {
        const badge = document.createElement('span');
        badge.className = 'type-badge';
        badge.textContent = 'C';
        span.appendChild(badge);
        span.appendChild(document.createTextNode(seg.name));
      } else {
        span.textContent = seg.name;
      }
      nav.appendChild(span);
    } else {
      const link = document.createElement('a');
      link.href = '#';
      link.setAttribute('data-id', seg.id ?? seg.path);
      link.textContent = seg.name;
      nav.appendChild(link);
    }
  }
}

/**
 * Builds an array of { name, path } segments from root to node.
 */
function buildBreadcrumbPath(node) {
  const treeData = buildTreeData(DATA.tree);
  const segments = [];

  // Always start with root
  segments.push({ name: treeData.name || 'Project', path: '', id: treeData.id ?? '', type: 'project' });

  if (!node.path) return segments;

  // Split the path and find each intermediate node
  const parts = node.path.split('\\');
  let currentPath = '';

  const namespaceParts = node.type === 'class' ? parts.length - 1 : parts.length;
  for (let i = 0; i < namespaceParts; i++) {
    currentPath = i === 0 ? parts[0] : currentPath + '\\' + parts[i];
    const found = findNode(treeData, currentPath);
    if (found) {
      segments.push({ name: found.name, path: found.path, id: found.id ?? found.path, type: found.type });
    } else {
      segments.push({ name: parts[i], path: currentPath, id: currentPath, type: 'namespace' });
    }
  }

  if (node.type === 'class') {
    segments.push({ name: node.name, path: node.path, id: node.id ?? node.path, type: 'class' });
  }

  return segments;
}

// ---------------------------------------------------------------------------
// Tooltip
// ---------------------------------------------------------------------------

function createTooltip() {
  tooltip = document.createElement('div');
  tooltip.className = 'treemap-tooltip';
  tooltip.style.display = 'none';
  document.body.appendChild(tooltip);
}

function showTooltip(event, node) {
  if (!tooltip) return;

  const loc = getLoc(node);

  const typeLabel = node.type === 'class'
    ? '<span class="type-badge">C</span> '
    : '';
  let html = `<strong>${typeLabel}${escapeHtml(node.name)}</strong><br>`;
  html += `LOC: ${loc.toLocaleString()}`;

  if (node.violationCountTotal > 0) {
    html += ` | Violations: ${node.violationCountTotal}`;
  }

  // Show overall health first, then detailed breakdown
  const overall = node.metrics?.['health.overall'];
  if (overall != null) {
    const v = Math.round(overall);
    const color = v >= 70 ? '#28a745' : v >= 40 ? '#ffc107' : '#ff6b6b';
    html += `<br><span style="color:${color}">●</span> Health: <strong>${v}</strong>`;
  }

  const detailKeys = ['complexity', 'cohesion', 'coupling', 'typing', 'maintainability'];
  const detailEntries = detailKeys
    .map(k => ({ label: k, value: node.metrics?.['health.' + k] }))
    .filter(e => e.value != null);

  if (detailEntries.length > 0) {
    html += '<div style="margin-top:4px">';
    for (const e of detailEntries) {
      const v = Math.round(e.value);
      const color = v >= 70 ? '#28a745' : v >= 40 ? '#ffc107' : '#ff6b6b';
      html += `<br><span style="color:${color}">●</span> ${e.label}: ${v}`;
    }
    html += '</div>';
  }

  // Show up to 3 top issues with useful descriptions
  const violations = node.violations || [];
  const shown = violations.slice(0, 3);
  if (shown.length > 0) {
    html += '<br><span style="color:#aaa">Issues:</span>';
    for (const v of shown) {
      const label = v.code || v.rule;
      const sevColor = v.severity === 'error' ? '#ff6b6b' : '#ffc107';
      html += `<br><span style="color:${sevColor}">●</span> ${escapeHtml(label)}`;
    }
    if (violations.length > 3) {
      html += `<br><span style="color:#aaa">+${violations.length - 3} more</span>`;
    }
  }

  if (node._isOther && node.children) {
    html += `<br><span style="color:#aaa">${node.children.length} small items aggregated</span>`;
  }

  tooltip.innerHTML = html;
  tooltip.style.display = 'block';
  moveTooltip(event);
}

function moveTooltip(event) {
  if (!tooltip) return;

  const offsetX = 12;
  const offsetY = 12;

  let x = event.clientX + offsetX;
  let y = event.clientY + offsetY;

  // Keep tooltip within viewport
  const rect = tooltip.getBoundingClientRect();
  const vw = window.innerWidth;
  const vh = window.innerHeight;

  if (x + rect.width > vw) {
    x = event.clientX - rect.width - offsetX;
  }
  if (y + rect.height > vh) {
    y = event.clientY - rect.height - offsetY;
  }

  tooltip.style.left = x + 'px';
  tooltip.style.top = y + 'px';
}

function hideTooltip() {
  if (tooltip) {
    tooltip.style.display = 'none';
  }
}

function escapeHtml(str) {
  if (!str) return '';
  return str.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

// ---------------------------------------------------------------------------
// Metric selector animation
// ---------------------------------------------------------------------------

/**
 * Animates the color transition when the metric selector changes.
 * Transitions each treemap node's background-color over 300ms.
 */
function animateColorTransition() {
  const container = document.getElementById('treemap');
  if (!container) return;

  const nodes = container.querySelectorAll('.node');

  for (const nodeEl of nodes) {
    const path = nodeEl.getAttribute('data-id');
    if (path == null) continue;

    // Find the source node by path
    const treeData = buildTreeData(DATA.tree);
    const sourceNode = path === '' ? treeData : findNode(treeData, path);
    if (!sourceNode) continue;

    const newColor = getHealthColor(sourceNode, currentMetric, colorScale);

    // Use CSS transition for smooth animation
    nodeEl.style.transition = 'background-color 300ms ease';
    nodeEl.style.backgroundColor = newColor;

    // Remove transition property after animation completes
    setTimeout(() => {
      nodeEl.style.transition = 'opacity 0.2s';
    }, 310);
  }
}

// ---------------------------------------------------------------------------
// Resizable split panel
// ---------------------------------------------------------------------------

function getActiveViewEl() {
  return currentView === 'martin'
    ? document.getElementById('martin-diagram')
    : document.getElementById('treemap');
}

function initResizeHandle() {
  const handle = document.getElementById('resize-handle');
  const detailEl = document.getElementById('detail-panel');
  const layout = document.getElementById('split-layout');

  if (!handle || !detailEl || !layout) return;

  let isDragging = false;
  let startY = 0;
  let startHeight = 0;

  handle.addEventListener('mousedown', (e) => {
    const viewEl = getActiveViewEl();
    if (!viewEl) return;
    isDragging = true;
    startY = e.clientY;
    startHeight = viewEl.getBoundingClientRect().height;
    handle.classList.add('dragging');
    document.body.style.cursor = 'row-resize';
    document.body.style.userSelect = 'none';
    e.preventDefault();
  });

  document.addEventListener('mousemove', (e) => {
    if (!isDragging) return;

    const viewEl = getActiveViewEl();
    if (!viewEl) return;

    const delta = e.clientY - startY;
    const layoutHeight = layout.getBoundingClientRect().height;
    const handleHeight = handle.getBoundingClientRect().height;
    const newHeight = Math.max(100, Math.min(
      layoutHeight - handleHeight - 100,
      startHeight + delta,
    ));

    viewEl.style.flex = 'none';
    viewEl.style.height = newHeight + 'px';
    detailEl.style.flex = '1';
  });

  document.addEventListener('mouseup', () => {
    if (!isDragging) return;
    isDragging = false;
    handle.classList.remove('dragging');
    document.body.style.cursor = '';
    document.body.style.userSelect = '';

    // Re-render active view with new dimensions
    if (treemapNode) {
      renderActiveView(treemapNode);
    }
  });
}

// ---------------------------------------------------------------------------
// View switching (Treemap / Martin Diagram)
// ---------------------------------------------------------------------------

/**
 * Initializes the view tab buttons.
 */
function initViewTabs() {
  const tabs = document.getElementById('view-tabs');
  if (!tabs) return;

  tabs.addEventListener('click', (e) => {
    const btn = e.target.closest('.view-tab');
    if (!btn) return;

    const view = btn.getAttribute('data-view');
    if (view && view !== currentView) {
      switchView(view);
      // Update hash to reflect the view
      if (treemapNode) {
        const hash = generateHash(treemapNode, currentView);
        if (hash) {
          window.location.hash = hash;
        } else {
          history.pushState(null, '', window.location.pathname + window.location.search);
        }
      }
    }
  });
}

/**
 * Switches between treemap and Martin diagram views.
 *
 * @param {string} view - 'treemap' or 'martin'
 */
function switchView(view) {
  if (view === currentView) return;
  currentView = view;

  const treemapEl = document.getElementById('treemap');
  const martinEl = document.getElementById('martin-diagram');
  const metricSel = document.getElementById('metric-selector');
  const searchEl = document.getElementById('search');

  if (treemapEl) {
    treemapEl.style.display = view === 'treemap' ? '' : 'none';
    // Reset drag-resize inline styles so flex layout takes over
    if (view === 'treemap') {
      treemapEl.style.removeProperty('flex');
      treemapEl.style.removeProperty('height');
    }
  }
  if (martinEl) {
    martinEl.style.display = view === 'martin' ? '' : 'none';
    if (view === 'martin') {
      martinEl.style.removeProperty('flex');
      martinEl.style.removeProperty('height');
    }
  }

  // Clean up Martin diagram tooltip when leaving that view
  if (view !== 'martin') {
    cleanupMartinTooltip();
  }

  // Metric selector and search are only relevant for treemap
  if (metricSel) metricSel.style.display = view === 'treemap' ? '' : 'none';
  if (searchEl) searchEl.style.display = view === 'treemap' ? '' : 'none';

  // Update tab active state and ARIA
  const tabs = document.querySelectorAll('.view-tab');
  for (const tab of tabs) {
    const isActive = tab.getAttribute('data-view') === view;
    tab.classList.toggle('active', isActive);
    tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
  }

  // Render the active view
  if (treemapNode) {
    renderActiveView(treemapNode);
  }
}

/**
 * Renders the currently active view for the given node.
 *
 * @param {object} node - Tree node to render
 */
function renderActiveView(node) {
  if (currentView === 'martin') {
    const container = document.getElementById('martin-diagram');
    if (container) {
      renderMartinDiagram(node, container, {
        onDrillDown: (ns) => {
          navigateTo(ns);
          window.location.hash = generateHash(ns, 'martin');
        },
        onSwitchToTreemap: (ns) => {
          switchView('treemap');
          navigateTo(ns);
          window.location.hash = generateHash(ns, 'treemap');
        },
        onSelect: (ns) => {
          currentNode = ns;
          renderDetail(ns, DATA.summary, currentMetric);
          updateBreadcrumb(ns);
        },
      });
    }
  } else {
    renderTreemap(node);
  }
}

// ---------------------------------------------------------------------------
// Footer
// ---------------------------------------------------------------------------

export function renderFooter(project) {
  const footer = document.getElementById('report-footer');
  if (!footer) return;

  const date = new Date(project.generatedAt);
  const formatted = date.toLocaleDateString(undefined, {
    year: 'numeric', month: 'short', day: 'numeric',
    hour: '2-digit', minute: '2-digit',
  });

  footer.textContent = '';
  footer.append(`Generated ${formatted} | Qualimetrix ${project.qmxVersion}`);

  // Absent in older/partial report-data — degrade to the plain line above
  // rather than throwing.
  if (project.docs && project.llmsTxt) {
    footer.append(' · Docs: ', createFooterLink(project.docs), ' · AI agents: ', createFooterLink(project.llmsTxt));
  }
}

function createFooterLink(url) {
  const link = document.createElement('a');
  link.href = url;
  link.textContent = url;
  link.target = '_blank';
  link.rel = 'noopener noreferrer';
  return link;
}

// Auto-init when DOM is ready
if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
}
