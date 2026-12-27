# Git decisions

**Keep Git and Comparison mutually dependent.** The client supplies comparison
endpoints and both share the same scope refusal so callers can distinguish
an invalid selection from an empty diff.

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**A line counts as changed only if the analysed bytes are the version Git
described.** The index can hold part of a change, and a range can end at a commit
that is not checked out. Line numbers from the diff alone would then mark other
code. Missing or contradictory line evidence removes the mark, never the finding,
and does not fail the run. Accepted: partly staged files, converted line endings
and binary patches can stay without marks.

**With the scope `git:HEAD`, Git reads a private copy of the index.** `git diff`
can rewrite the repository index after a mere timestamp change, even with
`GIT_OPTIONAL_LOCKS=0`. Switching the refresh off was rejected: Git then lists
unchanged files as modified. The copy has its lock already taken, so Git filters
correctly and cannot save. Accepted: temporary space for the index, a directory
left behind by a killed process, and possible timestamp updates of shared
split-index files.

**Renames are paired over the whole repository before the patch is narrowed.** A
diff limited to the selected files can show a rename as an addition or choose
another source. When movement is not compared and no file was added, copied or
renamed, this extra pass is skipped.

**The patch covers selected files, and may read more.** A patch of the whole
repository would pay for every unrelated change. The path list has a size limit;
above it the arguments become less exact and finally cover everything. What was
read in excess is ignored. The form is chosen before Git starts, so a failed patch
is not requested a second time.

**The reads are not one snapshot.** Commits are pinned, but the working tree can
change between two calls. For this reason observations are compared with each
other and with the analysed bytes; do not trust a later read by itself.
