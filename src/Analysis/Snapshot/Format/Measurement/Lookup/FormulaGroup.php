<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup;

use Closure;
use UnexpectedValueException;

/** Counts and examples describe a whole formula, never an individual cause. */
final class FormulaGroup
{
    private readonly Preview $keys;
    private readonly Preview $samples;
    /** @var list<string> At most three, even when the preview is smaller. */
    private array $examples = [];

    /** @param Closure(int):void $checkpoint */
    public function __construct(private readonly int $missing, private readonly int $empty, int $limit, Closure $checkpoint)
    {
        $this->keys = new Preview($limit, $checkpoint);
        $this->samples = new Preview($limit, $checkpoint);
    }

    public function detail(string $tag, string $value): void
    {
        if ($tag === 'sample') {
            $this->examples[] = $value;
            $this->samples->add($value);
        } else {
            $this->keys->add($value);
        }
    }

    public function check(string $subject, int $population, bool $isPresent): void
    {
        $available = $population - (int) $isPresent;
        if ($this->missing > $available || $this->empty > $available - $this->missing) {
            throw new UnexpectedValueException('Impossible computed absence count.');
        }
        $sampled = \in_array($subject, $this->examples, true);
        if ($sampled ? $isPresent : (!$isPresent && \count($this->examples) === $this->missing + $this->empty)) {
            throw new UnexpectedValueException('Measurement contradicts computed absence samples.');
        }
    }

    /** @return array<string,mixed> */
    public function result(): array
    {
        return [
            'missingKeysCount' => $this->missing, 'noValueCount' => $this->empty,
            'missingKeys' => $this->keys->result(), 'samples' => $this->samples->result(),
        ];
    }
}
