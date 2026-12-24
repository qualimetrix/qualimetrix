<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\IndependentRefusals;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\PolicyExpectationsInterface;

final readonly class PolicyExpectations implements PolicyExpectationsInterface
{
    public function __construct(private ArchitecturePolicy $policy, private ClassOriginInterface $origin, private PackageTypes $packages) {}

    public function read(mixed $document, string $file): array
    {
        if (!\is_array($document) || !array_is_list($document) || $document === []) {
            throw ConfigurationRefusal::aboutConfigFileDocument($file, \sprintf('%s has to be a nonempty list of expectations.', $file));
        }
        $views = [];
        foreach ($this->policy->configuredViews()->all() as $view) {
            $views[] = $view->name();
        }
        if ($views === []) {
            throw ConfigurationRefusal::aboutResolvedInput('The configuration declares no architecture layers, so there is no policy to test.', 'architecture');
        }
        $answers = new ExpectedAnswers($views);
        $reader = new EntryReader($answers);
        $builder = new CaseBuilder(new CaseNames($this->origin, $this->packages), $answers);

        $cases = IndependentRefusals::each($document, static fn(mixed $entry, int $index): iterable => $builder->cases($reader->read($entry, new EntrySpot($file, $index))));
        \assert($cases !== []);

        return array_values($cases);
    }

    public function compare(ExpectationCase $case, array $objections, array $layers): array
    {
        return (new CaseComparison($case, $objections, $layers))->mismatches();
    }
}
