# Интеграция с GitHub Actions

Qualimetrix предоставляет готовый GitHub Action для простой интеграции в ваши CI/CD-пайплайны.

## Быстрый старт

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
        uses: qualimetrix/qualimetrix@v0.36.1
        with:
          paths: 'src/'
          baseline: 'baseline.json'
```

## Входные параметры

| Параметр            | Описание                                                                 | Обязательный | По умолчанию |
| ------------------- | ------------------------------------------------------------------------ | ------------ | ------------ |
| `paths`             | Пути для анализа (через пробел)                                          | Нет          | `src/`       |
| `baseline`          | Путь к файлу baseline                                                    | Нет          | -            |
| `config`            | Путь к файлу конфигурации                                                | Нет          | -            |
| `format`            | Формат вывода: `text`, `json`, `sarif`, `gitlab`, `github`, `suppressed` | Нет          | `text`       |
| `php-version`       | Используемая версия PHP                                                  | Нет          | `8.4`        |
| `working-directory` | Рабочая директория для анализа                                           | Нет          | `.`          |

## Выходные параметры

| Параметр     | Описание                                                                                                                                                      |
| ------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `violations` | Количество нарушений в отчёте для форматов `text`, `json`, `sarif` и `gitlab`; иначе пусто, в том числе когда отчёта нет                                      |
| `exit-code`  | Код возврата (0 = чисто, 1 = предупреждения, 2 = ошибки, 3 = отказ ввода/конфигурации/среды, 4 = неполный анализ или OOM координатора, 5 = внутренняя ошибка) |

Для [сравнения Git](../usage/git-integration.ru.md#movement) после загрузки
базовой ветки и установки зависимостей запустите CLI напрямую с
`--report=git:origin/main..HEAD`. У действия нет параметра `report`.
Сохраняйте код 4, даже если на изменённых строках PR нет аннотаций.

## Примеры

<!-- llms:skip-begin -->
### С Baseline

```yaml
- name: Run Qualimetrix
  uses: qualimetrix/qualimetrix@v0.36.1
  with:
    paths: 'src/'
    baseline: 'baseline.json'
```

### Несколько путей

```yaml
- name: Run Qualimetrix
  uses: qualimetrix/qualimetrix@v0.36.1
  with:
    paths: 'src/ lib/ app/'
    config: 'qmx.yaml'
```
<!-- llms:skip-end -->

### SARIF-вывод для вкладки Security в GitHub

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
        uses: qualimetrix/qualimetrix@v0.36.1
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

### Инлайн-аннотации в PR (рекомендуется)

Самый простой способ видеть нарушения прямо в диффе PR. Не требует дополнительных шагов загрузки.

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

Нарушения отображаются как аннотации warning и error прямо на изменённых строках. По умолчанию `--fail-on=error` — предупреждения не приводят к падению сборки. Добавьте `--fail-on=warning` для более строгого контроля.

!!! tip "Аннотации и результаты Security"
    Для одновременного получения инлайн-аннотаций И результатов во вкладке Security запустите Qualimetrix дважды — один раз с `--format=github` и один раз с `--format=sarif`.

### JSON-вывод с артефактами

```yaml
- name: Run Qualimetrix
  uses: qualimetrix/qualimetrix@v0.36.1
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

### Использование выходных параметров

```yaml
- name: Run Qualimetrix
  id: qmx
  uses: qualimetrix/qualimetrix@v0.36.1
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

### Матричное тестирование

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
        uses: qualimetrix/qualimetrix@v0.36.1
        with:
          paths: 'src/'
          php-version: ${{ matrix.php-version }}
```

<!-- llms:skip-begin -->
## Полный пример workflow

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
        uses: qualimetrix/qualimetrix@v0.36.1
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
        uses: qualimetrix/qualimetrix@v0.36.1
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
## Интеграция с другими инструментами

### С PHPStan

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
        uses: qualimetrix/qualimetrix@v0.36.1
        with:
          paths: 'src/'
```
<!-- llms:skip-end -->

## Решение проблем

### «Can't find 'action.yml'»

Релизы v0.28.0–v0.36.0 вышли без action. Используйте более новый.

### Какая версия запускается

1. Версия, которую требует ваш проект, в том числе как dev-зависимость.
2. Иначе релиз, указанный в `uses:`, он ставится глобально. Для ветки или коммита это последний релиз.

Чтобы в CI и локально работала одна версия, укажите её в `composer.json`:

```json
{
  "require-dev": {
    "qualimetrix/qualimetrix": "^0.36"
  }
}
```

### Загрузка SARIF не работает

Убедитесь, что указаны правильные permissions:

```yaml
permissions:
  security-events: write
  contents: read
```

### Проблемы с рабочей директорией

Если ваш PHP-проект находится в подкаталоге:

```yaml
with:
  working-directory: './backend'
  paths: 'src/'
```

<!-- llms:skip-begin -->
## Советы по производительности

1. **Используйте кэширование** зависимостей composer:

    ```yaml
    - name: Cache composer dependencies
      uses: actions/cache@v5
      with:
        path: ~/.composer/cache
        key: ${{ runner.os }}-composer-${{ hashFiles('**/composer.lock') }}
    ```

   Если сохраняете AST через `actions/cache`, используйте пользовательский каталог `qmx` вне checkout (на Linux обычно `~/.cache/qmx`) под uid runner без доступа на запись группе или остальным. Восстанавливайте только из доверенного источника: записи остаются недоверенным вводом, а старый формат даёт промах. `--clear-cache` затрагивает все проекты в этом корне.

2. **Используйте baseline**, чтобы проверять только новые проблемы
3. **Ограничивайте пути** только нужными директориями с исходным кодом
<!-- llms:skip-end -->

**См. также:**

- [Коды выхода](../usage/output-formats.ru.md#коды-выхода) — из-за чего падает сборка
- [Baseline](../usage/baseline.ru.md) — принять то, что есть сейчас, и падать только на новых или ухудшенных находках
