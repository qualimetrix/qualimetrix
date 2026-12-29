<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyLocationInterface;
use Qualimetrix\Core\Path\RelativePath;

final readonly class DependencyLocation implements DependencyLocationInterface
{
    public function __construct(
        private RelativePath $file,
        private int $positiveLine,
    ) {
        self::assertPositiveLine($positiveLine);
    }

    private static function assertPositiveLine(int $line): void
    {
        if ($line < 1) {
            throw new InvalidArgumentException('Dependency location line must be positive');
        }
    }

    /** @return array{RelativePath, int} */
    public function __serialize(): array
    {
        return [$this->file, $this->positiveLine];
    }

    /** @param array{RelativePath, int} $data */
    public function __unserialize(array $data): void
    {
        self::assertPositiveLine($data[1]);
        [$this->file, $this->positiveLine] = $data;
    }

    public function file(): RelativePath
    {
        return $this->file;
    }

    public function line(): int
    {
        return $this->positiveLine;
    }

    public function toString(): string
    {
        return $this->file->value() . ':' . $this->positiveLine;
    }
}
