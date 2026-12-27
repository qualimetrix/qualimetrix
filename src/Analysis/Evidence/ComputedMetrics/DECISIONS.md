# Computed metric decisions

**Keep Evaluation and formula analysis mutually dependent.** Both need the
same expression and dependency order. A second parser or graph could accept
an expression that execution cannot evaluate.

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Formulas and missing values

**Scores are formulas that a project can read and replace.** They use Symfony
Expression Language. Fixed letter grades were rejected because nobody could see or
change how they arise. A query language of our own was rejected as too much for a
command-line tool.

**A missing input stays missing.** A health dimension without a value leaves the
overall mean together with its weight, and so does a missing half of cohesion. A
neutral substitute was rejected: it looks like a measurement and hides how little
the score has seen. The `??` defaults inside other formulas only fill a term. They
do not publish a metric and do not count as coverage.

**Coverage describes the inputs that took part in the score.** It is the narrowest of
them; an absent input is shown in the decomposition. Counting the absent input was
rejected: a score computed from three measured inputs read as measured nowhere. Accepted
jump: distance measured for one namespace of twenty gives 5%, for none of them the coverage
of the other inputs.

**A built-in formula that applies must give a value; a formula from the
configuration may give none for some symbols.** A built-in one without a value
refuses the run, since a partial report would look complete. An absent value of a
configured formula is listed in the report. A log warning was rejected: a quiet run loses it. A formula
that fails to evaluate refuses the run in both cases.

**A configured formula under a built-in name takes over none of the built-in
evidence.** Description, levels, direction and thresholds stay unless written.
Applicability, coverage and the list of inputs follow the formula that runs.
Otherwise a constant 80 named `health.coupling` would claim measurements it
never read. A copied built-in text counts as configured too. Changing only the
description or thresholds keeps the built-in formula and all that belongs to it.

**Excluding a dimension rewrites the overall formula only in its standard form.**
Any other form is refused with an explanation. Removing what can be recognised was
rejected: the rest of the formula could keep a term or a weight unnoticed.

## What the scores do not promise

**A namespace or project may score above all its children.** Its formula reads
averaged metrics, not averaged scores, and inputs that complement each other can
add up to a better result. A cap was rejected because this result is correct. A
lost input can look the same, so look for it in presence and sample counts, not by
comparing scores.

**Cohesion also scores classes with very few methods.** A graph of one method gives
full marks for the LCOM half. The score describes the shape of the graph and does
not prove a good split of responsibilities. Using `min_methods` of `cohesion.lcom`
was rejected: tuning a rule would silently change health scores.

**Coupling sees only dependencies on named types.** Service locators, global state
and hooks stay invisible, so an old application can score well. Lowering thresholds
until such projects look right was rejected: it would distort every project that
does depend on types.

**The breadth term of project coupling is not calibrated.** It was zero for every
benchmark project in the last calibration, so its weight has no measured support.
Below its threshold the score does not tell ordinary breadth apart. Promising more
needs another model and a search in which this term has an effect.

**Calibration compares projects with an order fixed in advance.** The order is in
`scripts/health-calibration.php`. Do not change it, the project set or the criteria
to let a candidate formula pass: a target adjusted to the result confirms any
formula.

## Worst offenders

**A namespace is ranked as a worst offender only if it declares a type itself.**
A container of child namespaces is left out: it declares nothing itself, and its
values only combine those of its children. The values of a ranked namespace
still describe its whole subtree.

**A measured health score without configured thresholds is an error.** Falling
back to built-in numbers was rejected: reasons, labels and colours would then
disagree with the thresholds the user configured. All of them use the definitions
captured once for the report.
