<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Symbol;

use InvalidArgumentException;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\SourceText\SourceBytes;

/**
 * Durable identity of one source declaration.
 *
 * The ordinal discriminates declarations that share a logical identity inside
 * one file. It is a rank, not a position, so editing text above a declaration
 * leaves its identity alone. There is no default: dropping the argument during
 * a migration must not silently mean "the first one".
 *
 * @qmx-threshold coupling.cbo 23 -- This public fact or option contract combines its declaration vocabulary with bounded implementation dependencies; its incoming readers do not independently justify a popularity exception.
 */
final readonly class DeclarationPath
{
    public const string CANONICAL_PREFIX = 'declaration:';

    private function __construct(
        public SymbolPath $logical,
        public RelativePath $file,
        public DeclarationOrdinal $ordinal,
    ) {
        self::assertDeclaration($logical);
    }

    private static function assertDeclaration(SymbolPath $logical): void
    {
        if (!\in_array($logical->getType(), [SymbolType::Class_, SymbolType::Method, SymbolType::Function_], true)) {
            throw new InvalidArgumentException('Declaration logical symbol must identify a class, method, or function');
        }
    }

    public static function of(SymbolPath $logical, RelativePath $file, DeclarationOrdinal $ordinal): self
    {
        return new self($logical, $file, $ordinal);
    }

    /**
     * Keep shared symbol and file references in the worker message. Only
     * the rank is needed to reconstruct the ordinal.
     *
     * @return array{SymbolPath, RelativePath, int}
     */
    public function __serialize(): array
    {
        return [$this->logical, $this->file, $this->ordinal->value];
    }

    /** @param array{SymbolPath, RelativePath, int} $data */
    public function __unserialize(array $data): void
    {
        self::assertDeclaration($data[0]);
        $this->logical = $data[0];
        $this->file = $data[1];
        $this->ordinal = DeclarationOrdinal::fromWire($data[2]);
    }

    public function toCanonical(): string
    {
        $canonical = \sprintf(
            self::CANONICAL_PREFIX . '%s@%s',
            $this->logical->toCanonical(),
            SourceBytes::escape($this->file->value(), '#'),
        );

        return $this->ordinal->isFirst() ? $canonical : $canonical . '#' . $this->ordinal->value;
    }
}
