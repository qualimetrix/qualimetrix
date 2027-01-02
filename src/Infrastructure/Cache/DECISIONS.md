# Cache decisions

**Keep the reciprocal Cache and Contract references.** Snapshot locations
return the same clear outcome as the cache implementation. A second outcome
type would split the meaning of successful removal.

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**The cache lives outside the project.** The default is one directory per user,
shared by projects and worktrees. A cache in the checkout mixes generated data
with the code, and worktrees, workers and CI disagree about its owner. An explicit
directory inside the project is refused when it is used; an unusable default only
turns caching off with a warning. Accepted: a CI system that can cache only paths
inside the checkout cannot keep this one. With `/` as the project root the check
is skipped, because everything would be inside.

**An entry is untrusted input.** Only known parser classes are decoded, and a
defective entry costs one new parse, never a failed run. Do not return to
`igbinary`: its reader takes no list of allowed classes. Older formats are not
converted; parsing again is cheap.

**Trust is checked on the cache directory, not on its parents.** On POSIX systems
it must belong to the current user and give no write permission to group or
others. Whoever controls a parent can still replace it. This limit is accepted: do
not describe the check as protection of the whole path.

**The size limit is a target, not a quota.** Each run that uses the cache cleans a
sixteenth of it, so that no run pays for a full sweep. Until all parts had their
turn the cache can be larger, and the newest entry of a part stays even if it is
too large alone.

**`--clear-cache` removes the syntax tree entries and the unpinned snapshots of
every project that shares the directory.** Syntax tree entries are keyed by
content and do not know their project. Files qmx does not own are kept. If one
of them holds a cache directory in place, the command reports a failure, since
"cleared" would be untrue.

## Snapshots

**Keep fixed questions on a separate acquisition path.** Hashing the whole
image on each lookup costs time even for a single row. A valid same-size
edit can change an answer undetected. Defaulting to strict reads keeps
this trade-off out of validation, export, comparison and live reuse.

**Only confirmed damage can authorize a live refresh.** On read, invalid stored
bytes, malformed rows and SQLite primary codes CORRUPT and NOTADB raise
`UnexpectedValueException`. Unknown engine errors, resource limits and
I/O failures stay operational: another analysis could fail the same way.
During transfer even a corrupt private candidate is a write failure.
Classify native operations alone so producer exceptions retain their meaning.

**One traversal owns one statement.** A decoder can fail while another
iterator still needs the same private copy. Closing the connection would
invalidate both. A bound generator closure can retain the session after
unwinding, so expose a method generator to the decoder.

**Keep the SQLite catalog on one page.** PHP SQLite3 exposes no per-connection
parser limits. Check the packed catalog cells against the exact table and index
definitions before opening the image. Schema changes must still fit this page.

**Maintain the ranking index during insertion.** Building it from the whole
table at commit can require a full in-memory sort with `temp_store=MEMORY`.
The searchable column has no type affinity so integer and real values stay
distinct. The binary float carries the original sign of zero.

**Give SQLite a private name for the selected file.** A verified hard link
survives pruning and keeps unrelated journals out of read-only queries.
It shares the published bytes. SQLite locks cannot prevent external writes.
Strict reads and readers unable to link use a private copy from the held
handle. A killed process can leave private scratch for the OS.

**A snapshot file is finished first and then published by a hard link under a new name.** Publication never replaces an earlier file, and a reader never sees half of one. A journal or a recovery step was rejected: a crash can leave only a temporary name, which the age cleanup removes. The accepted price: a file system without hard links cannot store snapshots.

**The snapshot store has no total size limit.** Each project keeps its own short history, cleaned by age and count. A shared quota was rejected, because every write would have to inspect the other projects.

**The cache root may be reached through a trusted link; links inside the snapshot directory are refused.** Refusing a linked root made the answer depend on how the directory was written, while the AST cache accepted the same directory.
