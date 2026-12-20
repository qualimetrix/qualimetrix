<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\TokenIterator;

/** Limit speculative re-reading within one physical comment. */
final class BoundedTokenIterator extends TokenIterator
{
    private int $remaining;
    private int $saveDepth = 0;
    private int $units = 0;
    private int $lastCharged = -1;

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
        parent::__construct($tokens, $index);
        $this->remaining = 128 + 32 * \count($tokens);
    }

    public function next(): void
    {
        // PHPStan consumes prose via joinUntil(). Nested annotations and speculative
        // tag parses run inside a savepoint, even before the first rollback.
        $kind = $this->currentTokenType();
        $tag = $kind === Lexer::TOKEN_PHPDOC_TAG || $kind === Lexer::TOKEN_DOCTRINE_TAG;
        if ($tag && $this->saveDepth === 0) {
            $this->units = 0;
            $this->lastCharged = -1;
        } elseif ($tag || isset(self::STRUCTURAL[$kind])) {
            $this->charge($this->currentTokenIndex());
        }
        parent::next();
    }

    private function charge(int $index): void
    {
        if ($index <= $this->lastCharged) {
            return;
        }
        $this->lastCharged = $index;
        if (++$this->units > 384) {
            throw new DocblockLimitReached();
        }
    }

    public function pushSavePoint(): void
    {
        parent::pushSavePoint();
        ++$this->saveDepth;
    }

    public function dropSavePoint(): void
    {
        parent::dropSavePoint();
        --$this->saveDepth;
    }

    public function rollback(): void
    {
        // A failed callable parse can replay the entire bound of each nested generic.
        $before = $this->currentTokenIndex();
        parent::rollback();
        --$this->saveDepth;
        $this->remaining -= 1 + $before - $this->currentTokenIndex();
        if ($this->remaining < 0) {
            throw new DocblockLimitReached();
        }
    }
}
