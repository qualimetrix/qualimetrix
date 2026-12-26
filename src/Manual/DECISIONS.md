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

**An address is written below its heading, not derived from it.** Headings are
prose and change; the names of rules and keys are what a finding or an error
shows. A registry apart from the texts was rejected: a moved section would leave
it behind silently. `ManualAddressesTest` holds the addresses against the
registries of the product.

**The catalog is optional, and a name in several catalogs opens none.** A reader
has a name from the output and often not its kind. Picking a catalog for them
would hide the other entry.

**A miss lists close entries and never opens one.** A similar article could pass
for the answer. An entry that certainly covers the name is opened, and the answer
says so: for the end of a single key, such as `exposes`; for a key of `architecture` inside a view; for a key below one that
has an entry, but without `config` not below a root key, whose name a rule group
may share; for a name below one that also has
the address `name.*`, because projects define such names themselves; for an aggregate
of a metric key; and for the name of a rule asked for in `metric`.

**`metric` holds only the keys without an entry in `rule`.** A key and a rule often
share a name. In both catalogs, `complexity.ccn` would open neither.

**An option is found by its heading or table row, unlike every other name.**
Addresses would turn each option into an article of its own and clash with
configuration keys. A heading opens and names the rows elsewhere; without a heading, rows in several
sections are listed. `--force` and `--group-by` mean something else in each. Only a name written with dashes
opens an option; without them it could be a key or an ordinary word, and the option
comes first among the close entries.

**Long entries are cut at subheadings, not into numbered pages.** "Page 2" does not
say what is in it, and its borders move with every edit.

**The texts are the only source of an entry.** `man` does not add defaults or
options from the rule registry: the website prints the same page, and two sources
in one entry could contradict each other. Tests hold against the code: rule names,
options, the formulas of the health scores, and the default limits in the
reference, in the rules index and in some tables of the rule pages. Other tables
of limits on the rule pages, and limits in prose, are not held.

**`qmx man` reads nothing of the project.** It is needed most when `qmx.yaml` is
broken.
