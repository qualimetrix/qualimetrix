<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Symbol;

use InvalidArgumentException;

/**
 * Logical class graph identity, intentionally without source location.
 */
final readonly class LogicalClassPath
{
    public function __construct(public SymbolPath $symbolPath)
    {
        self::assertClass($symbolPath);
    }

    private static function assertClass(SymbolPath $symbolPath): void
    {
        if ($symbolPath->getType() !== SymbolType::Class_) {
            throw new InvalidArgumentException('LogicalClassPath requires a class SymbolPath');
        }
    }

    /** @return array{SymbolPath} */
    public function __serialize(): array
    {
        return [$this->symbolPath];
    }

    /** @param array{SymbolPath} $data */
    public function __unserialize(array $data): void
    {
        self::assertClass($data[0]);
        $this->symbolPath = $data[0];
    }

    public function toCanonical(): string
    {
        return $this->symbolPath->toCanonical();
    }
}
