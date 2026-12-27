import { describe, it, expect } from 'vitest';
import { parseHTML } from 'linkedom';
import { renderDetail, formatHealthCoverage, coverageRecordFor, findingMessage, acceptedLevelMessage, escapeHtml } from '../src/detail.js';

// The payload shape asserted here is HealthCoverageNarrator::record() in PHP,
// carried to the viewer as summary.healthCoverage keyed by the same health.*
// name as the score beside it. A score over a tenth of the classes and a score
// over all of them arrive at this surface looking identical; these cases pin
// what the reader is shown instead.

describe('formatHealthCoverage', () => {
  it('states the share and what it is a share of for a measured coverage', () => {
    const formatted = formatHealthCoverage({
      state: 'measured',
      measured: 166,
      eligible: 168,
      ratio: 166 / 168,
      unit: 'namespaces declaring a type',
      basis: 'coupling.distance-own.count',
      reason: null,
    });

    expect(formatted.short).toBe('99%');
    expect(formatted.full).toBe(
      'Computed over 166 of 168 namespaces declaring a type (99%), from coupling.distance-own.count',
    );
  });

  it('keeps an undefined coverage distinguishable from a coverage of nothing', () => {
    const undefinedCoverage = formatHealthCoverage({
      state: 'not-applicable',
      measured: null,
      eligible: null,
      ratio: null,
      unit: null,
      basis: null,
      reason: 'health.overall composes the other dimensions',
    });
    const nothingMeasured = formatHealthCoverage({
      state: 'measured',
      measured: 0,
      eligible: 2,
      ratio: 0,
      unit: 'classes',
      basis: 'cohesion.tcc.count',
      reason: null,
    });

    expect(undefinedCoverage.short).toBe('n/a');
    expect(undefinedCoverage.full).toContain('not applicable');
    expect(undefinedCoverage.full).toContain('composes the other dimensions');

    expect(nothingMeasured.short).toBe('0%');
    expect(nothingMeasured.full).toBe('Computed over 0 of 2 classes (0%), from cohesion.tcc.count');
  });

  it('renders no cell at all when the payload carries nothing for the dimension', () => {
    // An older report, or a node whose scores the payload states no coverage
    // for. An empty cell there would read as a measurement that came back
    // blank, which is a third claim neither state makes.
    expect(formatHealthCoverage(undefined)).toBeNull();
    expect(formatHealthCoverage(null)).toBeNull();
  });
});

describe('coverageRecordFor', () => {
  const summary = {
    healthCoverage: {
      'health.coupling': {
        state: 'measured',
        measured: 166,
        eligible: 168,
        ratio: 166 / 168,
        unit: 'namespaces declaring a type',
        basis: 'coupling.distance-own.count',
        reason: null,
      },
    },
  };

  it('gives the project node the record the payload states', () => {
    expect(coverageRecordFor({ type: 'project' }, summary, 'health.coupling')).toBe(
      summary.healthCoverage['health.coupling'],
    );
  });

  it('gives a namespace or class node nothing from the same payload', () => {
    // The object is on the report, not on the node, so a guard that only
    // looked it up by key would print the project's share of 168 namespaces
    // beside one namespace's own score.
    expect(coverageRecordFor({ type: 'namespace' }, summary, 'health.coupling')).toBeNull();
    expect(coverageRecordFor({ type: 'class' }, summary, 'health.coupling')).toBeNull();
  });

  it('gives nothing when the report carries no coverage at all', () => {
    expect(coverageRecordFor({ type: 'project' }, {}, 'health.coupling')).toBeNull();
    expect(coverageRecordFor({ type: 'project' }, summary, 'health.typing')).toBeNull();
  });
});

describe('acceptedLevelMessage', () => {
  const base = { message: 'Debt', recommendation: 'Repair it', metricValue: 31, acceptedLevel: { shape: 'magnitude', describe: '25', count: 1 } };

  it('states a breach only when the payload explicitly states one', () => {
    expect(acceptedLevelMessage({ ...base, baselineVerdict: 'worsened' })).toBe('worsened: accepted at 25, now 31');
    expect(acceptedLevelMessage({ ...base, metricValue: 31.5, baselineVerdict: 'worsened' })).toBe('worsened: accepted at 25, now 31.5');
    expect(acceptedLevelMessage(base)).toBe('');
    expect(acceptedLevelMessage({ ...base, acceptedLevel: null })).toBe('');
  });

  it('carries the not-compared reason through the actual escaped message', () => {
    const rendered = escapeHtml(acceptedLevelMessage({ ...base, baselineVerdict: 'not-compared', baselineReason: '<unknown & scope>' }));
    expect(rendered).toBe('not compared: &lt;unknown &amp; scope&gt;');
    expect(rendered).not.toContain(', now ');
  });

  it.each([
    [1e30, '1e+30'],
    [1e100, '1e+100'],
    [-1.25e30, '-1.25e+30'],
    [30, '30'],
    [31.1234567, '31.123457'],
  ])('preserves the magnitude of %s while trimming fractional zeros', (metricValue, displayed) => {
    expect(acceptedLevelMessage({ ...base, metricValue, baselineVerdict: 'worsened' })).toBe(`worsened: accepted at 25, now ${displayed}`);
  });

  it('never invents a current count on an occurrence or nonfinite breach', () => {
    expect(acceptedLevelMessage({ ...base, baselineVerdict: 'worsened', acceptedLevel: { shape: 'occurrence', describe: '3 occurrences', currentCount: 4 } })).toBe('worsened: accepted at 3 occurrences, now 4');
    expect(acceptedLevelMessage({ ...base, baselineVerdict: 'worsened', metricValue: null })).toBe('worsened: accepted at 25');
  });
});


describe('findingMessage', () => {
  it('keeps the diagnostic independent of advice and baseline state', () => {
    expect(findingMessage({ message: 'Debt', recommendation: 'Repair it', acceptedLevel: { describe: '25' }, baselineVerdict: 'worsened' })).toBe('Debt');
  });
});


describe('not measured health coverage', () => {
  it('publishes zero of N as an absent measurement rather than a measured score of zero', () => {
    const formatted = formatHealthCoverage({ state: 'not-measured', measured: 0, eligible: 2, unit: 'classes', ratio: 0, basis: 'cohesion.tcc.count' });
    expect(formatted.short).toBe('not measured 0/2');
    expect(formatted.full).toContain('not measured 0/2 classes');
  });
});


describe('prepared health rows in the mounted detail panel', () => {
  it('mounts an absent project score beside measured numeric zero without a numeric target', () => {
    const originalDocument = globalThis.document;
    const { document } = parseHTML('<html><body><div id="health-bars"></div></body></html>');
    globalThis.document = document;
    try {
      renderDetail({ type: 'project', metrics: {}, children: [] }, {
        healthScores: { 'health.cohesion': null, 'health.coupling': 0 },
        healthCoverage: {
          'health.cohesion': { state: 'not-measured', measured: 0, eligible: 2, unit: 'classes' },
          'health.coupling': { state: 'measured', measured: 2, eligible: 2, ratio: 1, unit: 'classes' },
        },
        healthDecomposition: { 'health.cohesion': [], 'health.coupling': [] },
      }, 'health.overall');
      const rows = [...document.querySelectorAll('.health-bar-row')];
      expect(rows).toHaveLength(2);
      expect(rows[0].querySelector('.health-bar-value').textContent).toBe('not measured');
      expect(rows[0].querySelector('.health-bar-inner').hasAttribute('data-score')).toBe(false);
      expect(rows[0].textContent).toContain('not measured 0/2');
      expect(rows[1].querySelector('.health-bar-value').textContent).toBe('0');
      expect(rows[1].querySelector('.health-bar-inner').getAttribute('data-score')).toBe('0');
    } finally {
      globalThis.document = originalDocument;
    }
  });
});


describe('local offender count in the mounted detail panel', () => {
  it('shows ten of fifteen scored classes in the selected subtree', () => {
    const originalDocument = globalThis.document;
    const { document } = parseHTML('<html><body><div id="worst-offenders"></div></body></html>');
    globalThis.document = document;
    try {
      renderDetail({ type: 'namespace', name: 'App', path: 'App', metrics: {}, children:
        Array.from({ length: 15 }, (_, index) => ({
          type: 'class', name: `C${index}`, path: `App\\C${index}`, id: `exact:${index}`,
          metrics: { 'health.overall': index }, violationCountTotal: 0,
        })),
      }, {});
      expect(document.querySelector('#worst-offenders summary').textContent).toBe('Worst Classes (10 of 15 in subtree)');
      expect(document.querySelectorAll('#worst-offenders tbody tr')).toHaveLength(10);
    } finally {
      globalThis.document = originalDocument;
    }
  });
});
