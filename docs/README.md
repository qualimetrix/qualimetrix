# Documentation Index — Qualimetrix

Where to find what. Each document below owns its subject; this index only points.

## Using the tool

- **[Quick Start](../website/docs/getting-started/quick-start.md)** — first run and integration options
- **[GitHub Action](../website/docs/ci-cd/github-actions.md)** — CI integration
- **[Documentation website](https://qualimetrix.dev/)** — all user-facing documentation

## Understanding the code

- **[Architecture](ARCHITECTURE.md)** — module boundaries, the five-phase pipeline, invariants and how to extend the system
- **[Repository decisions](DECISIONS.md)** — decisions that apply to the whole repository, with their reasons
- **[Analysis modules](../src/Analysis/README.md#current-leaves)** — every analysis module and its document
- **[Core](../src/Core/README.md)** — shared primitives and contracts
- **[Reporting](../src/Reporting/README.md)** — reports and output formats
- **[Infrastructure](../src/Infrastructure/README.md)** — CLI, dependency injection, parsing and caching

## Contributing

Start with [AGENTS.md](../AGENTS.md): the working rules, commands and validation
order for people and AI agents. `CLAUDE.md` is a link to the same file. It names
the document to read for each kind of work in [`docs/internal/`](internal/).

The full check is `composer check`. It runs, in this order:

1. `composer check-leaks` — private paths and names in tracked files.
2. `composer check:code:tests` — code style, PHPUnit, test names, JavaScript tests and the Python tests of the validation tools.
3. PHPStan side by side with three groups: `check:docs` (website build),
   `check:artifacts` (generated files are current) and `check:self` (Qualimetrix on its own code).

Requirements and versions are in [`composer.json`](../composer.json).
