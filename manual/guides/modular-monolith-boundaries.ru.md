# Границы модулей в модульном монолите

В модульном монолите модуль заказов Orders может обращаться к модулю расчётов Billing,
а Billing при этом остаётся независимым от Orders. Чтобы проверить такую границу
предметных областей, определите, кому принадлежит каждый класс и в какую сторону
разрешена зависимость. По числу классов или метрике зацепления этого не определить.

Используйте следующий `qmx.yaml` для C1, C4, C6 и C7. В C2, C3 и C5 замените
секцию `architecture` целиком, сохранив `paths`. Результаты описаны для конкретных
правил по отдельности.

## C1. Возможен ли цикл модулей без цикла классов?

```yaml
paths: [src]
architecture:
  layers:
    - {name: orders, patterns: ['App\Orders\**']}
    - {name: billing, patterns: ['App\Billing\**']}
  allow:
    orders: [billing]
    billing: []
```

Чтобы воспроизвести цикл, поместите эти четыре класса в `src/Example.php`
в пустом тестовом проекте:

```php
<?php
namespace App\Orders;

final class SurchargeRule {}
final class Checkout
{
    public function __construct(private \App\Billing\Amount $amount) {}
}

namespace App\Billing;

final class Amount {}
final class TariffPolicy
{
    public function __construct(private \App\Orders\SurchargeRule $rule) {}
}
```

```bash
bin/qmx check src/ --only-rule=architecture.layer-violation --format=text --detail
bin/qmx check src/ --only-rule=architecture.circular-dependency --format=text
```

Если есть только эти две зависимости в конструкторах, первая команда покажет одно нарушение
`architecture.layer-violation`: `Layer "billing" must not depend on layer "orders"`.
Вторая не найдёт цикла классов: обратная зависимость начинается в другом классе.
Если сгруппировать классы по предметным областям, виден цикл Orders → Billing → Orders.

Рекомендация к нарушению показывает обратный путь `orders → billing` с одной парой `App\Orders\Checkout → App\Billing\Amount` и местом ссылки. Запрещённое направление не входит в граф разрешённых зависимостей.

### Что если `allow` пропускает оба направления?

Оставьте тот же PHP-код и замените `architecture` этим представлением. Взаимные точные разрешения вызвали бы ошибку при загрузке. С маской направления определяются по фактическим ссылкам в коде.

```yaml
architecture:
  views:
    subjects:
      acyclic: true
      layers:
        - name: 'module-{ctx}'
          patterns: ['App\{ctx}\**']
      allow:
        'module-*':
          - target: 'module-*'
            allow_cross_instance: true
```

```bash
bin/qmx check src/ --only-rule='architecture.*' --format=text --detail=all
```

Под общим заголовком появятся две находки `architecture.group-cycle`, по одной на каждую ссылку в конструкторах. Уберите любую ссылку, и исчезнут обе находки. `allow_cross_instance` подтверждает широкое разрешение, сохраняя проверку циклов. Если обратный путь идёт через класс без слоя, он не замыкает цикл групп. Задайте `coverage: error` в `subjects`, чтобы выявить пропуск. Для C4, C6 и C7 верните исходную конфигурацию C1.

### C1e. Что если Billing использует посредника без слоя?

Верните C1. Замените тип в конструкторе `TariffPolicy` на `\App\Shared\Bridge`,
а в этом классе сошлитесь на `\App\Orders\SurchargeRule`. Добавьте в `architecture`:

```yaml
forbid_reach:
  - {name: no-orders-via-unassigned, from: billing, to: orders, via: unassigned}
```

Запустите `bin/qmx check src/ --only-rule=architecture.forbidden-reach`.
Предупреждение укажет на ссылку в `Bridge`. Новый выход в отдельном файле Billing
добавит находку, которую может скрыть строгий фильтр Git, если файл `Bridge`
не менялся. См. [граничные пары](../rules/architecture/reachability.ru.md#forbidden-reach).

## C2. Как проверить одновременно предметные области и технические роли?

Объявите эти представления в `qmx.yaml`:

```yaml
architecture:
  views:
    contexts:
      layers:
        - {name: orders, patterns: ['App\Orders\**']}
        - {name: billing, patterns: ['App\Billing\**']}
      allow: {orders: [billing]}
    roles:
      layers:
        - {name: domain, patterns: ['App\*\Domain\**']}
        - {name: api, patterns: ['App\*\Api\**']}
      allow: {api: [domain]}
    subjects:
      refines: contexts
      layers:
        - {name: 'subject-{ctx}-{part}', patterns: ['App\{ctx}\{part}\**']}
      allow: {'subject-*': [{target: 'subject-*', allow_cross_instance: true}]}
```

```bash
bin/qmx check src/ --only-rule=architecture.layer-violation --format=json
bin/qmx snapshot:views:assignment 'App\Billing\Domain\Price' --view=roles
```

Ссылка из `App\Billing\Domain\Price` на `App\Orders\Api\Quote` даёт два нарушения `architecture.layer-violation`: Billing → Orders в `contexts` и Domain → API в `roles`. Третье представление разрешает связи между экземплярами и проверяет вложенность. Принятие одного нарушения оставляет второе видимым. Два отдельных файла в краткой форме оба используют `default` и могут случайно разделить одно исключение baseline.

## C3. К какой части Orders относится класс?

```yaml
architecture:
  layers:
    - {name: returns, patterns: ['App\Orders\Returns\**', 'App\Orders\Refunds\**']}
    - {name: codes, patterns: ['App\Orders\Codes\**']}
    - {name: orders, patterns: ['App\Orders\**']}
  allow:
    orders: [returns, codes]
```

```bash
bin/qmx snapshot:views:assignment 'App\Orders\Refunds\Refund' --format=json
```

Для найденного класса `Refund` поле `assignments.items[0].assigned.layer` получит значение `returns`. Класс из
`App\Orders\Lines` останется в `orders`. Если `Refund` ссылается на `Codes\Reason`,
проверка слоёв из C1 покажет нарушение returns → codes. Ставьте узкие шаблоны раньше
широких и проверяйте остальные совпадения перед переносом класса. В шаблонах со
звёздочкой добавляйте `\**` в конце, чтобы охватить классы внутри пространства имён.

Без имени класса команда покажет назначения по всему [снимку](../usage/snapshots.ru.md).
Чтобы понять, почему победил `returns`, проверьте критерии представления из краткой записи:

```bash
bin/qmx snapshot:views:assignment --view=default
bin/qmx snapshot:views:explain 'App\Orders\Refunds\Refund' --view=default
```

## C4. Кто использует общий класс чтения фильтров?

Верните конфигурацию C1. Пусть `ListProductsController` и `ListFiltersController`
используют `FilterExpressionReader`, а тот использует `FilterToken`. Все четыре
класса находятся в `App\Orders`. Перед выделением общего сервиса проверьте входящие ссылки:

```bash
bin/qmx snapshot:graph:dependents 'App\Orders\FilterExpressionReader'
bin/qmx snapshot:graph:dependents 'App\Orders\FilterToken'
```

На глубине один первый ответ покажет оба контроллера и места ссылок, второй —
только `FilterExpressionReader`. Добавьте `--depth=2` ко второму запросу, чтобы
увидеть и контроллеры. Проверка слоёв C1 разрешает эти связи внутри Orders.
Пустой список входящих ссылок сам по себе не доказывает, что класс не используется.

Добавьте `entry_points: [{suffix: [Controller]}]` в `architecture`. Выполните
`bin/qmx snapshot:graph:consumers 'App\Orders\FilterToken' --transitive`,
чтобы увидеть кратчайший путь от каждого контроллера. Проверьте классы вне
досягаемости контроллеров через `bin/qmx snapshot:graph:unreached`.
Места ссылок на DTO, охват тестов и ограничения статического анализа разобраны
в [C4a–c](../usage/snapshots.ru.md#static-reach).

## C5. Как разрешить публичный контракт и выявить доступ к внутренним классам?

```yaml
architecture:
  views:
    contexts:
      layers:
        - name: 'module-{ctx}'
          patterns: ['App\{ctx}\**']
          exposes: ['App\{ctx}\Contract\**']
      allow:
        'module-*':
          - target: 'module-*'
            allow_cross_instance: true
```

```bash
bin/qmx check src/ --only-rule='architecture.*' --format=text
```

`Orders\Checkout` может использовать `Billing\Contract\AmountQuery`. Ссылка на тип `Billing\Internal\Calculator` даёт `architecture.internal-access`. Каждый модуль открывает только собственный контракт. Маска разрешает все пары модулей; `allow_cross_instance` подтверждает этот широкий доступ. Для взаимных портов двух статических слоёв задайте `allow: {orders: [billing], billing: [{target: orders, allow_cycle: true}]}`: [обратное направление](../rules/architecture/dependencies.ru.md#allow-cycle) разрешено, остальные циклы проверяются. С маской из примера обратная зависимость может образовать [цикл групп](../rules/architecture/cycles.ru.md#group-cycle). Для закрытой цели сохраняется находка о внутреннем доступе с пояснением о цикле. Циклы классов проверяются отдельно.

Чтобы проверить сам контракт, добавьте `encapsulation: signature` рядом с `exposes` в шаблоне. Если `AmountQuery` возвращает `Billing\Internal\Amount`, правило [architecture.contract-leak](../rules/architecture/dependencies.ru.md#contract-leak) отметит возвращаемый тип, даже если Orders не вызывает этот метод. Выберите `strict`, если создание `Calculator` внутри контракта тоже должно считаться нарушением.

## C6. Скроет ли baseline новую зависимость?

С конфигурацией C1 зафиксируйте существующую запрещённую ссылку, измените код
и выполните вторую команду с той же областью анализа:

```bash
bin/qmx baseline:generate boundaries.json src/ --only-rule=architecture.layer-violation
bin/qmx check src/ --baseline=boundaries.json --only-rule=architecture.layer-violation --format=text
```

При добавлении `Billing\Discounts → Orders\Channel` возникнет новое нарушение,
хотя пара слоёв прежняя. Если добавить ещё одно место с той же зависимостью
(то же исходное объявление, цель и вид связи), число вхождений превысит принятый
предел. Чтобы найти добавленное место, посмотрите разницу версий.

### Что если источник переехал, а зависимость осталась запрещённой?

Добавьте слой `shipping` с шаблоном `App\Shipping\**` без разрешённых целей.
До создания baseline зафиксируйте `TariffPolicy` в отдельном файле, как в C7.
Затем перенесите его из Billing в Shipping и добавьте переименование в индекс.
Сохраните ссылку на `App\Orders\SurchargeRule`.

```bash
bin/qmx check src/ --baseline=boundaries.json --report=git:staged --only-rule='architecture.*' --format=text
```

Когда пара установлена и охват сопоставим, старая запись Billing устаревает,
зависимость из Shipping даёт новое нарушение, а перенос — отдельное предупреждение.
Если выбрать только `architecture.layer-violation`, предупреждения о переносе не будет.

### Что произойдёт при слиянии двух принятых циклов классов?

Пусть baseline принимает обе сводки и все четыре ссылки в `A ↔ B` и `C ↔ D`. Добавьте `B → C` и `D → A`. Полный прогон покажет новую сводку для четырёх классов и две новые [ссылки внутри цикла](../rules/architecture/cycles.ru.md#cycle-edge). Четыре исходные ссылки останутся принятыми. Обе прежние сводки устареют. В показанной петле может не оказаться ни одной из двух соединяющих ссылок.

## C7. Что делать, если после переноса класса проверка проходит?

Перенос класса может снизить `coupling.cbo-own`, даже если все зависимости сохранились.
Проверьте назначение класса в каждом представлении и разберите связи, которые стали
внутренними. С `--fail-on=warning` даже предупреждения блокируют CI.

По умолчанию полный анализ проверяет CBO классов и собирает метрики пространств
имён независимо от настроек представлений. Если команда также хочет ограничить
число соседних пространств имён, включите [проверку CBO](../rules/coupling.ru.md):

```yaml
rules:
  coupling.cbo:
    namespace:
      enabled: true
```

Оставьте конфигурацию C1. Перенесите `TariffPolicy` в `App\Orders`, измените
пространство имён и выполните `bin/qmx snapshot:views:assignment 'App\Orders\TariffPolicy'`.
Теперь класс относится к `orders`. Зависимость от `SurchargeRule` остаётся внутри
слоя, поэтому нарушение из C1 исчезает. Новый класс в том же месте даст такой же
результат. Выясните, кто меняет правила расчёта тарифа, и обсудите перенос с
владельцами обоих модулей, прежде чем его принять.

### Как проверить перенос и добавление

Перед переносом выделите `TariffPolicy` из `Example.php` примера C1 в
`src/BillingTariff.php` с исходным пространством имён и зафиксируйте это
состояние в Git. Переименуйте файл в `src/OrdersTariff.php`, смените
пространство имён и добавьте оба пути в индекс. Проверьте наличие записи `R`:

```bash
git diff --cached -M --name-status
bin/qmx check src/ --report=git:staged --only-rule='architecture.*' --format=text
```

При одном классе в каждом из двух файлов `architecture.membership-change`
покажет `billing` → `orders`, хотя нарушение исчезло. Если Git показывает
удаление и добавление, а полное имя изменилось, проверьте добавления:

```bash
bin/qmx check src/ --report=git:staged --rule-opt=architecture.new-declaration:report-new=true --format=text
```

Эта же команда один раз покажет действительно новый класс Orders и его назначения.
По умолчанию добавления не выводятся. Перед выводами по пустому отчёту проверьте
[статус сравнения](../usage/git-integration.ru.md#movement). Оба события оставляют
решение о владельце бизнес-логики команде.

От ослабления самой границы защищают [тесты политики](../rules/architecture/policy-tests.ru.md).
См. [правила архитектуры](../rules/architecture/index.ru.md) о синтаксисе слоёв и
[исследование архитектуры](architecture-investigation.ru.md) о командах для графа и метрик.

**См. также:**

- [`architecture:test-policy`](../rules/architecture/policy-tests.ru.md) — держать под тестом примеры разрешённых и запрещённых зависимостей
- [`architecture.layers`](../rules/architecture/layers.ru.md) — все критерии слоя
