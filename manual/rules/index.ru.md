# Обзор правил

Qualimetrix содержит набор встроенных правил для проверки качества PHP-кода. Каждое правило анализирует определённый аспект кода -- сложность, размер, связанность, проектирование, поддерживаемость или распространённые плохие практики -- и сообщает о нарушениях при достижении или пересечении порога в направлении, заданном правилом.

## Идентификаторы правил и судимые метрики

Идентификатор правила и ключ метрики -- это два имени из двух словарей, и они не одно и то же даже там, где выглядят похоже. Идентификатор правила -- `complexity.ccn` -- это то, что настраивают, подавляют и перенастраивают. Ключ метрики -- `complexity.ccn` -- это измеренное число, которое правило сравнивает со своими порогами.

Там, где правило берёт своё число из каталога метрик, раздел правила на странице группы называет его как **Судимая метрика**, сразу под идентификатором правила; ту же пару печатает `bin/qmx rules`. Правила, публикующие величину собственного изготовления -- размер цикла, число сработавших критериев, -- не называют метрики, и вывод команды тоже.

## Уровни серьёзности

У каждого нарушения есть уровень серьёзности:

- **Info (информация)** -- полезно знать, прогон не завершается ошибкой. Используется в немногих правилах.
- **Warning (предупреждение)** — по умолчанию попадает в отчёт; с `--fail-on=warning` предупреждения тоже приводят к провалу проверки.
- **Error (ошибка)** — замечание получило уровень ошибки, например при пересечении порога ошибки или превышении предела baseline.

Для замечания по метрике проверьте объявление, измеренное значение, направление сравнения и действующий порог. По серьёзности нельзя установить наличие дефекта или необходимость рефакторинга. Отсутствие замечания не означает низкого значения.

## Сводная таблица правил

<!-- llms:skip-begin -->
### Правила сложности

Правила измеряют поток управления в отдельных методах и функциях и обобщают сложность на уровне классов.

| Правило                                       | ID                     | Что проверяет                                 | Warning     | Error        |
| --------------------------------------------- | ---------------------- | --------------------------------------------- | ----------- | ------------ |
| [Цикломатическая сложность](complexity.ru.md) | `complexity.ccn`       | Число решений плюс единица                    | 10 (метод)  | 20 (метод)   |
| [Когнитивная сложность](complexity.ru.md)     | `complexity.cognitive` | Баллы за конструкции управления и вложенность | 15 (метод)  | 30 (метод)   |
| [NPath-сложность](complexity.ru.md)           | `complexity.npath`     | Расчётное число путей без циклов              | 200 (метод) | 1000 (метод) |
| [WMC](complexity.ru.md)                       | `complexity.wmc`       | Сумма CCN методов                             | 50          | 80           |

[Подробнее о правилах сложности --&gt;](complexity.ru.md)

### Правила размера

Правила размера считают члены классов и классы в пространствах имён.

| Правило                          | ID                    | Что проверяет                     | Warning | Error |
| -------------------------------- | --------------------- | --------------------------------- | ------- | ----- |
| [Количество методов](size.ru.md) | `size.method-count`   | Число методов в классе            | 20      | 30    |
| [Количество классов](size.ru.md) | `size.class-count`    | Число классов в пространстве имён | 15      | 25    |
| [Количество свойств](size.ru.md) | `size.property-count` | Число свойств в классе            | 15      | 20    |

[Подробнее о правилах размера --&gt;](size.ru.md)

### Правила проектирования

Эти правила проверяют глубину наследования, покрытие типами и структурные проблемы.

| Правило                                    | ID                              | Что проверяет                                     | Warning     | Error                  |
| ------------------------------------------ | ------------------------------- | ------------------------------------------------- | ----------- | ---------------------- |
| [Глубина наследования](design.ru.md)       | `design.dit`                    | Глубина цепочки наследования                      | 4           | 6                      |
| [NOC](design.ru.md)                        | `design.noc`                    | Количество классов, наследующих от данного        | 10          | 15                     |
| [Покрытие типами параметров](design.ru.md) | `design.type-coverage.param`    | Процент типизированных параметров                 | 80% (ниже)  | 50% (ниже)             |
| [Покрытие типами возврата](design.ru.md)   | `design.type-coverage.return`   | Процент типизированных возвращаемых значений      | 80% (ниже)  | 50% (ниже)             |
| [Покрытие типами свойств](design.ru.md)    | `design.type-coverage.property` | Процент типизированных свойств                    | 80% (ниже)  | 50% (ниже)             |
| [Data-класс](design.ru.md)                 | `design.data-class`             | WOC и WMC не выше заданных порогов                | Warning     | --                     |
| [God-класс](design.ru.md)                  | `design.god-class`              | Совпавшие критерии сложности, связности и размера | 3+ критерия | все доступные критерии |

[Подробнее о правилах проектирования --&gt;](design.ru.md)

### Правила связности (Cohesion)

Метрики связности описывают связи через обращения к свойствам и вызовы методов.

| Правило                | ID              | Что проверяет                      | Warning | Error |
| ---------------------- | --------------- | ---------------------------------- | ------- | ----- |
| [LCOM](cohesion.ru.md) | `cohesion.lcom` | Компоненты связности графа методов | 3       | 5     |

| Метрика               | ID             | Что проверяет                                    |
| --------------------- | -------------- | ------------------------------------------------ |
| [TCC](cohesion.ru.md) | `cohesion.tcc` | Доля пар публичных методов, разделяющих свойства |
| [LCC](cohesion.ru.md) | `cohesion.lcc` | Доля с учётом транзитивных связей                |

!!! note "Метрики связности"
    TCC и LCC — **метрики** без самостоятельных замечаний и селекторов правил. God Class использует TCC. У LCOM есть собственное правило и пороги.

[Подробнее о правилах связности --&gt;](cohesion.ru.md)

### Правила связанности

Правила связанности описывают зависимости в наблюдаемом графе.

| Правило                          | ID                     | Что проверяет                                                                 | Warning | Error |
| -------------------------------- | ---------------------- | ----------------------------------------------------------------------------- | ------- | ----- |
| [CBO](coupling.ru.md)            | `coupling.cbo`         | Уникальные соседи в обоих направлениях                                        | 14      | 20    |
| [Ce](coupling.ru.md#ce)          | `coupling.ce`          | Только исходящие зависимости (по умолчанию выключено)                         | 14      | 20    |
| [Нестабильность](coupling.ru.md) | `coupling.instability` | Насколько класс зависит от других по сравнению с тем, сколько зависят от него | 0.8     | 0.95  |
| [Расстояние](coupling.ru.md)     | `coupling.distance`    | Баланс между абстрактностью и стабильностью                                   | 0.3     | 0.5   |
| [ClassRank](coupling.ru.md)      | `coupling.class-rank`  | Ранг класса относительно равномерного                                         | 5       | 10    |

[Подробнее о правилах связанности --&gt;](coupling.ru.md)

### Правила поддерживаемости

| Правило                                          | ID                   | Что проверяет                      | Warning   | Error     |
| ------------------------------------------------ | -------------------- | ---------------------------------- | --------- | --------- |
| [Индекс поддерживаемости](maintainability.ru.md) | `maintainability.mi` | Общая оценка поддерживаемости кода | 40 (ниже) | 20 (ниже) |

[Подробнее о правилах поддерживаемости --&gt;](maintainability.ru.md)

### Правила архитектуры

| Правило                                                                           | ID                                   | Что проверяет                                                                | Warning | Error           |
| --------------------------------------------------------------------------------- | ------------------------------------ | ---------------------------------------------------------------------------- | ------- | --------------- |
| [Циклические зависимости](architecture/cycles.ru.md)                              | `architecture.circular-dependency`   | Классы, которые зависят друг от друга по кругу                               | --      | Error / Warning |
| [Ссылки внутри циклов классов](architecture/cycles.ru.md#cycle-edge)              | `architecture.cycle-edge`            | Каждая внутренняя ссылка по правилу циклических зависимостей                 | —       | Error / Warning |
| [Нарушения слоёв](architecture/dependencies.ru.md)                                | `architecture.layer-violation`       | Зависимости между слоями, не разрешённые архитектурной политикой             | --      | Warning         |
| [Внутренний доступ](architecture/dependencies.ru.md#internal-access)              | `architecture.internal-access`       | Разрешённые связи вне публичной поверхности цели                             | —       | Warning         |
| [Утечка в контракте](architecture/dependencies.ru.md#contract-leak)               | `architecture.contract-leak`         | Ссылка из контракта на внутренний тип своего слоя                            | —       | Warning         |
| [Циклы групп](architecture/cycles.ru.md#group-cycle)                              | `architecture.group-cycle`           | Открытые цели в разрешённых циклах между группами                            | —       | Warning         |
| [Запрещённые пути](architecture/reachability.ru.md#forbidden-reach)               | `architecture.forbidden-reach`       | Связанные рёбра выхода и входа                                               | —       | Warning         |
| [Недостигнутые объявления](architecture/reachability.ru.md#unreached-declaration) | `architecture.unreached-declaration` | Объявления вне статических путей от точек входа                              | —       | Выкл. (Info)    |
| [Смена слоя](architecture/git-changes.ru.md#membership-change)                    | `architecture.membership-change`     | Git: переходы по объявлениям и представлениям                                | —       | Warning         |
| [Новое объявление](architecture/git-changes.ru.md#new-declaration)                | `architecture.new-declaration`       | Git: одно добавление для всех представлений                                  | —       | Выкл. (Info)    |
| [Вложенность](architecture/views.ru.md#view-refinement)                           | `architecture.view-refinement`       | Диагностика вложенности от `architecture.layer-declaration`                  | —       | Error           |
| [Классы без слоя](architecture/coverage.ru.md#unassigned-class)                   | `architecture.unassigned-class`      | Классы без слоя по представлениям                                            | —       | Выкл.           |
| [Диагностики объявления](architecture/coverage.ru.md#layer-declaration)           | `architecture.layer-declaration`     | Критерии слоёв, покрытие и установленные эффекты объявления                  | —       | По каналу       |
| [Обязательный каталог](architecture/coverage.ru.md#required-roots)                | `architecture.required-root`         | Нет каталога, пропущен файл или нарушено размещение                          | —       | Error           |
| [Использование направления](architecture/dependencies.ru.md#direction-use)        | `architecture.direction-use`         | Неиспользуемое разрешение, устаревший резерв или пропавший экземпляр шаблона | —       | Error           |
| [Устаревшее исключение](architecture/coverage.ru.md#root-exceptions)              | `architecture.stale-root-exception`  | Файл исчез или уже анализируется                                             | —       | Warning         |

[Подробнее о правилах архитектуры --&gt;](architecture/index.ru.md)

### Правила дублирования

Эти правила обнаруживают дублированные блоки кода по всей кодовой базе с помощью анализа потока токенов.

| Правило                                | ID                  | Что обнаруживает                               | Warning         | Error            |
| -------------------------------------- | ------------------- | ---------------------------------------------- | --------------- | ---------------- |
| [Дублирование кода](duplication.ru.md) | `duplication.clone` | Структурно идентичные блоки кода между файлами | < 50 строк кода | >= 50 строк кода |

[Подробнее о правилах дублирования --&gt;](duplication.ru.md)

### Правила запахов кода

Эти правила отмечают конкретные конструкции. Чтобы оценить их влияние, изучите окружающий код и места вызова.

| Правило                                               | ID                                     | Что обнаруживает                                                                  |
| ----------------------------------------------------- | -------------------------------------- | --------------------------------------------------------------------------------- |
| [Булевый аргумент](code-smell.ru.md)                  | `code-smell.boolean-argument`          | Параметры типа `bool` в сигнатурах методов                                        |
| [Count в цикле](code-smell.ru.md)                     | `code-smell.count-in-loop`             | Вызов `count()` в условии цикла                                                   |
| [Отладочный код](code-smell.ru.md)                    | `code-smell.debug-code`                | `var_dump`, `print_r`, `debug_print_backtrace` и т.д.                             |
| [Пустой catch](code-smell.ru.md)                      | `code-smell.empty-catch`               | Блоки `catch` без тела                                                            |
| [Подавление ошибок](code-smell.ru.md)                 | `code-smell.error-suppression`         | Оператор подавления ошибок `@`                                                    |
| [Eval](code-smell.ru.md)                              | `code-smell.eval`                      | Использование `eval()`                                                            |
| [Exit](code-smell.ru.md)                              | `code-smell.exit`                      | Использование `exit()` или `die()`                                                |
| [Goto](code-smell.ru.md)                              | `code-smell.goto`                      | Использование `goto`                                                              |
| [Суперглобальные переменные](code-smell.ru.md)        | `code-smell.superglobals`              | Прямой доступ к `$_GET`, `$_POST` и т.д.                                          |
| [Длинный список параметров](code-smell.ru.md)         | `code-smell.long-parameter-list`       | Число параметров относительно порога                                              |
| [Недостижимый код](code-smell.ru.md)                  | `code-smell.unreachable-code`          | Код после return/throw/exit                                                       |
| [Идентичные подвыражения](code-smell.ru.md)           | `code-smell.identical-subexpression`   | Одинаковые операнды, дублирующиеся условия, идентичные ветки тернарного оператора |
| [Избыточная инъекция в конструктор](code-smell.ru.md) | `code-smell.constructor-overinjection` | Число параметров конструктора относительно порога                                 |
| [Неиспользуемый private](code-smell.ru.md)            | `code-smell.unused-private`            | Неиспользуемые приватные методы, свойства, константы                              |

[Подробнее о правилах запахов кода --&gt;](code-smell.ru.md)

### Правила безопасности

Эти правила обнаруживают паттерны, которые могут привести к уязвимостям безопасности.

| Правило                                         | ID                               | Что обнаруживает                                |
| ----------------------------------------------- | -------------------------------- | ----------------------------------------------- |
| [Захардкоженные учётные данные](security.ru.md) | `security.hardcoded-credentials` | Пароли, API-ключи, токены в коде                |
| [SQL-инъекция](security.ru.md)                  | `security.sql-injection`         | Суперглобальные переменные в SQL-запросах       |
| [XSS](security.ru.md)                           | `security.xss`                   | Несанитизированные суперглобальные в echo/print |
| [Внедрение команд](security.ru.md)              | `security.command-injection`     | Суперглобальные переменные в shell-функциях     |
| [Чувствительные параметры](security.ru.md)      | `security.sensitive-parameter`   | Отсутствующий атрибут #[\SensitiveParameter]    |

[Подробнее о правилах безопасности --&gt;](security.ru.md)

### Правила аннотаций

Это правило проверяет сами аннотации `@qmx-ignore` / `@qmx-threshold`, написанные в коде, а не код. Оно публикуется через четыре канала — `annotation.unresolved-directive`, `annotation.unsupported-threshold` и `annotation.invalid-threshold` являются ошибками конфигурации и валят прогон безусловно; `annotation.unused-directive` — обычный долг с настраиваемой severity и не адресуется через `@qmx-ignore`.

Канал дублирования `duplication.clone` также не адресуется через `@qmx-ignore`.

| Правило                                | ID                     | Что обнаруживает                                                                                            |
| -------------------------------------- | ---------------------- | ----------------------------------------------------------------------------------------------------------- |
| [Валидация директив](annotation.ru.md) | `annotation.directive` | Некорректные, неподдерживаемые, неразбираемые или неиспользуемые директивы `@qmx-ignore` / `@qmx-threshold` |

[Подробнее о правилах аннотаций --&gt;](annotation.ru.md)

### Правила обнаружения файлов (Discovery)

Это правило сообщает о выборе файлов самим прогоном, а не о коде: значение `--exclude` или запись `exclude:`, не совпавшая ни с одним каталогом. Отчёт тогда покрывает файлы, которые автор собирался исключить, а без этого канала промахнувшееся исключение и его отсутствие давали побайтно одинаковый вывод.

| Правило                                     | ID                            | Что обнаруживает                                   |
| ------------------------------------------- | ----------------------------- | -------------------------------------------------- |
| [Непривязанное исключение](discovery.ru.md) | `discovery.unmatched-exclude` | Паттерн исключения, не убравший ни одного каталога |

[Подробнее о правилах обнаружения файлов --&gt;](discovery.ru.md)

### Правила подавления (Suppression)

Это правило сообщает о конфигурации подавлений самого прогона, а не о коде: значение `suppress_paths` или `suppress_namespaces` — глобальное или под `rules.<имя>` — не назвавшее ни одного проанализированного файла и ни одного объявленного неймспейса. Такое значение ничего не прячет и не спрячет, тогда как автор считает, что прячет.

| Правило                                      | ID                          | Что обнаруживает                                        |
| -------------------------------------------- | --------------------------- | ------------------------------------------------------- |
| [Конфигурация подавлений](suppression.ru.md) | `suppression.configuration` | Значение подавления, не назвавшее ничего из измеренного |

[Подробнее о правилах подавления --&gt;](suppression.ru.md)

## Отключение правил

Можно отключить отдельные правила или целые группы:

```bash
# Отключить одно правило
bin/qmx check src/ --disable-rule=complexity.npath

# Отключить целую группу (wildcard-сопоставление; захватывает только потомков, не сам "code-smell")
bin/qmx check src/ --disable-rule=code-smell.*
```

## Исключение неймспейсов

Любое правило поддерживает явные namespace-селекторы `exact`, `subtree` и `regex`. Файлы по-прежнему анализируются и метрики собираются, но нарушения не выводятся:

```yaml
rules:
  complexity.ccn:
    suppress_namespaces:
      - subtree: App\Tests
      - subtree: App\Legacy
```

```bash
bin/qmx check src/ --rule-opt="complexity.ccn:suppress_namespaces=subtree:App\Tests"
```

Это полезно для тестового кода, сгенерированного кода или legacy-модулей, которые вы хотите сохранить в метриках, но исключить из отчёта о нарушениях для конкретного правила.

## Настройка пороговых значений

Переопределение любого порога через командную строку:

```bash
bin/qmx check src/ --rule-opt="complexity.ccn:callable.warning=15"
bin/qmx check src/ --rule-opt="size.method-count:warning=25"
```

Или в конфигурационном файле `qmx.yaml`:

```yaml
rules:
  complexity.ccn:
    callable:
      warning: 15
      error: 25
  size.method-count:
    warning: 25
    error: 40
```
<!-- llms:skip-end -->

<!-- llms-only
Компактный каталог правил. Значения порогов warning/error — в [справочнике порогов](../reference/default-thresholds.ru.md). Синтаксис конфигурации — в [Configuration](../getting-started/configuration.ru.md).

- **Complexity:** `complexity.ccn`, `complexity.cognitive`, `complexity.npath`, `complexity.wmc`
- **Size:** `size.method-count`, `size.class-count`, `size.property-count`
- **Design:** `design.dit`, `design.noc`, `design.type-coverage.param`, `design.type-coverage.return`, `design.type-coverage.property`, `design.data-class`, `design.god-class`
- **Cohesion:** `cohesion.lcom` (правило); `cohesion.tcc`, `cohesion.lcc` (только метрики; `design.god-class` использует TCC)
- **Coupling:** `coupling.cbo`, `coupling.ce`, `coupling.instability`, `coupling.distance`, `coupling.class-rank`, `coupling.unmatched-framework-namespace`
- **Maintainability:** `maintainability.mi`
- **Architecture** ([overview](architecture/index.md)):
    - `architecture.circular-dependency`: class cycles, plus one `cycle-edge` finding per reference inside them
    - `architecture.layer-violation`: dependency outside `allow`
    - `architecture.direction-use`: unused internal direction, stale reserve or missing template instance under `require_use`
    - `architecture.internal-access`: allowed dependency on a class outside the target layer's `exposes`
    - `architecture.contract-leak`: exposed declaration uses an internal type of its own layer under `encapsulation`
    - `architecture.group-cycle`: allowed dependencies that close a cycle between layers
    - `architecture.forbidden-reach`: indirect route banned by `forbid_reach`
    - `architecture.unreached-declaration`: outside all paths from `entry_points`; off by default
    - `architecture.unassigned-class`: analysed classes in no layer; off by default
    - `architecture.layer-declaration`: mistakes in the layer declaration, including `refines`; its channels are listed on [Coverage and diagnostics](architecture/coverage.md#layer-declaration)
    - `architecture.membership-change`, `architecture.new-declaration`: moved and new declarations in a Git report
- **Duplication:** `duplication.clone`
- **Code Smell:** `code-smell.boolean-argument`, `code-smell.count-in-loop`, `code-smell.debug-code`, `code-smell.empty-catch`, `code-smell.error-suppression`, `code-smell.eval`, `code-smell.exit`, `code-smell.goto`, `code-smell.superglobals`, `code-smell.long-parameter-list`, `code-smell.unreachable-code`, `code-smell.identical-subexpression`, `code-smell.constructor-overinjection`, `code-smell.unused-private`
- **Security:** `security.hardcoded-credentials`, `security.sql-injection`, `security.xss`, `security.command-injection`, `security.sensitive-parameter`
- **Annotation:** `annotation.directive` (публикуется через четыре канала — см. [Правила аннотаций](annotation.ru.md))
- **Discovery:** `discovery.unmatched-exclude` (см. [Правила обнаружения файлов](discovery.ru.md))
- **Suppression:** `suppression.configuration` (его каналы перечислены на странице [Правила подавления](suppression.ru.md))
- **Baseline:** entries the run no longer needs (rule ID on [Baseline findings](baseline.md))

Отключение правила: `--disable-rule=complexity.npath`. Отключение группы: `--disable-rule=code-smell.*` (по wildcard; захватывает только потомков, не сам `code-smell`).
-->

## Producers и channels

Rule metadata именует producers; producer может публиковать несколько channels. Имена computed/health и их уровни берутся из invocation snapshot, не фиксированного числа. Bare producer selector адресует producer; channel-name:level использует declared channel code с одним реальным level witness. Diagnostic roles могут допускать дополнительную публикацию под only filters. См. [selection](../usage/cli-options.ru.md#опции-правил).
