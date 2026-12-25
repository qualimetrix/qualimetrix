# 0039. The Directive Audit Is a Separate Contract, and Its Verdicts Are Four

**Date:** 2026-09-01
**Status:** Accepted; amended 2026-12-25 by Decision 7; Decision 4 is partially superseded by [ADR 0041](0041-no-directive-may-silence-the-unused-directive-channel.md), and exclusion vocabulary by [ADR 0047](0047-suppression-is-not-exclusion.md)

## Context

`bin/qmx directives` answers, for every inline `@qmx-ignore` and
`@qmx-threshold` in the analysed tree, whether it still does anything. The
suppression half has always been computable: a suppression that matched no
finding silenced nothing, and `annotation.unused-directive` already reports it.

The threshold half is not computable that way, because nothing a rule publishes
says which boundary it decided with. Its only observable is the run it changes,
so each authored directive is removed on its own and the rules are executed
again over the run's own measurements. That is the whole cost of the feature:
one rule execution per directive.

Three decisions in the resulting design are not recoverable from the code.

## Decision 1 — a second contract on the pipeline, not a field, a port, or a
second operation on `AnalysisPipelineInterface`

The audit needs the entire prepared stage of a run: the measurements, the graph,
the namespace tree, the prepared capabilities and the executor that produced the
baseline. Exactly one type assembles that — `AnalysisPipeline` — so the audit
enters through it.

It enters through a **separate** contract,
`Analysis\Run\Contract\Pipeline\DirectiveAuditInterface`, implemented by the same
class. The alternatives were each rejected for a reason:

- **A ninth field on `AnalysisResult`** would make every caller of `analyze()`
  pay for an audit nobody asked for; the audit costs N executions.
- **An observer port in `Run`** is the generic lifecycle port ADR 0022 refuses.
- **A second operation on `AnalysisPipelineInterface`** would hand the audit to
  four consumers that analyse and do not audit. `DependencyGraphAnalyzerInterface`
  already sets the precedent for splitting instead.

The composition root binds one instance under both contracts.

## Decision 2 — four verdicts, and one of them is not observable everywhere

`Effective`, `Overrun`, `Inert`, `Unmeasured`.

`Unmeasured` exists so that "nobody asked" is never reported as "it does
nothing". Reporting a directive as inert tells an author to delete it, and a
directive addressing a rule that did not run has not failed to do anything. Its
four reasons are read off the code that already refuses to account for them,
not invented: a disabled producer, a directive already refused by
`annotation.unresolved-directive`, a directive with no rule filter, and a
directive masked by a neighbour (Decision 3).

`Overrun` — the directive applied, and nothing moved except the boundary the
finding prints — is the interesting one, in two ways.

First, **it is not observable for every rule.** Nine of the twenty-seven rules
that build findings put no boundary in them, and four of those nine support
overrides. For them a raised boundary the measured value had already passed and
a directive that does nothing produce the identical fingerprint, so the verdict
comes out `Inert`. The report says so — `boundaryObservable` is false exactly
when the addressed rule reported on a covered subject without publishing a
boundary — rather than passing silence off as a check. Extending findings with a
boundary for the audit's benefit is a separate decision with its own subject.

Second, **it makes no claim about direction.** The rule layer has no notion of
which way is stricter: `coupling.instability` is worse when higher,
`cohesion.tcc` when lower. A directive that tightens a boundary and one whose
promise the value had already overrun are the same observable. So the verdict
states exactly what it supports — applied, and nothing moved except the printed
boundary — and the text projection prints that sentence while the machine
projection keeps `overrun` as a stable key. Splitting the verdict in two is
possible only after the rule layer acquires a notion of direction.

*Amended 2026-12-25:* options now state their boundaries with a direction, and
Decision 7 uses that where the outcomes agree. `Overrun` is no longer read off
the printed boundary alone: it also covers a tightened boundary that the value
has passed and the finding does not name. It states that the directive applied,
a boundary it sets is passed, and no finding appeared, disappeared or changed
severity. It still does not say whether the boundary was raised or tightened:
nobody has needed that split yet.

## Decision 3 — a coalition of directives is not inertness

Leave-one-out is blind to mutual masking, and that is a property of the method
rather than an oversight. A class-level directive materialises on the class and
on every method in it; a method-level one materialises on the callable; and the
context picks one by specificity. If two of them give the same verdict on a
subject, removing either alone changes nothing, and both would be reported inert
although removing both changes the outcome.

So a directive that comes out `Inert` is asked again, **differentially**. Every
directive of the same rule on the same subject is removed, and two
counterfactual executions are compared: without the maskers, and without the
maskers and the directive together. A difference makes it
`Unmeasured / Masked`, naming the neighbour; agreement makes it genuinely inert.

Two details are load-bearing and were each wrong in an earlier revision:

- **A set, not a pair.** One subject can carry three directives — a class
  docblock, a property docblock and a hook docblock — and then no pair moves the
  outcome while the triple does.
- **A difference, not a comparison against the baseline.** Comparing against the
  baseline run charges a live neighbour's effect to the dead annotation beside
  it.

## Decision 4 — the universe is what the run produced, including what it
produces late

The suppression half is judged against the findings the rules produced, not
against what a report would have published: `exclude_paths`,
`exclude_namespaces` and `exclude_namespace_channels` suppress publication, and
a suppression covering a finding the ledger would have dropped anyway did not
silence nothing.

One channel makes "produced" less obvious than it sounds.
`annotation.unused-directive` is not emitted inside rule execution — the owning
rule returns nothing and merely arms a gate, and the findings are assembled
afterwards. Judging against the executor's own set therefore reported *every*
suppression aimed at that channel as inert, while removing one demonstrably
adds findings to a `check` of the same tree: the command would have told an
author to delete an annotation and turned their build red for obeying. So the
universe is the executor's set plus that late channel — everything the run
produced, in whichever step it produced it.

The threshold half keeps the executor's own set, and correctly: a
`@qmx-threshold` cannot move a channel that declares no boundary, and the late
one declares none.

## Decision 5 — a verdict fails the build only where the answer was observable

Exit `2` means "this directive is proven dead". Where the addressed rule
publishes no boundary with its finding, `Inert` and `Overrun` are the same
observable, and the report says so. Failing the build on that would report an
unasked question as proven debt — the exact error `Unmeasured` exists to
prevent — so an inert verdict with `boundaryObservable = false` is printed with
its note and moves nothing.

A run that discovered no PHP file at all is refused with the configuration
error code rather than reported clean. Its verdict list is empty for the same
reason a run over an empty directory is: nothing was measured, and "nothing was
measured" is not "nothing is wrong".

## Decision 6 — a suppression is judged against what a suppression can reach

A channel declared by a configuration validator is exempt from annotation
suppression by the kind of thing it is: the projection never offers such a
finding to an annotation, in any run and under any configuration. Counting one
as something a suppression matched reported a directive as live that provably
cannot work — measured on a fixture, `@qmx-ignore-file
annotation.unresolved-directive` came out effective while `check` printed the
very error it claimed to silence.

This is not the publication ledger of Decision 4 returning. That ledger is a
configuration choice about a report, and excluding it would have made a
directive's verdict depend on someone's `exclude_namespaces`. This is a
property of the producing type, identical in every run.

**The two halves do not share one universe in one case, and it is recorded
rather than hidden.** `annotation.unused-directive` is the staleness
accounting's own output, so the accounting cannot be given a list containing
it, while a caller asking for verdicts can be. A suppression aimed at that
channel is therefore called live by `qmx directives` and stale by `check`. The
command is the correct one of the two — it did silence the neighbour's finding
— and closing the gap means making the channel's accounting two-pass, which
changes a published channel and belongs to the package that owns it.

## Decision 7 — an unreached limit that only tightens is a guard

*Added 2026-12-25.* A project allows 10 and one class promises to stay below 9.
Until the code reaches 9, removing the directive changes no finding, so the
outcome alone cannot tell this promise from a leftover. Calling both `Inert`
with exit 2 advised deleting the promise.

Where the outcomes agree and no neighbour masks the directive, the audit
compares the **limits** each covered subject was judged against, with and
without the directive. `Guard`, exit 0: no boundary is looser anywhere, at
least one is stricter, and no measured value has passed a boundary that became
stricter. A directive that loosens anything stays `Inert`, even if it tightens
another boundary: finding that is the purpose of the audit.

- **Equal outcomes do not prove that the boundary was not reached.** A finding
  names the boundary of its own severity only. Six parameters under `4/6` are an
  error with `warning=3` and without it, and the finding prints 6 both times. So
  the audit compares the values of the rule's findings with the tightened
  boundaries. A passed one makes the verdict `Overrun`, the same broken promise
  that one number for both boundaries already gives. `error=15` under `10/20`
  with a value of 12 has not been reached and is a `Guard`.

- **The limits come from the executions the audit already makes.** The rule
  executor takes an optional `LimitWatch` naming the subjects of interest, and
  rules report the boundaries they apply. No execution is added, and a run
  without a watch does not collect boundaries: each report is one skipped call.
  Deriving the limits from configuration
  instead would repeat how each rule picks its options.
- **A subject the rule did not admit takes no part**, because no limit was
  applied to it. A subject admitted in only one of the two runs counts as
  stricter or looser: `design.god-class` moves its own population gate.
- **An exception to Decision 3.** There, a neighbour that hides a difference in
  outcome withholds the verdict. A neighbour that hides a difference in *limits*
  does not: a directive that repeats the limit its neighbour already applies is
  `Inert`, and both are when neither covers anything else.
- **The report states facts about this directive and proposes no edit.** It
  names the looser boundary, or the neighbour whose limit is repeated. A
  suggested spelling is not safe: a more specific directive replaces its
  neighbour whole, so an axis it leaves out comes from the configuration and not
  from the neighbour. Nor is "one of the two should go": the class directive may
  be what holds another method. If both are inert, remove one and audit again.
- **`boundaryObservable = false` still wins.** "Not reached" was never observed
  there, so the verdict stays `Inert` with its note and moves no exit code.

## Consequences

- `qmx check` is unchanged. The audit is its own command and its own contract,
  and its cost is paid only by callers that ask for it.
- The verdict types of `Analysis\Policy\Inline` became contracts when — and not
  before — the command that renders them began naming them in code.
- Preparing the run's directives no longer depends on the directive rule being
  enabled. Switching that rule off silences its channels through gates that were
  always the real ones (the rule opens its own channel as it runs; a validator
  executes inside its producer's slot), and clearing the store as well silenced a
  third thing nobody asked to silence: the audit's answer about suppressions,
  which then read as "this tree carries no annotations".
- A verdict is relative to the analysed scope, and the report prints that scope.
  There is no "was the whole project analysed" flag, because a resolved
  `RunConfiguration` no longer knows what it was resolved from.
- Comparing limits added one outgoing dependency to
  `Analysis\Policy\Inline\Directive\Audit`, whose accepted instability moved
  from 0.95122 to 0.953488, and moved the accepted `health.coupling` of
  `Analysis\Evidence` from 49.1 to 49.0. Each entry closes when its value passes
  the configured warning boundary, 0.90 and 50.
