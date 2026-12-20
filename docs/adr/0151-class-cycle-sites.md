# 0151. Class cycle sites and aggregate remediation

**Date:** 2026-12-20
**Status:** Accepted

## Context

An accepted component can gain another internal dependency without
changing membership or size. A representative path may omit that edge.
When components merge, replacing every accepted edge with a new one
would obscure the links that made the merge possible.

## Decision

Keep the project magnitude for `architecture.circular-dependency`.
The same rule publishes `architecture.cycle-edge` at each admitted
internal dependency site. Both use the same graph, relation filter,
size ceiling and severity decision. The site channel compares counts by
exact source declaration, logical target and dependency kind. Positions
locate a reference; moving a line leaves the acceptance intact.

This narrows [ADR 0031](0031-channel-shape-is-a-producer-property.md).
The producer still declares the shape of all independent channels.
A project magnitude may also identify contributing class sites. These
are always occurrences. The compiler requires the primary magnitude
in the same declaration set. Neither a validator nor an independent
channel may override the producer's shape.

`report-edges` controls the class level in effective selection. Skipping
emission alone would turn unmeasured baseline groups into stale entries.
The component's repair estimate covers its sites. Each adds zero minutes,
even when the component is hidden from the report. An edge that also
violates a layer policy still answers a separate architectural question.

## Consequences

One new return edge can make a whole chain reportable. Existing component
acceptances survive the upgrade but do not cover the new channel. Accept
reviewed edge identities separately on a known revision. A site can fail
CI even with zero estimated minutes and therefore zero impact score.
The baseline document format is unchanged.

The configuration schema already accepts a recursive component: a node
can contain a map or collection whose entries are nodes. The Configuration
owner retains the exact existing site counts for these three types. Remove
each ceiling when the corresponding typed reference disappears; any new
kind, direction or additional site requires a fresh decision.
