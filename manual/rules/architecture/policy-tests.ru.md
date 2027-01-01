# Тесты политики

`check` доказывает, что сегодняшний код соответствует конфигурации. Он не показывает, что правило откажет в том, ради чего вы его написали: расширенный `allow`, голая цель рядом с ограниченной или слой, поднятый выше по списку, оставляют проверку зелёной. `architecture:test-policy` фиксирует, что политика обязана разрешать и запрещать, на классах, которых может и не быть.

## Тест за пять минут

```yaml
# qmx.yaml
paths: [src]
fail_on: warning
architecture:
  layers:
    - {name: '{ctx}-contract', patterns: ['App\{ctx}\Contract\**']}
    - {name: '{ctx}-domain', patterns: ['App\{ctx}\Domain\**']}
    - {name: '{ctx}-api', patterns: ['App\{ctx}\Api\**']}
  allow:
    '{ctx}-domain': ['*-contract']
    '{ctx}-api': ['{ctx}-domain', '*-contract']
rules:
  architecture.unassigned-class: {mode: error}
```

```yaml
# policy-tests.yaml: список ожиданий
- edge: 'App\{ctx}\Api\Probe -> App\{ctx}\Domain\Target'
  with: {ctx: [Billing, Orders]}
  expect: allowed

- edge: 'App\Billing\{from}\Probe -> App\Orders\{to}\Target'
  with: {from: [Domain, Api], to: [Domain, Api]}
  expect: architecture.layer-violation

- class: 'App\Billing\Reports\Probe'     # роль, которую никто не объявил
  expect: architecture.unassigned-class
```

```bash
bin/qmx architecture:test-policy policy-tests.yaml
```

```text
91 case(s) of 3 expectation(s) judged: the policy answers as expected.
```

Теперь пустим домен в чужой контекст только через статические вызовы, как бывает при спешной правке:

```yaml
    '{ctx}-domain': ['*-contract', {target: '*-domain', relations: [static_call]}]
```

```text
policy-tests.yaml [1] with from=Domain, to=Domain
  App\Billing\Domain\Probe -> App\Orders\Domain\Target
  view default, kind static_call: expected architecture.layer-violation, got allowed
  layers: App\Billing\Domain\Probe: Billing-domain; App\Orders\Domain\Target: Orders-domain
```

## Что пишут в записи

| Ключ        | Смысл                                                                                                                                                                                                                                  |
| ----------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `edge`      | `'A -> B'` спрашивает об одной зависимости, `'A -> B -> C'` о маршруте. Пишется либо `edge`, либо `class`                                                                                                                              |
| `class`     | спрашивает, к какому слою относится класс                                                                                                                                                                                              |
| `expect`    | ответ или карта «[представление](views.ru.md): ответ»                                                                                                                                                                                  |
| `kind`      | один или несколько видов зависимости словами [`relations`](dependencies.ru.md). Без ключа проверяется каждый вид по отдельности                                                                                                        |
| `signature` | [принадлежность к сигнатуре](#signature-probes) для пары классов с явно заданным нативным видом связи                                                                                                                                  |
| `given`     | все факты о классах: `{'App\X': {implements: 'App\Y', attributes: ['App\Z']}}`, ещё `extends`, `member_attributes` и `interface: true`. Чего у описанного класса не названо, того у него нет; `{'App\X': {}}` означает, что нет ничего |
| `with`      | значения для подстановок `{name}`. Списки внутри одной карты перемножаются, список карт добавляет строки                                                                                                                               |

| О чём вопрос    | Ответы                                                                                                                |
| --------------- | --------------------------------------------------------------------------------------------------------------------- |
| два класса      | `allowed`, `unassigned`, `architecture.layer-violation`, `architecture.internal-access`, `architecture.contract-leak` |
| длинный маршрут | `allowed`, `architecture.group-cycle`, `architecture.forbidden-reach`                                                 |
| класс           | имя слоя, `unassigned`, `architecture.unassigned-class`                                                               |

- Ожидаемый отказ называет своё правило. Тест на «отказано» прошёл бы и тогда, когда другое правило отказало по другой причине.
- Отказ засчитывается, только если он провалил бы `check`: находка не снята `suppress_namespaces` и достигает [`fail_on`](../../usage/cli-options.ru.md#fail-on). Возражение, при котором `check` остаётся зелёным, не подходит ни под имя правила, ни под `allowed`. По умолчанию `architecture.layer-violation` — предупреждение, а `fail_on` равен `error`, поэтому настройте одно из двух.
- `expect: allowed` значит, что ни одно представление не возражает и у каждого конца есть слой хотя бы в одном из них. Опечатка в имени класса так не пройдёт.
- Если представлений несколько, назовите отвечающее: `expect: {roles: architecture.layer-violation}`. Остальные обязаны не возражать.
- `unassigned` говорит, что у класса нет слоя. `architecture.unassigned-class` говорит ещё и о том, что из-за этого падает `check`.
- Собственные шаги маршрута должны быть разрешены. Прямой отказ проверяйте записью о двух классах.

## Проверка сигнатуры контракта { #signature-probes }

Для [слоя Billing](dependencies.ru.md#contract-leak) с `fail_on: warning` проверьте один тип в двух ролях: как результат публичного метода и как параметр приватного:

```yaml
- edge: 'App\Billing\Contract\Checkout -> App\Billing\Internal\Payment'
  kind: type_hint
  signature: true
  expect: architecture.contract-leak
- edge: 'App\Billing\Contract\Checkout -> App\Billing\Internal\Payment'
  kind: type_hint
  signature: false
  expect: allowed
```

Логический ключ `signature` допустим только для `edge` между двумя классами с явно заданным `kind`, где перечислены только `type_hint`, `property_type` или `constant_type`. Для наследования, других видов связей, маршрутов и проверок класса опустите ключ. Если фактов не хватает, чтобы определить принадлежность к сигнатуре, а ответ от неё зависит, результат — `undecided`. Для маршрута проверьте спорный шаг отдельно как пару классов. В режиме `strict` оба примера дают утечку.

## Гипотетические классы

Каждая запись, строка подстановки и вид зависимости судятся как отдельный проект. О классах вашего проекта известно только имя, даже если файл с таким классом есть. Слою, заданному через `patterns` или `suffix`, больше ничего и не нужно. Если слой зависит от атрибутов, интерфейсов или родителей, ответом будет `undecided`, пока их не назовёт `given`. Это касается и классов проекта, которые названы в самих фактах: связь с ними судится наравне с остальными:

```yaml
- class: 'App\Orders\Order'
  given: {'App\Orders\Order': {attributes: 'Doctrine\ORM\Mapping\Entity'}}
  expect: entity
```

О пакетном классе известно ровно то, что знает `check`: вид, родители, интерфейсы и трейты берутся из установленного пакета, атрибуты остаются неизвестными, и такой класс может только замыкать связь. Где `check` не может назвать слой такого класса, например на маршруте, тест молчит вместе с ним. `given` говорит только о классах проекта, поэтому недостающий пакет нужно установить, а не описывать.

Описанный класс считается классом, пока не написано `interface: true`: `{'App\Port': {interface: true, extends: 'Psr\Log\LoggerInterface'}}`. Описанные родители и интерфейсы должны соответствовать тому, что о них говорят PHP, пакет или сам `given`. Спрошенные связи так не проверяются: вопрос в том, разрешит ли их политика.

Для `kind: trait_use`, если трейт проекта добавляет метод `__toString`, укажите `given: {'App\Printer': {implements: Stringable}}` у класса, который его использует. Сам трейт оставьте без описания: `{}` описывает класс, а сам трейт не реализует `Stringable`. Если выбор слоя для трейта зависит от чего-то кроме имени, возможен ответ `undecided`. Когда нужно учесть объявление трейта, например если его использует ещё и класс из пакета, запустите `check`.

Класс принадлежит проекту, если его файл лежит в настроенных `paths`, и пакету, если файл лежит в пакете. Без файла решает самый длинный подходящий префикс PSR-4, а имя, которое никто не считает своим, судится как класс проекта. Пакеты читаются только внутри `vendor`: подключённый ссылкой считается неустановленным.

## Много случаев

```yaml
- edge: 'App\{ctx}\{from}\Probe -> App\{other}\Domain\Target'
  with:
    - {ctx: Billing, other: Orders, from: [Domain, Api]}
    - {ctx: Orders, other: Billing, from: [Domain, Api]}
  expect: architecture.layer-violation
```

Один случай занимает до миллисекунды, а без `kind` каждый превращается в пятнадцать. Большую матрицу проверяйте по всем видам в одном контексте, а в остальных с `kind: [type_hint, new]`.

## О чём тест не говорит

При наличии [обязательных каталогов](coverage.ru.md#required-roots)
`architecture:test-policy` проверяет ссылки в конфигурации и сообщает,
что пропускает проверку каталогов. У гипотетических классов нет дерева
исходников. Тест может пройти даже при отсутствии каталога. Для проверки
файлов и их расположения запустите в проекте `bin/qmx check --strict-policy`.

- Он не судит ваш код. Запускайте и `check`: ошибки в объявлении слоёв, например пустой шаблон, видны только там.
- Другой класс настоящего проекта может сменить владельца, если экземпляры одного шаблона перекрываются. Добавьте его свидетелем: `given: {'App\Other\Thing': {}}`.
- `exclude`, `suppress_paths`, baseline и встроенные теги не действуют. `paths` тоже не отбирают классы, но эти каталоги должны существовать: от них ищется установка Composer.
- Ожидаемый `architecture.forbidden-reach` не уточняет, какую запись `forbid_reach` он имеет в виду. При расхождении печатаются слова правила вместе с её именем.

Заметки перед итогом указывают на выключенное правило, `suppress_paths` в конфигурации, класс, который никто не считает своим, и два класса, слои которых не знает ни одно представление сразу.

Коды выхода: 0, если все ожидания выполнены; 2, если нет; 3 при нечитаемом файле или конфигурации; 4, если исчерпан `max_reach_work` или `max_reach_output_bytes`. `--config`, `--preset`, `--fail-on` и `--format=json` работают как у `check`.

**См. также:**

- [`architecture.layer-violation`](dependencies.ru.md#нарушения-слоёв-layer-violations) — находка, которую даёт политика
- [Проверить принадлежность](../../usage/snapshots.ru.md#как-проверить-назначение-и-сравнить-версии) — в какой слой попал класс и по какому критерию
