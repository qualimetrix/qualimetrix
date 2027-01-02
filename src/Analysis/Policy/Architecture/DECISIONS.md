# Architecture decisions

Update decisions in place; Git keeps history.

## Which layer owns a class

**The first matching layer wins.** Specificity scoring overrides author intent.
Later files replace the list because merging destroys order.

**Only `class(FQN)` singles out a type by name.** Reinterpreting bare names
would silently narrow existing subtrees. Inferring intent from declarations
would change permissions with analysis scope.

**Doubt never removes a match.** Unreadable ancestry could otherwise hide
violations by withdrawing the class. `architecture.doubted-assignment` informs;
a coverage gap would fail covered projects using vendor classes.

**Missing classes require project coverage.** Narrowing can hide witnesses
for layers, templates, excludes and named types.

**Required directories need independent live evidence.** A moved declaration
can keep its namespace. Check its deepest root and every directory separately.
An exception excuses only a proven omission. Saved assignments cannot establish
current file presence.

**PHP's own types come from a static table, never from reflection.** Otherwise
the result would depend on the local PHP version and extensions.

## Templates

**An instance exists only if it can own a class.** A binding whose classes all
belong to earlier layers becomes no layer. Classes in doubt still create one.
This check ignores the other instances of the same template, whose order is
alphabetical, not the author's; an overlap still goes to the first of them.

**A partly absorbed template is silent.** A finding would fire on correct
configurations, where the shared layer is intended. `snapshot:views:explain`
shows the absorbed bindings.

**An exact layer name may point at an instance and must exist after a full run.**
Silence, as for a pattern, would let a typo switch off a ban.

**With `match: any`, only `patterns` may stand in a template.** Another
criterion would be copied into every instance as one net over the whole project.

## Views and permissions

**Permission audits need both Composer sections.** Required roots cannot bound consumers.

**Views are independent partitions.** Each has its own assignments, permissions
and findings; the graph and class facts are shared. `refines` checks containment
and passes on no permission.

**Between layers, check `allow` before `exposes`.** This gives each forbidden
edge one owner: layer violation or internal access.

**Within a layer, encapsulation reuses `exposes`.** A second view would duplicate
the boundary and lose visibility per occurrence. DependencyModel supplies that
fact. Strict counts include private uses, so visibility alone cannot breach an
accepted count. Layer names stay out of identity to preserve acceptance on rename.

**Group cycles are judged on permitted, certain edges.** A view with exact
permissions is proven when loading and is not checked again at run time. One
uncertain edge can hide a way back anywhere, so it blocks conclusions of absence
for the whole channel. Findings are per site: a total per component would let a
new pair replace an old one unnoticed.

**`allow_cycle` exempts one named direction.** It needs exact names and applies
to the edges that permission admits, not to the pair of layers. Rejected:
patterns, which exempt directions nobody named, and naming a whole cycle, which
each new dependency would outdate. Unmarked directions form an order; a cycle
through a marked one can exist. A mark without an unmarked way back is refused
when loading, except in a view with templates: its layers are unknown then, and
later one uncertain class could hide the way back.

## Indirect reach

**`forbid_reach` follows recorded dependencies only.** Entry reach also
continues from a requested type to its implementations. The ban does not:
handing an implementation to a port is how a boundary is meant to be crossed.

**A route is identified by its first and last edge.** Changes inside the route
keep the accepted finding; a new exit or entry is a new one.

**Unreached classes are reported only from proven entry points and a complete
collection.** A narrowed run still reports them, about what it read. Anything
reachable from a possible entry point is uncertain and is not reported.

## Comparison with a Git revision

**The previous side is rebuilt inside the current checkout.** Changed files are
replaced by their old versions, and today's policy and packages apply to both
sides. A second checkout would answer another question and cost a second full
collection. All pairs are compared, not only changed files: a changed ancestor
or template moves untouched classes.

**A rename is accepted only when each file declares one class of the same
kind.** Any other pairing is a guess. Duplicate names make the comparison
unavailable.

## `architecture:test-policy`

**Run the rules of `check`.** A separate interpreter would drift. Isolate cases
to prevent facts changing another case's layers or closing a cycle. Only
independent kinds stating no facts share a project.

**Read packages as `check` does, never project code.** Unstated project facts
stay unknown across edits. "Undecided" means `check` would know more.
Comparisons omit cycles only `check` sees through unstated links.

**`given` cannot declare traits.** State implicit `Stringable` on the consuming
class. Comparisons cannot require a project trait's methods and layer together:
describing it as a `Stringable` class can change its layer.

**Expectations live separately.** Editing tests in configuration would invalidate snapshots.

## Saved assignments

**Only creation reuses closed admission.** Validation repeats expansion and
matching. Reads check answers locally: rebuilding witnesses rescans
earlier layers. Instance names can omit exclusion and exposure variables.

**Observed rows remain tentative:** later views can invalidate earlier projections.

**Verify every fallible alternative.** Even late literal exposures use PCRE.
Pattern-only checks skip display rows; mixed criteria need full graph guards.

**Bind type queries immediately** to avoid mixing graphs and installations.

**Store layer modes for queries and occurrence signature flags.**
Relation kinds omit visibility.

## What is reported, and how

**Declaration errors always fail when enabled.** Baselines and `only_rules`
cannot repair a policy that no longer covers its intended scope. Idle excludes,
stale exceptions, unmet types, overlap and doubt remain ordinary findings.

**Producers share evidence and switch independently.**

**Keep pattern languages separate.** Architecture patterns match type names,
`allow` selects layers and public selectors address open sets. Mixing them
would give the same spelling conflicting meanings.
