/**
 * Detail panel — renders health bars, worst offenders, metrics, violations.
 */

import { getWorstOffenders, getLoc } from './tree.js';
import { getWorstSubNamespaces } from './subtree.js';
import { getMetricHint, getHealthHint } from './hints.js';

/** @type {function|null} Navigation callback for sub-namespace clicks */
let _navigateTo = null;

/** @type {HTMLElement|null} Detail tooltip element (reused for health bar hints) */
let detailTooltip = null;

/** @type {boolean} Suppresses tooltip show immediately after navigation */
let tooltipSuppressed = false;

/**
 * Sets the navigation callback used by sub-namespace click handlers.
 *
 * @param {function} fn - navigateTo(node) callback
 */
export function setNavigateTo(fn) {
  _navigateTo = fn;
}

/**
 * The coverage record this node may be shown for one health dimension, or null.
 *
 * The payload states coverage for the **project** scores only, so the question
 * is not "is there a record under this key" — there always is, once the report
 * carries the object at all — but "are the scores being drawn the ones it
 * speaks for". Attaching the project's share to a namespace's own score would
 * be a number about a different population printed next to it.
 *
 * @param {object} node - the selected tree node
 * @param {object} summary - report summary data
 * @param {string} metric - a `health.*` key
 * @returns {object|null}
 */
export function coverageRecordFor(node, summary, metric) {
  if (node?.type !== 'project') return null;

  return summary?.healthCoverage?.[metric] ?? null;
}

/**
 * The share of the subject a health score speaks for, as a cell and a sentence.
 *
 * A score over a tenth of the classes and a score over all of them look the
 * same next to each other, which is why the payload carries this at all. The
 * two states keep the same keys, so the reader branches on `state` rather than
 * inferring absence from a zero: `n/a` (coverage is undefined and says why) and
 * `0%` (nothing was measured) are different claims and never share a cell.
 *
 * Returns null when the payload carries nothing for this dimension — an older
 * report, or a node that is not the project — so the caller renders the bar
 * exactly as before rather than an empty cell that looks like a missing
 * measurement.
 *
 * @param {object|undefined|null} record - one entry of summary.healthCoverage
 * @returns {{short: string, full: string}|null}
 */
export function formatHealthCoverage(record) {
  if (!record || typeof record !== 'object') return null;

  if (record.state === 'not-measured') {
    return { short: `not measured ${record.measured}/${record.eligible}`, full: `Coverage: not measured ${record.measured}/${record.eligible} ${record.unit ?? 'symbols'}` };
  }

  if (record.state !== 'measured') {
    return {
      short: 'n/a',
      full: record.reason ? `Coverage: not applicable — ${record.reason}` : 'Coverage: not applicable',
    };
  }

  const ratio = typeof record.ratio === 'number' ? record.ratio : 0;
  const percent = `${Math.round(ratio * 100)}%`;
  const unit = record.unit ?? 'symbols';
  const basis = record.basis ? `, from ${record.basis}` : '';

  return {
    short: percent,
    full: `Computed over ${record.measured} of ${record.eligible} ${unit} (${percent})${basis}`,
  };
}

/**
 * Renders the detail panel for a selected node.
 *
 * @param {object} node - Selected tree node
 * @param {object} summary - Report summary data
 * @param {string} currentMetric - Currently selected metric
 */
export function renderDetail(node, summary, currentMetric) {
  if (!node) return;

  suppressDetailTooltip();
  renderHealthBars(node, summary);
  renderNodeSummary(node);
  renderWorstSubNamespaces(node, currentMetric);
  renderWorstClasses(node, currentMetric);
  renderMetricsTable(node);
  renderViolationsTable(node);
}

function renderHealthBars(node, summary) {
  const container = document.getElementById('health-bars');
  if (!container) return;

  const healthMetrics = ['health.complexity', 'health.cohesion', 'health.coupling',
    'health.typing', 'health.maintainability', 'health.overall'];

  // Use node metrics if available, otherwise summary
  const source = node.type === 'project' ? summary.healthScores : node.metrics;

  container.innerHTML = '';

  for (const metric of healthMetrics) {
    const value = source?.[metric];
    if (value == null && (node.type !== 'project' || !Object.hasOwn(summary?.healthCoverage ?? {}, metric))) continue;

    const label = metric.replace('health.', '');
    const row = document.createElement('div');
    row.className = 'health-bar-row';

    const nameEl = document.createElement('span');
    nameEl.className = 'health-bar-label';
    nameEl.textContent = label;

    const barOuter = document.createElement('div');
    barOuter.className = 'health-bar-outer';

    const barInner = document.createElement('div');
    barInner.className = 'health-bar-inner';
    barInner.style.width = value == null ? '0%' : `${Math.max(0, Math.min(100, value))}%`;
    if (value != null) barInner.setAttribute('data-score', Math.round(value));

    const valueEl = document.createElement('span');
    valueEl.className = 'health-bar-value';
    valueEl.textContent = value == null ? 'not measured' : Math.round(value);

    barOuter.appendChild(barInner);
    row.appendChild(nameEl);
    row.appendChild(barOuter);
    row.appendChild(valueEl);

    // Coverage is published beside the score, and this surface used to show
    // the score alone. Which node may be shown it is decided by
    // `coverageRecordFor()`, not here.
    const coverage = formatHealthCoverage(coverageRecordFor(node, summary, metric));
    if (coverage) {
      const coverageEl = document.createElement('span');
      coverageEl.className = 'health-bar-coverage';
      coverageEl.textContent = coverage.short;
      coverageEl.title = coverage.full;
      row.appendChild(coverageEl);
    }

    // Tooltip with health decomposition
    // For project nodes, health scores live in summary.healthScores, not node.metrics
    // `type` travels with the metrics: the decomposition is chosen by the
    // node's level, and a project node reads its scores from the summary.
    const hintNode = source === node.metrics ? node : { type: node.type, metrics: { ...node.metrics, ...source }, preparedDecomposition: summary.healthDecomposition, preparedCoverage: summary.healthCoverage };
    const hint = getHealthHint(metric, hintNode);
    if (hint || coverage) {
      // The coverage sentence rides in the same tooltip as the decomposition:
      // the cell shows the share, and what that share is of belongs next to
      // the inputs it was measured from.
      const details = [...(hint?.details ?? [])];
      if (coverage) details.push(coverage.full);
      const title = hint?.text ?? label;
      row.style.cursor = 'help';
      row.addEventListener('mouseenter', (e) => {
        showDetailTooltip(e, title, details);
      });
      row.addEventListener('mousemove', (e) => moveDetailTooltip(e));
      row.addEventListener('mouseleave', () => hideDetailTooltip());
    }

    container.appendChild(row);
  }
}

function renderNodeSummary(node) {
  const container = document.getElementById('node-summary');
  if (!container) return;

  container.innerHTML = '';

  const items = [];

  const loc = getLoc(node);
  if (loc > 0) items.push(['Lines of Code', loc.toLocaleString()]);

  const violations = node.violationCountTotal;
  if (violations != null) items.push(['Violations', violations.toLocaleString()]);

  const debt = node.debtMinutes;
  if (debt != null && debt > 0) {
    const hours = Math.floor(debt / 60);
    const mins = debt % 60;
    const formatted = hours > 0 ? `${hours}h ${mins}m` : `${mins}m`;
    items.push(['Tech Debt', formatted]);
  }

  // Child counts for non-class nodes
  if (node.children && node.children.length > 0) {
    const namespaces = node.children.filter(c => c.type === 'namespace').length;
    const classes = node.children.filter(c => c.type === 'class').length;
    if (namespaces > 0) items.push(['Namespaces', namespaces.toLocaleString()]);
    if (classes > 0) items.push(['Classes', classes.toLocaleString()]);
  }

  for (const [label, value] of items) {
    const row = document.createElement('div');
    row.className = 'summary-row';

    const labelEl = document.createElement('span');
    labelEl.className = 'summary-label';
    labelEl.textContent = label;

    const valueEl = document.createElement('span');
    valueEl.className = 'summary-value';
    valueEl.textContent = value;

    row.appendChild(labelEl);
    row.appendChild(valueEl);
    container.appendChild(row);
  }
}

function renderWorstSubNamespaces(node, metric) {
  const container = document.getElementById('worst-sub-namespaces');
  if (!container) return;

  container.innerHTML = '';

  if (node.type === 'class') {
    container.style.display = 'none';
    return;
  }

  const worst = getWorstSubNamespaces(node, 10, metric);
  if (worst.length === 0) {
    container.style.display = 'none';
    return;
  }

  container.style.display = '';

  const title = document.createElement('h3');
  title.textContent = 'Worst Sub-Namespaces';
  container.appendChild(title);

  const hint = document.createElement('p');
  hint.className = 'section-hint';
  hint.textContent = 'Published namespace score — uses the repository metric bag';
  container.appendChild(hint);

  const table = document.createElement('table');
  table.className = 'worst-offenders-table';

  const thead = document.createElement('thead');
  thead.innerHTML = '<tr><th>Namespace</th><th>Published Score</th><th>LOC</th><th>Violations</th></tr>';
  table.appendChild(thead);

  const tbody = document.createElement('tbody');
  for (const ns of worst) {
    const tr = document.createElement('tr');
    tr.className = 'clickable-row';
    tr.innerHTML = `<td>${escapeHtml(ns.name)}</td>` +
      `<td>${formatMetricValue(ns.metrics[metric])}</td>` +
      `<td>${getLoc(ns)}</td>` +
      `<td>${ns.violationCountTotal ?? 0}</td>`;
    tr.addEventListener('click', () => {
      if (_navigateTo) _navigateTo(ns);
    });
    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  container.appendChild(table);
}

function renderWorstClasses(node, metric) {
  const container = document.getElementById('worst-offenders');
  if (!container) return;

  container.innerHTML = '';

  if (node.type === 'class') {
    container.style.display = 'none';
    return;
  }

  container.style.display = '';

  const { visible: worst, available } = getWorstOffenders(node, 10, metric);
  if (worst.length === 0) {
    container.innerHTML = '<p class="empty-state">No classes with health scores</p>';
    return;
  }

  const details = document.createElement('details');
  details.className = 'worst-classes-toggle';

  const summary = document.createElement('summary');
  summary.textContent = `Worst Classes (${worst.length} of ${available} in subtree)`;
  details.appendChild(summary);

  const table = document.createElement('table');
  table.className = 'worst-offenders-table';

  const thead = document.createElement('thead');
  thead.innerHTML = '<tr><th>Class</th><th>Score</th><th>LOC</th><th>Violations</th></tr>';
  table.appendChild(thead);

  const tbody = document.createElement('tbody');
  for (const cls of worst) {
    const tr = document.createElement('tr');
    tr.innerHTML = `<td>${escapeHtml(cls.name)}</td>` +
      `<td>${Math.round(cls.metrics[metric] ?? 0)}</td>` +
      `<td>${getLoc(cls)}</td>` +
      `<td>${cls.violationCountTotal}</td>`;
    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  details.appendChild(table);
  container.appendChild(details);
}

function renderMetricsTable(node) {
  const container = document.getElementById('metrics-table');
  if (!container) return;

  container.innerHTML = '';

  if (!node.metrics || Object.keys(node.metrics).length === 0) {
    return;
  }

  const title = document.createElement('h3');
  title.textContent = 'Metrics';
  container.appendChild(title);

  if (node.type === 'namespace') {
    const hint = document.createElement('p');
    hint.className = 'section-hint';
    hint.textContent = 'Published namespace metrics; -own keys refer to this namespace only, other keys retain their published scope';
    container.appendChild(hint);
  }

  const table = document.createElement('table');
  table.className = 'metrics-table';

  const tbody = document.createElement('tbody');

  // Group metrics: health first, then others
  const entries = Object.entries(node.metrics)
    .filter(([, v]) => v != null)
    .sort(([a], [b]) => {
      const aHealth = a.startsWith('health.') ? 0 : 1;
      const bHealth = b.startsWith('health.') ? 0 : 1;
      if (aHealth !== bHealth) return aHealth - bHealth;
      return a.localeCompare(b);
    });

  for (const [key, value] of entries) {
    const tr = document.createElement('tr');
    const keyTd = document.createElement('td');
    keyTd.textContent = key;
    const valTd = document.createElement('td');
    valTd.textContent = typeof value === 'number' ? formatMetricValue(value) : String(value);
    const hintTd = document.createElement('td');
    hintTd.className = 'metric-hint';
    const hint = typeof value === 'number' ? getMetricHint(key, value) : null;
    if (hint) hintTd.textContent = hint;
    tr.appendChild(keyTd);
    tr.appendChild(valTd);
    tr.appendChild(hintTd);
    tbody.appendChild(tr);
  }

  table.appendChild(tbody);
  container.appendChild(table);
}

function renderViolationsTable(node) {
  const container = document.getElementById('violations-table');
  if (!container) return;

  container.innerHTML = '';

  if (!node.violations || node.violations.length === 0) {
    return;
  }

  const title = document.createElement('h3');
  title.textContent = `Violations (${node.violations.length})`;
  container.appendChild(title);

  const table = document.createElement('table');
  table.className = 'violations-table';

  const thead = document.createElement('thead');
  thead.innerHTML = '<tr><th>Rule</th><th>File</th><th>Severity</th><th>Message</th><th>Recommendation</th><th>Accepted Level</th><th>Line</th></tr>';
  table.appendChild(thead);

  const tbody = document.createElement('tbody');

  const sorted = [...node.violations].sort((a, b) => {
    // Errors first
    if (a.severity !== b.severity) return a.severity === 'error' ? -1 : 1;
    return (a.code || a.rule).localeCompare(b.code || b.rule);
  });

  for (const v of sorted) {
    const tr = document.createElement('tr');
    tr.className = `violation-${v.severity}`;
    const message = findingMessage(v);
    tr.innerHTML = `<td>${escapeHtml(v.code || v.rule)}</td>` +
      `<td>${escapeHtml(v.file || '')}</td>` +
      `<td>${escapeHtml(v.severity)}</td>` +
      `<td>${escapeHtml(message)}</td>` +
      `<td>${escapeHtml(v.recommendation || '')}</td>` +
      `<td>${escapeHtml(acceptedLevelMessage(v))}</td>` +
      `<td>${v.line ?? ''}</td>`;
    tbody.appendChild(tr);
  }

  table.appendChild(tbody);
  container.appendChild(table);
}

export function findingMessage(finding) {
  return finding.message;
}

export function acceptedLevelMessage(finding) {
  const accepted = finding.acceptedLevel;
  if (finding.baselineVerdict === 'no-entry') return 'not in the baseline';
  if (finding.baselineVerdict === 'not-compared') {
    return `not compared: ${finding.baselineReason}`;
  }
  if (!accepted || finding.baselineVerdict !== 'worsened') return '';
  if (accepted.shape === 'occurrence') return `worsened: accepted at ${accepted.describe}, now ${accepted.currentCount}`;
  const current = finding.metricValue;
  const now = accepted.shape === 'magnitude' && Number.isFinite(current)
    ? `, now ${current.toFixed(6).replace(/\.0+$|(\.\d*?[1-9])0+$/, '$1')}`
    : '';
  return `worsened: accepted at ${accepted.describe}${now}`;
}

function formatMetricValue(value) {
  if (Number.isInteger(value)) return String(value);
  return value.toFixed(2);
}

function escapeHtml(str) {
  return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

// ---------------------------------------------------------------------------
// Detail tooltip (for health bar hints)
// ---------------------------------------------------------------------------

function ensureDetailTooltip() {
  if (!detailTooltip) {
    detailTooltip = document.createElement('div');
    detailTooltip.className = 'treemap-tooltip detail-tooltip';
    detailTooltip.style.display = 'none';
    document.body.appendChild(detailTooltip);
  }
  return detailTooltip;
}

function showDetailTooltip(event, title, details) {
  if (tooltipSuppressed) return;
  const tip = ensureDetailTooltip();
  let html = `<strong>${escapeHtml(title)}</strong>`;
  for (const line of details) {
    html += `<br>${escapeHtml(line)}`;
  }
  tip.innerHTML = html;
  tip.style.display = 'block';
  moveDetailTooltip(event);
}

function moveDetailTooltip(event) {
  const tip = detailTooltip;
  if (!tip) return;

  const offsetX = 12;
  const offsetY = 12;
  let x = event.clientX + offsetX;
  let y = event.clientY + offsetY;

  const rect = tip.getBoundingClientRect();
  if (x + rect.width > window.innerWidth) x = event.clientX - rect.width - offsetX;
  if (y + rect.height > window.innerHeight) y = event.clientY - rect.height - offsetY;

  tip.style.left = x + 'px';
  tip.style.top = y + 'px';
}

function hideDetailTooltip() {
  if (detailTooltip) detailTooltip.style.display = 'none';
}

/**
 * Hides tooltip and suppresses re-show briefly.
 * Prevents stale tooltips when DOM is rebuilt under the cursor (navigation).
 * Uses setTimeout because synthetic mouseenter on newly created elements
 * fires after requestAnimationFrame (during layout/paint).
 */
function suppressDetailTooltip() {
  hideDetailTooltip();
  tooltipSuppressed = true;
  setTimeout(() => { tooltipSuppressed = false; }, 100);
}

// Export escapeHtml for reuse
export { escapeHtml, formatMetricValue };
