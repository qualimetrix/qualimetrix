# Usage Scenarios
<!-- man: guide usage-scenarios -->

Qualimetrix fits into several development workflows. This page describes the most common scenarios and recommended configurations for each.

---

## CI/CD Pipeline

The most common scenario. Qualimetrix runs on every push or pull request and blocks merges if quality standards are not met.

**Recommended configuration:**

- Use `only_rules` in your config file to pin the set of active rules. This prevents new rules from breaking your pipeline when you upgrade Qualimetrix.
- The default `--fail-on=error` allows warnings without failing the build. Use `--fail-on=warning` if you want strict enforcement.
- Use a [baseline](baseline.md) for legacy projects to focus on new violations only.
- Use `--format=github` for inline annotations in GitHub PRs, or `--format=sarif` for the GitHub Security tab.

**Example config (qmx.yaml):**

```yaml
fail_on: error

only_rules:
  - complexity.*
  - coupling.cbo
  - size.*

rules:
  complexity.ccn:
    callable:
      warning: 10
      error: 20
```

**Example GitHub Actions workflow:**

```yaml
- name: Run Qualimetrix
  run: vendor/bin/qmx check src/ --format=github --no-progress
```

Since `--fail-on=error` is the default, you don't need to specify it explicitly.

### Upgrading Qualimetrix in CI

When upgrading Qualimetrix to a new version, new rules may be added. If you use `only_rules`, new rules won't activate automatically. If you don't use `only_rules`, review the CHANGELOG for new rules and either:

- Add them to `disabled_rules` if you don't want them
- Accept what a new rule finds now: `vendor/bin/qmx baseline:update baseline.json src/ --accept-new=<channel>`. Generating the baseline again would also accept everything that got worse since

!!! tip
    Combining `only_rules` with a baseline gives you the most stable CI experience. You control exactly which rules run and which existing violations are ignored.

---

## Pre-commit Hook

Fast feedback loop during local development. Qualimetrix checks only staged files before each commit.

**Setup:**

```bash
vendor/bin/qmx hook:install
```

**How it works:**

- Analyzes only staged PHP files (fast)
- Blocks the commit if error-severity violations are found
- Respects your project's `qmx.yaml` and baseline

**Tips:**

- If a commit is blocked, you can fix the issues or skip the hook with `git commit --no-verify`
- The hook automatically analyzes only staged files
- Warnings pass through by default. The hook passes no `--fail-on`, so set `fail_on: warning` in `qmx.yaml` for stricter enforcement

!!! note
    The hook takes the list of files from the index and reads them from the working tree. After a partial `git add -p` it also judges the lines you did not stage.

---

## AI-Assisted Development

A developer (with or without an AI coding assistant) writes code, then runs Qualimetrix to check quality before submitting for review.

**Workflow:**

1. Write or generate code
2. Run `vendor/bin/qmx check src/ --format=text` to get a list of violations
3. Review the results and decide what to fix, ignore, or suppress
4. For issues worth fixing, either fix manually or delegate to your AI assistant with a specific instruction like "reduce cyclomatic complexity of method X by extracting helper methods"
5. Re-run Qualimetrix to verify fixes

**Tips:**

- Use `--format=json` if your AI tool works better with structured data
- Use `--report=git:main..HEAD` to focus publication on changed files under the [Git scope rules](git-integration.md#how---report-works)
- Without `--format` you get a summary; `--format=text` prints one finding per line

---

## Code Review

Qualimetrix annotates pull requests with quality findings, giving reviewers objective data alongside the code diff.

**GitHub -- inline annotations (recommended):**

```yaml
- name: Run Qualimetrix
  run: vendor/bin/qmx check src/ --format=github --no-progress
```

Violations appear as warning/error annotations directly on the changed lines in the PR diff. No extra setup required. Only errors cause the build to fail (the default).

**GitHub -- Security tab:**

```yaml
- name: Run Qualimetrix
  run: vendor/bin/qmx check src/ --format=sarif --no-progress > results.sarif

- name: Upload SARIF
  uses: github/codeql-action/upload-sarif@v3
  if: always()
  with:
    sarif_file: results.sarif
```

**GitLab -- Code Quality widget:**

```yaml
script:
  - vendor/bin/qmx check src/ --format=gitlab --no-progress > gl-code-quality-report.json
artifacts:
  reports:
    codequality: gl-code-quality-report.json
```

**Scoped reporting:**

To limit code findings to changed files while retaining relevant namespace/project
results and project-scoped configuration diagnostics:

```bash
vendor/bin/qmx check src/ --report=git:main..HEAD --format=github --no-progress
```

!!! tip
    Scoped reporting with `--report=git:main..HEAD` is especially useful for large projects where a full report would overwhelm reviewers with pre-existing issues.

---

## Comparison

| Scenario          | Recommended format             | Key options                                            |
| ----------------- | ------------------------------ | ------------------------------------------------------ |
| CI/CD             | `github` or `sarif`            | `only_rules` in config, `--fail-on=warning` for strict |
| Pre-commit        | `summary` (default)            | Automatic via `hook:install`                           |
| AI-assisted       | `text` or `json`               | `--report=git:main..HEAD`                              |
| Code review       | `github`, `sarif`, or `gitlab` | `--report=git:main..HEAD`                              |
| Suppression audit | `suppressed`                   | See [Output Formats](output-formats.md#suppressed)     |
