<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;

/** Reads what a project expects of its layer policy and compares the answers with it. */
interface PolicyExpectationsInterface
{
    /**
     * Judges every entry before the first case is built.
     *
     * @param mixed $document the decoded file
     * @param string $file the name refusals show
     *
     * @throws ConfigurationRefusal naming every entry that cannot be read
     *
     * @return non-empty-list<iterable<ExpectationCase>> the cases of each entry
     */
    public function read(mixed $document, string $file): array;

    /**
     * @param list<Objection> $objections
     * @param array<string, array<string, LayerAnswer>> $layers view => class => answer
     *
     * @return list<Mismatch>
     */
    public function compare(ExpectationCase $case, array $objections, array $layers): array;
}
