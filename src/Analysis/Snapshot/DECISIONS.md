# Snapshot decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## What is saved

**Metric joins use direct occurrences from the same saved run.** Traversal
can add implementations and omit type hints. It cannot reconstruct how
many physical sites a marked direction has or which declaration made
each reference. A duplicated logical target has no unique recipient for
incoming consumers, but still has one logical assignment for direction tests.

**Format builds the selection summary for both fresh and loaded observations.**
The two representations store coverage differently. Mapping both beside the
publication keeps their fields consistent and leaves callers of storage with
only the summary array on `SnapshotSelection`.

**A snapshot comes from the ordinary analysis, the same one `check` runs.** A
lighter pass that builds only the graph was rejected: it loses the individual
places of each dependency, the layer assignments and the coverage, and it would
accept a configuration that `check` refuses.

**An analysis with unread files can be saved, and its answers say so.** Such a
snapshot is still useful as history.

**Saving never changes the verdict of `check`, and `check` never takes an answer
from a snapshot.** A failed write or a refused capture is a warning. A stored
answer that decided a check would make the verdict depend on the cache.

**After saving, the answer comes from memory, not from the new file.** Reading
the file back could fail on memory and refuse a publication that succeeded, and
another process may already have pruned the file.

## When a saved answer counts as current

**Only the newest snapshot of the same scope and build is considered.** If it is
missing, damaged or outdated, the question runs one new analysis, or fails under
`--no-refresh`. Searching further back for an older match was rejected: every
candidate would need a full read and check.

**If the check of the current files is inconclusive, the question fails.** It
does not start an analysis: files that change or cannot be read now would make
the new result just as doubtful.

**The normal check trusts identity, size and modification time of a source
file.** An edit that keeps all of them goes unnoticed; `--verify` reads the
contents. Reading everything on every question was rejected as the default for
its cost.

**The live project is found from the current directory, never from paths in the
file.** Recorded paths are compared, not opened.

## Reading an old snapshot

**A snapshot named by its ID is read without the current code, configuration or
packages.** Therefore its storage is chosen by `--cache-dir` or the user cache
directory, not by `cache.dir` in the YAML file: today's configuration must not
decide whether yesterday's analysis can be found.

**It needs the same tool build, PHP version, PCRE version and `short_open_tag`
setting.** Deep validation replays
template expansion, including regular expressions, and must reach the same
answer. Reading across versions was given up for this. There is no conversion of
older files; create a new snapshot.

**Ordinary fixed questions trust the published body.** Publication verifies
the candidate once. Repeating the full checksum for each question makes
even a summary pay for every byte. Keep the terminal checksum, identity,
schema and consumed-record checks. A plausible altered value may escape
detection. Validation, exportable selections, comparison and live reuse
still verify the body. The checksum cannot authenticate its author.

**A series of questions shares one held version.** Drop the cached graph
and views when the callback exits: a retained exception can hold the
reader through its trace arguments. PHP can independently retain arguments
of a failing query. Keep export cursors on the strict selection path.

**Use recorded answers for ordinary questions.** Repeating template expansion
and evaluating the full assignment matrix on every lookup costs almost as
much as deep replay. Creation verifies the candidate against the accepted
attempt. Ordinary reads check the relations they consume. A consistent
rewrite may require independent validation to detect.

**One selection owns one held copy.** Reopening a filename for another
cursor could change the answer after pruning or concurrent publication.
A failed traversal closes its own cursor. Only failures before handoff may
turn confirmed damage into a refresh reason.

**Keep the terminal outside the database image.** History protection and
cache clearing need the metadata even when the PHP runtime lacks SQLite.
The terminal covers framing and payload so an altered length fails verification.

**Keep one heap allowance through image verification.** Decoded records stay
live while the graph and its contexts are rebuilt. Recalculating the reserve
after the last row spends part of it twice. A memory refusal says nothing
about the stored facts and cannot authorize a refresh.

## History

**Automatic cleanup, prune and clear never remove a pinned snapshot.** This
includes pins that the current build cannot read.

**Retention counts publications, not readable contents.** Cleanup checks the
last line of each file and does not restore the analysis. A file whose last line
cannot be verified is skipped and reported, since unclear data gives no right to
delete it.

**A failed cleanup is a warning.** The new snapshot is already published and
stays valid.
