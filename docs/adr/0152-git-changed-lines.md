# 0152. Verify changed lines against the analysed source

**Date:** 2026-12-20
**Status:** Accepted

## Context

Git report scope filters a run over the working files. The index can contain
only part of a change, and the right commit of a range can be unrelated to
the current checkout. Looking up added line numbers in the working file can
therefore mark a different dependency. A baseline can also promote several
sites at once when only one site changed.

## Decision

Freeze the ordinary name-status listing and pin commit operands before
collection. Keep the existing file and namespace selection semantics.
Request extra patch evidence only for formats that publish changed lines.

For literal `HEAD`, use one private copy of the index across all observations.
Git can refresh the repository index after a timestamp-only change even
with optional locks disabled. Disabling automatic refresh also changes the
listing: Git can report an unchanged file as modified. Preserve Git's own
filtering and prevent refresh by reserving the private lock. Resolve the
index from the listing directory and round its timestamp down to seconds
so Git rechecks potentially simultaneous edits. This costs one path probe
and temporary space proportional to the index. Git may still update the
timestamps of shared split-index files. Abrupt termination can leave a
private directory behind.
Use raw names and modes alongside full object IDs and zero-context hunks.
Stream bodies without retaining source lines. Treat line attribution as
optional when Git cannot supply an unambiguous right side.

A global patch pays for every changed line in unrelated files. Restrict
the patch to PHP destinations and their paired sources. When an addition,
copy or rename can participate in rename detection, establish the pairs
with a repository-wide raw `-M` diff first. A scoped diff alone can turn
a rename into an addition or select a different source. Reject conflicting
pairs, including changes in similarity score. A raw working-tree diff can
omit the right ID: the patch then fixes that version at the later read.
An independent movement observation must already have its own versions.

Git also matches descendants of a literal path. When either rename operand
is a directory on the opposite side, this can pull a whole unrelated tree
into the patch. Give every selected name a root-relative literal pathspec.
Exclude the corresponding directory with a trailing slash only for leaves:
Git applies exclusions after all positive matches, so excluding an ancestor
would lose a selected rename operand. Sort names with the slash appended
in byte order. A prefix then needs only one comparison with its successor
to detect a selected descendant, even with punctuation in sibling names.

Choose the command before the single patch read. If encoding exceeds
64 KiB for the full argument vector, keep the original literal scope with
`--literal-pathspecs`. This preserves the previous capacity for large sets
of unrelated paths. Only an original path list over 64 KiB requires a
global patch. Both limits include terminators and argument pointers.

The physical records carry both repository names, modes and versions.
Keep them independent of project-relative name-status translation: a
rename crossing the project boundary can lose one side during translation.
The raw parser, patch reader and comparison share these two concrete
values. Their stability is intentional; the pair falls below the minimum
namespace size for the distance rule.

Run passes a per-file version expectation to the processor that actually
reads the source, including on a cache hit. The final successful attempt
owns the match. A second reader supplying positions, such as duplication
detection, reports the published path and bytes through a callback. Run
alone retains the verdict and revokes it on a mismatch or failed read.
An independent result merge drops the matches.
Git owns the object format; Run only transports and checks expectations.
Worker probes and tasks share processor settings. Bind the expectation
to each task separately: a reused processor must never retain the previous
file's expected version or require a new cache entry for every blob.

After baseline judgement and Git projection, intersect eligible paths and
matching versions. Only the precise primary location can establish a mark.
Keep this lookup separate from findings and occurrence identities so the
same measurement retains its severity, debt, rank and baseline outcome.

## Consequences

Overlapping selections can still read unrelated descendants of a selected
ancestor. Literal fallback can read trees under any selected name, and a
global patch reads all changes. The raw pairing pass stays repository-wide.

Partial staging, line-ending conversion, binary patches and ambiguous
observations can leave a file without marks. An edit that only reformats
code can produce a mark. Determining whether an issue was introduced would
require a separate comparison of analysed revisions. The captured listing
and supplementary reads do not constitute an atomic snapshot of Git and
the working tree.

Removing the marker requires no baseline, AST cache or configuration
migration. Consumers of JSON must accept records without `changed`.
