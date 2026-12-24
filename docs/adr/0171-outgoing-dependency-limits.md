# 0171. Outgoing Dependency Limits

**Date:** 2026-12-24
**Status:** Accepted

## Context

CBO adds incoming and outgoing dependencies. A class that is meant to be
popular approaches the limit with every new consumer, and the author of the
consumer sees a failure they cannot act on. Two applications that adopted the
product raised or suppressed CBO for such classes and namespaces, and one wrote
a script to cap their outgoing count, because an accepted CBO also hides
outgoing growth.

## Decision

**The outgoing direction gets a channel of its own, `coupling.ce`.** It judges
the published `coupling.ce` of a class and `coupling.ce-own` of a namespace. A
finding carries one magnitude and one limit, a baseline entry is keyed by
subject and channel, and an inline directive addresses a channel. Accepting CBO
on a class while limiting its outgoing dependencies takes two addresses, so it
takes two channels. Options inside `coupling.cbo` would give two judgements one
key; a new word of its `scope` option would change what recorded magnitudes
mean and would not let a project keep both limits. The name follows
[ADR 0060](0060-published-vocabulary-and-name-ownership.md).

**It is off by default and absent from the built-in presets.** Outgoing
dependencies are a subset of CBO, so with equal limits every class finding
would repeat a CBO finding and count its debt twice. For namespaces the reason
of [ADR 0149](0149-namespace-cbo-opt-in.md) also holds.

**Switching is monotonic.** A written limit switches its level on and never
switches anything off, so a layer that adjusts one level cannot silence the
other. Rule-level `enabled: true` reaches both levels. There is no rule-level
number: a class limit and a namespace limit differ by a factor of three.

**The defaults are 14/20 for a class and 40/60 for a namespace.** The class
band is the familiar CBO band. The namespace band was read off the distribution
over twelve benchmark packages, 305 namespaces with three or more classes of
their own; 40 lies between the 75th and 90th percentiles and 60 just above the
90th. The rule itself has no such population floor, so smaller namespaces are
judged by numbers measured without them. The band is not a proven boundary of
quality.

**There is no limit on incoming dependencies.** Every reason found in the two
applications asks to stop reacting to consumers, and a limit on them would fail
the same author again. `coupling.class-rank` already reports centrality and CBO
caps the sum. Reconsider when a project needs to cap the consumers themselves,
which neither of those expresses. `coupling.ca` stays free for that channel.

## Consequences

- A class whose outgoing dependencies exceed both limits is reported twice
  where both rules run. The documented recipe switches class CBO off.
- With class CBO off, a class that reaches the CBO limit from both sides at
  once is no longer reported.
- No limit can name one namespace. Namespaces have no docblock to annotate, and
  no other rule offers it.
- An inline cap stricter than the configured limit reads as `inert` in the
  directive audit until the class reaches it. The audit
  ([ADR 0039](0039-directive-audit-command-and-contract.md)) is unchanged, so
  the command exits 2 for such a cap. A project that gates on the audit has to
  leave `coupling.ce` out of it, keep to the configured limits, or stop
  blocking on it. The documentation says so.
- Framework classes count. An application-only variant would need a metric of
  its own.
