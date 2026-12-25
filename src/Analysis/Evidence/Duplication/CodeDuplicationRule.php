<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication;

use Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateBlock;
use Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateLocation;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Detects duplicated code blocks across files.
 *
 * Generates one finding per copy of a duplicated block, located on that copy
 * and naming the other copies as its related locations. A copy lying whole
 * inside a copy of a longer block in the same file has no finding: the longer
 * copy's finding names the other places of that part. Each copy has an
 * identity of its own — see {@see copyOccurrenceKey()} — so a new copy of a
 * block the detector still finds is a new finding to a baseline, to a
 * fingerprint-matching consumer and to a git scope alike, and the copies
 * already there keep theirs.
 */
final class CodeDuplicationRule extends AbstractRule
{
    public const string NAME = 'duplication.clone';

    public const string DESCRIPTION = 'Detects duplicated code blocks';
    public const string DOCS_PAGE = 'rules/duplication.md';

    /**
     * Frozen to today's channel spelling on purpose — it does not follow a
     * future rename of {@see NAME}. Changing this value moves the
     * `occurrence` of every already-accepted finding on this channel.
     */
    private const string OCCURRENCE_KIND = 'duplication.code-duplication';

    public const int REMEDIATION_MINUTES = 15;

    public const ChannelShape SHAPE = ChannelShape::Magnitude;

    /**
     * How many places one copy's finding names, in its message and as its
     * related locations: the other copies first, then the places sharing
     * part of the block. The message counts the rest. Without a bound a block
     * copied N times would carry N² related locations, which a thousand
     * copies turn into a SARIF report that exhausts memory.
     */
    private const int NAMED_PLACE_LIMIT = 10;

    public function __construct(
        RuleOptionsInterface $options,
        private readonly DuplicationResultProvider $resultProvider,
    ) {
        parent::__construct($options);
    }

    public function analyze(AnalysisContext $context): array
    {
        if (!$this->options->isEnabled()) {
            return [];
        }

        $findings = [];
        $fileSubjects = [];
        $declaration = self::channelDeclarations()[self::NAME];

        foreach ($this->resultProvider->all() as $blockOrdinal => $block) {
            array_push($findings, ...$this->copyFindings($block, $fileSubjects, $context, $blockOrdinal, $declaration));
        }

        return $findings;
    }

    public static function getOptionsClass(): string
    {
        return CodeDuplicationOptions::class;
    }

    /**
     * `duplication.clone` reports the code lines one copy covers as its
     * `metricValue`, judged worse the higher it goes. Its `error` option
     * selects Error at and above the boundary and Warning below it. Admission
     * is separate: every copy of an admitted block is reported, including a
     * shorter copy below `min_lines`.
     *
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [
            self::NAME => ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::File)->readingRunEvidence()
                ->withoutConfiguredWarningBoundary(),
        ];
    }

    /**
     * The block's copies are turned into locations once and every finding
     * shares them rather than building its own.
     *
     * Each copy supplies its own covered code lines and source hint.
     * A copy below min_lines is reported too; the longest copy admits the
     * block, not each finding. A covered copy is counted in the ordinal and
     * the judged population but gets no finding: the keys of the copies left
     * do not move, and a baseline sees its entry's absence as measured.
     *
     * @param array<string, MetricSubject> $fileSubjects
     *
     * @return list<Finding>
     */
    private function copyFindings(DuplicateBlock $block, array &$fileSubjects, AnalysisContext $context, int $blockOrdinal, ChannelDeclaration $declaration): array
    {
        $locations = array_map(self::locationOf(...), $block->locations);

        $findings = [];
        $copiesInFile = [];

        foreach ($locations as $index => $location) {
            $copy = $block->locations[$index];
            $file = $copy->pathString();
            $subject = $fileSubjects[$file] ??= MetricSubject::aggregate(SymbolPath::forFile($copy->file));
            $filePath = $subject->toSymbolPath();
            $lines = $copy->codeLines;
            $copyInFile = $copiesInFile[$file] = ($copiesInFile[$file] ?? -1) + 1;
            $context->admit(self::NAME, new FindingChannel(self::NAME), SymbolLevel::File, PopulationIdentity::occurrence(json_encode([$blockOrdinal, $block->contentHash, $subject->toCanonical(), $copyInFile], \JSON_THROW_ON_ERROR), $index, 'copy-occurrence'), $declaration, []);
            if ($copy->covered) {
                continue;
            }

            $named = self::namedOthers($block->occurrences(), $index);
            $partial = \array_slice($copy->partialCopies, 0, self::NAMED_PLACE_LIMIT - \count($named));

            $findings[] = new Finding(
                location: $location,
                subject: $subject,
                symbolPath: $filePath,
                ruleName: $this->getName(),
                code: $this->getName(),
                message: \sprintf(
                    'Duplicated code block (%d code lines, %d occurrences)%s — also at %s%s',
                    $lines,
                    $block->occurrences(),
                    $copy->hint !== null ? \sprintf(': "%s"', $copy->hint) : '',
                    self::placeList(array_map(static fn(int $other): DuplicateLocation => $block->locations[$other], $named), $block->occurrences() - 1),
                    $copy->partialCopies !== [] ? '; part of it also at ' . self::placeList($partial, \count($copy->partialCopies)) : '',
                ),
                severity: $this->options->getSeverity($lines) ?? Severity::Warning,
                metricValue: $lines,
                relatedLocations: [
                    ...array_map(static fn(int $other): Location => $locations[$other], $named),
                    ...array_map(self::locationOf(...), $partial),
                ],
                recommendation: 'Extract duplicated code into a shared method or class.',
                occurrenceKey: self::copyOccurrenceKey($block->contentHash, $copyInFile),
            );
        }

        return $findings;
    }

    /**
     * The subject identifies the file. The occurrence identifies the block's
     * content and the copy's place among that block's copies in the file,
     * counted in line order. No line number enters it, so lines added or
     * removed outside the matched tokens re-key nothing while the detector
     * finds the same block.
     *
     * The block is the longest token run all of its copies agree on, and the
     * match takes in whatever context the copies share around the copied
     * code. A copy that agrees with only part of the block, an edit inside
     * one copy, or code inserted between a copy and that shared context
     * changes the blocks the detector finds: each copy of a new block is a
     * new finding, in untouched files too, and an entry whose block is gone
     * goes stale.
     *
     * A copy moved to another file, or a file renamed, is a new copy and
     * leaves a stale one behind; a copy pasted above another in the same file
     * takes the lower place, and the one it displaced reads as the new copy —
     * the count of new copies stays right.
     */
    private static function copyOccurrenceKey(string $contentHash, int $copyInFile): OccurrenceKey
    {
        return OccurrenceKey::semantic(self::OCCURRENCE_KIND, [
            'contentHash' => $contentHash,
            'copyInFile' => $copyInFile,
        ]);
    }

    /**
     * The first {@see NAMED_PLACE_LIMIT} copies other than `$index`, in the
     * block's order.
     *
     * @return list<int>
     */
    private static function namedOthers(int $copies, int $index): array
    {
        $candidates = range(0, min($copies, self::NAMED_PLACE_LIMIT + 1) - 1);

        return \array_slice(array_values(array_diff($candidates, [$index])), 0, self::NAMED_PLACE_LIMIT);
    }

    private static function locationOf(DuplicateLocation $place): Location
    {
        return new Location($place->file, $place->startLine, precise: true);
    }

    /** @param list<DuplicateLocation> $named */
    private static function placeList(array $named, int $total): string
    {
        $unnamed = $total - \count($named);

        return implode(' and ', array_filter([
            implode(', ', array_map(static fn(DuplicateLocation $place): string => $place->toString(), $named)),
            $unnamed > 0 ? \sprintf('%d more', $unnamed) : '',
        ], static fn(string $part): bool => $part !== ''));
    }

    /**
     * Declared, never inferred from the options class: `@qmx-threshold` cannot
     * retune this rule. See
     * {@see \Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOverrideSupportReader},
     * which also explains why this is a constant and why it is declared last.
     */
    public const bool SUPPORTS_THRESHOLD_OVERRIDE = false;
}
