# Finding decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Names and selectors

**`X` selects exactly `X`; `X.*` selects only what lies below it.** A prefix rule
was rejected: a new channel named below an existing one would silently fall under
every selector and suppression already written for the parent. A general glob was
rejected because it would widen every selector at once. A bare prefix that names
nothing is refused with the exact form to write, not guessed.

**A channel name does not tell which metric it judges.** A channel usually takes
the key of the metric it judges, but not when two channels share a metric or when
the verdict is wider than one number, as in `design.data-class`. So the metric is
declared on the channel. Deriving it from the name was rejected: the names agree
often enough to look right.

**What users tune separately is a separate rule.** Type coverage is three rules,
not one with prefixed options, because `@qmx-threshold` and the `rules:` section
address a rule: one rule would retune all three dimensions together. The rules
may share an options class. Accepted exception: `code-smell.long-parameter-list`
keeps a second band for value object constructors in one rule; an inline
directive retunes the band that applies to its constructor.

## Rule options

**An unknown option key or a value of the wrong form stops the run, at the rule
and at every level below it.** A warning was rejected: the exit code stays zero,
so CI does not notice.

**An options class declares its keys, and each key carries its form.** Reading
the set from constructor parameters was rejected: they do not show what the
method that builds the options reads or accepts. A second method or a central
registry for the forms was rejected because two lists of keys can disagree. There
is no form meaning "anything"; add a named form when none fits.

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

**Of the claims about missing namespaces, only exact and subtree suppressions
are still judged beside removed code, and only when that code does not declare
the namespace.** Whether removed code declares such a namespace follows from its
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
Composer is judged as the project's own.

**Subjects a rule could not judge are reported apart from findings.** An empty list of
findings can mean healthy code, a missing metric or a population left out by a
condition of the rule. The JSON report therefore lists the unjudged ones under
`abstentions`, with the reason and count. Reconstructing them from findings was
rejected: healthy subjects and excluded ones leave no finding. As findings they
would get a severity and a place in the baseline without stating anything bad.
