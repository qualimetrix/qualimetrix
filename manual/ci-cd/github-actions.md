# GitHub Actions Integration
<!-- man: guide github-actions -->

The Qualimetrix provides a GitHub Action for easy integration into your CI/CD pipelines.

## Quick Start

```yaml
# .github/workflows/quality.yml
name: Code Quality

on: [push, pull_request]

jobs:
  qmx:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v5

      - name: Run Qualimetrix
        uses: qualimetrix/qualimetrix@v0.36.0
        with:
          paths: 'src/'
          baseline: 'baseline.json'
```

## Inputs

| Input               | Description                                                              | Required | Default |
| ------------------- | ------------------------------------------------------------------------ | -------- | ------- |
| `paths`             | Paths to analyze (space-separated)                                       | No       | `src/`  |
| `baseline`          | Path to baseline file                                                    | No       | -       |
| `config`            | Path to config file                                                      | No       | -       |
| `format`            | Output format: `text`, `json`, `sarif`, `gitlab`, `github`, `suppressed` | No       | `text`  |
| `php-version`       | PHP version to use                                                       | No       | `8.4`   |
| `working-directory` | Working directory for analysis                                           | No       | `.`     |

## Outputs

| Output       | Description                                                                                                                                           |
| ------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| `violations` | Number of violations in the report for the formats `text`, `json`, `sarif` and `gitlab`; otherwise empty, also when there is no report                |
| `exit-code`  | Exit code (0 = clean, 1 = warnings, 2 = errors, 3 = input/config/environment refusal, 4 = incomplete analysis or coordinator OOM, 5 = internal error) |

For [Git comparisons](../usage/git-integration.md#movement), run the CLI
directly with `--report=git:origin/main..HEAD` after fetching the base
and installing dependencies. The action has no `report` input. Preserve
exit 4 even if no annotations are visible on the PR diff.

## Examples

<!-- llms:skip-begin -->
### With Baseline

```yaml
- name: Run Qualimetrix
  uses: qualimetrix/qualimetrix@v0.36.0
  with:
    paths: 'src/'
    baseline: 'baseline.json'
```

### Multiple Paths

```yaml
- name: Run Qualimetrix
  uses: qualimetrix/qualimetrix@v0.36.0
  with:
    paths: 'src/ lib/ app/'
    config: 'qmx.yaml'
```
<!-- llms:skip-end -->

### SARIF Output for GitHub Security Tab

```yaml
jobs:
  qmx:
    runs-on: ubuntu-latest
    permissions:
      security-events: write
      contents: read

    steps:
      - uses: actions/checkout@v5

      - name: Run Qualimetrix
        id: qmx
        uses: qualimetrix/qualimetrix@v0.36.0
        with:
          paths: 'src/'
          format: 'sarif'
        continue-on-error: true

      - name: Upload SARIF to GitHub Security
        uses: github/codeql-action/upload-sarif@v3
        if: always()
        with:
          sarif_file: results.sarif
          category: qmx

      - name: Fail if violations found
        if: steps.qmx.outputs.exit-code != '0'
        run: exit ${{ steps.qmx.outputs.exit-code }}
```

### Inline PR Annotations (Recommended)

The simplest way to see violations directly in your PR diff. No extra upload steps needed.

```yaml
jobs:
  qmx:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v5

      - name: Setup PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'

      - name: Install dependencies
        run: composer install

      - name: Run Qualimetrix
        run: vendor/bin/qmx check src/ --format=github --no-progress
```

Violations appear as warning and error annotations directly on the changed lines. By default, `--fail-on=error` — warnings are shown but don't fail the build. Add `--fail-on=warning` for stricter enforcement.

!!! tip
    For both inline annotations AND Security tab results, run Qualimetrix twice — once with `--format=github` and once with `--format=sarif`.

### JSON Output with Artifacts

```yaml
- name: Run Qualimetrix
  uses: qualimetrix/qualimetrix@v0.36.0
  with:
    paths: 'src/'
    format: 'json'

- name: Upload results
  if: always()
  uses: actions/upload-artifact@v6
  with:
    name: qmx-results
    path: qmx-results.json
```

### Using Outputs

```yaml
- name: Run Qualimetrix
  id: qmx
  uses: qualimetrix/qualimetrix@v0.36.0
  with:
    paths: 'src/'
  continue-on-error: true

# The job needs `permissions: { contents: read, pull-requests: write }`.
- name: Comment on PR
  if: github.event_name == 'pull_request'
  uses: actions/github-script@v7
  with:
    script: |
      github.rest.issues.createComment({
        issue_number: context.issue.number,
        owner: context.repo.owner,
        repo: context.repo.repo,
        body: `## Qualimetrix Results\n\n` +
              `Violations found: ${{ steps.qmx.outputs.violations }}\n` +
              `Exit code: ${{ steps.qmx.outputs.exit-code }}`
      })
```

### Matrix Testing

```yaml
jobs:
  qmx:
    runs-on: ubuntu-latest
    strategy:
      matrix:
        php-version: ['8.4', '8.5']

    steps:
      - uses: actions/checkout@v5

      - name: Run Qualimetrix
        uses: qualimetrix/qualimetrix@v0.36.0
        with:
          paths: 'src/'
          php-version: ${{ matrix.php-version }}
```

<!-- llms:skip-begin -->
## Complete Workflow Example

```yaml
name: Code Quality

on:
  push:
    branches: [main, master, develop]
  pull_request:
    branches: [main, master, develop]

jobs:
  qmx-basic:
    name: Qualimetrix
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v5

      - name: Run Qualimetrix
        uses: qualimetrix/qualimetrix@v0.36.0
        with:
          paths: 'src/'
          baseline: 'baseline.json'
          format: 'text'

  qmx-sarif:
    name: Qualimetrix (SARIF)
    runs-on: ubuntu-latest
    permissions:
      security-events: write
      contents: read
    steps:
      - uses: actions/checkout@v5

      - name: Run Qualimetrix
        id: qmx
        uses: qualimetrix/qualimetrix@v0.36.0
        with:
          paths: 'src/'
          baseline: 'baseline.json'
          format: 'sarif'
        continue-on-error: true

      - name: Upload SARIF results
        uses: github/codeql-action/upload-sarif@v3
        if: always()
        with:
          sarif_file: results.sarif
          category: qmx

      - name: Fail if violations found
        if: steps.qmx.outputs.exit-code != '0'
        run: exit ${{ steps.qmx.outputs.exit-code }}
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
## Integration with Other Tools

### With PHPStan

```yaml
jobs:
  quality:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v5

      - name: Setup PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'

      - name: Install dependencies
        run: composer install

      - name: Run PHPStan
        run: vendor/bin/phpstan analyse

      - name: Run Qualimetrix
        uses: qualimetrix/qualimetrix@v0.36.0
        with:
          paths: 'src/'
```
<!-- llms:skip-end -->

## Troubleshooting

### "Can't find 'action.yml'"

The releases v0.28.0–v0.36.0 were published without the action. Use a later one.

### Which version runs

1. The version your project requires, also as a dev dependency.
2. Otherwise the release named in `uses:`, installed globally. For a branch or a commit it is the latest release.

To keep CI and local runs on the same version, require it in `composer.json`:

```json
{
  "require-dev": {
    "qualimetrix/qualimetrix": "^0.36"
  }
}
```

### SARIF upload fails

Ensure correct permissions:

```yaml
permissions:
  security-events: write
  contents: read
```

### Working directory issues

If your PHP project is in a subdirectory:

```yaml
with:
  working-directory: './backend'
  paths: 'src/'
```

<!-- llms:skip-begin -->
## Performance Tips

1. **Use caching** for composer dependencies:

    ```yaml
    - name: Cache composer dependencies
      uses: actions/cache@v5
      with:
        path: ~/.composer/cache
        key: ${{ runner.os }}-composer-${{ hashFiles('**/composer.lock') }}
    ```

   If caching ASTs with `actions/cache`, use the user `qmx` directory outside the checkout (usually `~/.cache/qmx` on Linux), under the runner uid with no group/other write. Restore only from a trusted source: cache entries remain untrusted input and obsolete entries are misses. `--clear-cache` affects every project sharing the root.

2. **Use baseline** to focus on new issues only
3. **Limit paths** to relevant source directories
<!-- llms:skip-end -->

**See also:**

- [Exit codes](../usage/output-formats.md#exit-codes) — what makes the build fail
- [Baseline](../usage/baseline.md) — accept what is there now and fail only on new or worse findings
