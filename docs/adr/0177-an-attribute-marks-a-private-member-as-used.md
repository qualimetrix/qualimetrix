# 0177. An Attribute Marks a Private Member as Used

**Date:** 2026-12-25
**Status:** Accepted

## Context

`code-smell.unused-private` reported private properties that an ORM fills and
reads by reflection, and private methods that a message bus calls the same way.
Following the advice drops a database column or a handler. Over 57 thousand
PHP files the rule reported 57 private properties and 114 private methods that
carry an attribute: 53 ORM mappings, 3 upload fields, 1 validated property, and
112 message handlers among the methods. None was evidently dead.

## Decision

**A private member that carries an attribute which is not PHP's own is not a
candidate.** This holds for methods, properties (static and promoted ones
included) and constants. The library that defines the attribute finds the member
by it, and the code of the class cannot show that use. The rule knows no
library by name.

**PHP's own attributes free nothing.** They instruct the engine, and no library
uses the member because of them. `PhpBuiltinClassRegistry` decides which ones
they are, after import resolution, so a project class named `App\Deprecated`
is not taken for PHP's.

**An attribute on the class frees nothing.** `#[Entity]` says nothing about
which properties are mapped.

Rejected:

- *Any attribute, PHP's own included.* In the same files 223 promoted
  properties carry only `#[SensitiveParameter]` and would no longer be judged.
- *An option listing attribute selectors.* Every project with an ORM would have
  to write it to stop receiving harmful advice, while the default without it
  was wrong in every case examined.

## Consequences

- A dead member that carries a foreign attribute is not reported. For a
  promoted property that includes an attribute meant for the constructor
  parameter, such as one naming a service to inject.
- Members mapped in XML or in a docblock are still reported; `@qmx-ignore` or a
  suppression answers them.
- What a marked method uses still counts, and a marked magic method still opens
  the class.
