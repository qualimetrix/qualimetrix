# Other CI Systems
<!-- man: guide other-ci -->

Qualimetrix works with any CI system that can run PHP. This page shows how to set it up in the most popular ones.

## GitLab CI

If you add `--report=git:origin/main..HEAD`, fetch the base and keep stderr
and the process exit code. An empty Code Quality array can accompany exit 4
when a [layer comparison](../usage/git-integration.md#movement) is incomplete.

GitLab `cache:paths` inside the checkout cannot represent qmx's supported user-cache location. Do not point `cache.dir` into the project. Restore the external user cache only under a trusted runner uid; foreign or obsolete records are misses.

GitLab has a built-in Code Quality widget that shows issues right in merge requests. Qualimetrix supports the GitLab format natively.

```yaml
# .gitlab-ci.yml
code_quality:
  stage: test
  image: composer:2
  before_script:
    - composer install
  script:
    - vendor/bin/qmx check src/ --format=gitlab > gl-code-quality-report.json
  artifacts:
    reports:
      codequality: gl-code-quality-report.json
```

The `--format=gitlab` flag produces output in GitLab Code Quality format. Once configured, you will see code quality findings directly in your merge request diffs. To ignore pre-existing violations, add `--baseline=baseline.json` to the `qmx check` command.

<!-- llms:skip-begin -->
### Using a Baseline

To ignore known issues in a legacy project:

```yaml
code_quality:
  stage: test
  image: composer:2
  before_script:
    - composer install
  script:
    - vendor/bin/qmx check src/ --format=gitlab --baseline=baseline.json > gl-code-quality-report.json
  artifacts:
    reports:
      codequality: gl-code-quality-report.json
```
<!-- llms:skip-end -->

## Jenkins

Jenkins works well with Checkstyle format. The [Warnings Next Generation](https://plugins.jenkins.io/warnings-ng/) plugin can parse Checkstyle XML and display results in the Jenkins UI.

```groovy
pipeline {
    agent any
    stages {
        stage('Code Quality') {
            steps {
                sh 'composer install'
                sh 'vendor/bin/qmx check src/ --format=checkstyle > checkstyle-result.xml'
            }
        }
    }
    post {
        always {
            recordIssues tools: [checkStyle(pattern: 'checkstyle-result.xml')]
        }
    }
}
```

Make sure to install the Warnings Next Generation plugin first. It provides the `recordIssues` step used above.

## CircleCI

```yaml
# .circleci/config.yml
version: 2.1

jobs:
  code-quality:
    docker:
      - image: cimg/php:8.4
    steps:
      - checkout
      - run: composer install
      - run: vendor/bin/qmx check src/
```

<!-- llms:skip-begin -->
### Storing Results as Artifacts

```yaml
jobs:
  code-quality:
    docker:
      - image: cimg/php:8.4
    steps:
      - checkout
      - run: composer install
      - run: vendor/bin/qmx check src/ --format=json > qmx-results.json
      - store_artifacts:
          path: qmx-results.json
          destination: code-quality
          when: always
```
<!-- llms:skip-end -->

## Bitbucket Pipelines

```yaml
# bitbucket-pipelines.yml
pipelines:
  default:
    - step:
        name: Code Quality
        image: composer:2
        script:
          - composer install
          - vendor/bin/qmx check src/
```

<!-- llms:skip-begin -->
### With Caching

```yaml
pipelines:
  default:
    - step:
        name: Code Quality
        image: composer:2
        caches:
          - composer
        script:
          - composer install
          - vendor/bin/qmx check src/
```
<!-- llms:skip-end -->

## Generic CI (Any System)

No matter what CI system you use, the setup follows the same steps:

### 1. Install Dependencies

```bash
composer install
```

### 2. Run the Analysis

```bash
vendor/bin/qmx check src/
```

### 3. Choose the Right Format

Pick the output format that works best with your CI system:

| Format     | Flag                  | Best For                                |
| ---------- | --------------------- | --------------------------------------- |
| Text       | `--format=text`       | Console output, simple CI               |
| JSON       | `--format=json`       | Custom integrations, scripts            |
| Checkstyle | `--format=checkstyle` | Jenkins, tools that read Checkstyle XML |
| SARIF      | `--format=sarif`      | GitHub, VS Code, security dashboards    |
| GitHub     | `--format=github`     | GitHub Actions inline annotations       |
| GitLab     | `--format=gitlab`     | GitLab Code Quality widget              |
| Suppressed | `--format=suppressed` | Auditing what a run held back and why   |

### 4. Handle Exit Codes

Process workers require `proc_open` and, outside Windows, `ext-posix`. On an eligible run, explicit `--workers=N>1` refuses with environment exit 3 if the first worker cannot answer within 10 seconds; automatic selection warns and runs sequentially.

Qualimetrix uses standard exit codes:

| Exit Code | Meaning                                                                |
| --------- | ---------------------------------------------------------------------- |
| `0`       | No violations                                                          |
| `1`       | Warnings found (but no errors)                                         |
| `2`       | Errors found                                                           |
| `3`       | Configuration, input or environment refusal                            |
| `4`       | Incomplete analysis, missing strict policy evidence or coordinator OOM |
| `5`       | Internal tool error                                                    |

Most CI systems treat a non-zero exit code as a failure. By default, Qualimetrix uses `--fail-on=error`, so warnings are shown but don't cause failure. To also fail on warnings:

```bash
vendor/bin/qmx check src/ --fail-on=warning
```

To fail only on warnings of chosen rules and on stale baseline entries, write a
[`fail_on` map](../getting-started/configuration.md#fail-on-map) in `qmx.yaml` and
leave `--fail-on` out of the job: the option replaces the map. See
[One-run ratchet](../usage/baseline.md#ratchet).

To continue the pipeline regardless of violations:

```bash
vendor/bin/qmx check src/ || true
```

### 5. Use a Baseline for Legacy Projects

If you are adding Qualimetrix to a project that already has many issues, generate a baseline first:

```bash
vendor/bin/qmx baseline:generate baseline.json src/
```

Then use it in CI to only report new violations:

```bash
vendor/bin/qmx check src/ --baseline=baseline.json
```

### 6. Use a Config File

For consistent settings across local and CI environments, use a YAML config file:

```bash
vendor/bin/qmx check src/ --config=qmx.yaml
```

<!-- llms:skip-begin -->
## Tips

- **Cache composer dependencies** in your CI system to speed up builds.
- **Install dev dependencies** in the job that runs Qualimetrix: with `--no-dev` there is no `vendor/bin/qmx` if you required it with `--dev`.
- **Run Qualimetrix in parallel with other checks** (PHPStan, PHP-CS-Fixer) to save time.
- **Use a baseline** when introducing Qualimetrix into an existing project so CI does not fail on pre-existing issues.
<!-- llms:skip-end -->
