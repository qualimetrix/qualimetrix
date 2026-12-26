# Ключи метрик

Все ключи измерений, которые бывают в `--format=metrics`. По этим же ключам [вычисляемая метрика](health-scores.md#доступные-переменные) читает значения: `m["size.lloc"]`. Какие метрики судит правило и с какими порогами, написано на странице правила.

**Уровни** показывают, где ключ стоит сам по себе: `callable` — метод, функция, замыкание или хук свойства; `class` включает также интерфейсы, трейты и enum. Уровни выше несут агрегаты, их обозначает окончание:

| Окончание                      | Значение                                         |
| ------------------------------ | ------------------------------------------------ |
| `.sum`, `.avg`, `.min`, `.max` | Сумма, среднее, наименьшее и наибольшее значение |
| `.p95`, `.p5`                  | 95-й и 5-й перцентиль                            |
| `.count`                       | По скольким значениям взято среднее              |

Не у каждого ключа есть все агрегаты, а ключ без значения пропускается, а не пишется как 0. Ключи вашего проекта покажет запуск с `--format=metrics`.

Перцентили есть только у пространств имён и проекта.

Что охватывает ключ пространства имён, зависит от ключа. `coupling.*`, `size.symbol-*` и все агрегаты включают вложенные пространства имён. `coupling.*-own` и остальные ключи `size.*` без окончания считают только то, что объявлено в самом пространстве; для всего поддерева берите `.sum`, например `size.class-count.sum`. Для `coupling.*-own` вложенное пространство имён — такое же внешнее, как любое другое, поэтому значение может быть больше, чем без `-own`.

Оценки `health.*` описаны в [«Оценках здоровья»](health-scores.md).

## Размер

| Ключ                                    | Значение                                                                                                 | Уровни                    |
| --------------------------------------- | -------------------------------------------------------------------------------------------------------- | ------------------------- |
| `size.loc`                              | Физические строки                                                                                        | file, namespace           |
| `size.lloc`                             | Строки, где есть хотя бы один токен кода                                                                 | file, namespace           |
| `size.cloc`                             | Строки, где есть только комментарий                                                                      | file, namespace           |
| `size.class-loc`                        | Физические строки одного класса, интерфейса, трейта или enum                                             | class                     |
| `size.method-statement-count`           | Исполняемые операторы и ветви управления; не зависит от форматирования                                   | callable                  |
| `size.class-count`                      | Классы, включая абстрактные                                                                              | file, namespace           |
| `size.abstract-class-count`             | Абстрактные классы                                                                                       | file, namespace           |
| `size.interface-count`                  | Интерфейсы                                                                                               | file, namespace           |
| `size.trait-count`                      | Трейты                                                                                                   | file, namespace           |
| `size.enum-count`                       | Enum                                                                                                     | file, namespace           |
| `size.implementing-enum-count`          | Enum, реализующие интерфейс                                                                              | file, namespace           |
| `size.function-count`                   | Функции вне классов                                                                                      | file, namespace           |
| `size.method-count`                     | Методы без простых геттеров и сеттеров                                                                   | class                     |
| `size.method-count.total`               | Все методы                                                                                               | class                     |
| `size.method-count.public`              | Публичные методы без простых геттеров и сеттеров                                                         | class                     |
| `size.method-count.protected`           | То же для protected-методов                                                                              | class                     |
| `size.method-count.private`             | То же для private-методов                                                                                | class                     |
| `size.getter-count`                     | Простые геттеры: названы `get*`, `is*` или `has*` и только возвращают свойство                           | class                     |
| `size.setter-count`                     | Простые сеттеры: названы `set*` и только присваивают параметр свойству                                   | class                     |
| `size.property-count`                   | Свойства, включая объявленные в конструкторе                                                             | class                     |
| `size.property-count.public`            | Публичные свойства                                                                                       | class                     |
| `size.property-count.protected`         | Protected-свойства                                                                                       | class                     |
| `size.property-count.private`           | Private-свойства                                                                                         | class                     |
| `size.promoted-property-count`          | Свойства, объявленные в параметрах конструктора                                                          | class                     |
| `size.symbol-method-count`              | Все `callable` внутри уровня; у класса — его методы и хуки свойств. Делитель средних в формулах здоровья | class, namespace, project |
| `size.symbol-class-count`               | Классы, интерфейсы, трейты и enum внутри уровня                                                          | namespace, project        |
| `size.symbol-declaring-namespace-count` | Пространства имён, где объявлен хотя бы один тип                                                         | project                   |

Правила: [Размер](../rules/size.md).

## Сложность

| Ключ                   | Значение                                           | Уровни   |
| ---------------------- | -------------------------------------------------- | -------- |
| `complexity.ccn`       | Цикломатическая сложность: независимые пути        | callable |
| `complexity.cognitive` | Когнитивная сложность: насколько трудно читать код | callable |
| `complexity.npath`     | Возможные пути выполнения                          | callable |
| `complexity.wmc`       | Сумма цикломатической сложности методов            | class    |

Правила: [Сложность](../rules/complexity.md).

## Связанность

| Ключ                        | Значение                                                                                                                           | Уровни           |
| --------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- | ---------------- |
| `coupling.ca`               | Внешние классы, которые зависят от этого (входящие)                                                                                | class, namespace |
| `coupling.ce`               | Внешние классы, от которых зависит этот (исходящие); встроенные классы PHP не считаются                                            | class, namespace |
| `coupling.cbo`              | У класса — разные связанные классы в обе стороны; у пространства имён — разные связанные пространства имён                         | class, namespace |
| `coupling.instability`      | `Ce / (Ca + Ce)`: 0 — стабилен, 1 — нестабилен                                                                                     | class, namespace |
| `coupling.abstractness`     | Доля абстрактных классов и интерфейсов среди типов, 0–1; enum учитывается, только если реализует интерфейс                         | namespace        |
| `coupling.distance`         | Расстояние от главной последовательности, `abs(A + I - 1)`                                                                         | namespace        |
| `coupling.ca-own`           | `coupling.ca` пространства имён без вложенных                                                                                      | namespace        |
| `coupling.ce-own`           | `coupling.ce` пространства имён без вложенных                                                                                      | namespace        |
| `coupling.cbo-own`          | `coupling.cbo` пространства имён без вложенных                                                                                     | namespace        |
| `coupling.instability-own`  | `coupling.instability` пространства имён без вложенных                                                                             | namespace        |
| `coupling.abstractness-own` | `coupling.abstractness` пространства имён без вложенных                                                                            | namespace        |
| `coupling.distance-own`     | `coupling.distance` пространства имён без вложенных; у проекта есть `.avg`, взвешенное по числу типов, и `.count` пространств имён | namespace        |
| `coupling.ce-packages`      | Чужие пространства имён верхнего уровня, от которых зависит класс                                                                  | class            |
| `coupling.ce-framework`     | Зависимости от классов из `framework-namespaces`                                                                                   | class            |
| `coupling.cbo-app`          | `coupling.cbo` без классов из `framework-namespaces`                                                                               | class            |
| `coupling.class-rank`       | PageRank класса в графе зависимостей                                                                                               | class            |
| `coupling.class-rank-share` | Ранг относительно среднего класса                                                                                                  | class            |
| `coupling.rfc`              | Методы класса плюс вызываемые ими методы и функции                                                                                 | class            |
| `coupling.rfc-own`          | Собственные методы в `coupling.rfc`                                                                                                | class            |
| `coupling.rfc-external`     | Вызываемые методы вне класса и функции в `coupling.rfc`                                                                            | class            |

Правила: [Связанность](../rules/coupling.md).

## Связность (Cohesion)

| Ключ                          | Значение                                                                                              | Уровни |
| ----------------------------- | ----------------------------------------------------------------------------------------------------- | ------ |
| `cohesion.lcom`               | LCOM4: группы методов без общих данных; 1 — связный класс                                             | class  |
| `cohesion.lcom-method-count`  | Методы, по которым считался `cohesion.lcom`                                                           | class  |
| `cohesion.tcc`                | Доля пар публичных методов, напрямую связанных свойством, 0–1                                         | class  |
| `cohesion.lcc`                | То же с косвенными связями, 0–1                                                                       | class  |
| `cohesion.tcc-method-count`   | Публичные нестатические методы, по которым считался `cohesion.tcc`                                    | class  |
| `cohesion.pure-method-count`  | Те из них, что не обращаются к свойствам                                                              | class  |
| `cohesion.unread-trait-count` | Используемые трейты, которые не удалось прочитать; если больше 0, LCOM и TCC посчитаны без их методов | class  |

Правила: [Связность (Cohesion)](../rules/cohesion.md).

## Проектирование

| Ключ                                  | Значение                                                                                                 | Уровни |
| ------------------------------------- | -------------------------------------------------------------------------------------------------------- | ------ |
| `design.dit`                          | Глубина цепочки наследования; нижняя граница, если `design.dit-unresolved` равен 1                       | class  |
| `design.dit-unresolved`               | 1, если цепочку не удалось пройти до корня                                                               | class  |
| `design.noc`                          | Прямые наследники                                                                                        | class  |
| `design.woc`                          | Доля поведения, а не доступа к данным, в публичном интерфейсе, 0–100                                     | class  |
| `design.type-coverage.param`          | Параметры с типом, %                                                                                     | class  |
| `design.type-coverage.param.typed`    | Параметры с типом                                                                                        | class  |
| `design.type-coverage.param.total`    | Все параметры                                                                                            | class  |
| `design.type-coverage.return`         | Методы с типом результата, %; без конструкторов, деструкторов и `__clone`                                | class  |
| `design.type-coverage.return.typed`   | Методы с типом результата                                                                                | class  |
| `design.type-coverage.return.total`   | Методы, у которых он возможен                                                                            | class  |
| `design.type-coverage.property`       | Свойства с типом, %                                                                                      | class  |
| `design.type-coverage.property.typed` | Свойства с типом                                                                                         | class  |
| `design.type-coverage.property.total` | Все свойства                                                                                             | class  |
| `design.type-coverage.all`            | Параметры, типы результата и свойства вместе, %                                                          | class  |
| `design.is-abstract`                  | 1 для абстрактного класса                                                                                | class  |
| `design.is-interface`                 | 1 для интерфейса                                                                                         | class  |
| `design.is-trait`                     | 1 для трейта                                                                                             | class  |
| `design.is-enum`                      | 1 для enum                                                                                               | class  |
| `design.is-exception`                 | 1, если класс ведёт к `Throwable`; отсутствует, если это неизвестно                                      | class  |
| `design.is-readonly`                  | 1 для класса `readonly`                                                                                  | class  |
| `design.is-promoted-properties-only`  | 1, если свойства есть и все объявлены в параметрах конструктора                                          | class  |
| `design.is-data-class`                | 1, если в классе только простые методы доступа и конструктор; это не вердикт правила `design.data-class` | class  |

Правила: [Проектирование](../rules/design.md).

## Сопровождаемость

| Ключ                                  | Значение                                                        | Уровни   |
| ------------------------------------- | --------------------------------------------------------------- | -------- |
| `maintainability.mi`                  | Индекс сопровождаемости, 0–100; больше — лучше                  | callable |
| `maintainability.halstead.volume`     | Объём по Холстеду: количество информации в коде                 | callable |
| `maintainability.halstead.difficulty` | Трудность по Холстеду: насколько трудно написать или понять код | callable |
| `maintainability.halstead.effort`     | Объём × трудность                                               | callable |
| `maintainability.halstead.time`       | Оценка времени написания в секундах, effort / 18                | callable |
| `maintainability.halstead.bugs`       | Оценка числа ошибок, volume / 3000                              | callable |

Правила: [Сопровождаемость](../rules/maintainability.md).

## Запахи кода

| Ключ                                     | Значение                                             | Уровни   |
| ---------------------------------------- | ---------------------------------------------------- | -------- |
| `code-smell.parameter-count`             | Параметры метода или функции                         | callable |
| `code-smell.is-vo-constructor`           | 1 для конструктора value-объекта; иначе отсутствует  | callable |
| `code-smell.is-injection-constructor`    | 1 для любого другого конструктора; иначе отсутствует | callable |
| `code-smell.unreachable-code`            | Операторы, которые никогда не выполнятся             | callable |
| `code-smell.unreachable-code.first-line` | Строка первого из них                                | callable |
| `code-smell.unused-private.total`        | Неиспользуемые private-методы, свойства и константы  | class    |

Правила: [Запахи кода](../rules/code-smell.md).

**См. также:**

- [`--format=metrics`](../usage/output-formats.md#metrics) — отчёт, в котором стоят эти ключи
- [Свои вычисляемые метрики](health-scores.md#пользовательские-вычисляемые-метрики) — собрать из ключей метрику со своими порогами
