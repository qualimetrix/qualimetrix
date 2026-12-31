<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedListInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;

/** Typed reads of one producer's already judged canonical document paths. */
final readonly class ResolvedRuleOptionValues
{
    /** @param list<string> $prefix */
    public function __construct(
        private ResolvedDocument $document,
        public string $producer,
        private array $prefix = [],
        private ?bool $decidedEnabled = null,
    ) {}

    /** Authored switches before rule filters, including local option writes. */
    public function authored(): self
    {
        return $this->decidedEnabled === null ? $this : new self($this->document, $this->producer, $this->prefix);
    }

    public function projectPolicy(): self
    {
        $project = $this->document->projectPolicy();
        return $project === $this->document ? $this->authored() : new self($project, $this->producer, $this->prefix);
    }

    /** @return array<string, ConfigurationOrigin> Effective removals by key, with the last source that removed each record. */
    public function removedEntries(string $key): array
    {
        $prefix = ['rules', $this->producer, ...$this->prefix, $key];
        $removed = [];
        $map = $this->map($key);
        foreach ($this->document->removals as $event) {
            $path = $event['path'];
            $name = array_pop($path);
            if ($path === $prefix && $name !== null && $event['effective'] && !$map?->get($name) instanceof ResolvedMapInterface) {
                unset($removed[$name]);
                $removed[$name] = $event['writer']->origin;
            }
        }
        return $removed;
    }

    /** @qmx-ignore code-smell.boolean-argument -- The boolean is copied into an immutable resolved value snapshot. */
    public function withEnabled(bool $enabled): self
    {
        return new self($this->document, $this->producer, $this->prefix, $enabled);
    }

    public function atLevel(string $level): self
    {
        return new self($this->document, $this->producer, [...$this->prefix, $level]);
    }

    public function node(string $key): ?ResolvedValueInterface
    {
        return $this->document->get('rules', $this->producer, ...[...$this->prefix, $key]);
    }

    /** @qmx-ignore code-smell.boolean-argument -- The boolean is a fallback value for an absent authored value. */
    public function boolean(string $key, bool $default): bool
    {
        $node = $this->node($key);
        if ($node === null) {
            if ($this->prefix === [] && $key === 'enabled' && $this->decidedEnabled !== null) {
                return $this->decidedEnabled;
            }
            return $default;
        }
        $value = $node->plain();
        if (!\is_bool($value)) {
            self::wrongType($key);
        }
        return $this->prefix === [] && $key === 'enabled' && $this->decidedEnabled !== null
            ? $this->decidedEnabled : $value;
    }

    public function integer(string $key, int $default): int
    {
        $node = $this->node($key);
        if ($node === null) {
            return $default;
        }
        $value = $node->plain();
        return \is_int($value) ? $value : self::wrongType($key);
    }

    public function number(string $key, int|float $default): int|float
    {
        $node = $this->node($key);
        if ($node === null) {
            return $default;
        }
        $value = $node->plain();
        return \is_int($value) || \is_float($value) ? $value : self::wrongType($key);
    }

    public function text(string $key, string $default): string
    {
        $node = $this->node($key);
        if ($node === null) {
            return $default;
        }
        $value = $node->plain();
        return \is_string($value) ? $value : self::wrongType($key);
    }

    public function list(string $key): ?ResolvedListInterface
    {
        $node = $this->node($key);
        return $node === null || $node instanceof ResolvedListInterface ? $node : self::wrongType($key);
    }

    public function map(string $key): ?ResolvedMapInterface
    {
        $node = $this->node($key);
        return $node === null || $node instanceof ResolvedMapInterface ? $node : self::wrongType($key);
    }

    /** The sentence a finding ends with to name the sources that wrote the option; null when none did. */
    public function writtenBy(string $key): ?string
    {
        $node = $this->node($key);

        return $node === null ? null : ConfiguredValueWriters::fromProvenance($node->contributors())->sentence();
    }

    /**
     * @param list<string> $default
     *
     * @return list<string>
     */
    public function strings(string $key, array $default = []): array
    {
        $list = $this->list($key);
        if ($list === null) {
            return $default;
        }
        $strings = [];
        foreach ($list->items() as $item) {
            $value = $item->plain();
            if (!\is_string($value)) {
                self::wrongType($key);
            }
            $strings[] = $value;
        }
        return $strings;
    }

    private static function wrongType(string $key): never
    {
        throw new LogicException(\sprintf('Resolved rule option "%s" violates its declared value type.', $key));
    }
}
