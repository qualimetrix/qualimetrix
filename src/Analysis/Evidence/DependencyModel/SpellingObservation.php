<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;

/** One build only. A fallback spelling can be identical to a successful answer. */
final class SpellingObservation implements ExternalClassSpellingInterface
{
    /** @var list<array{string, ?string}> */
    public private(set) array $lookups = [];

    public function __construct(private readonly ExternalClassSpellingInterface $resolver) {}

    public function declaredSpelling(string $className): ?string
    {
        $answer = $this->resolver->declaredSpelling($className);
        $this->lookups[] = [$className, $answer];

        return $answer;
    }
}
