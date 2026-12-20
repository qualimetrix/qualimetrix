<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\TokenIterator;

/** Limit speculative re-reading within one physical comment. */
final class BoundedTokenIterator extends TokenIterator
{
    private int $remaining;

    private const array STRUCTURAL = [
        Lexer::TOKEN_OPEN_PARENTHESES => true,
        Lexer::TOKEN_OPEN_ANGLE_BRACKET => true,
        Lexer::TOKEN_OPEN_SQUARE_BRACKET => true,
        Lexer::TOKEN_OPEN_CURLY_BRACKET => true,
        Lexer::TOKEN_NULLABLE => true,
    ];

    /** @param list<array{string, int, int}> $tokens */
    public function __construct(array $tokens, int $index = 0)
    {
        // Even a single forward pass can recurse deeply, including successive [] suffixes.
        $units = 0;
        foreach ($tokens as [, $kind]) {
            if (isset(self::STRUCTURAL[$kind]) && ++$units > 384) {
                throw new DocblockLimitReached();
            }
        }
        parent::__construct($tokens, $index);
        $this->remaining = 128 + 32 * \count($tokens);
    }

    public function rollback(): void
    {
        // A failed callable parse can replay the entire bound of each nested generic.
        $before = $this->currentTokenIndex();
        parent::rollback();
        $this->remaining -= 1 + $before - $this->currentTokenIndex();
        if ($this->remaining < 0) {
            throw new DocblockLimitReached();
        }
    }
}
