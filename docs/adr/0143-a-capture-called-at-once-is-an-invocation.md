# 0143. A Capture Called at Once Is an Invocation

**Date:** 2026-12-14
**Status:** Accepted

## Context

A first-class callable (`f(...)`, PHP 8.1) and a PHP 8.6 partial application
(`f(?, 1)`) create a closure and run nothing where they are written. Every
evidence site that tells a call from a capture treated them as invoking nothing:
command and SQL injection, `define()` credentials, debug code, `exit`,
count-in-loop, unreachable code, chain-of-attempts work, RFC, Halstead operands,
cohesion's construction calls and cognitive recursion.

PHP 8.5's pipe operator and an immediate call consume such a closure at once:
`$_GET['cmd'] |> exec(?)` runs `exec($_GET['cmd'])`, `(exit(...))($code)`
exits. Every site above missed these calls; cognitive recursion even counted an
own first-class callable kept for later as a self-call.

Knowing whether a capture is consumed needs its parent, and the sites read
different nodes in different walks (collector visitors, RFC's own recursive
walk, ad hoc traversers in code-smell helpers).

## Decision

One neutral pair in `Core\Ast` answers the question for every site.
`CaptureMarking` records which captures are consumed and how their placeholders
are filled; `CaptureInvocation` answers the sites: `arguments($call)` returns what the target receives where the call
is written — an ordinary call's own arguments, a consumed capture's filled
placeholders, or null for a capture nobody calls there. `invokes($call)` is
`arguments() !== null`.

- **One marking pass.** `CaptureMarking::mark($ast)` runs once per file in
  `CompositeCollector::collect()`, right after `NameResolution::resolve()`, and
  stamps every capture with an attribute. A consumer (a `Pipe`, or a `FuncCall`
  whose name is a capture) is entered before its child, so the stamp is in place
  before any reader. The AST cache stores the tree before collection, so the
  attribute never reaches it.
- **Fail closed.** A capture without the stamp throws `LogicException`, as
  `ResolvedName` does for a missing `resolvedName`: an unmarked tree would
  otherwise silently answer "not invoked".
- **Binding follows PHP 8.6.** Positional arguments fill the `?` in order (a
  named `?` keeps its name), surplus ones go to the `...` position or are
  discarded, named ones follow; too few throw before the target runs, so that
  capture is not an invocation. Where a named or unpacked argument fills a `?`,
  which one depends on the target's signature, so the `?` stays as a placeholder
  and every bound argument keeps its position — a site reading `print_r`'s
  second argument or `sprintf`'s format never reads a shifted one.
- **Sites dispatch on the call node they already handled**, so lines and token
  positions do not move; only the guard changes. A site that steps from a
  statement to its expression (unreachable code) uses
  `CaptureMarking::consumed($node)` to reach the capture the expression runs.
  The pair is split so that neither class carries both the sites' readership
  and the marking's dependence on php-parser's traversal types.

Per-site decisions under the Metrics Policy:

- **Halstead** counts tokens as written. The capture operator stays; the pipe
  or the immediate call is its own operator, so no `call` is counted twice; the
  target becomes an operand because it now runs — the existing rule that a name
  is an operand only for an invocation. The same spelling therefore counts
  differently by context; the website says so.
- **Cohesion** records a consumed own capture as an immediate edge, like the
  call it is. A closure literal stays deferred even when invoked at once
  (`array_map`): telling registration from use there would need the callee's
  behaviour, while the pipe's is defined by the language.
- **RFC** counts the response; **cognitive recursion** counts a consumed own
  capture and no longer counts one kept for later, matching its documented
  "a call through a callable is not detected".
- **Security** keeps reading bound arguments of a capture kept for later
  (the closure will receive them); a consumed one is read once, with the
  supplied value, so `$y |> exec($_GET['c'], ?)` stays one finding. The pipe's
  left side is entered before its right, so the visitor judges the consumed
  sink when it enters the pipe: a query built in the piped value is anchored
  at the sink, where the direct call anchors it.
- A pipe always calls its right side, so chain-of-attempts work and
  identical sub-expressions treat any `Pipe` as a call, whatever its right side.

## Consequences

- Only a capture that is itself the pipe's right side or the called name is
  consumed. `$x |> ($c ? f(...) : g(...))` and `$o->m(...)->__invoke($x)` leave
  their captures unconsumed. *Amended by [ADR 0144](0144-a-capture-in-a-branch-is-invoked-in-that-branch.md):
  a capture in a branch of a conditional consumer is consumed in that branch.*
- A capture called with arguments the target refuses (a surplus argument to an
  internal function, an unknown name) throws at run time but still counts as an
  invocation: an over-approximation that can only add a finding.
- Identity facts that read call arguments without asking whether the call runs
  are unchanged: cohesion's own-class references do not recognise
  `$this |> get_class(...)` as naming the own class. *Amended by
  [ADR 0144](0144-a-capture-in-a-branch-is-invoked-in-that-branch.md): they do.*
- A future site that tells a call from a capture asks `CaptureInvocation`; a
  test that drives a visitor directly must call `CaptureMarking::mark()` after
  parsing.
- `Core\Ast`'s namespace CBO, an exact contract-readership exception in
  `qmx.yaml`, rises from warning to error with the new readers; the suppression
  composition snapshot records it.
