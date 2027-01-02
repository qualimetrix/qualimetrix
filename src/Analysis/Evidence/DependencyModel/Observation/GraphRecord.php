<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use BackedEnum;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\TypeShape;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use UnexpectedValueException;

final readonly class GraphRecord
{
    /** @param list<mixed> $fields */
    public function __construct(public array $fields) {}

    public function number(int $index): int
    {
        $value = $this->fields[$index];

        return \is_int($value) && $value >= 0 ? $value : throw new UnexpectedValueException('Invalid graph integer.');
    }

    public function flag(int $index): bool
    {
        $value = $this->fields[$index];

        return \is_bool($value) ? $value : throw new UnexpectedValueException('Invalid graph flag.');
    }

    public function text(int $index): string
    {
        $value = $this->fields[$index];

        return \is_string($value) && $value !== '' ? $value : throw new UnexpectedValueException('Invalid graph string.');
    }

    /**
     * @template T of BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return T
     */
    public function choice(int $index, string $enum): BackedEnum
    {
        return $enum::tryFrom($this->text($index)) ?? throw new UnexpectedValueException('Invalid graph record choice.');
    }

    public function symbol(int $index): SymbolPath
    {
        return self::endpoint($this->text($index));
    }

    public function logical(int $index): LogicalClassPath
    {
        return new LogicalClassPath($this->symbol($index));
    }

    public function shape(int $index): TypeShape
    {
        return $this->choice($index, TypeShape::class);
    }

    public function attributeSite(int $index): AttributeSite
    {
        return $this->choice($index, AttributeSite::class);
    }

    public function location(int $index, RelativePath $file): DependencyLocation
    {
        $line = $this->number($index);
        if ($line === 0) {
            throw new UnexpectedValueException('Invalid occurrence line.');
        }

        return new DependencyLocation($file, $line);
    }

    public static function endpoint(string $name): SymbolPath
    {
        $symbol = SymbolPath::fromClassFqn($name);
        // Integer array keys cannot represent spelling groups in the canonicalizer.
        if ($symbol->toString() !== $name || $symbol->type === '' || (string) (int) $name === $name
            || str_contains($name, '\\\\') || str_contains($name, "\0")
        ) {
            throw new UnexpectedValueException('Invalid graph endpoint.');
        }

        return $symbol;
    }
}
