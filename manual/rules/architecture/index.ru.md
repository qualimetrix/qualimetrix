# Правила архитектуры (Architecture)

Опишите части проекта как слои, укажите, кто кого может использовать, и Qualimetrix сверит с этим описанием каждую найденную зависимость. Циклы классов проверяются без настройки.

## Начните с двух модулей

```yaml
# qmx.yaml
paths: [src]
architecture:
  layers:
    - {name: orders, patterns: ['App\Orders\**']}
    - {name: billing, patterns: ['App\Billing\**']}
  allow:
    orders: [billing]          # у billing нет разрешения использовать orders
rules:
  architecture.unassigned-class:
    mode: warn                 # сообщать о классах вне обоих слоёв
```

```bash
bin/qmx check src/ --only-rule='architecture.*' --format=text --detail
```

Теперь класс из `App\Billing`, который использует `App\Orders`, даёт `architecture.layer-violation`. Чистый отчёт доказывает изоляцию только для классов, которые относятся к слою, поэтому пример считает и остальные.

## Какая проверка ответит на мой вопрос?

| Вопрос                                                                                                                                                    | Что настроить                                          | Правило или команда                                                            |
| --------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------ | ------------------------------------------------------------------------------ |
| [Зависят ли классы друг от друга по кругу?](cycles.ru.md#циклические-зависимости-circular-dependencies){ #циклические-зависимости-circular-dependencies } | ничего                                                 | `architecture.circular-dependency`                                             |
| [Какие ссылки образуют этот круг?](cycles.ru.md#cycle-edge){ #cycle-edge }                                                                                | ничего                                                 | `architecture.cycle-edge`                                                      |
| [Использует ли слой то, что ему нельзя?](dependencies.ru.md#нарушения-слоёв-layer-violations){ #нарушения-слоёв-layer-violations }                        | `layers`, `allow`                                      | `architecture.layer-violation`                                                 |
| [Лезет ли модуль во внутренности другого?](dependencies.ru.md#internal-access){ #internal-access }                                                        | `exposes` у слоя                                       | `architecture.internal-access`                                                 |
| [Выдаёт ли контракт внутренние типы?](dependencies.ru.md#contract-leak){ #contract-leak }                                                                 | `encapsulation`, `exposes`                             | `architecture.contract-leak`                                                   |
| [Зависят ли модули друг от друга в обе стороны?](cycles.ru.md#group-cycle){ #group-cycle }                                                                | ничего; `allow_cycle: true` исключает одно направление | `architecture.group-cycle`                                                     |
| [Обходят ли запрет через другой класс?](reachability.ru.md#forbidden-reach){ #forbidden-reach }                                                           | `forbid_reach`                                         | `architecture.forbidden-reach`                                                 |
| [До чего не доходят точки входа?](reachability.ru.md#unreached-declaration){ #unreached-declaration }                                                     | `entry_points`, включить правило                       | `architecture.unreached-declaration`                                           |
| [Какие классы не относятся ни к одному слою?](coverage.ru.md#unassigned-class){ #unassigned-class }                                                       | `mode: warn` или `coverage: warn`                      | `architecture.unassigned-class`, `architecture.coverage-gap`                   |
| [Сменил ли класс слой после переноса?](git-changes.ru.md#membership-change){ #membership-change }                                                         | `--report=git:…`                                       | `architecture.membership-change`                                               |
| [Куда попал новый класс?](git-changes.ru.md#new-declaration){ #new-declaration }                                                                          | `--report=git:…`, `report_new: true`                   | `architecture.new-declaration`                                                 |
| [Откажет ли политика в том, ради чего написана?](policy-tests.ru.md)                                                                                      | файл ожиданий                                          | `architecture:test-policy`                                                     |
| [Остаются ли части внутри одного модуля?](views.ru.md#view-refinement){ #view-refinement }                                                                | `refines` у представления                              | `architecture.view-refinement`                                                 |
| [Нет ли ошибки в самом объявлении слоёв?](coverage.ru.md#layer-declaration){ #layer-declaration }                                                         | ничего                                                 | `architecture.layer-declaration`                                               |
| [Все ли исходники на месте?](coverage.ru.md#required-roots)                                                                                               | `required_roots`, `required_root_exceptions`           | `architecture.required-root`, `architecture.stale-root-exception`              |
| [Остались ли у разрешения потребители?](dependencies.ru.md#direction-use)                                                                                 | `require_use`, `required_roots`                        | `architecture.direction-use`                                                   |
| [Почему класс относится к этому слою?](coverage.ru.md#snapshot-assignment){ #snapshot-assignment }                                                        | `layers`                                               | `snapshot:views:assignment`, `snapshot:views:explain`                          |
| [Кто использует класс и каким путём?](../../usage/snapshots.ru.md#static-reach)                                                                           | `entry_points` для ответов по точкам входа             | `snapshot:graph:dependents`, `snapshot:graph:consumers`, `snapshot:graph:path` |

## В этом разделе

- [Слои](layers.ru.md): как классы попадают в слой. Паттерны имён, атрибуты и наследование, [шаблоны](layers.ru.md#шаблонные-слои){ #шаблонные-слои } для слоя на каждый модуль, [исключения](layers.ru.md#unmatched-exclude){ #unmatched-exclude }, [слои впрок](layers.ru.md#pending-layers){ #pending-layers } для будущего кода.
- [Представления](views.ru.md): [несколько независимых политик](views.ru.md#architecture-views){ #architecture-views } для одного кода, например модули и технические роли.
- [Разрешённые зависимости](dependencies.ru.md): `allow`, `relations`, публичные контракты, [уровень нарушения](dependencies.ru.md#layer-violation-options){ #layer-violation-options } и [подавление](dependencies.ru.md#подавление-нарушений){ #подавление-нарушений }.
- [Циклы](cycles.ru.md): между классами и между слоями.
- [Достижимость](reachability.ru.md): обходные пути и объявления вне всех путей от точек входа.
- [Покрытие и диагностики](coverage.ru.md): [режимы покрытия](coverage.ru.md#режимы-покрытия-coverage){ #режимы-покрытия-coverage }, [назначения под сомнением](coverage.ru.md#doubted-assignment){ #doubted-assignment }, [недостижимые слои](coverage.ru.md#диагностика-недостижимого-слоя){ #диагностика-недостижимого-слоя }, [опечатки в типах](coverage.ru.md#unmatched-type){ #unmatched-type }.
- [Изменения в Git](git-changes.ru.md): перенесённые и новые объявления в отчёте Git.
- [Тесты политики](policy-tests.ru.md): что конфигурация разрешает и запрещает, на классах, которых может и не быть.

Все ключи конфигурации перечислены в разделе [Конфигурация](../../getting-started/configuration.ru.md#architecture). Полные разобранные примеры — в руководстве [Границы модулей в модульном монолите](../../guides/modular-monolith-boundaries.ru.md), сохранённые анализы и запросы к графу — на странице [Снимки и запросы](../../usage/snapshots.ru.md).
