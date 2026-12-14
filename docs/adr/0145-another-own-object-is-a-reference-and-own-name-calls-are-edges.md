# 0145. Another Own Object Is a Reference, and Own-Name Calls Are Edges

**Date:** 2026-12-14
**Status:** Accepted

Amends [ADR 0137](0137-constructor-only-helpers-leave-the-lcom4-graph.md)
decisions 5 and 10, and the last consequence of
[ADR 0144](0144-a-capture-in-a-branch-is-invoked-in-that-branch.md).

## Context

A linter whose answer differs from the language's on a form PHP decides from
the source alone loses trust. After ADR 0144 six such forms remained:

1. `Own::m()` and `$this::m()` in an instance method run `m` on `$this`, as
   `self::m()` does, but Cohesion recorded them as references, not edges.
2. A call on another object of the class (`(new self)->m()`,
   `[new static, 'm']`, `equals(self $other)` calling `$other->m()`,
   `$self = $this; $self->m()`) was ignored by Cohesion, so a helper used only
   that way was removed as initialization. Unused-private already recognised
   typed parameters, but not `$self = $this` or a captured variable.
3. Unused-private read only calls and member fetches in a same-file trait's
   methods, so `[$this, 'h']` there did not keep the class's private `h`.
4. `$x = exit(1) ? 1 : 2;`, `f(exit());` and `$a = [1, throw $e];` end the run,
   but unreachable code followed a terminal operand only at the statement top.
5. `@($c ? unlink($f) : rmdir($f))` with both functions allowed was reported:
   the error-suppression entry held one function name.
6. `new Client(password: 'x')` binds a literal to a sensitive name as
   `['password' => 'x']` does, and was not reported.

## Decision

**A call through the own class name forwards `$this`, so it is an edge.** A
non-static call through `self`, `static`, the own class name (resolved, any
letter case) or `$this::` passes the current object, so `Own::m()` and
`$this::m()` are LCOM4 and TCC/LCC call edges exactly like `self::m()`. In a
trait the own name is the trait's; `T::m()` reaches only a static method, which
static methods already leave the graph for. `$other::m()` and `(new self)::m()`
stay references.

**Another object of decidable class is a reference, not an edge.** LCOM4
measures the cohesion of one object; a call on a second object does not connect
two methods through shared state of the first. It still proves the method is
behaviour, so it protects an initialization helper (ADR 0137 decision 5). A
local bound to `$this` (`$self = $this`) holds the same object, yet it is a
reference too: the edge set stays the syntactic calls on `$this`, `self`,
`static` and the own name, and following an alias of `$this` into edges would
start value flow in the graph, which every other spelling keeps out. The cost
is measured: LCOM may be one higher for a class that calls through such an
alias. Which
variables hold such an object is PHP scope semantics with no subject owner:
`Core\Ast\OwnObjectVariables` answers it for Cohesion and unused-private alike,
from the function's own scope:

- a parameter typed `self`, `?self`, `self|null` or the own name, never written
  to in the body;
- a local whose only binding is one assignment of `$this` or `new` of the own
  class, read anywhere in the body;
- such a variable of the enclosing function that an arrow function sees, or a
  closure imports by value, unless the nested function shadows or writes it.

`Core\Ast\VariableScope` holds the scope reading this needs (`LocalScope`,
`VariableRebinding`). A value that reaches a variable any other way — a second
assignment, a property, a by-reference capture, a call — is value flow and
stays outside the rule. The rule leans towards inclusion where both owners only
keep something: an assignment counts when any branch of a conditional holds an
own object, and a write through a reference alias (`$r = &$self`, a
by-reference array item), `extract()` or `$$name` is not seen. Unused-private keeps its flow-sensitive tracking of
`$v = new self` on top, now extended to `$v = $this`.

**A trait body is read like the class body.** Unused-private passes every node
of a same-file trait method to the same usage tracking as the class, each with
the own-object variables of the function it runs in (the method, or a closure
or arrow function inside it), so literal callables and callable texts there keep
the class's private members. An anonymous class body inside belongs to another
class and is skipped, as in the class body.

**Terminality follows every operand PHP always evaluates.** An expression ends
the run when an operand evaluated every time it is evaluated does, at any
depth: every sub-expression, argument value and array item, except the right
side of `&&`, `||`, `and`, `or`, `??` and `??=`, the branches of a ternary,
`?:` and `match` (their condition and subject do count), everything in a chain
after a `?->` (later `->`, `?->`, `[]` and `::` links and their arguments,
which a null receiver skips as a whole: `$a?->b->c(exit())`), every `isset()`
variable after the first, and the body of a closure or arrow function. The
bound arguments of a partial application are evaluated when it is created, so
`f(exit(), ?)` counts. The rule is written as these exclusions over the
parser's sub-nodes, so a conditional position missing from it reads as always
evaluated: the list, not the visitor, is where such a defect is fixed. ADR 0144's "every branch" rule is unchanged. Only expression and `echo` statements are read; an `if` or
loop condition is not.

**An `@` records every function its alternatives call.** The entry lists the
resolved lower-case names, sorted, separated by a comma no function name can
contain. It is allowed when every listed function is allowed, and a finding
names them all (`on rmdir(), unlink()`). An alternative that is not a function
call still makes the entry unknown.

**A named argument is a keyed literal.** A literal bound to a named argument is
judged under the argument's name with the keyed-array heuristics and reported
under the `named_argument` pattern, attributes included. `define()`'s
`constant_name:` and `value:` are not sensitive names, so its own detection is
not doubled.

## Measurement

Classes with an LCOM value on the base revision (070299ba1); the Qualimetrix
row measures the base revision's `src/` with both binaries:

| Corpus                  | Classes | Fell      | Rose | Disappeared | Unchanged |
| ----------------------- | ------- | --------- | ---- | ----------- | --------- |
| Benchmark projects (16) | 3843    | 3 (0.08%) | 0    | 0           | 3840      |
| Qualimetrix `src/`      | 913     | 0         | 0    | 0           | 913       |

All three are WordPress classes calling their own methods through the class
name (`PO::poify()`, `MO::get_byteorder()`); LCOM fell by 1 in each. TCC and
LCC changed on no class. Findings of `code-smell.unreachable-code` (14),
`code-smell.error-suppression` (520) and `security.hardcoded-credentials` (5)
are identical on the corpus: none of the new forms occurs there.

## Consequences

- LCOM falls on classes that call their own methods through the class name;
  thresholds are not recalibrated.
- A helper used only through another own object stays in the LCOM graph; the
  graph may hold one more vertex, never one more edge.
- `$t = $this->next; $t->m()` and other value flow stay unrecorded (ADR 0137
  decision 10).
- The error-suppression entry is a comma-joined list; a consumer reading it as
  one name sees `rmdir,unlink` only for an operand whose branches differ. The
  entry is part of the finding's identity, so such a finding's baseline entry,
  SARIF and GitLab fingerprints change (CHANGELOG Breaking).
