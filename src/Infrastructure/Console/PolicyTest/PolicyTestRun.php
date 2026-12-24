<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\PolicyTest;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Finding\Contract\Filter\ChannelFileScope;
use Qualimetrix\Analysis\Finding\Contract\Filter\NamespaceExclusionFilter;
use Qualimetrix\Analysis\Finding\Contract\Finding;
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
            $entries[$file] = $this->expectations->read(self::document($file), $file);
        }
        $exclusions = $this->exclusions->resolve($document);
        $weight = new ObjectionWeight(
            (new NamespaceExclusionFilter(new NamespaceMatcher($exclusions->suppressNamespaces), $this->fileScope))->shouldInclude(...),
            $failing,
        );
        $report = new PolicyTestReport($this->notices->about($exclusions));
        foreach ($entries as $file => $cases) {
            foreach ($cases as $entry) {
                $report->beginEntry();
                $project = $layers = null;
                $objections = [];
                foreach ($entry as $case) {
                    // Cases that differ in kind alone can share one project.
                    if ($layers === null || $case->project !== $project) {
                        $project = $case->project;
                        $judged = $this->judgement->judge($project);
                        $layers = $judged->layers;
                        $objections = $weight->weigh($judged);
                    }
                    $report->record($file, $case, $this->expectations->compare($case, $objections, $layers), $layers);
                }
            }
        }

        return $report;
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
