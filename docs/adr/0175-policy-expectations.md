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
A reach limit is promised to a case, so a shared graph that exhausts it is judged
again kind by kind.

**An expected refusal names its rule, and counts only when it fails `check`.**
A bare "refused" passes when another rule refuses. A finding that a namespace
suppression removes or that `fail_on` lets pass is a third outcome: it meets
neither the rule name nor `allowed`. Answers are compared as outcomes, never as
the text of a report. Severity has no word of its own, because
`check` does not distinguish two severities that both fail it.

**Classes of the project are hypothetical.** Only their names and the facts in
`given` are known; their files are never read. Reading them would let an edit
of the code change what the policy test says. Where a layer depends on a fact
nobody stated, the answer is `undecided`, not "no such fact".

**Declarations are read from installed packages only, by the place of the file.**
A name does not tell where its declaration lies: Composer looks for a class its
package lacks under a shorter prefix of the project. The file has to lie, by its
real path, in the install directory of a package below `vendor`; the search for
spellings while the graph is built obeys the same rule. A package linked from the
project tree is unknown, because its code changes with the project. Any other
place, or none, means "unknown".

**What the rules say and whether the test may believe it are two questions.** The
policy is prepared by the code of `check`, in the state `check` has: the kind, parents,
interfaces and traits of a package class are read, its attributes stay unknown. A
route rule keeps silent about a class whose layer it cannot tell, and so does the test.
An answer is `undecided` only when `check` would know more over real code: a class of
the project whose facts nobody stated, or a package nobody could read. Attributes of a
read package class are unknown to both, so alone they never open an answer. Beside an
unstated ancestor they do, even when the layer hangs on the attributes only: the two
doubts cannot be told apart safely, and `{}` for the ancestor settles it. This holds for
both ends of every judged link, the links stated in `given` included.

Every earlier form drifted from `check`: a stated header turned a package interface
into a class, stated attributes proved a permission `check` does not give, and
attributes taken for absent made a route rule object where `check` is silent. So
`given` speaks of project classes alone, and a differential test compares the two
commands over random projects with every class stated: `PolicyTestAgainstCheckTest`
keeps a few dozen seeds, and `QMX_POLICY_SEEDS=from:count` draws more.

**The kind of a class is written, not inferred.** `interface: true`, and a class by
default. Inferred from the links around it, the answer changed with facts about other
classes. Stated facts are compared with the kinds that are known; asked links are not,
because the question is what the policy says about them.

**A class belongs to whoever holds its file.** A file in the configured paths makes it
one of the project, a file in an installed package one of the package. Without a file
the longest PSR-4 prefix decides, because packages may share a company prefix with the
project. A name nobody claims is judged as one of the project, with a note. The rules
never see a package class as declared: it would create template instances and carry
routes that a real run does not have.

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

### Self-analysis ceilings

The command adds four ceilings to the self-analysis baseline and moves the accepted
`health.coupling` of `Analysis\Evidence` from 49.2 to 49.1. The namespace itself owns
its entry. An entry closes when a complete `src/` analysis without the baseline reports
the value below its warning boundary; health closes at 50 and above.

| Namespace                              | Metric      | Accepted | Closes below | Why it is accepted                                                                       |
| -------------------------------------- | ----------- | -------: | -----------: | ---------------------------------------------------------------------------------------- |
| `Console\PolicyTest`                   | CBO         | 24       | 16           | one command joins expectation files, the judgement, suppressions, `fail_on` and output   |
| `Console\PolicyTest`                   | instability | 0.945946 | 0.90         | only the command loader and the container read it                                        |
| `Finding\Contract\Filter`              | distance    | 0.50     | 0.50         | one more reader of the namespace filter `check` applies; a copy could drift from it      |
| `Console\Invocation\CommandDefinition` | distance    | 0.50     | 0.50         | one more command takes the shared options; a second declaration would be a second source |

A service that applies root suppressions and `fail_on` for both `check` and
`architecture:test` would take those imports out of `Console\PolicyTest` and the extra
reader off `Finding\Contract\Filter`. No other consumer asks for it yet.

Two inline ceilings of the contract packages are read through rise with the new reader:
`ExternalSupertypeSourceInterface` CBO from 21 to 22, and `ExternalSupertypes`
class-rank from 6.202604 to 6.4. Architecture owns both. They return to the former
values when the policy tests no longer read package declarations through this port.
