<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\IndependentRefusals;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\PolicyExpectationsInterface;

final readonly class PolicyExpectations implements PolicyExpectationsInterface
{
    public function __construct(private ArchitecturePolicy $policy, private ClassOriginInterface $origin) {}

    public function read(mixed $document, string $file): array
    {
        if (!\is_array($document) || !array_is_list($document) || $document === []) {
            throw ConfigurationRefusal::aboutConfigFileDocument($file, \sprintf('%s has to be a nonempty list of expectations.', $file));
        }
        $views = [];
        foreach ($this->policy->configuredViews()->all() as $view) {
            $views[$view->name()] = $view->registry()->layerNames();
        }
        if ($views === []) {
            throw ConfigurationRefusal::aboutResolvedInput('The configuration declares no architecture layers, so there is no policy to test.', 'architecture');
        }
        foreach ($views as $layers) {
            if (\in_array(AnswerVocabulary::UNASSIGNED, $layers, true)) {
                throw self::reservedLayer($file);
            }
        }
        $answers = new ExpectedAnswers(array_keys($views));
        $reader = new EntryReader($answers);
        $builder = new CaseBuilder(new CaseNames($this->origin), $answers);

        $cases = IndependentRefusals::each($document, static fn(mixed $entry, int $index): iterable => $builder->cases($reader->read($entry, new EntrySpot($file, $index))));
        \assert($cases !== []);

        return array_values($cases);
    }

    public function compare(ExpectationCase $case, array $objections, array $layers): array
    {
        foreach ($layers as $answers) {
            if (array_any($answers, static fn(LayerAnswer $answer): bool => $answer->layer === AnswerVocabulary::UNASSIGNED)) {
                throw self::reservedLayer('The expectation file');
            }
        }

        return (new CaseComparison($case, $objections, $layers))->mismatches();
    }

    private static function reservedLayer(string $file): ConfigurationRefusal
    {
        return ConfigurationRefusal::aboutResolvedInput(
            \sprintf('%s cannot be judged against a layer named "unassigned": expectations use that word for "no layer". Rename the layer.', $file),
            'architecture',
        );
    }
}
