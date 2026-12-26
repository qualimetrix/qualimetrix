# Size Rules
<!-- man: rule size -->

Size rules catch classes and namespaces that have grown too large. Large classes are harder to understand, test, and maintain. These rules set upper bounds on how big your code units should be.

The implementation belongs to the `Analysis\Evidence\Size` capability and
continues to consume and publish Measurement metric facts; rule IDs and
configuration remain unchanged.

---

## Method Count
<!-- man: rule size.method-count -->

**Rule ID:** `size.method-count`

**Judged metric:** `size.method-count`

### What it measures

Counts behavioral methods in a class. A `get`/`is`/`has` method is a getter only when its sole statement returns an instance property without parameters; a `set` method is a setter only when it assigns its sole parameter to an instance property, optionally returning `$this`. A matching name with a computed or forwarding body still counts as a method. `size.method-count.total` counts all declared methods. A class with too many methods is likely doing too much and should be split into smaller, more focused classes.

**How to read the value:**

| Methods | Interpretation                              |
| ------- | ------------------------------------------- |
| 1--10   | Focused class                               |
| 11--20  | Large class                                 |
| 21--30  | Very large class -- review responsibilities |
| 30+     | God Class territory -- split immediately    |

### Thresholds

| Value  | Severity | Meaning                                    |
| ------ | -------- | ------------------------------------------ |
| 1--19  | OK       | Reasonable class size                      |
| 20--29 | Warning  | Class is getting large, consider splitting |
| 30+    | Error    | Class is too large, should be refactored   |

### Configuration

| Option    | Default | Description                        |
| --------- | ------- | ---------------------------------- |
| `enabled` | `true`  | Enable or disable this rule        |
| `warning` | `20`    | Method count that triggers warning |
| `error`   | `30`    | Method count that triggers error   |

```yaml
# qmx.yaml
rules:
  size.method-count:
    warning: 20
    error: 30
```

For a simple pass/fail threshold:

```yaml
rules:
  size.method-count:
    threshold: 25     # warning=25, error=25 → all violations are errors
```

```bash
bin/qmx check src/ --rule-opt="size.method-count:warning=25"
bin/qmx check src/ --rule-opt="size.method-count:error=40"
```

<!-- llms:skip-begin -->
### Example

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
    // ...and more -- this class does everything!
}
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

1. **Identify method groups.** Look for clusters of methods that work together (e.g., all payment-related methods, all notification methods).

2. **Extract service classes.** Move each group into its own class:

    ```php
    class OrderService       { /* create, update, delete, find */ }
    class OrderPricing       { /* calculateTotal, applyDiscount */ }
    class PaymentProcessor   { /* processPayment, refundOrder */ }
    class OrderNotifier      { /* sendConfirmation, notifyCustomer */ }
    class OrderExporter      { /* exportToCSV, importFromCSV */ }
    ```

3. **Use composition.** If the original class needs to orchestrate these operations, inject the new services as dependencies.

<!-- llms:skip-end -->

**See also:**

- [`complexity.wmc`](complexity.md#wmc----weighted-methods-per-class) — the complexity of those methods in total
- [`design.god-class`](design.md#god-class) — size, complexity and cohesion judged together
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code

---

## Class Count
<!-- man: rule size.class-count -->

**Rule ID:** `size.class-count`

**Judged metric:** `size.class-count`

### What it measures

Counts classes declared directly in each namespace (package), including parent namespaces. Descendant classes remain in the published `size.class-count.sum` subtree metric but do not contribute to this rule's verdict for the parent. A namespace with too many own classes is hard to navigate and likely has too broad a scope.

**How to read the value:**

| Classes | Interpretation                              |
| ------- | ------------------------------------------- |
| 1--10   | Focused namespace                           |
| 11--14  | Moderate namespace                          |
| 15--24  | Large namespace -- consider sub-namespacing |
| 25+     | Bloated namespace                           |

### Thresholds

| Value  | Severity | Meaning                                       |
| ------ | -------- | --------------------------------------------- |
| 1--14  | OK       | Focused namespace                             |
| 15--24 | Warning  | Namespace is getting crowded                  |
| 25+    | Error    | Namespace should be split into sub-namespaces |

### Configuration

| Option    | Default | Description                       |
| --------- | ------- | --------------------------------- |
| `enabled` | `true`  | Enable or disable this rule       |
| `warning` | `15`    | Class count that triggers warning |
| `error`   | `25`    | Class count that triggers error   |

```yaml
# qmx.yaml
rules:
  size.class-count:
    warning: 15
    error: 25
```

For a simple pass/fail threshold:

```yaml
rules:
  size.class-count:
    threshold: 20     # warning=20, error=20 → all violations are errors
```

```bash
bin/qmx check src/ --rule-opt="size.class-count:warning=20"
bin/qmx check src/ --rule-opt="size.class-count:error=30"
```

<!-- llms:skip-begin -->
### Example

```
App\Service\                  # 28 classes -- too many!
├── UserService.php
├── OrderService.php
├── PaymentService.php
├── NotificationService.php
├── ReportService.php
├── ... (23 more files)
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

1. **Group related classes into sub-namespaces:**

    ```
    App\Service\User\           # 5 classes
    App\Service\Order\          # 6 classes
    App\Service\Payment\        # 4 classes
    App\Service\Notification\   # 3 classes
    ```

2. **Follow the Single Responsibility Principle** at the namespace level -- each namespace should represent one cohesive concept.

<!-- llms:skip-end -->

**See also:**

- [`architecture.layers`](architecture/layers.md) — keep the boundary checked once you split the namespace

---

## Property Count
<!-- man: rule size.property-count -->

**Rule ID:** `size.property-count`

**Judged metric:** `size.property-count`

### What it measures

Counts the number of properties (fields) in a class. A class with many properties often has too many responsibilities or is storing too much state.

**How to read the value:**

| Properties | Interpretation                           |
| ---------- | ---------------------------------------- |
| 1--10      | Normal                                   |
| 11--14     | Large -- review for data clumps          |
| 15--19     | Heavy -- consider splitting or using VOs |
| 20+        | Excessive                                |

!!! note
    This rule uses an inclusive comparison (`>=`). A class with exactly 15 properties reaches the default warning boundary.

### Thresholds

| Value  | Severity | Meaning                                          |
| ------ | -------- | ------------------------------------------------ |
| 1--14  | OK       | Reasonable number of properties                  |
| 15--19 | Warning  | Too many properties, consider extracting objects |
| 20+    | Error    | Far too many properties, refactor needed         |

### Configuration

| Option                | Default | Description                                                           |
| --------------------- | ------- | --------------------------------------------------------------------- |
| `enabled`             | `true`  | Enable or disable this rule                                           |
| `warning`             | `15`    | Property count at or above this triggers warning                      |
| `error`               | `20`    | Property count at or above this triggers error                        |
| `excludeReadonly`     | `true`  | Skip `readonly` classes (DTOs, value objects)                         |
| `excludePromotedOnly` | `true`  | Skip classes where all properties are promoted constructor parameters |

```yaml
# qmx.yaml
rules:
  size.property-count:
    warning: 15
    error: 20
    exclude_readonly: true
    exclude_promoted_only: true
```

For a simple pass/fail threshold:

```yaml
rules:
  size.property-count:
    threshold: 18     # warning=18, error=18 → all violations are errors
```

```bash
bin/qmx check src/ --rule-opt="size.property-count:warning=18"
bin/qmx check src/ --rule-opt="size.property-count:error=25"
```

<!-- llms:skip-begin -->
### Example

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
    // 18 properties -- this class knows too much!
}
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

1. **Extract value objects.** Group related properties into small, focused objects:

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

2. **Look for property clusters** -- properties that are always used together are candidates for extraction.

!!! tip
    Classes with only promoted constructor properties (common in DTOs) are excluded by default via `excludePromotedOnly`. This avoids false positives on classes like `CreateUserRequest(string $name, string $email, ...)`.
<!-- llms:skip-end -->

**See also:**

- [`cohesion.lcom`](cohesion.md#lcom----lack-of-cohesion-of-methods) — whether the properties serve separate groups of methods
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code
