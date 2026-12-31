# Другие CI-системы

Qualimetrix работает с любой CI-системой, способной запускать PHP. На этой странице показано, как настроить его в самых популярных из них.

## GitLab CI

Если добавляете `--report=git:origin/main..HEAD`, загрузите базовую ветку,
сохраните stderr и код выхода процесса. При неполном [сравнении слоёв](../usage/git-integration.ru.md#movement)
код 4 возможен даже при пустом массиве Code Quality.

GitLab `cache:paths` внутри checkout не может представить поддерживаемое размещение пользовательского кэша qmx. Не направляйте `cache.dir` в проект. Внешний кэш восстанавливайте только под доверенным uid runner; чужая или устаревшая запись даёт промах.

В GitLab есть встроенный виджет Code Quality, который показывает проблемы прямо в merge request-ах. Qualimetrix поддерживает формат GitLab из коробки.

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

Флаг `--format=gitlab` генерирует вывод в формате GitLab Code Quality. После настройки вы увидите результаты анализа прямо в диффах merge request-ов. Чтобы игнорировать существующие нарушения, добавьте `--baseline=baseline.json` к команде `qmx check`.

<!-- llms:skip-begin -->
### Использование Baseline

Чтобы игнорировать известные проблемы в legacy-проекте:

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

Jenkins хорошо работает с форматом Checkstyle. Плагин [Warnings Next Generation](https://plugins.jenkins.io/warnings-ng/) умеет парсить Checkstyle XML и отображать результаты в интерфейсе Jenkins.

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

Убедитесь, что плагин Warnings Next Generation установлен. Именно он предоставляет шаг `recordIssues`, используемый выше.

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
### Сохранение результатов как артефактов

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
### С кэшированием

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

## Универсальная настройка (любая CI-система)


Независимо от используемой CI-системы, настройка следует одним и тем же шагам:

### 1. Установите зависимости

```bash
composer install
```

### 2. Запустите анализ

```bash
vendor/bin/qmx check src/
```

### 3. Выберите подходящий формат

Выберите формат вывода, который лучше всего подходит для вашей CI-системы:

| Формат     | Флаг                  | Лучше всего подходит для                         |
| ---------- | --------------------- | ------------------------------------------------ |
| Text       | `--format=text`       | Консольный вывод, простые CI                     |
| JSON       | `--format=json`       | Пользовательские интеграции, скрипты             |
| Checkstyle | `--format=checkstyle` | Jenkins, инструменты с поддержкой Checkstyle XML |
| SARIF      | `--format=sarif`      | GitHub, VS Code, дашборды безопасности           |
| GitHub     | `--format=github`     | Инлайн-аннотации в GitHub Actions                |
| GitLab     | `--format=gitlab`     | Виджет Code Quality в GitLab                     |
| Suppressed | `--format=suppressed` | Аудит того, что прогон удержал и почему          |

### 4. Обработайте коды возврата

Процессным воркерам нужны `proc_open` и, вне Windows, `ext-posix`. На подходящем прогоне явное `--workers=N>1` даёт отказ среды с кодом 3, если первый воркер не отвечает за 10 секунд; автоматический выбор предупреждает и работает последовательно.

Qualimetrix использует стандартные коды возврата:

| Код возврата | Значение                                                                           |
| ------------ | ---------------------------------------------------------------------------------- |
| `0`          | Нет нарушений                                                                      |
| `1`          | Найдены предупреждения (но нет ошибок)                                             |
| `2`          | Найдены ошибки                                                                     |
| `3`          | Отказ конфигурации, ввода или среды                                                |
| `4`          | Неполный анализ, нехватка доказательств при `--strict-policy` или OOM координатора |
| `5`          | Внутренняя ошибка инструмента                                                      |

Большинство CI-систем считают ненулевой код возврата ошибкой. По умолчанию `--fail-on=error` — предупреждения отображаются, но не приводят к ненулевому коду возврата. Для строгого контроля используйте `--fail-on=warning`:

```bash
vendor/bin/qmx check src/ --fail-on=warning
```

Чтобы валить прогон только на предупреждениях выбранных правил и на stale-записях
baseline, задай [карту `fail_on`](../getting-started/configuration.md#fail-on-map) в
`qmx.yaml` и не передавай `--fail-on`: опция заменяет карту. См.
[Храповик одним прогоном](../usage/baseline.md#ratchet).

Чтобы продолжить пайплайн независимо от нарушений:

```bash
vendor/bin/qmx check src/ || true
```

### 5. Используйте Baseline для legacy-проектов

Если вы внедряете Qualimetrix в проект, в котором уже много проблем, сначала сгенерируйте baseline:

```bash
vendor/bin/qmx baseline:generate baseline.json src/
```

Затем используйте его в CI, чтобы получать отчеты только о новых нарушениях:

```bash
vendor/bin/qmx check src/ --baseline=baseline.json
```

### 6. Используйте файл конфигурации

Для единообразных настроек в локальном окружении и CI используйте YAML-файл конфигурации:

```bash
vendor/bin/qmx check src/ --config=qmx.yaml
```

<!-- llms:skip-begin -->
## Советы

- **Кэшируйте зависимости composer** в вашей CI-системе для ускорения сборок.
- **Ставьте dev-зависимости** в задаче, которая запускает Qualimetrix: с `--no-dev` не будет `vendor/bin/qmx`, если пакет добавлен через `--dev`.
- **Запускайте Qualimetrix параллельно с другими проверками** (PHPStan, PHP-CS-Fixer) для экономии времени.
- **Используйте baseline** при внедрении Qualimetrix в существующий проект, чтобы CI не падал из-за уже существующих проблем.
<!-- llms:skip-end -->
