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
An oversized path list uses one unrestricted patch.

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

Partial staging, line-ending conversion, binary patches and ambiguous
observations can leave a file without marks. An edit that only reformats
code can produce a mark. Determining whether an issue was introduced would
require a separate comparison of analysed revisions. The captured listing
and supplementary reads do not constitute an atomic snapshot of Git and
the working tree.

Removing the marker requires no baseline, AST cache or configuration
migration. Consumers of JSON must accept records without `changed`.
