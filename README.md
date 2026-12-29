# Qualimetrix

Static analysis tool for PHP code quality metrics.

**[Documentation](https://qualimetrix.dev/)** | [Quick Start](https://qualimetrix.dev/getting-started/quick-start/) | [llms.txt](https://qualimetrix.dev/llms.txt)

## Features

- **Complexity Metrics**: Cyclomatic (CCN), Cognitive, NPATH
- **Maintainability**: Halstead metrics, Maintainability Index
- **Coupling**: RFC, Instability, Abstractness, Distance from Main Sequence
- **Cohesion**: TCC/LCC, LCOM4, WMC
- **Size**: LOC, Class/Method/Property Count
- **Structure**: DIT, NOC
- **Architecture**: Class cycle detection, [named views](https://qualimetrix.dev/guides/modular-monolith-boundaries/) for independent module and role boundaries, public surfaces and group containment

## Quick Start

```bash
# Install
composer require --dev qualimetrix/qualimetrix

# Analyze
vendor/bin/qmx check src/

# With specific format
vendor/bin/qmx check src/ --format=json

# Pre-commit hook
vendor/bin/qmx hook:install

# Look up a rule, key, command or format offline
vendor/bin/qmx man complexity.ccn
```

## Output Formats

| Format       | Use Case                                                                             |
| ------------ | ------------------------------------------------------------------------------------ |
| `summary`    | CLI, human-readable overview — the default                                           |
| `text`       | CLI, one line per finding                                                            |
| `json`       | CI/CD integration                                                                    |
| `metrics`    | Raw metric values for every symbol                                                   |
| `health`     | Health-score table with worst contributors                                           |
| `html`       | Interactive treemap report (`-o report.html`)                                        |
| `checkstyle` | Jenkins, SonarQube                                                                   |
| `sarif`      | GitHub Security, VS Code                                                             |
| `gitlab`     | GitLab Code Quality                                                                  |
| `github`     | GitHub Actions inline PR annotations                                                 |
| `suppressed` | Auditing what a run held back and why (`--show-suppressed` for a partial prose view) |

## Configuration

Create `qmx.yaml` ([full format](https://qualimetrix.dev/getting-started/configuration/)):

```yaml
rules:
  complexity.ccn:
    callable:
      warning: 15
      error: 25
```

Or use CLI options:

```bash
vendor/bin/qmx check src/ --cyclomatic-warning=15 --cyclomatic-error=25
```

## Snapshots and queries

Plain `check` leaves no snapshot. For a report and saved evidence from the
same configured run, use `vendor/bin/qmx check --snapshot` without paths,
a Git report or a baseline. Capture needs extra memory. Keep the full ID
from the `Snapshot:` diagnostic for `snapshot:show ID` or an independent
offline check with `snapshot:validate ID`.

Snapshots require `ext-sqlite3` (SQLite 3.31.0+) in the PHP CLI running
QMX, including the PHAR. Check with `php --ri sqlite3`. The Docker image
includes it. To see who uses a class and why it belongs to a
layer, run these from your project root with your own class and view names:

```bash
vendor/bin/qmx snapshot:graph:dependents 'App\Orders\FilterExpressionReader'
vendor/bin/qmx snapshot:graph:consumers 'App\Orders\FilterToken' --by=class --transitive
vendor/bin/qmx snapshot:views:explain 'App\Orders\FilterExpressionReader' --view=default
vendor/bin/qmx snapshot:export --format=json --output=graph.json
```

Use [architecture rules](https://qualimetrix.dev/rules/architecture/#forbidden-reach)
to forbid indirect access through other classes. Configure `architecture.entry_points`
to run `snapshot:graph:unreached`. Review the results for dynamic uses such as
dependency injection and for tests outside the analysed scope.

Queries refresh stale results by default. To reproduce an answer later,
keep the full ID from `snapshot:create --pin=before` and pass it to graph
or view queries as `--snapshot=ID`. See [Snapshots and queries](https://qualimetrix.dev/usage/snapshots/)
for storage requirements, limits and incomplete results.

## Git Integration

```bash
# Show staged-file violations and project-level findings
vendor/bin/qmx check src/ --report=git:staged

# Show violations in changed files
vendor/bin/qmx check src/ --report=git:main..HEAD
```

## Baseline Support

```bash
# Generate baseline for existing violations
vendor/bin/qmx baseline:generate baseline.json src/

# Use baseline
vendor/bin/qmx check src/ --baseline=baseline.json
```

## Documentation

- [Quick Start](https://qualimetrix.dev/getting-started/quick-start/)
- [Architecture](docs/ARCHITECTURE.md)
- [Analysis capability index](src/Analysis/README.md)
- [GitHub Action](https://qualimetrix.dev/ci-cd/github-actions/)
- [Changelog](CHANGELOG.md)
- [llms.txt](https://qualimetrix.dev/llms.txt) — index for AI agents, with a link to a plain markdown copy of each documentation page

## Requirements

- PHP 8.4+
- Composer

## Development

```bash
composer install
composer test      # Run tests
composer phpstan   # Static analysis
composer check     # Full validation
```

For a local edit to Complexity, Cohesion or Design, run the subject tests
alongside the aggregation and CLI checks from the repository root:

```bash
subject=Complexity  # or Cohesion or Design
vendor/bin/phpunit -c phpunit.xml.dist --no-coverage \
  --exclude-group=benchmark --exclude-group=finding-gate-e2e \
  "tests/Analysis/Evidence/$subject/Unit" "tests/Analysis/Evidence/$subject/Integration" \
  tests/Analysis/Evidence/Measurement/Integration/Aggregation/MetricInvariantTest.php \
  tests/Analysis/Evidence/Measurement/Integration/Aggregation/GoldenFileAggregationTest.php \
  tests/Infrastructure/Console/Functional/Check/CheckCommandTest.php
```

This is a focused check. It omits other consumers, governance and static
analysis. Follow the [validation order](https://github.com/qualimetrix/qualimetrix/blob/main/AGENTS.md#efficient-validation-order)
for affected consumers and local checks. Review can start while CI runs
`composer check` on the integration PR. For Finding Gate or corpus
changes, also run `composer check:gate`; see the [gate guide](finding-gate/README.md)
for comparisons against a reference revision.

## License

MIT
