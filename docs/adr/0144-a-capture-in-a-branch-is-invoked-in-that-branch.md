# 0144. A Capture in a Branch Is Invoked in That Branch

**Date:** 2026-12-14
**Status:** Accepted

## Context

[ADR 0143](0143-a-capture-called-at-once-is-an-invocation.md) made a
first-class callable or partial application an invocation when it is itself
the pipe's right side or the called name. A conditional between the consumer
and the capture left every capture unconsumed:
`$_GET['cmd'] |> ($c ? exec(...) : system(...))` reported nothing, although it
runs exactly what `$c ? exec($_GET['cmd']) : system($_GET['cmd'])` runs. Cohesion
did not see `$this |> get_class(...)` as naming the own class.

## Decision

**A capture a consumer may evaluate to is invoked in that branch.**
`Core\Ast\ConditionalValue::alternatives()` lists the expressions an expression
may evaluate to: each branch of a ternary and of `match`, both sides of `?:`,
`??` and `??=`, the assigned value of `=` and the cloned value of `clone`,
recursively. `CaptureMarking::consumed()` returns every capture among the
alternatives of the callee and fills each with the same supplied arguments; a
branch with too few still throws before its target runs.

A capture and a closure are truthy and never null (a `new` object is not
always truthy: `new SimpleXMLElement('<a/>')` is falsy), so when
every alternative on the left of `?:` or `??` is one of them the right side is
not an alternative: `$x |> (f(...) ?: g(...))` never runs `g`.

**`invokes()` keeps its meaning.** For an ordinary call it has always meant "a
call written here", including one in a branch: `$c ? f($x) : g($x)` holds two
invocations. A capture in a branch of a consumer is that call in another
spelling. A separate "may be invoked" query was rejected: it would let a site
answer differently for two spellings of one program, the defect this ADR
removes. Each site therefore answers as it already does for the direct
spelling:

| Site                                              | Answer for a branch capture                                | Ground                                                                                                                                                                              |
| ------------------------------------------------- | ---------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Command/SQL injection, `define()` credentials     | judged with the supplied value; one finding per sink       | any reachable sink is a finding. Every branch receives the same piped value node, so each consumed sink is judged against the reads reported before the pipe, not after its sibling |
| Debug code, `exit` smell, count-in-loop           | flagged                                                    | the smell is the call written in an executable position, as `if ($c) exit($x);` is flagged                                                                                          |
| RFC                                               | response                                                   | C&K 1994: the response set holds the methods that *can* be executed in response to a message                                                                                        |
| Halstead                                          | target is an operand                                       | the target is a name in an executable call position; the pipe stays one operator, the capture operators stay                                                                        |
| LCOM4 edge (cohesion)                             | immediate edge                                             | LCOM4's call relation is static: an own call in any branch connects the methods                                                                                                     |
| Own-class names (cohesion)                        | own when any branch names the own class, in both spellings | over-matching only keeps a helper                                                                                                                                                   |
| Cognitive recursion                               | counted                                                    | Campbell 2018 counts a recursive call wherever it is written                                                                                                                        |
| Chain-of-attempts work, identical sub-expressions | unchanged                                                  | any `Pipe` already counts as a call                                                                                                                                                 |

**Terminality needs every branch.** Unreachable code asks whether a statement
ends the run, not whether a call is written. An expression statement is
terminal when it is `throw`/`exit`, an invoked `exit`/`die` call, or when every
alternative of a conditional, assignment or consumer is terminal. A `match`
whose arms all end the run is terminal with or without `default`: a value no
arm matches throws. The rule is applied to the direct spelling too, so
`$c ? exit(1) : throw $e;` became terminal together with
`$code |> ($c ? exit(...) : die(...));`.

## Consequences

- `$c ? exit(1) : throw $e;`, `match ($m) { 1 => exit(1), default => die() };`
  and `$status = exit(1);` now make the following statements unreachable.
- A branch that throws `ArgumentCountError` because it receives too few
  arguments is not counted as terminal: an under-approximation that can only
  miss a finding.
- A conditional reached through a variable (`$f = $c ? g(...) : h(...); $x |> $f`)
  is value flow and stays outside the model.
- Which class an expression denotes and which method a callable array,
  `ReflectionMethod` or callable text names are PHP semantics with no subject
  owner, and cohesion and unused-private ask the same question: one neutral
  recogniser in `Core\Ast` (`OwnClass`, `ClassNameCall`, `CallablePair`,
  `OwnCallable`) answers both, parameterised by the own class name and the
  variables an owner proves to hold an own object. Each owner keeps its own
  policy on top: Cohesion keeps its call edges (`OwnReference\OwnMethod`) and,
  since [ADR 0145](0145-another-own-object-is-a-reference-and-own-name-calls-are-edges.md),
  counts another object of the class as a reference; unused-private counts a
  callable text only as a call argument.
