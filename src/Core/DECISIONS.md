# Core decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Paths

**The two path values share a private segment normalizer.** A cancelled tail
means `/` for an absolute path and an invalid empty value for a relative one.
Keeping that distinction in each constructor avoids exposing a third path API
that returns a partially validated string.

**A file path is an `AbsolutePath` or a `RelativePath`, not a string.** As strings,
absolute, project-relative and Git-relative paths look alike, and comparing two
kinds gives a right answer only when the project root is also the Git root. One
path type with a kind field was rejected: a wrong kind would be found only at run
time. The PHPStan rule against string paths covers properties with a few known
names in selected namespaces, not parameters or array shapes, so review still has
to look at those.

**There is no third type for Git-relative paths.** The list of changed files
becomes project-relative where Git output is read, and a file outside the
project is dropped there. A third type would pass through many callers and
protect only that one place. The line and rename comparison inside
`Infrastructure/Git` keeps repository names as strings, because translation
would lose one side of a rename across the project border. Separate types for
the project root and the Git root were rejected too: both are ordinary absolute
paths.

**Path values are normalized as text and prove nothing about safety.** `..` is
resolved without touching the disk, which differs from the real path when a
component is a link. Refusing a leading `..` keeps a relative path inside its
base; it is not a guard against traversal. Before a write, resolve the target with
`TargetPath`.

**Only POSIX paths are supported.** A backslash is an ordinary character of a file
name, so replacing it with a slash would name a different file. Windows drive
and network paths are not supported.

## Selectors

**A selector over an open set of paths or PHP names states its kind: `exact`,
`subtree` or `regex`.** Bare strings and globs were rejected: the punctuation inside
a value decided what it meant. A regex is a fragment without delimiters, since
delimiters and modifiers would be a second grammar, and it must match the whole
subject. Architecture layer patterns are a separate language. Rule and channel
selectors choose from a closed set and take no regex.

## Reading code

**Whether a call runs or only creates a closure is answered once, by
`CaptureInvocation`.** `f(...)` and `f(?, 1)` run nothing by themselves, but a pipe
or an immediate call runs them at once. Every rule and metric asks this class; when
each decided alone, they disagreed. A capture in a branch counts as a call there. A
separate "may be called" query was rejected: it would let a reader judge
`$x |> ($c ? f(...) : g(...))` and `$c ? f($x) : g($x)` differently.

**`SuperglobalRead` recognises only names written in the code.** `$$name` with an unknown
value is a missed read on purpose: guessing would report ordinary dynamic variables.
