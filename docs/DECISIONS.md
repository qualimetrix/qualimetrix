# Repository decisions

Rules in force for the whole repository, each with its reason and the alternatives
already rejected. How to keep this file and the ones beside the modules: [module
documentation](internal/MODULE_DOCS.md).

## Documentation

**Decisions live beside the code they govern and describe only the present.** Numbered
records changed each other without notice, so an old one still claimed to be in force.
Having no written reasons was rejected too: agents then derived "why" from the code,
but had to read more.

**Module documents stay short.** In trials a longer text did not help agents find the
files to change, and it costs upkeep.

## Product

**These ideas were rejected.** Verdicts over stored run history differ between
machines; compare two revisions. Rules as PHP plugins need a stable internal API and
run foreign code. Feature envy and unused variables give too many false positives in
PHP. CRAP needs coverage data. A computed metric expresses cyclomatic density of a
class or namespace. Authorship maps describe people. An MCP server adds nothing for an
agent with a terminal.

**A new chart must answer a question the existing reports do not.** A graph of a whole
project was rejected as unreadable.

## Layout

**A directory is named for its subject, not for the role of its classes.** Under role
directories such as `Rules` and `Metrics` one capability changed in several places at
once. Slicing only "large enough" features by subject was rejected: it reopens the
question for every feature.

**If only a dependency rule explains where a type stands, the layout is wrong, not the
rule.** Many readers do not make a contract neutral either: it stays with the module
that promises the behaviour.

**A child directory does not import the operation that uses it.** Put the facts both
need below them, or keep the operation whole. Otherwise the split cuts one operation
in two and creates a namespace cycle. The code still has many such pairs, for example
Finding `Contract` with `Contract\Channel`. They are not a pattern to copy.

**A split is not a way to lower namespace coupling.** The metric counts namespaces at
the far end, so a finer split raises the value of every reader that uses more than one
part, without any new dependency between classes. Merging two subjects, or adding an
interface with one implementation, to improve distance or instability is rejected as
well. When there is no real design problem to fix, keep a finite ceiling.

## Module boundaries

**Isolate a submodule when it has a boundary worth enforcing.** A distinct
responsibility can justify a directory. Add an internal access rule when a
specific dependency must stay one-way or siblings need a narrow API. Making
every directory a layer would turn routine file moves into policy changes.
An API shared inside one owner stays private to that owner unless explicitly
exported. Neither a `Contract/` path nor a DI registration grants access.

**Check membership separately from access.** In a finer QMX view, `refines`
checks containment, `allow` controls directions and `exposes` restricts targets.
An omitted class can escape all three in a partial view. Verify a permitted
edge, a forbidden one and a deliberately missing assignment. Check the actual
refusal reason: a forbidden direction can mask a missing access restriction.

**Run state belongs to one capability and one run.** A shared context object, a
general runtime store and a universal phase port were rejected: they carry the state
of one feature through all the others and hide who depends on it.

**QMX enforces the authored policy in `qmx.architecture.yaml` and `qmx.yaml`.**
An independent module needs an explicit owner. Classes and subnamespaces within
an admitted leaf inherit it. Shared parents enumerate their children so a new
peer cannot acquire another module's permissions. Direction and visibility are
separate decisions: every reader in an allowed owner may use the target's
public API. Tracking each reader separately made routine changes edit the
policy even when the boundary stayed the same.

**Public names are explicit.** A direct-child wildcard admits future types in
that namespace. Use `class(FQN)` where internal and public types coexist.
An exported type can be imported directly even when callers currently receive it
only through another contract. Review those transfers and stale permissions
when the contract changes. The independent `membership` view catches missing
API assignments; refinement alone says nothing about an unassigned child.

**DI has its own service vocabulary.** Granting service access in the ordinary
API would expose private implementations. Keep the two specific ComputedMetrics
caller restrictions. A name match cannot prove which configurator registered
a service, what operation it performed or how a string was resolved.

**Coverage applies to observed declarations and dependencies.** Review file
placement, duplicate names, excluded sources, unused imports, dynamic references
and suppressed findings separately. A second repository parser would have to
duplicate the product's resolution and recovery rules.

## Self-analysis

**Each populated namespace belongs to one owner.** A namespace split between
owners gives its coupling findings and cycle permissions no single maintainer.
The `namespaces` view refines `default` so that a split fails even when both
views assign every class. One owner can still span several namespaces.

**Judge namespace cycles separately from owner permissions.** Twelve new
cyclic components once passed unnoticed inside owners. The `default`
view keeps the owner policy. The `namespaces` view permits every
direction and checks cycles during ordinary analysis, without a second run.
Coverage fails outside the declared depths; extend the templates deliberately.
Three interleaved local `selfcheck:analysis` runs per configuration gave
medians of 40.9 s with owners alone and 40.2 s with both views at 512 MB.
Host load varied widely (25–48 s); the earlier trial added 4.6 s. Budget
for that extra work in every self-analysis, including the directive audit.

**Review each marked direction on a full graph including PHPDoc.** Group
declared classes by exact namespace. Within each cyclic component, minimize
backward directions over vertex orders, then the number of sites they carry.
Check that unmarked directions are acyclic and restoring each mark closes a
cycle. A mark also admits longer cycles through it; templates cannot detect
stale marks while both names still exist.

**Update exact marks when moving code.** A missing marked instance, an
empty template or exceeding the expansion budget can fail a harmless rename.
One new return direction can report many sites in a large component. Inspect
the cycle before changing permissions; a cycle mark never grants access in another view.

**The ratchet is for warnings; an error is to be refactored.** Accepting an error says
that a serious design problem is normal. Error entries still in `qmx-baseline.json`
are debt, not precedent.

**The module that owns the subject of a ratchet entry owns the entry. It closes when a
complete `src/` run without the baseline no longer reports it, under limits and
exceptions no looser than before.** Two entries belong to navigation namespaces, which
own nothing: Snapshot answers for the coupling health of `Analysis`, DependencyModel
for that of `Analysis\Evidence`.

**A `coupling.cbo` exception for a popular contract class names one exact subject, and
its incoming count alone must reach the warning limit.** Coupling counts both
directions together, so the exception also hides later outgoing growth. This cost is
accepted for vocabulary and base types that many modules must read, never for policy
or operations placed in `Contract`.

**A maintainability ceiling on a namespace of container configurators is a limit of
the metric.** The value reflects the number of registrations, not methods that are
hard to maintain. Compiler passes and guards are judged as ordinary code.

## Tools and tests

**Check test ownership and discovery against live inputs.** Generated tables
caused merge conflicts on unrelated branches. Test placement uses QMX owner
assignments for verified production claims. The occurrence guard queries PHPUnit live.
Reachability checks catch a lost test attribute, but deleting a case or a
provider row can still reduce coverage without a separate inventory diff.

**The tool that builds the phar has no `composer.json` of its own.** It would be
another install and another development root to maintain; `scripts/build-phar.sh` pins
the tool instead.

**The Docker image contains `qmx.phar` built inside Docker.** The same build
script and locked production dependencies keep the contents aligned with the
release archive; byte identity is unnecessary. Taking a CI artifact would
couple the jobs and prevent a standalone build from a checkout.

**Hook installation cannot validate paths on the host.** Even a known
container sees only its own filesystem and mounts. It cannot tell whether
Git on the host can execute the recorded path or a project-local fallback.
Refusing on container detection alone would reject working installations.

**The requirement checker of the phar is off in `box.json`.** It ignores version
ranges and would refuse to start wherever the Redis extension is loaded. `bin/qmx`
checks the PHP version only.

**Tests enter an empty private directory from a PHPUnit extension, not from
`tests/bootstrap.php`.** From the repository root a test can depend on the checkout
unnoticed, and PHPUnit resolves relative arguments only after the bootstrap. Data
providers run earlier and are not covered.
