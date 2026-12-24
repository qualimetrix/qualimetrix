# 0175. Policy Expectations Are Judged by the Real Rules

**Date:** 2026-12-24
**Status:** Accepted

## Context

A clean `check` proves that today's code satisfies the layer policy. It does
not show that the policy would refuse what it was written for: a widened
`allow`, a bare target beside one restricted by `relations`, or a wide layer
moved above a narrow one all stay green. Two applications that adopted the
product first re-implemented layer resolution in their tests, then replaced
that with a generator that wrote a tree of planted dependencies and parsed the
report of `check`. Every project would have to write the same generator.

## Decision

**`architecture:test` runs the ordinary rules over classes that need not
exist.** A case is a graph built in memory. Run prepares the layer policy with
it and executes the four rules about links and the one about unassigned
classes; no second reading of `allow`, `exposes` or `forbid_reach` exists. A
test holds the answers equal to those of `check` over a tree with the same
classes, for every dependency kind and each of the five rules.

**One case is one project.** Each row of values has a graph of its own, and so
has each dependency kind. Judging a file as one graph would be several times faster,
but a stated `implements` of one entry would change a layer in another, and two
entries could close a route or a cycle nobody asked about. The kinds of one edge
that state no fact about its source are the exception: with nothing else in the
graph their answers cannot meet, and a test holds them equal to separate graphs.

**An expected refusal names its rule, and counts only when it fails `check`.**
A bare "refused" passes when another rule refuses. A finding that a namespace
suppression removes or that `fail_on` lets pass is a third outcome: it meets
neither the rule name nor `allowed`. Severity has no word of its own, because
`check` does not distinguish two severities that both fail it.

**Classes of the project are hypothetical.** Only their names and the facts in
`given` are known; their files are never read. Reading them would let an edit
of the code change what the policy test says. Where a layer depends on a fact
nobody stated, the answer is `undecided`, not "no such fact". The membership
matcher already has that state for classes outside the graph, so the unstated
classes are presented to it that way instead of being judged by new code.

**A name belongs to the owner of its longest PSR-4 prefix.** Packages may share
a company prefix with the project. A package class is not declared in the case:
declared, it would create template instances and carry routes that a real run
does not have.

**Expectations live in their own file.** Under a configuration key they would
enter the configuration fingerprint, and editing a test would make every
snapshot stale.

## Consequences

- A test says nothing about the real project. Another class can change an owner
  when instances of one template overlap; an entry can name such a witness.
- The diagnostics of the layer declaration stay with `check`: over two classes
  an empty template is the normal case.
- A case costs up to a millisecond. Every kind of a full role matrix of 22,000
  cases takes over ten seconds; authors choose where to judge every kind.
- Path suppressions cannot apply to a class without a file and are reported as
  not applied.
