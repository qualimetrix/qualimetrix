<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;

/** One entry as written: its texts still carry placeholders. */
final readonly class AuthoredExpectation
{
    /**
     * @param non-empty-list<string> $classes
     * @param list<DependencyType> $kinds empty for an entry about a class
     * @param string|array<string, string> $expected one answer, or view => answer
     * @param array<string, array<string, list<string>>> $given class => fact => types
     * @param non-empty-list<array<string, string>> $rows
     */
    public function __construct(
        public EntrySpot $spot,
        public array $classes,
        public array $kinds,
        public string|array $expected,
        public array $given,
        public array $rows,
    ) {}
}
