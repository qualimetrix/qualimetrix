<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document\Resolved;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use UnexpectedValueException;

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

    private function __construct(private readonly FingerprintStream $stream) {}

    /** @param list<string> $delivery */
    public static function of(ResolvedDocument $document, array $delivery, int $maxEntries, int $maxBytes): ?string
    {
        $input = new self(new FingerprintStream($maxEntries, $maxBytes));
        try {
            $input->nodes($document->roots(), 0, $delivery);
            $input->removals($document, $delivery);
            $input->precedence();
        } catch (UnexpectedValueException) {
            return null;
        }

        return $input->stream->finish();
    }

    /** @param list<string> $delivery */
    private function removals(ResolvedDocument $document, array $delivery): void
    {
        foreach ($document->retiredWriters as $writer) {
            if (!\in_array($writer->path[0] ?? null, $delivery, true)) {
                $this->stream->shape('D');
                $this->writer($writer);
            }
        }
        foreach ($document->removals as $removal) {
            if (\in_array($removal['path'][0], $delivery, true)) {
                continue;
            }
            $this->stream->shape('R');
            $this->stream->raw($removal['path']);
            $this->stream->scalar($removal['effective']);
            $this->writer($removal['writer']);
            $this->stream->scalar(\count($removal['previous']));
            foreach ($removal['previous'] as $writer) {
                $this->writer($writer);
            }
        }
    }

    /**
     * @param array<array-key, ResolvedValueInterface> $nodes
     * @param list<string> $delivery
     */
    private function nodes(array $nodes, int $depth, array $delivery = []): void
    {
        if ($depth >= 512) {
            throw new UnexpectedValueException();
        }
        $count = \count($nodes);
        foreach ($delivery as $root) {
            if (isset($nodes[$root])) {
                --$count;
            }
        }
        $this->stream->scalar($count);
        foreach ($nodes as $key => $node) {
            if (\in_array($key, $delivery, true)) {
                continue;
            }
            $this->stream->entry();
            $this->stream->scalar($key);
            $this->node($node, $depth);
        }
    }

    private function node(ResolvedValueInterface $node, int $depth): void
    {
        $this->stream->shape(self::SHAPES[$node::class] ?? throw new UnexpectedValueException());
        if ($node instanceof ResolvedOpaque) {
            $writes = $node->contributions();
            $this->stream->scalar(\count($writes));
            foreach ($writes as $write) {
                $this->writer($write['provenance']);
            }
            $this->writes($writes);
            return;
        }

        $writers = $node->contributors();
        $this->stream->scalar(\count($writers));
        foreach ($writers as $writer) {
            $this->writer($writer);
        }

        if ($node instanceof ResolvedList) {
            $history = $node->explicitHistory();
            if ($history === null) {
                $this->stream->scalar(1);
                $this->writer($writers[0]);
                $this->plain($node, 0);
            } else {
                $this->writes($history);
            }
            $this->nodes($node->items(), $depth + 1);
        } elseif ($node instanceof ResolvedScalar) {
            $this->writes($node->writes());
            $this->stream->raw($node->value);
        } elseif ($node instanceof ResolvedMap) {
            $this->nodes($node->entries(), $depth + 1);
        } else {
            $this->stream->scalar(null);
        }
    }

    /** Stream the implicit list write without projecting any subtree through plain(). */
    private function plain(ResolvedValueInterface $node, int $depth, int|string|null $key = null): void
    {
        $this->stream->entry();
        if ($key !== null) {
            $this->stream->scalar($key);
        }
        if ($node instanceof ResolvedOpaque) {
            $this->stream->beginArray(\count($node->contributions()), $depth);
            foreach ($node->contributions() as $index => $write) {
                $this->stream->raw($write['value'], $depth + 1, $index);
            }
            return;
        }
        if ($node instanceof ResolvedScalar || $node instanceof ResolvedBareName) {
            $this->stream->scalar($node->plain());
            return;
        }

        $children = match (true) {
            $node instanceof ResolvedMap => $node->entries(),
            $node instanceof ResolvedList => $node->items(),
            default => throw new UnexpectedValueException(),
        };
        $this->stream->beginArray(\count($children), $depth);
        foreach ($children as $index => $child) {
            $this->plain($child, $depth + 1, $index);
        }
    }

    /** @param list<array{provenance: Provenance, value: mixed}> $writes */
    private function writes(array $writes): void
    {
        $this->stream->scalar(\count($writes));
        foreach ($writes as $write) {
            $this->writer($write['provenance']);
            $this->stream->raw($write['value']);
        }
    }

    private function writer(Provenance $writer): void
    {
        $this->stream->entry();
        if (!isset($this->layers[$writer->layerIndex])) {
            $this->stream->entry();
            $this->layers[$writer->layerIndex] = \count($this->layers);
        }
        $this->stream->scalar($this->layers[$writer->layerIndex]);
        if ($writer->path === null) {
            $this->stream->scalar(null);
        } else {
            $this->stream->beginArray(\count($writer->path));
            foreach ($writer->path as $index => $part) {
                $this->stream->raw($part, key: $index);
            }
        }
        for ($origin = $writer->origin; $origin !== null; $origin = $origin->importer()) {
            $this->stream->entry();
            $this->stream->beginArray(3);
            foreach ([$origin->source()->value, $origin->locator(), $origin->authoredExpression()] as $index => $field) {
                $this->stream->scalar($index);
                $this->stream->scalar($field);
            }
        }
        $this->stream->scalar(null);
    }

    /** Each admitted slot pays for its position in the final precedence sequence. */
    private function precedence(): void
    {
        ksort($this->layers, \SORT_NUMERIC);
        $this->stream->beginArray(\count($this->layers));
        $position = 0;
        foreach ($this->layers as $number) {
            $this->stream->scalar($position++);
            $this->stream->scalar($number);
        }
    }
}
