# Run decisions

**Keep Discovery and Observation in their existing cycles.** Selection and
observation share Discovery's entry kinds; roster capture consumes the
preparation that current selection verifies. Duplicating those facts would
let the saved scope diverge from the measured one.

## Which files a run covers

**Unreadable entries make a run incomplete.** This includes directories,
links to directories or PHP files encountered during traversal and special
`*.php` files. A distinct exit code prevents automation from treating
unread code as clean.

**A link named by the user is followed; a link met during the walk is not.**
Naming a path asks for what is behind it. Following a met link would silently
change the measured set, could leave the project and could loop. Refusing both
was rejected, because linked trees could not be analysed at all.

**A named file link may point outside the project.** Only its own directory must
lie inside, since the file is reported under the name the user wrote. A named
directory link must lead to a directory inside the project.

**An authored `exclude` wins over a named path, and an empty result is then a
success.** The exclusion declares the scope, so nothing is missing. The accepted
price: a configuration that excludes everything by accident also exits with 0,
and only the coverage in the report shows it.

## What a run can say about absent code

**Without usable `autoload`, only the project root can prove absence.**
Missing, empty or damaged declarations and missing roots still permit layer
and selector checks there. A partial selection could miss matching code.
Namespace suppressions remain unjudged without a locating PSR-4 entry.

**The published scope state is a description, not a permission.** A `covered`
run can still be unable to prove absence, for example when an exclusion removed
code. Code that reports absence asks the measured judgement.

**A declared directory that does not exist is named in the report and left out
of the comparison.** One stale `autoload` line must not make every run over
written paths partial. A run without written paths refuses it, because there the
directory is an input.

**Declared code outside the project narrows every run.** That code is known
but unselectable, so withhold absence claims. Continue auditing `exclude`:
project path selectors cannot match outside the root.

**An excluded directory of the declared project outside the selected paths is
not opened.** Whether it holds PHP stays unknown, so claims of absence are
withheld, even if it is empty. Walking excluded trees only to become certain was
rejected as too costly.

**Removed code is read only for its namespaces, within a budget.** This lets the
run judge an exact or subtree namespace suppression beside excluded or generated
files. When the budget ends or a file cannot be read, the answer is "unknown"
and the claim is withheld. Reading classes, methods and references as well, to
judge more kinds of claims, was rejected: it would be a second analyser without
a syntax tree. Reading on demand from the judgement was rejected because Run
measures and Finding only judges.

## Evidence for a saved analysis

**A run can record what it really read, and the record never changes the
verdict.** It covers the walk, the bytes given to the parser and the
declarations read from installed packages. When the evidence does not agree or
exceeds its limits, it is dropped or marked unusable, and the analysis
continues.

**Evidence is taken at the moment of use, not collected afterwards.** A later
read may see other bytes, and a link may lead elsewhere by then. The walk and
the parser are separate reads, so their records are compared, and names and
links are checked once more after the analysis.

**After a trait conflict, evidence of the rejected attempt is discarded, except
for the removed file.** The run removes that file and collects the rest again.
Keeping the first answers about installed classes would describe a graph that
was thrown away; starting to record only after the retry would miss answers used
to build the accepted one.

**A run with such a retry can be saved but not reused as current.** The
surviving files alone cannot show why one was removed. The accepted price: while
the conflict stays in the code, every question about the current state runs a
new analysis, or is refused under `--no-refresh`. The same holds when a file was
read by the parser but failed in a later inspection.

**Numeric evidence belongs to the final result and its measurement.** Equal
rosters and graphs can accompany different values. A second result can share a
measurement and differ in computed absences. Borrow both objects weakly.
Read logical overlays once: summing each declaration view would count the
same measurement repeatedly.

**This evidence is not a frozen copy of the project.** A change that is undone
between two checks can escape, and reads by other participants, such as the
search for duplicates, are not recorded. Do not promise more. The recorded
private paths stay out of reports.

## What a run executes

**The directive audit is a separate contract on the pipeline, not part of
`analyze()`.** It executes a rule again for each threshold it can measure, and
callers that only analyse should neither pay for that nor see it.

**Each owner lists its own producers that work without method metrics; the list
is not derived from channel metadata.** A rule can read metrics although its
channel declares no judged one, so a derived list could skip measurements that
the rule needs. A formula that is not built in also forces full measurement,
even when its findings are off, because its errors must still be reported.

**After an invalid trait composition, one file is refused and collection starts again.**
Refusing every class that looks invalid at once was rejected: a conflicting trait may
itself disappear with the first file, and another class then becomes valid. Accepted
limit: which file fails first depends on the input order.
