# Coupling decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Which code a namespace value describes

**Rules judge a namespace on the types it declares itself.** The `-own` metrics
hold these values. The metrics without the suffix cover the whole subtree. A
subtree CBO grows with the subtree, and a parent that declares nothing itself has
subtree instability near 1, because its sub-namespaces depend outward while few
classes use the parent. Rejected:

- judging only namespaces without children: which ones those are depends on the
  paths of the run;
- a `scope` option for instability: two package metrics could then judge different
  code of one namespace;
- correcting only parents without own types: any parent collects the outgoing
  dependencies of its children.

**The value itself still depends on the paths of the run.** A dependency is read
from the class where it starts, so a narrowed run can count fewer. Not judging CBO
on narrowed runs was rejected: every coupling metric has this limit. Counting only
outgoing dependencies was rejected as a fix for CBO: that is another metric.

**The Martin diagram and the namespace `health.coupling` read subtree values.**
They describe how a whole region depends on what lies outside it. A namespace can
therefore look unstable on the diagram without a finding.

**Instability and distance count the same types for their minimum size.** Both
belong to one package model, so a namespace is a package for both or for neither.
Counting only classes for instability was rejected: a namespace of interfaces
would be judged by one and skipped by the other. CBO counts own classes.

**Project distance is weighted by the counted types of each measured namespace.** An
equal weight per namespace was rejected: the result would depend on how finely
directories are cut. Subtree distance has no project value, because it would count
the types of nested namespaces more than once.

## Which limits exist

**Keep selector witnesses separate from measurement coverage.** A named type
below the size gate can prove that a selector binds. The same run may omit an
incoming consumer and cannot certify the measurement. Count declarations
independently of aggregate rows. When extra roots change canonical casing,
withhold a miss if an original spelling could have matched.

**Require complete source coverage for both Ce and CBO.** An unread file may
declare more types in the measured namespace, adding outgoing dependencies.
Even when the removal survey locates only other namespaces, it cannot rule out
dependencies introduced through a trait. CBO also needs every incoming consumer.
The survey can settle a selector miss independently of either measurement.

**Keep the winning writer on each threshold.** The two fallback axes can
come from different files or CLI options. Even for a named pair, the map's
contributors can include an earlier import replaced locally. Read the
scalar leaves for the decision and retain map writers for unmatched audits.

**A namespace limit replaces both edges together.** Inheriting one edge could
invert the pair when a preset changes. Exact beats subtree, then the longest
matching prefix wins, so moving a key between files cannot change specificity.
The selector addresses each own namespace separately. A smaller package still
binds a selector even when its size prevents a finding. Counting synthetic
parents would silently accept an exact key that can never affect a type.

**A proven missing selector is a configuration error.** Accepting the miss as
code debt would let a rename silently disable a budget. A project can replace
or remove an installed pair, so its writer explains where to edit the policy
without changing the verdict. Missing source evidence withholds only the
negative answer. Measured excess stays eligible for a baseline ceiling.

**The namespace level of `coupling.cbo` is off until the project configures it.**
Moving a class next to its dependency lowers this number without removing a
dependency, and splitting a neighbour raises it. A default limit would reward such
moves. A warning instead of an error was rejected: CI runs that fail on warnings
would keep the same incentive. Removing the check was rejected too: many small classes can together
touch many namespaces. A written namespace limit or minimum class count switches
the check on, unless `enabled` says otherwise; needing a second switch would
silently ignore a written policy. Built-in presets therefore set only the class
limit.

**Namespace CBO depends on how the code around it is divided, on purpose.** A split
neighbour or a class moved into an own sub-namespace raises it. A count of namespaces
that ignores the division depends only on the classes used, and that count exists as Ca
and Ce. Rejected:

- leaving out own sub-namespaces: hiding a heavily coupled class one level down would
  lower the number;
- counting the branch below the common ancestor: a whole vendor becomes one unit, and
  splitting one branch into two beside each other still counts twice;
- names cut to a fixed depth: the depth differs per project, and a split above it
  still counts.

For a limit that a split neighbour must not move, use `coupling.ce`. A class moved into
an own sub-namespace moves that one too.

**Outgoing dependencies have their own rule, `coupling.ce`.** CBO grows with every
new consumer, so a class meant to be popular fails because of code its author does
not control. Accepting its CBO also hides new outgoing dependencies. Options inside
`coupling.cbo` were rejected: a baseline entry and an inline directive address a
channel, so accepting one direction and limiting the other needs two channels.

**`coupling.ce` is off by default and absent from the presets.** Outgoing
dependencies are part of CBO, so with equal limits each class finding would appear
twice and its debt would count twice. For namespaces, moving a class next to its
dependency lowers this number too.

**There is no limit on incoming dependencies alone.** It would fail the authors
of consumers again. `coupling.class-rank` shows central classes, and CBO limits
both directions together. Reconsider if a project needs to limit the consumers
themselves.

**Default limits are starting points, not measured borders of quality.** The
namespace limits of `coupling.ce` come from the distribution over benchmark
packages, without very small namespaces, although the rule judges those too. The
limits of `coupling.class-rank` are round numbers without a calibration.

## ClassRank

**The rule judges a multiple of the average rank, not the raw probability.** Raw
probabilities shrink as the graph grows, so one limit cannot suit two projects. The
raw value stays published. The multiple still belongs to one graph: do not compare
it between runs over different code.

**Only classes are judged; interfaces, traits and enums still take part in the
graph.** Interfaces and enums can intentionally provide shared vocabulary,
and traits are composed into their users. The class finding reports the
observed graph position; it cannot establish the impact of a particular edit.

## RFC

**A response in RFC is identified by the method it reaches, not by the text of
the call.** Two variables of one known class name one response, and one variable
name may hold two classes. An unknown receiver is identified by the method name
alone. A variable or property has a known type only from declared types, `new`,
simple local assignments and `instanceof`; anything wider would be flow
analysis, which this metric does not promise.

**Inherited methods count as responses only when they are called.** The class's own set
holds what it declares or imports from traits, abstract methods included. The bodies
of inherited methods are not read on behalf of the subclass.
