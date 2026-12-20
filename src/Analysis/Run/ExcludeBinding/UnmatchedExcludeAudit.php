<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\ExcludeBinding;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;

use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorOutcome;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** Publishes findings from ProjectWalk's captured selector verdicts. */
final readonly class UnmatchedExcludeAudit
{
    public function __construct(
        private RuleOptionsInterface $options,
    ) {}

    public function population(ProjectScopeJudgement $scope, ChannelPublication $publication): JudgedPopulation
    {
        if (!$this->options->isEnabled()) {
            return JudgedPopulation::empty();
        }
        $members = (static function () use ($scope): iterable {
            foreach ($scope->excludeSelectors() as $verdict) {
                yield [
                    'identity' => PopulationIdentity::selector($verdict->display, 'configured-discovery-selector'),
                    'inputs' => [
                        GateInput::context('excludeVerdictJudged', \in_array($verdict->outcome, [ExcludeSelectorOutcome::Removed, ExcludeSelectorOutcome::Unmatched, ExcludeSelectorOutcome::CoveredBySameSource, ExcludeSelectorOutcome::InstalledWriter], true)),
                        GateInput::context('configuredValueWrittenHere', $verdict->outcome !== ExcludeSelectorOutcome::InstalledWriter),
                    ],
                ];
            }
        })();
        return ($publication)->measure(
            UnmatchedExcludeRule::NAME,
            new FindingChannel(UnmatchedExcludeRule::NAME),
            SymbolLevel::Project,
            UnmatchedExcludeRule::channelDeclarations()[UnmatchedExcludeRule::NAME],
            $members,
        );
    }

    public function result(
        ProjectScopeJudgement $scope,
        AbsolutePath $projectRoot,
        JudgedPopulation $population,
        ChannelPublication $publication,
    ): ExcludeAuditResult {
        return new ExcludeAuditResult($this->findings($scope, $projectRoot), $population, $publication);
    }

    /** @return list<Finding> */
    public function findings(ProjectScopeJudgement $scope, AbsolutePath $projectRoot): array
    {
        if (!$this->options->isEnabled()) {
            return [];
        }

        $findings = [];
        foreach ($scope->excludeSelectors() as $verdict) {
            if (!$verdict instanceof ExcludeSelectorVerdict) {
                throw new LogicException('Expected measured exclude selector verdict');
            }
            if ($verdict->outcome === ExcludeSelectorOutcome::Unmatched) {
                $findings[] = UnmatchedExcludeFinding::forPattern($verdict->display, $verdict->writers());
            } elseif ($verdict->outcome === ExcludeSelectorOutcome::CoveredBySameSource) {
                $findings[] = UnmatchedExcludeFinding::forPattern($verdict->display, $verdict->writers(), $verdict->coveredBy);
            } elseif ($verdict->outcome === ExcludeSelectorOutcome::Unjudgeable) {
                $directory = $projectRoot->value() . '/' . $verdict->blockedAt;
                $findings[] = UnjudgedExcludeFinding::forPattern(
                    $verdict->display,
                    AbsolutePath::fromString($directory),
                    $projectRoot,
                    $verdict->writers(),
                );
            }
        }

        return $findings;
    }
}
