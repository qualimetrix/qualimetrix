# Quick Start
<!-- man: guide quick-start -->

Three ways to integrate Qualimetrix into your project:

1. **Pre-commit Hook** — check before every commit
2. **GitHub Action** — automatic checks in CI/CD
3. **Docker** — run without installing PHP locally

---

## Your First Analysis

### Install

```bash
composer require --dev qualimetrix/qualimetrix
```

### Run the analysis

```bash
vendor/bin/qmx check src/
```

<!-- llms:skip-begin -->
### Interpret the output

The default output shows a health summary with scores by category:

```
Qualimetrix — 127 files analyzed, 2.3s

Health ████████████████████░░░░░░░░░░ 67.2% Fair

  Complexity      ██████████████████████████░░░░ 85.1% Excellent
  Cohesion        ████████████░░░░░░░░░░░░░░░░░░ 42.3% Poor
  Coupling        █████████████████░░░░░░░░░░░░░ 55.8% Fair
  Typing          ████████████████████████████░░ 92.0% Excellent
  Maintainability ████████████████████░░░░░░░░░░ 64.5% Good

Worst namespaces
  38 App\Service (12 classes, 28 violations) — Ranking (at or below catalog warning): cohesion, coupling
  42 App\Repository (8 classes, 15 violations) — Ranking (at or below catalog warning): cohesion

45 violations (12 errors, 33 warnings) | Tech debt: 2d 4h (8.5 min/kLOC)

Hints: --detail to list violations (up to 200; --detail=all for every one) | --namespace='subtree:App\Service' to drill down | --format=html -o report.html for full report
Explain a rule: qmx man rule complexity.ccn
Manual: qmx man · https://qualimetrix.dev
```

Each category gets a label: **Excellent** (top quality), **Good** (solid), **Fair** (room for improvement), **Poor** (needs attention), or **Critical** (action required). The "Worst namespaces" section highlights where to focus first.

<!-- llms:skip-end -->

### Drill down into a namespace

Investigate a specific namespace to see its classes and violations:

```bash
vendor/bin/qmx check src/ --namespace='subtree:App\Service'
```

### See detailed violations

List individual violations with file paths, line numbers, and remediation hints:

```bash
vendor/bin/qmx check src/ --detail
```

### Generate an HTML report

For a full interactive report with charts and drill-down navigation:

```bash
vendor/bin/qmx check src/ --format=html -o report.html
```

Open `report.html` in your browser to explore the results.

### Look something up

The documentation is built in and works offline:

```bash
vendor/bin/qmx man                  # what it covers
vendor/bin/qmx man complexity.ccn   # a rule, key, command or format by name
```

---

## 1. Pre-commit Hook

Automatic checking of staged files before every commit.

### Installation

```bash
vendor/bin/qmx hook:install
```

This writes `.git/hooks/pre-commit`, naming the binary that installed it. The
file is yours: edit it and the hook keeps running, reinstall with `--force`
and your edits are backed up beside it.

If a hook is already there, `hook:install` refuses until you pass `--force`,
and backs up what it replaces.

!!! warning "Upgrading from 0.27.0 or earlier"

    Earlier releases installed the hook as a symlink into a script that is no
    longer shipped, so that link now leads nowhere and git runs nothing. Run
    `vendor/bin/qmx hook:install --force` to replace it. `hook:status` says so
    too.

### Usage

After installation, the hook runs automatically on every `git commit`:

```bash
git add src/MyClass.php
git commit -m "Add new feature"

# Hook will run automatically:
# Running Qualimetrix on staged files...
# Qualimetrix passed.
```

### Bypassing the Hook

```bash
# Skip the check for a specific commit
git commit --no-verify -m "WIP: work in progress"
```

### Setting Up Baseline

If the project already contains legacy code with violations:

```bash
# Create a baseline for existing issues
vendor/bin/qmx baseline:generate baseline.json src/

# Now the hook will ignore issues from the baseline
git commit -m "Add feature"
```

### Removing the Hook

```bash
vendor/bin/qmx hook:uninstall
```

---

## 2. GitHub Action

Automatic analysis on push and pull request. See the [GitHub Actions guide](../ci-cd/github-actions.md) for detailed configuration.

### Quick Setup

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
        uses: qualimetrix/qualimetrix@v0.40.0
        with:
          paths: 'src/'
          baseline: 'baseline.json'
```

---

## 3. Docker

The image caches ASTs below `/cache`. Mount a persistent volume there, separate for each uid, to retain them across runs. The old checkout `.qmx-cache` is not read; `--clear-cache` affects all projects sharing this user cache. Automatic process-worker selection can warn and fall back to sequential after a failed ten-second first-start probe. The image includes pcntl: `docker stop` interrupts PID 1 with SIGTERM and releases temporary report files and worker startup logs, including runs reporting to stdout.

Run analysis in a container without installing PHP locally.

### Building the Image

Run this in a Qualimetrix checkout. Docker builds `qmx.phar` and links `qmx`
to it. Then switch to your project for the analysis. For version settings
and Git hook requirements, see [Installation](installation.md#docker).

```bash
docker build -t qmx .
```

### Usage

```bash
# Analyze the current directory
docker run --rm -v $(pwd):/app qmx check src/

# With baseline
docker run --rm -v $(pwd):/app qmx check src/ --baseline=baseline.json

# With configuration
docker run --rm -v $(pwd):/app qmx check src/ --config=qmx.yaml

# JSON output
docker run --rm -v $(pwd):/app qmx check src/ --format=json
```

### Docker Compose

```yaml
# docker-compose.yml
services:
  qmx:
    # The image built by `docker build -t qmx .` above, in the Qualimetrix
    # checkout. No image is published to a registry yet.
    image: qmx:latest
    volumes:
      - .:/app:ro
      - ./baseline.json:/app/baseline.json
      - qmx-cache:/cache
    command: check src/ --baseline=baseline.json
volumes:
  qmx-cache:
```

```bash
docker-compose run --rm qmx
```

### CI/CD with Docker

=== "GitLab CI"

    ```yaml
    # .gitlab-ci.yml
    qmx:
      stage: test
      image:
        name: qmx:latest
        entrypoint: [""]
      script:
        - qmx check src/ --baseline=baseline.json --format=json > qmx-results.json
      artifacts:
        when: always
        paths:
          - qmx-results.json
    ```

=== "Jenkins"

    ```groovy
    // Jenkinsfile
    pipeline {
        agent any
        stages {
            stage('Qualimetrix Analysis') {
                steps {
                    script {
                        docker.image('qmx:latest').inside('--entrypoint=""') {
                            sh 'qmx check src/ --baseline=baseline.json'
                        }
                    }
                }
            }
        }
    }
    ```

---

## Excluding Paths

Suppress violations with explicit path selectors. Useful for generated code, DTOs, or entity classes.

!!! note
    Excluded files are still analyzed (metrics are collected) — only violations are suppressed.

=== "YAML Configuration"

    ```yaml
    # qmx.yaml
    suppress_paths:
      - subtree: src/Entity
      - subtree: src/DTO
    ```

=== "CLI"

    ```bash
    vendor/bin/qmx check src/ --suppress-path='subtree:src/Entity' --suppress-path='regex:.*/DTO/.*'
    ```

CLI selectors are merged with those defined in the config file.

---

<!-- llms:skip-begin -->
## Method Comparison

| Method              | When to use       | Advantages                                | Disadvantages                      |
| ------------------- | ----------------- | ----------------------------------------- | ---------------------------------- |
| **Pre-commit Hook** | Local development | Fast feedback, prevents bad commits       | Can be bypassed with `--no-verify` |
| **GitHub Action**   | CI/CD pipeline    | Automatic for all PRs, cannot be bypassed | Slower than local                  |
| **Docker**          | Clean environment | No local PHP needed, reproducible         | Requires Docker, slower            |

### Recommended Strategy

- **Small teams (1-5):** Pre-commit Hook + GitHub Action
- **Medium teams (5-20):** GitHub Action (required) + Pre-commit Hook (optional) + Docker for devs without PHP
- **Large teams (20+):** GitHub Action with baseline (required) + Docker

---

<!-- llms:skip-end -->

## Troubleshooting

### Pre-commit Hook Not Working

**Hook does not run on commit:**

```bash
# Check that the hook exists and is executable
ls -la .git/hooks/pre-commit
chmod +x .git/hooks/pre-commit
```

**`qmx binary not found`:**

```bash
composer install
ls -la vendor/bin/qmx
```

### Docker Permission Issues

```bash
# Linux with SELinux: add :z flag
docker run --rm -v $(pwd):/app:z qmx check src/
```
