# Qualimetrix

**Fast PHP static analysis tool** focused on code quality metrics, complexity analysis, and architectural insights.

!!! warning "Beta software"
    Qualimetrix is a young project (currently in the `0.x` series). Expect rough edges, occasional bugs, and **breaking changes between minor versions** until `1.0`. Pin an exact version in your `composer.json` and review the [changelog](changelog.md) before upgrading.

---

## Why Qualimetrix?

- **Fast** — files are analysed in parallel, and unchanged files are parsed from cache
- **Deep OOP metrics** — Cyclomatic & Cognitive Complexity, LCOM4, TCC/LCC, RFC, Halstead, Maintainability Index
- **[Architecture checks](rules/architecture/index.md)** — layers and who may use whom, public contracts, cycles between modules, indirect routes, several independent policies
- **[Dependency queries](usage/snapshots.md)** — who uses a class and through what path, what changed between two saved analyses
- **Modern PHP** — built for PHP 8.4, leveraging php-parser v5
- **CI/CD ready** — text, JSON, Checkstyle, SARIF, and GitLab Code Quality output formats
- **Baseline support** — ignore known issues, focus on new code quality
- **Git integration** — focus reports on changed files and review [layer changes](usage/git-integration.md#movement)

## Quick Example

```bash
# Install
composer require --dev qualimetrix/qualimetrix

# Analyze your code
vendor/bin/qmx check src/

# Use with git pre-commit hook
vendor/bin/qmx hook:install

# Review changes against main
vendor/bin/qmx check src/ --report=git:main..HEAD
```

## Available Metrics

| Category            | Metrics                                                          |
| ------------------- | ---------------------------------------------------------------- |
| **Complexity**      | Cyclomatic (CCN), Cognitive Complexity, NPATH Complexity         |
| **Maintainability** | Halstead metrics, Maintainability Index                          |
| **Coupling**        | CBO, RFC, Instability, Abstractness, Distance from Main Sequence |
| **Cohesion**        | TCC/LCC, LCOM4, WMC                                              |
| **Size**            | LOC, Method Count, Class Count, Property Count                   |
| **Structure**       | DIT (Depth of Inheritance), NOC (Number of Children)             |
| **Architecture**    | Class and module cycles, layer policy, public contracts          |
| **Code Smells**     | Boolean arguments, eval, goto, debug code, empty catch, and more |

## Getting Started

Head to the [Quick Start](getting-started/quick-start.md) guide to integrate Qualimetrix into your project in minutes.

## For AI Agents

If you are an AI coding agent, start with [llms.txt](llms.txt). It summarizes the tool and links to a plain markdown copy of each page, so you load only what you need. Where the tool is installed, `vendor/bin/qmx man` prints the same texts without network access.
