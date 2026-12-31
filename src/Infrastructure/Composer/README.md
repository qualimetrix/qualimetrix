# Analysed Composer installation

## Classmap discovery

`ClassmapExpansion` keeps native directory matches in declaration order and
preserves unmatched masks. Composer prefers an existing literal file or
directory, even if its name contains `*`. `ClassmapGlobCoverage` checks
ordinary star masks one component at a time, including literal suffixes.
An inaccessible branch, a mismatch or unsupported syntax leaves the affected
autoload section incomplete. This does not invalidate the other section.
Even a verified expansion cannot authorize later snapshot reuse.

## Current snapshot checks

`Observation\InstallObservation::matches()` takes the
live project root and ordered absolute path strings used by `pointAt()`, the
validated `InstallEvidence`, the verified graph spelling tape and the current
`InstallLimits`. It returns `true` for a match, `false` for a change or an
ineligible proof, and `null` when inspection was inconclusive.
Insufficient parser memory makes the check inconclusive unless a metadata
probe already proved a change. Exceeding a configured input limit still
precludes reuse.

Call it only after the snapshot reader has verified graph replay, assignment
questions and complete consumption of the closed installation. Pass
`graph->input->lookups` from that replay, including misses and later spellings.
The installation's `demands` then supplies the verified architecture questions.
The caller checks source eligibility, build and capture-limit compatibility
before invoking Composer. The installation evidence does not encode the
capture limits.

`open()` and `matches()` accept an optional final `protect` callback. Pass
the same invocation-local callback to both. It receives the device and inode
as two integers for each identified regular input before reading, including
isolated declarations, parent lookups and sealing probes. Manifest preflight
also checks for an existing sibling `composer.lock`. Repeated observations
can report the same identity. Keep identities through publication and cleanup,
even when a pass fails. Protection starts at discovery; it cannot undo earlier
writes. No callback or file identity is stored in snapshot evidence.

`DeclaredParentReader` is the Console anchor. `Observation\InstallObservation`
builds an independent manifest reader and map for the check. The bounded
reader can establish its own project identity; a copy inheriting another
reader's inputs cannot. Live manifests determine root discovery, vendor
locations and mappings. Stored paths are comparison data only.

`InstallQuestions` feeds the two tapes to the existing reference reader,
checking exact names, spelling answers, placements, lengths, digests and
declaration facts. The reference reader caches repeated questions within
that check only. Unrelated ordinary placement probes in a capture do not
authorize further reads. `InstallFreshness` compares ordered roots and
mappings plus metadata fingerprints and absences. Sealing probes the lock,
installed packages and generated classmap even without a declaration lookup.
Metadata probe order can differ between a lazy read and a sealing read.

Composer inputs are checked by content on every pass. A glob expansion
cannot prove complete discovery and always requires refresh. Inspection
uses the existing per-pass budgets and filesystem race limitations in the
[observation lifecycle](../README.md#composer-declaration-observations).

## Who owns a class name

`Origin\PackageClassNames` tells project classes from package classes by where the
file really lies (`ComposerAutoloadMap::placeOf()`): the analysed paths make it one of
the project, the install directory of a package one of the package, and the nearer of
the two decides. Without a file the longest declared PSR-4 prefix does, project first
on a tie, so the answer covers classes nobody wrote yet. No file is opened.

For `architecture:test-policy` a second `DeclaredSupertypeReader` runs with `packagesOnly`
and reads the declarations of installed packages and of nobody else. The real path of the file decides: it has to
lie in the install directory of a package below `vendor`. A name does not suffice,
because PSR-4 looks for a class its package lacks under a shorter prefix of the
project. A package linked from outside `vendor` counts as code that is edited.

## Verification

Run `vendor/bin/phpunit tests/Infrastructure/Composer`. Keep both capture
and recheck coverage for new installation inputs. Check an unchanged tree,
a changed winner or miss, an unavailable input and an unchanged active
anchor. Fixed snapshot reads must never invoke this check.
