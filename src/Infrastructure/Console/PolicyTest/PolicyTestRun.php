<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\PolicyTest;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Finding\Contract\Filter\ChannelFileScope;
use Qualimetrix\Analysis\Finding\Contract\Filter\NamespaceExclusionFilter;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Objection;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\PolicyExpectationsInterface;
use Qualimetrix\Analysis\Run\Contract\ArchitectureJudgement\ArchitectureJudgementInterface;
use Qualimetrix\Core\Pattern\NamespaceMatcher;
use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusionsResolverInterface;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads every expectation file, then judges the cases one by one.
 *
 * @qmx-threshold coupling.instability 0.88 -- Only the command reads this coordinator of expectations, judgement and suppressions; the finite boundary keeps another dependency visible.
 */
final readonly class PolicyTestRun
{
    public function __construct(
        private PolicyExpectationsInterface $expectations,
        private ArchitectureJudgementInterface $judgement,
        private ConfiguredFindingExclusionsResolverInterface $exclusions,
        private ChannelFileScope $fileScope,
        private PolicyNotices $notices,
    ) {}

    /**
     * @param list<string> $files
     * @param Closure(list<Finding>): list<Finding> $failing
     */
    public function over(array $files, ConfigurationDocument $document, Closure $failing): PolicyTestReport
    {
        $entries = [];
        foreach ($files as $file) {
            $entries[] = [$file, $this->expectations->read(self::document($file), $file)];
        }
        $exclusions = $this->exclusions->resolve($document);
        $weight = new ObjectionWeight(
            (new NamespaceExclusionFilter(new NamespaceMatcher($exclusions->suppressNamespaces), $this->fileScope))->shouldInclude(...),
            $failing,
        );
        $report = new PolicyTestReport($this->notices->about($exclusions));
        foreach ($entries as [$file, $cases]) {
            foreach ($cases as $entry) {
                $report->beginEntry();
                foreach ($this->answers($entry, $weight) as [$case, $objections, $layers]) {
                    $mismatches = $this->expectations->compare($case, $objections, $layers);
                    $report->record($file, $case, $mismatches, $this->notices->aboutCase($case, $layers, $mismatches === []));
                }
            }
        }

        return $report;
    }

    /**
     * Cases that differ in kind alone can share a project. A reach limit is
     * promised to each case, so a project that exhausts it is judged link by link.
     *
     * @param iterable<ExpectationCase> $cases
     *
     * @return iterable<array{ExpectationCase, list<Objection>, array<string, array<string, LayerAnswer>>}>
     */
    private function answers(iterable $cases, ObjectionWeight $weight): iterable
    {
        $project = $shared = null;
        foreach ($cases as $case) {
            if ($case->project !== $project) {
                $project = $case->project;
                try {
                    $shared = $this->judged($project, $weight);
                } catch (ReachLimit) {
                    $shared = null;
                }
            }

            yield [$case, ...$shared ?? $this->judged($project->withOnly(...$case->asked), $weight)];
        }
    }

    /** @return array{list<Objection>, array<string, array<string, LayerAnswer>>} */
    private function judged(HypotheticalProject $project, ObjectionWeight $weight): array
    {
        $judged = $this->judgement->judge($project);

        return [$weight->weigh($judged), $judged->layers];
    }

    private static function document(string $file): mixed
    {
        $bytes = is_file($file) ? @file_get_contents($file) : false;
        if ($bytes === false) {
            throw ConfigurationRefusal::aboutCommandLineInput('files', \sprintf('Expectation file "%s" cannot be read.', $file));
        }
        try {
            return Yaml::parse($bytes);
        } catch (ParseException $failure) {
            throw ConfigurationRefusal::aboutConfigFileDocument($file, \sprintf('%s is not valid YAML: %s', $file, $failure->getMessage()), $failure);
        }
    }
}
