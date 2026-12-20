# 0147. Decide measurement from enabled producers and output needs

**Date:** 2026-12-19
**Status:** Accepted

## Context

The full pipeline retains LCOM, TCC and RFC method body facts for every
file until aggregation. An architecture check can exhaust the PHP memory
limit before any rule uses those facts. A declaration-only run still needs to reject the same
invalid trait compositions, attribute inline controls and preserve namespace
membership. Ranking a limited list also needs evidence from method bodies.

## Decision

The formatter declares its minimum requirement. Check resolves explicit
ranking, limits and drill-down before analysis. Run treats optional metrics
as permission to inspect the effective producer selection and formula catalog.
Only a direct architecture selection with an entirely supported set of live
producers and built-in formulas qualifies. Each owner names the producers
it supports. A rule can read metric data without declaring a judged metric,
so channel metadata alone cannot establish eligibility.

Pass one collection mode through retries and worker requests. Build fresh
projections from the registered composition sources. A second container
would duplicate registration policy and still need invocation state. Keep
the graph's exact declaration population, both owners' distinct trait
checks and local callable bindings for inline controls. Discard method
body facts before retaining file results.

Use sequential execution for declaration collection when the worker count
is automatic. A serialization round trip for each file reproduces the extra
memory retained by the coordinator even without a pool. Smaller batches and
fewer workers still leave the coordinator holding all decoded results.
Explicit worker counts retain the requested execution model. This trades
parallel speed and per-file fault isolation for lower default memory use.

## Consequences

The completed run supplies the reason for omitted measurements. Reports
retain namespace attribution, coverage, findings and debt minutes. Consumers
must check the reason before interpreting empty rankings or outcome lists.
Requesting `--top=10` restores full measurement and the usual ranking length.
Full runs still need enough memory for body facts and later aggregation.
Programmatic callers default to full measurement, and merging incompatible
measurement results fails. Baseline commands and directive audits remain full.
