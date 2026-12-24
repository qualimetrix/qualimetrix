<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\EventPopulation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\EventText;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\HeadSites;
use Qualimetrix\Core\Symbol\MetricSubject;

final class NewDeclarationRule extends AbstractRule
{
    public const string NAME = ArchitectureChannels::NEW_DECLARATION;
    public const string DESCRIPTION = 'Reports each new class-like declaration in a Git comparison with its membership in every view.';
    public const ChannelShape SHAPE = ChannelShape::Occurrence;
    public const string DOCS_PAGE = 'rules/architecture/git-changes.md';
    public const int REMEDIATION_MINUTES = 0;
    private const string OCCURRENCE_KIND = 'architecture.new-declaration';

    public function __construct(RuleOptionsInterface $options, private readonly MovementResults $movement)
    {
        parent::__construct($options);
    }

    /** @return class-string<NewDeclarationOptions> */
    public static function getOptionsClass(): string
    {
        return NewDeclarationOptions::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [self::NAME => EventPopulation::declare(self::NAME)];
    }

    /** @return list<Finding> */
    public function analyze(AnalysisContext $context): array
    {
        \assert($this->options instanceof NewDeclarationOptions);
        $result = $this->movement->current();
        if (!$this->options->isEnabled() || !$this->options->reportNew || $result === null) {
            return [];
        }
        $population = new EventPopulation($context, self::NAME);
        if (!$population->available($result)) {
            return [];
        }

        $findings = [];
        foreach ($result->additions as $addition) {
            // Unknown ownership leaves a gap, but the declaration is still provably new.
            $population->judge($addition);
            $head = $addition->entry->head->declaration;
            $subject = MetricSubject::declaration($head);
            $findings[] = new Finding(
                location: HeadSites::forContext($context)->location($addition),
                subject: $subject,
                symbolPath: $head->logical,
                ruleName: self::NAME,
                code: self::NAME,
                message: EventText::addition($addition),
                severity: Severity::Info,
                occurrenceKey: OccurrenceKey::semantic(self::OCCURRENCE_KIND, ['head' => $subject->toCanonical()]),
            );
        }

        return $findings;
    }
}
