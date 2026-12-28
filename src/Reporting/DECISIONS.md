# Reporting decisions

**Keep Reporting and Contract/Report mutually dependent.** The builder
supplies scope and the report carries the original selection. A parallel
selection model could describe different findings from those published.

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## What a report shows

**The default is a one-screen summary; details are asked for.** Rejected: a
separate format for AI agents, since the summary and JSON serve them; letter
grades, which are coarser than numbers; invented plain names for metrics, which
confuse experts and newcomers alike. Use the known abbreviation with an
explanation.

**Select and rank first, cut last.** A list with a limit is chosen from the full
set: findings by severity and then impact, top issues by impact alone, worst
classes and namespaces by score or density. Grouping comes after the cut.
Cutting earlier hid valid entries of a namespace or class that did not reach the
global top.

**`--namespace` includes file findings, `suppress_namespaces` does not remove
them.** A file can open several namespaces. Showing its finding under each of them
is harmless; hiding it because of one would also hide code of the others. Use
`suppress_paths` for a file.

**A changed-line mark is information only.** It does not alter severity, order,
debt or the baseline. It also does not say that the change caused the problem;
that would need a comparison of two analysed versions.

## What each format may carry

**Shared publication owns the representation consumed by formatters.**
Single-slot messages and detail rows share the accepted-level wording.
Structured records normalize numbers before encoding because HTML reads the
same values as JSON. Delaying conversion until JSON serialization would leave
non-finite values in the HTML tree.

**Formatters declare option keys privately within Reporting.** Only the registry
asks individual formatters which keys they read. Console consumes the combined
list, so the optional declaration interface belongs with format options and
adds no requirement to the public formatter port.

**Every run goes through the chosen formatter, also one with no files or only
failed files.** A special message for these cases broke the promised format on
stdout.

**Checkstyle and GitLab receive only findings and the reasons why an analysis is
incomplete.** Their readers count every entry as a finding. Notes about repaired
text, scope or incomplete measurements therefore do not appear there, and a
selection by namespace or class is refused, because a partial list would look like
the whole result.

**An incomplete inheritance depth is a fact about the measurement, not a
finding.** JSON, HTML, SARIF and the text formats publish it even if its rule is
off; `github` does not. Leaving it to the rule's warning was rejected: a report
without findings would look complete. An absent depth is not zero.

**The HTML viewer shows published values and calculates no metric or health
score.** A second calculation in JavaScript drifts from the analyser. It may order
its lists and add up line and violation counts to draw the "Other" box, which
carries no metrics. One
leftover breaks this rule: the Martin diagram computes a missing distance itself,
which happens for a namespace without coupling edges.

**`metrics` uses the same count keys in `summary` and `outOfScope`.** Adding the
parts of a narrowed report should not require translating four names.

**A method has no extra link to one of several declarations of its class.**
Only conditional duplicates need it, and no observed case needed that choice.

**Reports preserve the baseline verdict even when there is no accepted level.**
Inferring it from a number loses damaged entries and findings restored after
inline suppression. The run counts entries before selection, so a group with
several findings still counts once.

## ASCII output

**`QMX_ASCII` replaces a fixed list of our own symbols in the finished text.** It
is not a transliteration, and `Café` stays as it is. Accepted: one of these
symbols inside a class name is replaced too, because the finished text no longer
shows where it came from. Structured formats are not touched. Of the reports, only
the prose formats of `check` follow it; other commands apply it to diagnostics
only.
