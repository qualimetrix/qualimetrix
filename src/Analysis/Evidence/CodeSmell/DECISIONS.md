# Code smell decisions

**Keep the visitor and its smell families together.** BooleanArgument,
ControlFlow and Debug use the visitor's location vocabulary. Their return
dependencies keep source coordinates consistent across families.

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Constructor parameters

**Exactly one rule owns each constructor.** A value-object constructor belongs to
`code-smell.long-parameter-list`, any other to
`code-smell.constructor-overinjection`. Two rules on one constructor gave two
findings and two repair estimates for one change.

**The rules share a published flag, not each other's state.** Letting one rule look
at whether the other is enabled was rejected: it ties them to order and
configuration. Accepted cost: when the owner is disabled, nobody judges the
constructor.

**"Not a value object" is wide on purpose.** It includes entities, mutable data
objects and records that validate in the constructor, so these get the higher limits
and advice about dependencies. Counting only injected services was rejected: from a
type alone nobody can tell a service from an interface-typed value or a closure. An
option to bring back both reports was rejected too; `@qmx-threshold` sets a local
limit.

**A readonly class with promoted parameters is a value object only if it shows its
state.** Modern services have the same shape but keep everything private. One
property that is publicly readable, or returned as it is by a method of the class,
is enough. Rejected:

- requiring public properties: data rows with getters fail;
- requiring every property to be shown: records with one internal field fail;
- looking for calls on the properties: value objects delegate to their parts as
  well;
- a marker written by the author: `@qmx-threshold` already covers the exception.

**Accepted errors:** a value object shown only through derived values,
`toArray()` or a trait's getter is judged by `constructor-overinjection` and
gets advice about dependencies, and a readonly service that returns one
dependency counts as a value object.

## Exemptions

**A debug call is reported even inside a method named `dump`, `dd` or `debug`.** An
exemption by method name would hide real leftovers. An intended call carries a reasoned
`@qmx-ignore`.

**In a `foreach` that tries items in turn, a `break` after some work keeps the
empty `catch` exempt; a bare `continue` in an `if` directly in the `try` does
not when more work follows.** `break` more often means "found". Telling the two
apart fully needs data flow, so some successful `continue` branches are
reported. This is accepted.

## Unused private members

**A private member with an attribute that is not PHP's own counts as used.** An ORM,
a message bus or a validator finds the member by its attribute and uses it by
reflection; removing it drops a column or a handler. The rule names no library. An
attribute on the class proves nothing about its members. Rejected:

- counting any attribute: `#[SensitiveParameter]` instructs only the engine, and dead
  promoted properties that carry it would no longer be reported;
- an option listing attributes: every project with an ORM would need it to stop
  harmful advice.

**Accepted errors:** a dead member with such an attribute is not reported, also when
the attribute was meant for the constructor parameter. A member mapped in XML or in a
docblock still is.
