<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel;

use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Cycle\CycleExplanationInterface;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolLevelProjection;
use Qualimetrix\Core\Symbol\SymbolPath;

final readonly class Finding
{
    /** Standalone advice. For publication use explainedRecommendation(). */
    public ?string $recommendation;
    private ?CycleExplanationInterface $cycle;

    /**
     * @param list<Location> $relatedLocations Additional locations (e.g., other copies of duplicated code)
     * @param ?SymbolPath $dependencyTarget Target symbol of the offending dependency edge (for dependency-based rules)
     * @param ?DependencyType $dependencyType Type of the offending dependency edge (for dependency-based rules)
     * @param ?AcceptedLevel $acceptedLevel The recorded level on a measured breach or an explicitly
     *                                      uncompared group. Null when no applicable entry was found.
     * @param ?string $uncomparedReason Exact reason code when a recorded level could not be compared.
     *
     * @qmx-threshold code-smell.constructor-overinjection warning=18 error=18 -- Separating lazy advice from text requires a constructor body. The same 17 immutable finding fields remain bounded at the next field.
     */
    public function __construct(
        public Location $location,
        public MetricSubject $subject,
        public SymbolPath $symbolPath,
        public string $ruleName,
        public string $code,
        public string $message,
        public Severity $severity,
        public int|float|null $metricValue = null,
        public array $relatedLocations = [],
        string|CycleExplanationInterface|null $recommendation = null,
        public int|float|null $threshold = null,
        public ?SymbolPath $dependencyTarget = null,
        public ?DependencyType $dependencyType = null,
        public ?AcceptedLevel $acceptedLevel = null,
        public ?OccurrenceKey $occurrenceKey = null,
        public ?string $addressedProducer = null,
        public ?string $uncomparedReason = null,
    ) {
        $this->recommendation = \is_string($recommendation) ? $recommendation : null;
        $this->cycle = $recommendation instanceof CycleExplanationInterface ? $recommendation : null;
    }

    public function cycleExplanation(): ?CycleExplanationInterface
    {
        return $this->cycle;
    }

    public function explainedRecommendation(): ?string
    {
        if ($this->cycle === null) {
            return $this->recommendation;
        }

        return implode(' ', array_filter([
            $this->cycle->label(),
            $this->cycle->heading(),
            $this->cycle->individualAdvice(),
            $this->cycle->sharedAdvice(),
        ], static fn(?string $part): bool => $part !== null && $part !== ''));
    }

    /** The published view must agree with the evidence used for identity. */
    public function view(): ?string
    {
        return $this->occurrenceKey?->view;
    }

    /**
     * The same finding, reported as a measured breach of what a baseline
     * accepted: severity raised to Error, carrying the level it was accepted
     * at, as specified by ADR 0017.
     *
     * Promotion is what makes a breach fail a build at all — the default
     * `fail_on` is `error`, so without it a channel whose findings are
     * Warnings could grow without bound behind a baseline. It is scoped to a
     * *measured* breach and to nothing else: an entry the mechanism could not
     * apply says nothing about the debt, and its findings keep the severity
     * the rule gave them.
     *
     * The reconstruction lives here rather than at the call site because
     * {@see Finding} is `final readonly` and PHP has no `clone … with`:
     * open-coding a whole-object constructor call wherever a promotion
     * happens multiplies the places a later field can be dropped from.
     *
     * **Being the only such place does not make the copy self-maintaining.**
     * A field added to the constructor with a default is copied nowhere and
     * compiles fine, so what actually catches the omission is a test:
     * `Governance\FindingVocabulary\FindingFieldCensusTest::itCopiesEveryOtherFieldWhenItReportsItself()`
     * reads the constructor's parameters reflectively and fails on any it
     * has not been told is either copied here or rewritten here.
     */
    public function reportedAsBreach(AcceptedLevel $acceptedLevel): self
    {
        return new self(
            location: $this->location,
            subject: $this->subject,
            symbolPath: $this->symbolPath,
            ruleName: $this->ruleName,
            code: $this->code,
            message: $this->message,
            severity: Severity::Error,
            metricValue: $this->metricValue,
            relatedLocations: $this->relatedLocations,
            recommendation: $this->cycle ?? $this->recommendation,
            threshold: $this->threshold,
            dependencyTarget: $this->dependencyTarget,
            dependencyType: $this->dependencyType,
            acceptedLevel: $acceptedLevel,
            occurrenceKey: $this->occurrenceKey,
            addressedProducer: $this->addressedProducer,
            uncomparedReason: null,
        );
    }

    public function reportedUncompared(AcceptedLevel $acceptedLevel, string $reason): self
    {
        return new self(
            location: $this->location,
            subject: $this->subject,
            symbolPath: $this->symbolPath,
            ruleName: $this->ruleName,
            code: $this->code,
            message: $this->message,
            severity: $this->severity,
            metricValue: $this->metricValue,
            relatedLocations: $this->relatedLocations,
            recommendation: $this->cycle ?? $this->recommendation,
            threshold: $this->threshold,
            dependencyTarget: $this->dependencyTarget,
            dependencyType: $this->dependencyType,
            acceptedLevel: $acceptedLevel,
            occurrenceKey: $this->occurrenceKey,
            addressedProducer: $this->addressedProducer,
            uncomparedReason: $reason,
        );
    }

    /**
     * Returns the channel this finding was emitted on.
     *
     * The `(ruleName, code)` pair, not the rule class — see
     * {@see FindingChannel} for why the distinction is load-bearing.
     */
    public function channel(): FindingChannel
    {
        return new FindingChannel($this->code);
    }

    /**
     * The aggregation level this finding reports at, read off its subject.
     *
     * The subject — not `$symbolPath`, which a few producers fill from the
     * measured symbol rather than from the subject — is the only record of
     * the level: a channel no longer spells
     * one into its name, and nothing on this object repeats it. Emission
     * therefore cannot disagree with what is published, and what a channel
     * *declares* is compared against this by
     * {@see \Qualimetrix\Governance\Channel\ChannelLevelDeclarationDriftTest}
     * over the whole corpus.
     */
    public function level(): SymbolLevel
    {
        return SymbolLevelProjection::ofDeclaration($this->subject->toSymbolPath()->getType());
    }

    /**
     * Returns unique identifier for baseline.
     *
     * Format: channel:subject[:occurrence][:edge]
     *
     * Used by {@see \Qualimetrix\Reporting\Formatter\GitLab\GitLabCodeQualityFormatter::generateFingerprint()}
     * (hashed with md5, for cross-MR finding tracking) and by
     * {@see \Qualimetrix\Reporting\Formatter\Sarif\SarifFormatter} (as
     * `partialFingerprints.primaryLocationLineHash`, for GitHub code scanning
     * alert identity). A change to any input here — the occurrence key length
     * included — resets both.
     */
    public function getFingerprint(): string
    {
        $parts = [$this->channel()->code, $this->subject->toCanonical()];

        if ($this->occurrenceKey !== null) {
            $parts[] = $this->occurrenceKey->value;
        }

        if ($this->dependencyTarget !== null) {
            $target = $this->dependencyTarget->toCanonical();
            $parts[] = $this->dependencyType !== null
                ? $this->dependencyType->value . ':' . $target
                : 'untyped-edge:' . \strlen($target) . ':' . $target;
        }

        return implode(':', $parts);
    }

}
