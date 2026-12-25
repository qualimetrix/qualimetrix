# Module documentation

Read before writing or changing the documents of a module under `src/`, and
before recording a design decision.

A converted module has up to two files in its root, and no README:

| File                                                              | Answers                                                                       | Limit      |
| ----------------------------------------------------------------- | ----------------------------------------------------------------------------- | ---------- |
| [`DECISIONS.md`](../../src/Analysis/Policy/Baseline/DECISIONS.md) | Which rules are in force, why, and what was already rejected                  | 1000 words |
| `AGENTS.md`                                                       | Where the module ends, what else a change touches, which mistakes stay silent | 800 words  |

Create a file only when it has something to say. Beside each `AGENTS.md` keep
`CLAUDE.md` as a symbolic link to it: Claude Code loads the link when it reads a
file of the module. Codex loads only the files from the repository root down to
the launch directory, so it depends on the pointer in the root `AGENTS.md`.

## What belongs there

Keep a line only if an agent without it would make a mistake or search for long.

The decisions file, two to six lines per decision:

- the rule in bold, then the reason and the rejected alternatives;
- only rules in force. When a decision changes, rewrite its entry; history is in
  Git. No dates, numbers or status;
- record a decision when somebody could reasonably propose the rejected variant
  again and the code, tests and docblocks do not say why it was rejected;
- include limits accepted on purpose, so that nobody "fixes" them.

The map, `AGENTS.md`:

- the boundary: what the module owns and which neighbour owns the rest;
- the flow in a few steps, naming the entry points;
- a table of common changes: where to start, what else must change, which test
  fails when it is forgotten. Prefer the places that fail silently;
- traps: rules that look optional and are not.

## What does not belong there

- File trees, class lists and signatures: read the code.
- Details of one class or method: its docblock.
- Behaviour and formats as users see them: the website.
- Measurements, format history and descriptions of finished work: Git and
  `CHANGELOG.md`.

A long row in the table of changes is a reason to simplify the code. A file that
does not fit its limit is a reason to check the boundary of the module.

## Writing and checking

Compressing a text distorts it: a condition gets lost and the rule becomes false.
Check every sentence and every table row against the code, and have a reviewer who
did not write the text do the same. Open the named tests and confirm that they
fail for the mistake they stand for.

Update the files in the change that makes them wrong. A change inside a class
normally touches neither.

## Where a decision goes

- One module: its decisions file. A module that still has a README may get this
  file before it is converted.
- Several modules: the module that owns the rule; the others need no copy.
- A tool outside `src/` (`finding-gate/`, `html-report/`, a directory under
  `scripts/`): a decisions file in its directory.
- The whole repository, a control under `governance/`, or a tool without its own
  directory: `docs/DECISIONS.md`.

Do not start a series of numbered records: they were replaced by these files.

## Converting a module

Convert when work in the module is under way anyway; there is no separate campaign.

1. Write the files that have something to say, from the code, the README and the
   decisions file the module already has. Where a text and the code disagree, the
   code is right.
2. Remove the README and correct the links to it. Search `governance/` and `tests/`
   for its path: a test may read it, as `DocumentationRuleSurfaceTest` reads the
   CLI alias table of Configuration. Move such content and the test together. In
   the ownership map of `scripts/generate-modular-architecture-production-inventory.php`
   replace the README with the new files, `CLAUDE.md` included, and run
   `composer architecture:generate`. The package and the phar already leave these
   file names out.
3. Have the result reviewed as described above.
