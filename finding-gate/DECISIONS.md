# Finding gate decisions

Rules in force, each with its reason and the alternatives already rejected. How
the gate works and what it does not prove is in the [guide](README.md). Rewrite an
entry in place when the decision changes; history is in Git.

**In a report with records, a change is declared by meaning first: a record, a
value, a field, an order.** A diff of the whole report is the last resort. A diff
line does not say which finding changed or how many equal ones there were, so it
can approve more than was meant. The exact whole-surface form exists because some
changes have no narrower form. It also measures the findings the report hides, and
it is refused as stale when the narrower forms already explain the change.

**A person writes the intention and the reason; the run writes the data.** Data
typed by hand would describe what the author expected. An unused declaration is a
failure, because it would silently approve a later change.

**An authored intention does not name a position in a ranking.** Removing one
finding shifts the others, so the same position can hold a different finding.
Order is compared between unchanged findings instead.

**Findings hidden by a report limit are compared too.** Comparing only the visible
ones would drop fields from the comparison while the gate still claimed to cover
them. The price is additional runs of the tool.

**Each compared version decides by itself which findings its baseline can hold.**
The gate asks the baseline generator of that version. A list of channels kept in
the gate was rejected: it would go stale, and it would demand entries the product
never promised to write.

**Unsupported syntax that a rename touches is refused, not guessed;** the guide
names the one form that is not checked. Renames are applied at known positions in
YAML and PHP. Replacing text everywhere was rejected, because it also changes
comments and unrelated strings.

**The gate has ordinary behaviour tests and no register of its own failures.** An
earlier self-test required an observed example for every failure class and ran
planted defects on a schedule. It was removed: it checked a check, took long, and
said nothing about the product. The behaviour tests stay, since they hold
regressions of real defects. A new failure class without a test is therefore not
refused by any control; the author plants the defect once and keeps that input as
the test.

**A test uses the cheapest level that shows the behaviour.** Most failures can be
raised by calling one check directly. Turning every scenario into a complete run
was rejected, because it brings back the cost of the self-test. Tests that need a
whole run or a repository belong to the `finding-gate-e2e` group and stay out of
the routine check.
