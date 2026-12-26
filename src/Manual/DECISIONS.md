# Manual decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**The texts live in `manual/`, apart from the website and from this module.** The
website and the product publish the same texts, and the site generator can change
without touching them. The website reaches them through directory links. A copy
in each place was rejected: the copies would differ within weeks.

**The texts keep the syntax of MkDocs Material extensions.** Another dialect gives
a reader nothing today, and a short list of extensions keeps a later conversion
mechanical. The list is in the [documentation guide](../../website/CONTRIBUTING_DOCS.md).
Foreign syntax is not refused: unknown markdown is ordinary text, so such a check
could never be complete.

**This is a module of its own, not a part of Console.** Page structure, compact
rendering and anchors serve the site build as well as the command line, and
survive the removal of either. Inside Console, building the site would depend on a
delivery adapter. Addresses of the website, its navigation and the check of
`llms.txt` belong to the site and live in `scripts/manual-publication/`.

**Anchors are computed on the whole page, before anything is left out.** An
authored link names an anchor of the website, which numbers repeated headings
over the full page. Numbering the compact text would send the link to another
section.
