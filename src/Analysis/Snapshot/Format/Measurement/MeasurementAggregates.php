<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use UnexpectedValueException;

/** Minimum aggregate population recoverable from a full measurement stream. */
final class MeasurementAggregates
{
    private int $projects = 0;
    /** @var array<string,true> */
    private array $required = [];
    /** @var array<string,bool> True once the chain above this recorded name has been visited. */
    private array $recorded = [];

    /** @param Closure(int):void $checkpoint */
    public function __construct(private readonly Closure $checkpoint) {}

    public function accept(string $kind, string $foldedNamespace): void
    {
        if ($kind === 'project') {
            ++$this->projects;
        } elseif ($kind === 'namespace') {
            $key = $this->key($foldedNamespace, \count($this->recorded));
            if (isset($this->recorded[$key])) {
                throw new UnexpectedValueException('Duplicate measured namespace.');
            }
            $this->recorded[$key] = false;
        } elseif (\in_array($kind, ['class', 'method', 'function'], true)) {
            $this->required[$this->key($foldedNamespace, \count($this->required))] = true;
        }
    }

    private function key(string $namespace, int $size): string
    {
        $growth = ($size & ($size - 1)) === 0 ? 160 * $size : 0;
        ($this->checkpoint)(1024 + 2 * \strlen($namespace) + $growth);

        return 'ns:' . $namespace;
    }

    public function finish(): void
    {
        if ($this->projects !== 1) {
            throw new UnexpectedValueException('Expected one measured project.');
        }
        // Even a file without declarations contributes a namespace, but its name is lost.
        if ($this->recorded === []) {
            throw new UnexpectedValueException('Missing measured namespace population.');
        }
        foreach ($this->required as $key => $_) {
            $this->checkChain($key);
        }
    }

    private function checkChain(string $key): void
    {
        // Only shorten a recorded name once. Never materialize an absent ancestor chain.
        while (!($this->recorded[$key] ?? throw new UnexpectedValueException('Incomplete measured namespace set.'))) {
            $this->recorded[$key] = true;
            $separator = strrpos($key, '\\');
            if ($separator === false) {
                return;
            }
            ($this->checkpoint)(1024 + $separator);
            $key = substr($key, 0, $separator);
        }
    }
}
