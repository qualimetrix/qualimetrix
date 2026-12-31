# Finding decisions

## Contract boundaries

**Keep signature types in `Contract` even when only Finding reads them.**
`OptionActivity` and `RuleOptionValueForm` describe public values. Family derivation,
constant ownership checks and channel classification stay private: callers receive
labels, validated metadata and predicates.

**Addressing passes parsed text and separators to private refusal wording.**
Parsing again would make the wording depend on its caller's namespace.
`Contract/Rule/ChannelLevel` falls below the namespace size floor, losing
coupling checks. Its own distance went from 0.636364 (7/4) to 0.583333
(7/5); the warning disappears because only two types remain.
Private ChannelLevel (1/0) and RuleMetadata (5/0) have distance 1 below
that floor. Keep these concrete helpers independent: adding outgoing links
would couple wording and reflection to their callers.

**Keep reciprocal Contract references** with Channel, Configuration, Rule,
Selection and Rule's OptionLanguage, including Rule's own return link.
They share typed declarations; separating them would duplicate validation.

## Names and selectors

**`X` selects exactly `X`; `X.*` selects only descendants.** Implicit prefixes
would extend existing suppressions to future children. General globs would
widen every selector. Refuse an unknown bare prefix with the exact spelling to use.

**Declare the judged metric on the channel.** Deriving it from the channel name
silently fails when channels share a metric or a verdict combines several
measurements, as in `design.data-class`.

**Give separately tuned dimensions separate rules.** `@qmx-threshold` and
`rules:` address whole rules, so type coverage needs three rules even with
shared options. Exception: `code-smell.long-parameter-list` has a second band
for value object constructors. Inline directives retune the applicable band.

## Rule options

**An unknown option key or a value of the wrong form stops the run, at the rule
and at every level below it.** A warning was rejected: the exit code stays zero,
so CI does not notice.

**Declare each key with its form on the options class.** Constructor parameters
cannot show what the builder accepts. A separate registry or method would let
the lists diverge. Add a named form when none fits; there is no catch-all.

**Zero and very large thresholds are legal.** A negative one is refused because
it inverts a rule nobody meant to invert, but the two extremes are how a user asks
for every symbol or for none. Do not add upper bounds. An option for which zero
makes no sense declares its own minimum.

**The options of a disabled rule are built and checked too.** Otherwise a mistake
would appear only on the day somebody enables the rule.

**The published form of an option is only a declaration.** Matching a value,
wording a refusal and building the document schema stay in private classes.
Methods on the form itself were rejected: the public type would import its own
implementation and close a dependency cycle.

## Policy coverage

Only an explicit producer declaration creates obligations. A selected validator
may find nothing even when it lacked evidence. The session therefore starts
with unanswered checks and freezes known breaches alongside unresolved reasons.
A local check can explain a violation without satisfying a project obligation.

The executing slot grants permission to answer. Its validator returns the
findings that decide the exit code. Compare their object identities and
multiplicities with the recorded breaches before publication: a fingerprint
alone can match a different diagnostic or lose repeated occurrences. Only
selected policy coordinates participate in this check.

## Execution and publication

**A finding assembled after rule execution obeys channel selection, but not its
rule's own suppressions.** Its channel is declared a run audit: it rests on facts
the rules are not given, so assembling it during execution was rejected. By then
the account of per-rule suppressions is closed; applying them would drop a finding
no report could explain. Refusing selectors that name such a channel was rejected:
selection still applies.

**No suppression removes a configuration error, only selection does.** Otherwise a
broken setup passes as success.

**`suppress_*` under a rule is refused when every channel is project-scoped, a
configuration error or a run audit.** Accepting it silently was rejected: nobody
notices. Accepted limit: an option useless only for the rule's level still loads.

**Running rules and asking what a run publishes are two contracts.** Baseline
and the late audits need only the second, and a single interface would tie them
to the whole executor.

## What is reported, and what is withheld

**`suppress_*` drops a finding after a rule produced it; `exclude*` keeps something
out before a finding exists.** A file, a health dimension or a kind of class can be
excluded. Name a new option by this difference, at the root and under a rule alike.
One word for both hid which of the two the user gets. `ignore` was rejected for
dropping configured findings: `@qmx-ignore` already names another mechanism.

**Absence is asked as two questions: is all code known, and are all paths known.** Removed or generated code can hide a declaration, so claims about missing classes and namespaces are withheld beside it. It does not hide a path, so an unused `exclude` is still reported. One shared answer was rejected: it either accused correct configuration or silenced the exclude audit whenever something was excluded. The published scope state answers neither question.

**Exact and subtree suppressions and namespace limits can still be judged beside
removed code.** A proven match stands. A miss requires evidence that removed
code cannot declare that namespace. Whether it does follows from its
`namespace` statements alone. A regex stays unjudged beside code excluded from
the run or generated, and so do the other claims about missing classes and
namespaces: they also depend on class names, methods, references or parents,
which nobody read. The accepted price is that some stale values are found only
by a run without the exclusion.

**An unmatched value is not judged when only installed packages wrote it and the
project cannot remove it.** A finding would only push the project to disable the
channel. Rejected: skipping every imported value, which loses typo
detection in a split configuration; a lower severity, equally unactionable.
Accepted limit: a shared configuration delivered other than through
Composer is judged as the project's own. Namespace limits are removable by
the project, so their validators judge package and project values alike.

**Subjects a rule could not judge are reported apart from findings.** An empty list of
findings can mean healthy code, a missing metric or a population left out by a
condition of the rule. The JSON report therefore lists the unjudged ones under
`abstentions`, with the reason and count. Reconstructing them from findings was
rejected: healthy subjects and excluded ones leave no finding. As findings they
would get a severity and a place in the baseline without stating anything bad.
