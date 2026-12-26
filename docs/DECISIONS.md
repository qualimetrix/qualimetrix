# Repository decisions

Rules in force for the whole repository, each with its reason and the
alternatives already rejected. How to keep this file and the ones beside the
modules: [module documentation](internal/MODULE_DOCS.md).

## Documentation

**Decisions live beside the code they govern and describe only the present.** A
numbered series of records was kept before. Records changed each other without
notice, so an old one still claimed to be in force; learning one rule could take
up to ten of them. A single text per module is rewritten in place, and Git keeps
the history. Dropping written reasons altogether was rejected: in a trial on one
module without documents, agents still answered "why" from the code, but had to
read more.

**Module documents stay short, and they do not promise faster search.** In
trials agents found the files to change about equally well with long and with
short documents, and, on the one module tried, without any. The longer text
showed no benefit and costs upkeep, so add a line only for a mistake it
prevents.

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

**A directory is named for its subject, not for the role of its classes.** The
former `Rules` and `Metrics` directories held classes that shared only a base
type, so one capability changed in several places at once. Rejected: slicing only
"large enough" features by subject and leaving the rest in layers. The checklist
for "large enough" reopened the question for every feature and said nothing about
directories that already existed.

**If only a dependency rule explains where a type stands, the layout is wrong, not
the rule.** Many readers do not make a contract neutral either: it stays with the
module that promises the behaviour. Core takes a type only when no module is its
natural owner.

**A child directory does not import the operation that uses it.** Put the facts
both need below them, or keep the operation whole. A split that breaks this only
cuts one operation in two and creates a namespace cycle. Two known ones remain
and are not a pattern to copy: Architecture `Layer` with `Layer\ClassContext`,
and Baseline `Contract` with `Contract\Entry`.

**A split is not a way to lower namespace coupling.** The metric counts
namespaces at the far end, so a finer split raises the value of every reader
without giving any class a new dependency. Merging two subjects, or adding an
interface with only one implementation, to improve distance or instability is
rejected for the same reason. Keep a finite ceiling instead.

## Module boundaries

**Run state belongs to one capability and one run.** There is no shared context
object, general runtime store or universal phase port. Earlier holders of this
kind carried the state of one feature through all the others and hid who depended
on it. A port belongs to its consumer and covers one need.

**The manifest is the authority on imports; the layers in `qmx.architecture.yaml`
are derived from it.** Layers work per owner: one permitted edge between two
owners admits every import between them. The manifest names the exact type and its
reader. Rejected: a second tool such as deptrac beside our own rule, because the
two overlapped and each missed edges the other caught; wildcard owners, because a
new sibling would join without a decision.

**The container reaches a private class through an exact binding in the
manifest.** The binding names one source, one target and the container operation.
Publishing the class as a contract for the container's sake would open it to
everybody.

## Self-analysis

**The ratchet is for warnings; an error is to be refactored.** Accepting an error
says that a serious design problem is normal. Error entries still in
`qmx-baseline.json` break this rule and are debt, not precedent.

**The owner of a ratchet entry is the module that owns its subject, and the
entry closes when a complete `src/` run without the baseline no longer reports
it.** A separate list of owners was not kept: it repeats what the subject
already says. Two entries belong to navigation namespaces, which own nothing:
Snapshot answers for the coupling health of `Analysis`, DependencyModel for that
of `Analysis\Evidence`.

**An exception for a popular contract names one exact subject and one channel, and
it hides more than popularity.** For class coupling the incoming count alone must
reach the warning limit. Coupling counts incoming and outgoing
dependencies together, so the exception also hides later outgoing growth of that
subject. This cost is accepted for vocabulary that many modules must read, never
for executable code that happens to stand in `Contract`.

**A maintainability ceiling on a container namespace is a limit of the metric.**
The namespace value reflects the volume of registrations; it does not say that
the configurator's methods are hard to maintain.

## Tools and tests

**The tool that builds the phar stays out of the project's dependencies.** Its version
and checksum are pinned in `scripts/build-phar.sh`. A separate `composer.json` for it
was rejected: another install and another development root to maintain. Its requirement
checker is off in `box.json`: it ignores version ranges and would refuse to start
wherever the Redis extension is loaded. `bin/qmx` checks the PHP version instead.

**Tests start in an empty private directory, entered after PHPUnit has read its
arguments.** Started from the repository root, a test can depend on the checkout
without anyone noticing. Changing the directory in `tests/bootstrap.php` was
rejected, because PHPUnit resolves relative arguments later. Data providers run
earlier and are therefore not covered.
