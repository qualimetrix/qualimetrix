# Inline directive decisions

**Keep Directive and Audit mutually dependent.** The policy reports usage
and the audit reuses its level semantics. A second interpretation could
classify an effective directive as inert.

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## What a directive may cover

**Inline shares syntax in `Extraction/Comment`.** Extraction's CBO rises
from 16 to its existing ceiling of 17. Suppression and
threshold extraction need the same quotation rules and byte offsets. Keeping
masking on the extraction coordinator would make the threshold reader depend
on its caller. Run needs only the extracted controls.

**An exact `@qmx-` tag inside a line of text is refused unless it is quoted.** Obeying it
turns prose about a directive into a directive. Skipping it silently leaves an
author who meant it without an answer.

**A directive on a class member reaches class findings only inside the lines of
that member.** Binding it to the whole class would also silence its neighbours.
Two parameters on one line cannot be told apart; that limit is accepted.

**A threshold never moves from a member to its class.** It changes the limit of
a whole declaration and cannot be narrowed to lines. A threshold on a property
without hooks, a constant, an enum case or any parameter is therefore refused;
on a property with hooks it retunes the hooks.

**A comment before a statement binds to a closure only when the closure is the
direct value there or starts at the same place.** Taking the first closure found
deeper inside was rejected: the author may have meant another one. The refusal says
to move the comment directly before the closure.

**`@qmx-threshold` addresses one rule by its exact name; no group, no level.** One
number means different things to different rules, so a group form would retune
rules its author never thought of. A level is set through the rule's options.

**A directive that names nothing is a configuration error; one that had no effect
is an ordinary warning.** Treating both as errors was rejected: every project that
fixed a violation and left the annotation behind would fail. A disabled rule still
counts as named, so switching a rule off does not break its annotations.

## Who decides that a directive matched

**Only this module matches suppressions against findings.** The result names the
first directive that matched each finding, and Reporting prints that. A second
matcher in Reporting would have to repeat binding and reach, and would drift.

**The ban on silencing a channel is kept here, not in the channel declaration.**
Nothing outside this module asks whether a directive may address a channel. The
price is that the channel catalogue does not show the ban. Move it to the
declaration when another module needs the answer.

**A directive for every channel (`*`, or a bare `@qmx-ignore-file`) is not refused,
although it skips the banned channels without a message.** It names none of them,
and it may still silence others.

## The audit

**Disabling `annotation.directive` stops its findings, not the audit.**
Directives are prepared in every run, and `bin/qmx directives` still judges
them; an inert one still fails the command when its effect could be observed.
Clearing them together with the rule was rejected: the audit would then report a
tree without suppressions.

**`--sweep=full` stays in the product, although most users never need it.** It is
the other side of the check that the narrow sweep gives the same verdicts, and that
check must run the shipped command. A script assembling the audit itself could
drift from the real wiring. A stored result would not cover directives added later.

**A limit whose removal changes no finding is a `guard` if it only tightens, and a
leftover otherwise.** Removing it can still loosen a promise, so once the outcomes agree and
no neighbour masks the directive, the audit compares the limits each subject was judged
by, with and without it. Among these, one that loosens any boundary is inert, even if it tightens another: finding that is what the audit is for. The limits
come from the executions the audit makes anyway; deriving them from the configuration would
repeat how every rule picks its options.

**The audit does not say whether a boundary has been reached.** It sees findings, and they
do not show it: some values are rounded, some rules need two conditions, some print no
boundary.

**The report proposes no edit.** A more specific directive replaces its neighbour whole, so
a shorter spelling can loosen an axis. Of two directives that repeat each other, one can
hold a limit elsewhere.
