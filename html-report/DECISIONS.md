# HTML report decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**The report is one file that needs no network.** It is attached to CI runs, sent
to colleagues and opened in closed networks. A page served by a running process
and scripts loaded from a CDN were rejected for that reason. The file grows with
the analysed project, which is accepted.

**The built bundles are committed.** PHP reads them when it renders a report, so a
user of the tool needs no Node.js. Building them during installation would add
that requirement. The price: a change under `src/` has no effect on the report
until `composer build:js` has run.

**The charts are built from D3 modules, not from a ready-made chart library.**
Such a library was rejected as much larger and harder to adapt for the treemap,
and its size would be paid in every report.

**The viewer lives outside the PHP source root, as one directory.** `src/` holds
code that Composer autoloads; an npm project there is an exception every tool that
walks the tree has to learn. Leaving only the HTML, CSS and bundles in
`src/Reporting/` was rejected, because one change to the viewer would then touch
two places. Moving it under `tests/` was rejected because it is not a test and
that directory is not part of the package, so installed copies would lose the
format.

**The directory is named for what it produces.** `frontend/` or `assets/` would
name a technology or a role and attract unrelated files.
