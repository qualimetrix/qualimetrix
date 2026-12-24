<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\MoveObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\EventPopulation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\EventText;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\HeadSites;
use Qualimetrix\Core\Symbol\MetricSubject;

final class MembershipChangeRule extends AbstractRule
{
    public const string NAME = ArchitectureChannels::MEMBERSHIP_CHANGE;
    public const string DESCRIPTION = 'Reports changes in layer membership per view for paired declarations in a Git comparison.';
    public const ChannelShape SHAPE = ChannelShape::Occurrence;
    public const string DOCS_PAGE = 'rules/architecture/git-changes.md';
    public const int REMEDIATION_MINUTES = 0;
    private const string OCCURRENCE_KIND = 'architecture.membership-change';

    public function __construct(RuleOptionsInterface $options, private readonly MovementResults $movement)
    {
        parent::__construct($options);
    }

    /** @return class-string<MembershipChangeOptions> */
    public static function getOptionsClass(): string
    {
        return MembershipChangeOptions::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [self::NAME => EventPopulation::declare(self::NAME)];
    }

    /** @return list<Finding> */
    public function analyze(AnalysisContext $context): array
    {
        $result = $this->movement->current();
        if (!$this->options->isEnabled() || $result === null) {
            return [];
        }
        $population = new EventPopulation($context, self::NAME);
        if (!$population->available($result)) {
            return [];
        }

        $findings = [];
        foreach ($result->moves as $move) {
            if (!$population->judge($move) || $move->before === $move->after) {
                continue;
            }
            $findings[] = $this->changeFinding($context, $move);
        }

        return $findings;
    }

    private function changeFinding(AnalysisContext $context, MoveObservation $move): Finding
    {
        $base = $move->entry->base ?? throw new LogicException('A membership change requires a previous declaration.');
        $head = $move->entry->head->declaration;

        return new Finding(
            location: HeadSites::forContext($context)->location($move),
            subject: MetricSubject::declaration($head),
            symbolPath: $head->logical,
            ruleName: self::NAME,
            code: self::NAME,
            message: EventText::move($move, $base),
            severity: Severity::Warning,
            occurrenceKey: OccurrenceKey::semantic(self::OCCURRENCE_KIND, [
                'view' => $move->view,
                'base' => $base->declaration->toCanonical(),
                'before' => $move->before ?? false,
                'after' => $move->after ?? false,
            ]),
        );
    }
}
