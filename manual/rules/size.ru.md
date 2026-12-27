# Правила размера (Size)

Правила размера сравнивают число методов, классов и свойств с заданными порогами. У каждого счётчика своя выборка.

Реализация принадлежит capability `Analysis\Evidence\Size` и по-прежнему
использует и публикует факты метрик Measurement; идентификаторы правил и
конфигурация не меняются.

---

## Количество методов (Method Count)

**Идентификатор правила:** `size.method-count`

**Судимая метрика:** `size.method-count`

### Что измеряет

Подсчитывает поведенческие методы класса. Метод с именем `get`/`is`/`has` считается геттером только при отсутствии параметров и единственном `return $this->property;`; `set` считается сеттером только при присваивании единственного параметра свойству экземпляра, с необязательным `return $this;`. Вычисляющий или пересылающий вызов метод с таким именем остаётся поведенческим. `size.method-count.total` считает все объявленные методы.

Перед разделением класса проверьте, какие методы используют общие поля или вызывают друг друга. Даже большой API может решать одну задачу.

### Пороговые значения

| Значение | Серьезность |
| -------- | ----------- |
| 1--19    | OK          |
| 20--29   | Warning     |
| 30+      | Error       |

### Конфигурация

| Опция     | По умолчанию | Описание                              |
| --------- | ------------ | ------------------------------------- |
| `enabled` | `true`       | Включить или выключить правило        |
| `warning` | `20`         | Количество методов для предупреждения |
| `error`   | `30`         | Количество методов для ошибки         |

```yaml
# qmx.yaml
rules:
  size.method-count:
    warning: 20
    error: 30
```

Сокращённая запись с `threshold`:

```yaml
rules:
  size.method-count:
    threshold: 25   # warning=25, error=25 → все нарушения — ошибки
```

```bash
bin/qmx check src/ --rule-opt="size.method-count:warning=25"
bin/qmx check src/ --rule-opt="size.method-count:error=40"
```

<!-- llms:skip-begin -->
### Пример

```php
class OrderService
{
    public function createOrder() { /* ... */ }
    public function updateOrder() { /* ... */ }
    public function deleteOrder() { /* ... */ }
    public function findOrder() { /* ... */ }
    public function listOrders() { /* ... */ }
    public function validateOrder() { /* ... */ }
    public function calculateTotal() { /* ... */ }
    public function applyDiscount() { /* ... */ }
    public function sendConfirmation() { /* ... */ }
    public function generateInvoice() { /* ... */ }
    public function processPayment() { /* ... */ }
    public function refundOrder() { /* ... */ }
    public function shipOrder() { /* ... */ }
    public function trackShipment() { /* ... */ }
    public function notifyCustomer() { /* ... */ }
    public function exportToCSV() { /* ... */ }
    public function importFromCSV() { /* ... */ }
    public function archiveOrder() { /* ... */ }
    public function restoreOrder() { /* ... */ }
    public function auditOrder() { /* ... */ }
    // ...и еще -- этот класс делает всё!
}
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### Как исправить

1. **Определите группы методов.** Найдите кластеры методов, которые работают вместе (например, все методы оплаты, все методы уведомлений).

2. **Если группы меняются независимо**, можно вынести их в отдельные классы:

    ```php
    class OrderService       { /* create, update, delete, find */ }
    class OrderPricing       { /* calculateTotal, applyDiscount */ }
    class PaymentProcessor   { /* processPayment, refundOrder */ }
    class OrderNotifier      { /* sendConfirmation, notifyCustomer */ }
    class OrderExporter      { /* exportToCSV, importFromCSV */ }
    ```

3. **Используйте композицию.** Если исходный класс должен оркестрировать эти операции, внедрите новые сервисы как зависимости.

<!-- llms:skip-end -->

**См. также:**

- [`complexity.wmc`](complexity.ru.md#wmc----взвешенные-методы-класса) — суммарная сложность этих методов
- [`design.god-class`](design.ru.md#god-class-божественный-класс) — размер, сложность и связность вместе
- [`@qmx-threshold`](../usage/baseline.ru.md#переопределение-порогов-для-символа-с-qmx-threshold) — другой порог для одного класса или метода с причиной в коде

---

## Количество классов (Class Count)

**Идентификатор правила:** `size.class-count`

**Судимая метрика:** `size.class-count`

### Что измеряет

Подсчитывает классы, объявленные непосредственно в каждом пространстве имён (пакете), включая родительские. Классы потомков остаются в публикуемой сумме поддерева `size.class-count.sum`, но не влияют на решение правила для родителя.

Перед переносом классов проверьте связи между группами. После разделения пространства имён число межпространственных зависимостей может вырасти при тех же связях классов.

### Пороговые значения

| Значение | Серьезность |
| -------- | ----------- |
| 1--14    | OK          |
| 15--24   | Warning     |
| 25+      | Error       |

### Конфигурация

| Опция     | По умолчанию | Описание                              |
| --------- | ------------ | ------------------------------------- |
| `enabled` | `true`       | Включить или выключить правило        |
| `warning` | `15`         | Количество классов для предупреждения |
| `error`   | `25`         | Количество классов для ошибки         |

```yaml
# qmx.yaml
rules:
  size.class-count:
    warning: 15
    error: 25
```

Сокращённая запись с `threshold`:

```yaml
rules:
  size.class-count:
    threshold: 20   # warning=20, error=20
```

```bash
bin/qmx check src/ --rule-opt="size.class-count:warning=20"
bin/qmx check src/ --rule-opt="size.class-count:error=30"
```

<!-- llms:skip-begin -->
### Пример

```
App\Service\                  # 28 классов
├── UserService.php
├── OrderService.php
├── PaymentService.php
├── NotificationService.php
├── ReportService.php
├── ... (еще 23 файла)
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### Как исправить

1. Если в графе видны отдельные группы с редкими связями между ними, можно выделить такие пространства имён:

    ```
    App\Service\User\           # 5 классов
    App\Service\Order\          # 6 классов
    App\Service\Payment\        # 4 класса
    App\Service\Notification\   # 3 класса
    ```

2. Перед переносом классов сравните зависимости между предполагаемыми группами.

<!-- llms:skip-end -->

**См. также:**

- [`architecture.layers`](architecture/layers.ru.md) — чтобы граница проверялась после разделения пространства имён

---

## Количество свойств (Property Count)

**Идентификатор правила:** `size.property-count`

**Судимая метрика:** `size.property-count`

### Что измеряет

Подсчитывает объявленные в классе свойства.

Проверьте, какие поля изменяются вместе. Запись с множеством полей может представлять одно значение.

!!! note "Примечание"
    Это правило использует включающее сравнение (`>=`). Класс с ровно 15 свойствами достигает порога предупреждения по умолчанию.

### Пороговые значения

| Значение | Серьезность |
| -------- | ----------- |
| 1--14    | OK          |
| 15--19   | Warning     |
| 20+      | Error       |

### Конфигурация

| Опция                 | По умолчанию | Описание                                                               |
| --------------------- | ------------ | ---------------------------------------------------------------------- |
| `enabled`             | `true`       | Включить или выключить правило                                         |
| `warning`             | `15`         | Количество свойств, начиная с которого выдаётся предупреждение         |
| `error`               | `20`         | Количество свойств, начиная с которого выдаётся ошибка                 |
| `excludeReadonly`     | `true`       | Пропускать `readonly` классы (DTO, value objects)                      |
| `excludePromotedOnly` | `true`       | Пропускать классы, где все свойства -- promoted-параметры конструктора |

```yaml
# qmx.yaml
rules:
  size.property-count:
    warning: 15
    error: 20
    exclude_readonly: true
    exclude_promoted_only: true
```

Сокращённая запись с `threshold`:

```yaml
rules:
  size.property-count:
    threshold: 18     # warning=18, error=18 → все нарушения становятся ошибками
```

```bash
bin/qmx check src/ --rule-opt="size.property-count:warning=18"
bin/qmx check src/ --rule-opt="size.property-count:error=25"
```

<!-- llms:skip-begin -->
### Пример

```php
class ReportGenerator
{
    private string $title;
    private string $subtitle;
    private string $author;
    private \DateTimeInterface $createdAt;
    private string $format;
    private string $orientation;
    private float $marginTop;
    private float $marginBottom;
    private float $marginLeft;
    private float $marginRight;
    private string $headerText;
    private string $footerText;
    private string $fontFamily;
    private int $fontSize;
    private string $colorScheme;
    private bool $includeCharts;
    private bool $includeTables;
    private string $outputPath;
    // 18 свойств
}
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### Как исправить

1. Если у отступов общие единицы измерения и правила проверки, их можно объединить в объект-значение:

    ```php
    class PageMargins
    {
        public function __construct(
            public readonly float $top,
            public readonly float $bottom,
            public readonly float $left,
            public readonly float $right,
        ) {}
    }

    class ReportStyle
    {
        public function __construct(
            public readonly string $fontFamily,
            public readonly int $fontSize,
            public readonly string $colorScheme,
        ) {}
    }

    class ReportGenerator
    {
        public function __construct(
            private ReportMetadata $metadata,
            private PageMargins $margins,
            private ReportStyle $style,
            private ReportOptions $options,
        ) {}
    }
    ```

2. **Ищите кластеры свойств** -- свойства, которые всегда используются вместе, являются кандидатами на извлечение.

!!! tip "Совет"
    Классы, где все свойства -- promoted-параметры конструктора (типично для DTO), по умолчанию исключены через `excludePromotedOnly`. Это позволяет избежать ложных срабатываний на классах вроде `CreateUserRequest(string $name, string $email, ...)`.
<!-- llms:skip-end -->

**См. также:**

- [`cohesion.lcom`](cohesion.ru.md#lcom----недостаток-связности-методов) — не обслуживают ли свойства отдельные группы методов
- [`@qmx-threshold`](../usage/baseline.ru.md#переопределение-порогов-для-символа-с-qmx-threshold) — другой порог для одного класса или метода с причиной в коде
