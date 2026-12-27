# Changes in Git
<!-- man: guide architecture-changes -->

Moving a class can make a violation disappear without changing any dependency. In a [Git report](../../usage/git-integration.md#movement) these rules show such moves and, on request, every new declaration. Neither runs without `--report=git:…` and a declared view.

## Membership change { #membership-change }
<!-- man: rule architecture.membership-change -->

**Rule ID:** `architecture.membership-change`

In a [Git report](../../usage/git-integration.md#movement), each paired named
class, interface, trait or enum gets one warning per view where its first
matching layer changes. Entering or leaving a certainly unassigned state
counts. A different file with the same assignment does not. The message
names both declarations, paths and owners, the pairing method and whether
the current file changed. Check the winning criteria and the dependencies
that became internal before approving a [move](../../guides/modular-monolith-boundaries.md).

### How declarations are paired

1. Match unique fully qualified names case-insensitively across all files
   (`folded-fqn`), even across splits, case edits or changes of kind.
   Layer criteria still see each side's spelling.
2. For remaining names, infer a pair only from a Git rename within scope
   where each entire file has one named declaration of the same kind and
   both are free (`single-declaration-rename`). Copies never prove a rename.
3. An ambiguous rename or an unmatched import from outside scope leaves a
   gap for either rule. A deletion alone has no current site.

Each view expands independently on each side. Changes to ancestry, traits or
template instances can move untouched declarations. An uncertain earlier
match or exclusion can prevent a verdict. A template instance supported
only by uncertain matches makes that view uncertain for comparison. Other
views can still yield moves. `allow`, `exposes`, `encapsulation`, `coverage`, `refines` and
`acyclic` do not decide membership.

**See also:**

- [`architecture.new-declaration`](#new-declaration) — classes that did not exist before
- [Compare layer membership in Git](../../usage/git-integration.md#movement) — how to run the comparison
- [What if a move makes the check pass?](../../guides/modular-monolith-boundaries.md#c7-what-if-moving-a-class-makes-the-check-pass) — why a move deserves a review

## New declaration { #new-declaration }
<!-- man: rule architecture.new-declaration -->

**Rule ID:** `architecture.new-declaration`

Opt in to one Info finding per unmatched new named declaration in a changed
file. Its message lists each view in configuration order: a layer,
`unassigned` or `unknown`. An unknown assignment makes the comparison
partial while preserving the addition. A copy with a distinct name, an
in-place namespace rewrite or a rename Git sees as delete/add can all
count as new. Review the intended owner even if no dependency is forbidden.

### Configuration

```yaml
rules:
  architecture.membership-change: { enabled: true }
  architecture.new-declaration: { report_new: true }
```

```bash
bin/qmx check src/ --report=git:staged --rule-opt=architecture.new-declaration:report-new=true
```

Both rules have fixed severity and no numeric thresholds. See
[selection](../../getting-started/configuration.md#git-events) and
[baseline and inline controls](../../usage/baseline.md#git-events).

**See also:**

- [`architecture.membership-change`](#membership-change) — classes that changed their layer
