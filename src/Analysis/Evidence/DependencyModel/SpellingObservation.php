<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;

/** One build only. A fallback spelling can be identical to a successful answer. */
final class SpellingObservation implements ExternalClassSpellingInterface
{
    /** @var list<array{string, ?string}>|null Null permanently discards this build's journal. */
    public private(set) ?array $lookups = [];
    private int $remainingBytes;

    public function __construct(
        private readonly ExternalClassSpellingInterface $resolver,
        private readonly int $maxEntries = \PHP_INT_MAX,
        int $maxBytes = \PHP_INT_MAX,
    ) {
        $this->remainingBytes = $maxBytes;
    }

    public function declaredSpelling(string $className): ?string
    {
        $answer = $this->resolver->declaredSpelling($className);
        if ($this->lookups === null) {
            return $answer;
        }
        $questionBytes = \strlen($className);
        $answerBytes = \strlen($answer ?? '');
        if (\count($this->lookups) >= $this->maxEntries || $questionBytes > $this->remainingBytes
            || $answerBytes > $this->remainingBytes - $questionBytes
        ) {
            $this->lookups = null;

            return $answer;
        }
        $this->remainingBytes -= $questionBytes + $answerBytes;
        $this->lookups[] = [$className, $answer];

        return $answer;
    }
}
