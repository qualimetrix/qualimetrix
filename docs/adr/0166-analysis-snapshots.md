# 0166. Immutable analysis snapshots

**Date:** 2026-12-23
**Status:** Accepted

## Context

A graph export loses physical occurrences and assignment evidence. Repeating
analysis after an edit cannot reproduce the previous project. A snapshot
needs the evidence of one run, including incomplete coverage, independently
of current configuration and installed packages.

## Decision

Use the observation boundary in [ADR 0165](0165-detached-observation.md).
For the inspection workflow in [ADR 0079](0079-a-criterion-the-run-cannot-answer-is-undecidable.md)
and [ADR 0103](0103-layer-policy-declaration-evidence-and-selection.md),
`snapshot:views:assignment` replaces `debug:layer-assignment`. The rules for
uncertainty and policy selection remain in force.
Live export uses full analysis preflight, retiring the graph-only profile
in [ADR 0089](0089-composer-manifest-facts-and-project-scope-reasons.md).
Write the reconciled source outcomes after inspection, before rules. Only
the accepted graph and assignments can complete the document. Each owner
encodes its own facts. Preserve declarations before template expansion
as well as the concrete layers, so changes to an empty template remain visible.

Keep a single versioned JSON Lines file in the user's private cache, keyed
by canonical project root. Explicit CLI location wins for both creation and
fixed reads. Loading project YAML just to locate a file would make historic
reads depend on today's checkout. Scope identity includes ordered selection
inputs and the configuration fingerprint. A random suffix distinguishes
identical runs within the same UTC minute.

Seal the file before taking the project lock. Assign the next retained order
and link the complete file exclusively. A failed write reports an error and
discards its private name when possible. No earlier file is replaced. A
crash can leave a temporary name, including a second link after publication.
This does not require an additional journal or a recovery service.
The store has no global quota, reservations, cross-project admission scan,
quarantine or archive protocol. After publication, creation returns the
summary of the accepted facts directly. Reopening the file would duplicate
validation and could refuse a successful publication when the analysis
still occupies most of the PHP heap.

## Consequences

The latest compatible publication in the requested scope is the sole
current candidate. A verified change permits one new analysis. An
inconclusive inspection refuses reuse. The source walk and installation
checks use live roots; recorded paths never direct filesystem access.
Fast source checks trust identity, size and mtime. Verification reads the
content even when those fields agree. Neither mode freezes the checkout.

Keep pins across builds. Count successful publications for retention,
even when the body later becomes unreadable. Check terminal metadata and
the selected inode before removal. Automatic trim and project age cleanup
run after publication; explicit clearing visits managed projects one at a
time. Unverifiable metadata cannot authorize removal. When storage cannot
be inspected, a regular output file may be a history file unless its own
facts exclude that; see [below](#query-and-export-cutover).

Accept a cache root behind a symbolic link that [ADR 0096](0096-file-target-claims.md)
trusts, and address storage by its physical path. Refusing the link made the
answer depend on the directory's spelling, while the AST cache accepted it.
Links inside the reserved subtree still refuse.

Fixed reads require the original root, matching cache and compatible tool.
Validate the file as data before answering. A digest detects corruption
but does not authenticate the producer. Keep private evidence out of user
reports and never let a stored answer decide a check. Filesystems without
hard links cannot publish. Atomic visibility does not promise survival of
media loss or a power failure.

Verification replays template expansion against stored contexts, including
regular expressions. Require the same parser and tool references, PHP and
PCRE versions and `short_open_tag` setting for a fixed read. This deliberately
trades portability across patch upgrades for consistent interpretation.
Pins survive cleanup even when this build cannot read their bodies.

The 512 MiB file and 64 KiB line limits bound serialized data. Scope inputs
are separate ordered rows. On each read the cache also checks allocated PHP
memory growth, capped at 512 MiB, reserving at least 8 MiB and a quarter of
available finite memory for array growth and verification. This detects
accumulating small records; it cannot guarantee that an individual allocation
or subsequent graph operation will fit. The capture counters measure repeated
algorithm work, including comparisons, independently of allocated memory.

## Query and export cutover

The same selection carries either a verified document or the accepted
observation from a refresh. This avoids rereading the file after publication
and lets a query succeed even when a later writer has already pruned it.
Diff opens both operands together. Readers keep the open descriptors while
validating and comparing them outside the project lock.

The old graph-only run skipped finding configuration. Live export now
validates the same configuration as capture, so an invalid selector or
computed expression prevents export. DOT retains the ordinary dependency
projection. JSON includes individual occurrences, implicit dependencies
and isolated declarations. Neither format exposes private discovery or
installation evidence. Name lookup uses PHP casing rules for classes and
exact names for views. Assignment reports observed membership regardless
of whether a rule would publish a finding.

Only explicit shared cache clearing inspects other project histories for
output aliases. When the working directory is unresolved or inspection
is incomplete, a regular process stream carries an answer or diagnostic only
if its facts at the start of the invocation exclude history. Snapshots and
their temporary siblings are created with mode 0600 or stricter, so a file
that group or others may access is not one. An empty file, such as the
project lock, has no bytes to protect. Without an override or a user cache
directory the run has no history to inspect, and nothing is closed. A blanket ban hid
the reason of ordinary refusals from every shell redirection. A nonempty
private file stays closed, so appending to one can still leave only the exit
status; the mode evidence also misses a history file whose mode the user
widened. Pipes and terminals remain available. A list or maintenance pass limits retained
terminal bytes to 16 MiB and checks for 8 MiB of memory headroom. The
directory listing itself still scales with the number of names. A failed
maintenance pass preserves the published file and the analysis verdict.

This amends [ADR 0096](0096-file-target-claims.md). A failed configuration
load can leave no document from which to recover the files already read.
The loader therefore reports physical identities before parsing, including
imports and diagnostic dist reads. The Composer stage reports the manifest
before later stages run. The same invocation protects live installation
inputs discovered after claim. Check held descriptors at each write and
the original replacement destination before commit; a descriptor number
may already refer to another file. Bytes written before discovery remain.

## Self-analysis

The history commands have a distinct lifecycle from the capture adapter.
The loader still names each command so discovery can run without building
the container. The DI entry point binds the assignment codec; the public
interface keeps the Architecture contract zone independent of implementation.
The record reader reuses the live allow and expansion language. Reimplementing
those rules to reduce the dependency count would create two policy models.
Closed replay adds the graph and external ancestry contracts to assignment
verification. Sharing the live budget, tuple extractor and ancestry answers
avoids diverging checks. Console depends on the environment and refusal
contracts to preserve cancellation and publication state, and on cache
location during early diagnostics. These additional dependencies account
for the adjusted LayerAssignment, Snapshot and History namespace ceilings.
Roster depends on Configuration's writer set to verify installed sources
using the same origin descriptions and membership rules as live selection.
This accounts for one additional namespace and one outgoing type.

Freshness adds Run's discovery and source readers and Composer's cold
declaration checks. The narrower dependency facts contract keeps the
verification pass independent of metric indexes. Cache uses Core resolution
for absence and removal; automatic publication uses the existing result
and diagnostic lifetimes. These links account for the observation, source,
root, resolution and publication namespace changes. The Automatic and
History adapters share the session while keeping distinct refusal rules.
The obsolete Snapshot instability entry is removed. Revisit Composer's
observation distance below 0.50 along with the other owner ceilings.

The class ceilings bound the current inbound readers of shared identities,
path checks, diagnostics and measured facts, the transitive rank of warning
capture and name folding, and the outward dependencies of the command and
codec adapters. No
class or method is added to the warning baseline.

The owners of the touched namespaces retain their warning ceilings. Run
owns collection, observation, coverage and roster; Architecture owns layer,
view, context and assignment. Cache owns its root judgement, Console owns
preflight, publication, refusal and history delivery, and Core owns target
resolution and publication. Recheck at command cutover and remove each
entry when a full analysis without the baseline measures namespace CBO
below 16, distance below 0.50 or instability below 0.90 respectively.
Snapshot and DependencyModel retain the Analysis and Evidence coupling
floors until health reaches 50. The new readers keep private source
selection, external installation and file publication in their existing
owners; combining them to improve aggregate scores would cross those
boundaries.

At cutover the loader and container enumerate thirteen commands explicitly.
Splitting the registrations by operation keeps their setup readable; hiding
the list behind discovery would lose the exact binding checks. The higher
class ceilings count these bindings, the readers of shared occurrences and
byte framing, and the adapters that own output until cleanup. Console keeps
the namespace CBO ceilings for shared selection, history, automatic
input protection and export documents until each falls below 16. The
export document adapter now owns DOT selector validation alongside JSON
and text delivery; it owns the instability ceiling until it falls below 0.90. Snapshot owns
Storage CBO until below 16, Views distance until below 0.50 and Diff
maintainability until at least 50. Diff compares physical multisets and
ordered policy separately; combining the two would lose their distinct
identity and ordering rules. The retired analyzer, layer command and
unused publication ceilings leave the baseline in the same change.
