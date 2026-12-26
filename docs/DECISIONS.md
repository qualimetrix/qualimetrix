# Repository decisions

Rules in force for the whole repository, each with its reason and the
alternatives already rejected. How to keep this file and the ones beside the
modules: [module documentation](internal/MODULE_DOCS.md).

## Documentation

**Decisions live beside the code they govern and describe only the present.**
Numbered records changed each other without notice, so an old one still claimed to be
in force. Having no written reasons was rejected too: agents then derived "why" from
the code, but had to read more.

**Module documents stay short.** In trials a longer text did not help agents find the
files to change, and it costs upkeep. Add a line only for a mistake it prevents.

## Product

**These ideas were rejected.** Verdicts over stored run history differ between
machines; compare two revisions. Rules as PHP plugins need a stable internal API and
run foreign code. Feature envy and unused variables give too many false positives in
PHP. CRAP needs coverage data. A computed metric expresses cyclomatic density.
Authorship maps describe people. An MCP server adds nothing for an agent with a
terminal.

**A new chart must answer a question the report cannot.** A graph of a whole project
is unreadable.

## Layout

**A directory is named for its subject, not for the role of its classes.** Under role
directories such as `Rules` and `Metrics` one capability changed in several places at
once. Slicing only "large enough" features by subject was rejected: it reopens the
question for every feature.

**If only a dependency rule explains where a type stands, the layout is wrong, not
the rule.** Many readers do not make a contract neutral either: it stays with the
module that promises the behaviour.

**A child directory does not import the operation that uses it.** Put the facts
both need below them, or keep the operation whole. Otherwise the split cuts one
operation in two and creates a namespace cycle. Two known ones remain and are not a
pattern to copy: Architecture `Layer` with `Layer\ClassContext`, and Baseline
`Contract` with `Contract\Entry`.

**A split is not a way to lower namespace coupling.** The metric counts namespaces at
the far end, so a finer split raises the value of every reader without any new
dependency between classes. Merging two subjects, or adding an interface with one
implementation, to improve distance or instability is rejected as well. Keep a finite
ceiling instead.

## Module boundaries

**Run state belongs to one capability and one run.** A shared context object, a
general runtime store and a universal phase port were rejected: they carry the state
of one feature through all the others and hide who depends on it.

**The manifest is the authority on imports; the layers in `qmx.architecture.yaml`
are derived from it.** One permitted edge between two layers admits every import
between them, while the manifest names the exact type and its reader. Rejected: a
second tool such as deptrac beside our own rule, because each missed edges the other
caught; wildcard owners, because a new sibling would join without a decision.

**The container reaches a private class through an exact binding in the
manifest.** Publishing the class as a contract for the container's sake would open it
to everybody.

## Self-analysis

**The ratchet is for warnings; an error is to be refactored.** Accepting an error
says that a serious design problem is normal. Error entries still in
`qmx-baseline.json` are debt, not precedent.

**The module that owns the subject of a ratchet entry owns the entry. It closes when
a complete `src/` run without the baseline no longer reports it.** Two entries belong
to navigation namespaces, which own nothing: Snapshot answers for the coupling health
of `Analysis`, DependencyModel for that of `Analysis\Evidence`.

**A coupling exception for a popular contract names one exact subject, and its
incoming count alone must reach the warning limit.** Coupling counts both directions
together, so the exception also hides later outgoing growth. This cost is accepted for
vocabulary that many modules must read, never for executable code in `Contract`.

**A maintainability ceiling on a container namespace is a limit of the metric.** The
value reflects the number of registrations, not methods that are hard to maintain.

## Tools and tests

**The tool that builds the phar has no `composer.json` of its own.** It would be
another install and another development root to maintain; `scripts/build-phar.sh`
pins the tool instead.

**The requirement checker of the phar is off in `box.json`.** It ignores version ranges
and would refuse to start wherever the Redis extension is loaded. `bin/qmx` checks the
PHP version.

**Tests enter an empty private directory from a PHPUnit extension, not from
`tests/bootstrap.php`.** From the repository root a test can depend on the checkout
unnoticed, and PHPUnit resolves relative arguments only after the bootstrap. Data
providers run earlier and are not covered.
