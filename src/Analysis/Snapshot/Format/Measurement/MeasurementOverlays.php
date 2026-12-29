<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use UnexpectedValueException;

/** Match by verified graph spelling during replay, by folded name during indexed reads. */
final class MeasurementOverlays
{
    /** @var array<string,string> */
    private array $logical = [];
    /** @var array<string,bool> */
    private array $linked = [];
    /** @var array<string,true> */
    private array $folds = [];

    /**
     * @param Closure(int):void $checkpoint
     * @param array<string,string>|null $names
     * @param array<string,string>|null $canonicalByFold
     */
    public function __construct(
        private readonly Closure $checkpoint,
        private readonly ?array $names,
        private readonly ?array $canonicalByFold,
    ) {}

    public function link(int $id, ?int $logical, string $canonical, string $name, string $fold): void
    {
        // Sparse IDs must not trigger an unbudgeted packed-to-hash conversion.
        $key = 'logical:' . ($logical ?? $id);
        if ($logical === null) {
            $this->register($key, $name, $fold);

            return;
        }
        $expected = $this->logical[$key] ?? throw new UnexpectedValueException('Missing logical class overlay.');
        $actual = $this->names === null ? $fold : ($this->names[$canonical] ?? null);
        if ($actual !== $expected) {
            throw new UnexpectedValueException('Wrong logical class overlay.');
        }
        $this->linked[$key] = true;
    }

    private function register(string $key, string $name, string $fold): void
    {
        $size = \count($this->logical);
        if (($size & ($size - 1)) === 0) {
            ($this->checkpoint)(480 * $size);
        }
        if ($this->names === null) {
            $this->checkSpelling($name, $fold);
        }
        $this->logical[$key] = $this->names === null ? $fold : $name;
        $this->linked[$key] = false;
    }

    private function checkSpelling(string $name, string $fold): void
    {
        ($this->checkpoint)(1024 + \strlen($name));
        if (isset($this->folds[$fold]) || ($this->canonicalByFold !== null && ($this->canonicalByFold[$fold] ?? null) !== $name)) {
            throw new UnexpectedValueException('Invalid logical class spelling.');
        }
        $this->folds[$fold] = true;
    }

    public function finish(): void
    {
        if (\in_array(false, $this->linked, true)) {
            throw new UnexpectedValueException('Unlinked logical class overlay.');
        }
    }
}
