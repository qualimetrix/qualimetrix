<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document\Resolved;

use HashContext;
use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedWriteHistoryInterface;

/** @internal */
final class ObservationFingerprint
{
    private const array SHAPES = [
        ResolvedMap::class => 'M',
        ResolvedList::class => 'L',
        ResolvedBareName::class => 'B',
        ResolvedOpaque::class => 'O',
        ResolvedScalar::class => 'S',
    ];

    /** @var array<int, int> document precedence => first encounter number */
    private array $layers = [];

    private function __construct(private readonly HashContext $hash) {}

    /** @param list<string> $delivery */
    public static function of(ResolvedDocument $document, array $delivery): ?string
    {
        $input = new self(hash_init('sha256'));
        $roots = array_diff_key($document->roots(), array_flip($delivery));
        if (!$input->nodes($roots)) {
            return null;
        }

        // Selection compares writers across roots. Keep relative precedence even
        // when an intervening layer wrote only delivery settings.
        ksort($input->layers, \SORT_NUMERIC);
        $input->value(array_values($input->layers));

        return hash_final($input->hash);
    }

    /** @param array<array-key, ResolvedValueInterface> $nodes */
    private function nodes(array $nodes): bool
    {
        $this->value(\count($nodes));
        foreach ($nodes as $key => $node) {
            $this->value($key);
            if (!$this->node($node)) {
                return false;
            }
        }

        return true;
    }

    private function node(ResolvedValueInterface $node): bool
    {
        if (!isset(self::SHAPES[$node::class])) {
            return false;
        }
        hash_update($this->hash, self::SHAPES[$node::class]);
        $writers = $node->contributors();
        $this->value(\count($writers));
        foreach ($writers as $writer) {
            $this->writer($writer);
        }

        if ($node instanceof ResolvedWriteHistoryInterface && !$this->writes($node->writes())) {
            return false;
        }

        return $this->contents($node);
    }

    private function contents(ResolvedValueInterface $node): bool
    {
        return match (true) {
            $node instanceof ResolvedMap => $this->nodes($node->entries()),
            $node instanceof ResolvedList => $this->nodes($node->items()),
            $node instanceof ResolvedBareName => $this->value(null),
            $node instanceof ResolvedOpaque => $this->writes($node->contributions()),
            $node instanceof ResolvedScalar => $this->value($node->value),
            default => false,
        };
    }

    /** @param list<array{provenance: Provenance, value: mixed}> $writes */
    private function writes(array $writes): bool
    {
        $this->value(\count($writes));
        foreach ($writes as $write) {
            $this->writer($write['provenance']);
            if (!$this->value($write['value'])) {
                return false;
            }
        }

        return true;
    }

    private function writer(Provenance $writer): void
    {
        $this->layers[$writer->layerIndex] ??= \count($this->layers);
        $this->value($this->layers[$writer->layerIndex]);
        $this->value($writer->path);
        for ($origin = $writer->origin; $origin !== null; $origin = $origin->importer()) {
            $this->value([$origin->source()->value, $origin->locator(), $origin->authoredExpression()]);
        }
        $this->value(null);
    }

    /** Frame raw bytes and binary64 numbers independently of UTF-8, locale and PHP precision settings. */
    private function value(mixed $value, int $depth = 0): bool
    {
        return match (true) {
            $value === null => hash_update($this->hash, 'n'),
            \is_bool($value) => hash_update($this->hash, $value ? 't' : 'f'),
            \is_int($value) => hash_update($this->hash, 'i' . $value . ';'),
            \is_float($value) => hash_update($this->hash, 'd' . pack('E', $value)),
            \is_string($value) => $this->text($value),
            \is_array($value) => $depth < 512 && $this->collection($value, $depth),
            default => false,
        };
    }

    private function text(string $value): bool
    {
        hash_update($this->hash, 's' . \strlen($value) . ':');

        return hash_update($this->hash, $value);
    }

    /** @param array<array-key, mixed> $values */
    private function collection(array $values, int $depth): bool
    {
        hash_update($this->hash, 'a' . \count($values) . ':');
        foreach ($values as $key => $value) {
            $this->value($key);
            if (!$this->value($value, $depth + 1)) {
                return false;
            }
        }

        return true;
    }
}
