<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Configuration;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;

use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowAliasExpander;

use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowListEntry;
use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowTarget;
use Qualimetrix\Analysis\Policy\Architecture\Allow\DirectionGrants;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector;
use Qualimetrix\Analysis\Policy\Architecture\Allow\WildcardSelfAllowDetector;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\Document\SectionSpot;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureConfigurationWarning;

/**
 * Parses and validates the {@code architecture.allow} sub-tree.
 *
 * Each key / target string is parsed into a {@see LayerSelector} per the D4
 * grammar (exact / glob / captured); the result is a {@see AllowListEntry}
 * list in user declaration order.
 *
 * A source name is judged against the declared layers by the configuration
 * document ({@see ArchitectureSection}), in the layer that wrote it, whatever
 * is written under it. A source written without targets allows nothing and
 * adds no entry, once its selector parses.
 *
 * Cross-validation of a target against the declared names runs only for
 * {@see LayerSelector}s of kind {@code exact}: the name must be a declared
 * layer or a possible instance of a declared template. Whether that instance
 * exists is known after expansion and judged by `architecture.empty-template`.
 * Glob and captured selectors are intentionally not validated. A glob that matches no concrete layer today may still be the intent
 * (the user may add layers later, or the template-expansion stage may produce
 * them); the rule executor will simply skip non-matching entries.
 *
 * The long form ({@code [target: 'service', relations: ['static_call']]}) is
 * fully wired: {@code relations:} expands through
 * {@see AllowAliasExpander} into a {@see DependencyType} list that
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy::isAllowed()} checks
 * the actual dependency edge against. Bare-string targets keep the legacy
 * "all relations allowed" semantics.
 */
final class AllowValidator
{
    private readonly WildcardSelfAllowDetector $wildcardSelfAllowDetector;

    public function __construct(?WildcardSelfAllowDetector $wildcardSelfAllowDetector = null)
    {
        $this->wildcardSelfAllowDetector = $wildcardSelfAllowDetector ?? new WildcardSelfAllowDetector();
    }

    /**
     * Judges one target while its authored layer is still visible, before a
     * higher layer can replace the containing allow list.
     */
    public static function judgeAuthoredTarget(SectionSpot $entry): void
    {
        $path = $entry->path;
        $count = \count($path);
        $source = $path[$count - 2];
        $index = (int) $path[$count - 1];

        $target = self::target($source, $index, $entry);
        if ($target->allowCycle) {
            self::requireNamedDirection(CarriedValueForm::parseSelector($source, $entry->display(), $entry), $target, $entry);
        }
    }

    /**
     * @param list<string> $layerNames Declared layer names and name templates; used for cross-validation of exact selectors only.
     * @param list<ArchitectureConfigurationWarning> $warnings Accumulator, mutated by reference for warning collection.
     *
     * @return list<AllowListEntry>
     */
    public function validate(SectionSpot $allow, array $layerNames, array &$warnings, ?DirectionGrants $grants = null): array
    {
        $entries = [];

        foreach ($allow->keys() as $sourceRaw) {
            $targets = $allow->child($sourceRaw);
            $sourceSelector = CarriedValueForm::parseSelector(
                $sourceRaw,
                \sprintf('%s.%s', $allow->display(), $sourceRaw),
                $targets,
            );

            if (!$targets->isWritten()) {
                continue;
            }

            $allowTargets = $this->normalizeAllowTargets($sourceRaw, $sourceSelector, $targets, $layerNames, $grants);
            $entries[] = new AllowListEntry($sourceSelector, $allowTargets);
        }

        $this->wildcardSelfAllowDetector->detect($allow->display(), $entries, $warnings);

        return $entries;
    }

    /**
     * @param list<string>|null $tokens
     *
     * @return list<DependencyType>|null
     */
    private static function relationTypes(?array $tokens, SectionSpot $relations, string $context): ?array
    {
        if ($tokens === null) {
            return null;
        }

        $expanded = [];
        foreach ($tokens as $index => $token) {
            $types = AllowAliasExpander::expand($token)
                ?? throw $relations->child($index)->refusal(
                    AllowAliasExpander::unknownTokenMessage($context, $token),
                    AllowAliasExpander::acceptedTokens(),
                    $token,
                );

            foreach ($types as $type) {
                $expanded[$type->value] ??= $type;
            }
        }

        return array_values($expanded);
    }

    /**
     * @param list<string> $layerNames
     *
     * @return list<AllowTarget>
     */
    private function normalizeAllowTargets(
        string $source,
        LayerSelector $sourceSelector,
        SectionSpot $targets,
        array $layerNames,
        ?DirectionGrants $grants,
    ): array {
        $result = [];
        $seenBareExact = $marks = [];
        foreach (array_keys((array) $targets->value()) as $index) {
            $entry = $targets->child($index);
            $target = self::target($source, $index, $entry);

            self::crossValidateCapturedTarget($entry->displayAllowEntry($source, $index), $sourceSelector, $target->target, $entry);
            if ($target->allowCycle) {
                self::requireNamedDirection($sourceSelector, $target, $entry);
            }
            if ($target->target->isExact()) {
                self::requireOneMark($marks, $target, $entry);
                $marks[$target->target->originalString()] = $target->allowCycle;
            }

            $grants?->add($sourceSelector, $target, $entry->provenance());
            if ($this->shouldSkipExactTarget($source, $index, $target, $layerNames, $seenBareExact, $entry)) {
                continue;
            }

            $result[] = $target;
        }

        return $result;
    }

    /**
     * Rejects captured target selectors that the runtime cannot satisfy
     * consistently with what the user declared. Three rejection cases plus
     * one shape-consistency check:
     *
     * - **Non-captured source.** {@code 'shared-*': ['domain-{m}']} or
     *   {@code 'controller': ['domain-{m}']}: target captures cannot bind to
     *   anything → reject with a hint to declare the variable on the source.
     * - **Undeclared variable.** {@code 'app-{x}': ['domain-{y}']}: typo or
     *   design error → reject with a hint to either match the name or fall
     *   back to a glob target.
     * - **Shape mismatch.** {@code 'app-{m}': ['domain-{m:**}']} or
     *   {@code 'app-{m:**}': ['domain-{m}']}: the runtime substitutes the
     *   bound value literally, so the target's multi-segment annotation
     *   would be silently ignored → reject so the user can align the two
     *   shapes explicitly.
     * - **Subset of source variables with matching shapes.** OK.
     *
     * The check runs regardless of {@code allow_cross_instance} — the flag
     * affects the **runtime** binding identity (whether the bound value is
     * substituted), not the grammar of which variables may appear or what
     * shape they have on the target side.
     */
    public static function crossValidateCapturedTarget(
        string $context,
        LayerSelector $sourceSelector,
        LayerSelector $targetSelector,
        SectionSpot $entry,
    ): void {
        if (!$targetSelector->isCaptured()) {
            return;
        }

        $sourceShapes = $sourceSelector->captureVariableShapes();
        $targetShapes = $targetSelector->captureVariableShapes();
        $undeclared = [];
        $shapeMismatches = [];

        foreach ($targetShapes as $variable => $isMultiSegment) {
            if (!\array_key_exists($variable, $sourceShapes)) {
                $undeclared[] = $variable;
                continue;
            }

            if ($sourceShapes[$variable] !== $isMultiSegment) {
                $shapeMismatches[$variable] = [
                    'source' => $sourceShapes[$variable],
                    'target' => $isMultiSegment,
                ];
            }
        }

        if ($undeclared !== []) {
            throw $entry->refusal(
                self::renderUndeclaredCaptureMessage(
                    $context,
                    $sourceSelector,
                    $targetSelector,
                    $undeclared,
                ),
                written: $targetSelector->originalString(),
            );
        }

        if ($shapeMismatches !== []) {
            throw $entry->refusal(
                self::renderShapeMismatchMessage(
                    $context,
                    $sourceSelector,
                    $targetSelector,
                    $shapeMismatches,
                ),
                written: $targetSelector->originalString(),
            );
        }
    }

    /**
     * Builds the user-facing rejection message for "captured target with
     * undeclared variables". The hint differs between the three flavours of
     * the rejection: non-captured source, undeclared variable on captured
     * source, etc.
     *
     * @param list<string> $undeclared
     */
    private static function renderUndeclaredCaptureMessage(
        string $context,
        LayerSelector $sourceSelector,
        LayerSelector $targetSelector,
        array $undeclared,
    ): string {
        $variableList = implode(', ', array_map(static fn(string $v): string => "'{$v}'", $undeclared));

        if (!$sourceSelector->isCaptured()) {
            // Glob / exact source: target captures have no binding to draw from.
            return \sprintf(
                "%s: captured target '%s' references variable(s) %s, " .
                "but source '%s' is %s and declares no capture variables. " .
                'Either declare the variable on the source (e.g. `app-{module}` → `domain-{module}`) ' .
                'so the runtime can bind it, or use a glob target (e.g. `domain-*`) so the target ' .
                'matches independently of the binding.',
                $context,
                $targetSelector->originalString(),
                $variableList,
                $sourceSelector->originalString(),
                $sourceSelector->isGlob() ? 'a glob selector' : 'an exact layer name',
            );
        }

        // Captured source: variable is declared elsewhere but not on this source.
        $sourceVariables = implode(', ', array_map(
            static fn(string $v): string => "'{$v}'",
            array_keys($sourceSelector->captureVariableShapes()),
        ));

        return \sprintf(
            "%s: captured target '%s' references variable(s) %s not declared by source '%s' " .
            "(source declares %s). " .
            'Rename the target variable to match the source, or use a glob target (e.g. `domain-*`) ' .
            'when the target should match independently of the binding.',
            $context,
            $targetSelector->originalString(),
            $variableList,
            $sourceSelector->originalString(),
            $sourceVariables,
        );
    }

    /**
     * Builds the user-facing rejection message for "captured target with
     * shape mismatch". The runtime substitutes the bound value literally
     * so a single-segment / multi-segment annotation conflict between
     * source and target would silently fall through.
     *
     * @param array<string, array{source: bool, target: bool}> $mismatches
     */
    private static function renderShapeMismatchMessage(
        string $context,
        LayerSelector $sourceSelector,
        LayerSelector $targetSelector,
        array $mismatches,
    ): string {
        $rendered = implode(', ', array_map(
            static fn(string $variable, array $shapes): string => \sprintf(
                "'%s' (source: %s, target: %s)",
                $variable,
                $shapes['source'] ? '{var:**}' : '{var}',
                $shapes['target'] ? '{var:**}' : '{var}',
            ),
            array_keys($mismatches),
            array_values($mismatches),
        ));

        return \sprintf(
            "%s: captured target '%s' declares variable(s) %s with a different segment shape " .
            "than source '%s'. The runtime substitutes the bound value literally, so a mismatched annotation would " .
            'be silently ignored. Align the shapes on both sides (use `{var}` everywhere for single-segment ' .
            'captures or `{var:**}` everywhere for multi-segment).',
            $context,
            $targetSelector->originalString(),
            $rendered,
            $sourceSelector->originalString(),
        );
    }

    /**
     * Performs the exact-target side-checks (unknown layer rejection and
     * exact-name dedup) and returns true when the caller should skip appending
     * this target to the result list. Explicit self-references are preserved so
     * {@see ExactAllowCycleValidator} can reject them as one-node cycles. Glob /
     * captured selectors are deliberately untouched here — only exact-shape
     * targets are cross-validated against the declared names.
     *
     * **Dedup scope.** Only targets without any long-form option are dedupped. A bare 'vendor' + long-form
     * 'vendor' with {@code relations: [extends]} carry different semantics
     * (the bare one rescues the relation gate via UNION) and MUST both reach
     * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy}; dedupping them
     * would silently drop the broader sibling's effect.
     *
     * @param list<string> $layerNames
     * @param array<string, true> $seenBareExact Map of exact-target names
     *                                           already emitted as bare-form
     *                                           for this source; mutated by
     *                                           reference for dedup state.
     *
     * @param-out array<string, true> $seenBareExact
     */
    private function shouldSkipExactTarget(
        string $source,
        int $index,
        AllowTarget $target,
        array $layerNames,
        array &$seenBareExact,
        SectionSpot $entry,
    ): bool {
        if (!$target->target->isExact()) {
            return false;
        }

        $targetName = $target->target->originalString();

        if (!CarriedValueForm::refersToALayer($targetName, $layerNames)) {
            throw $entry->refusal(\sprintf("%s: unknown layer '%s'.", $entry->displayAllowEntry($source, $index), $targetName), written: $targetName);
        }

        if ($target->relations !== null || $target->allowCrossInstance || $target->allowCycle) {
            return false;
        }

        if (isset($seenBareExact[$targetName])) {
            return true;
        }

        $seenBareExact[$targetName] = true;

        return false;
    }

    /**
     * Reads one target in either shape. A bare string ({@code 'service'},
     * {@code 'service-*'}, {@code 'app-{m}'}) sets no option and accepts any
     * relation. The long-form vocabulary (allowed keys, per-key shape rules)
     * lives in {@see LongFormAllowEntryNormalizer}.
     */
    private static function target(string $source, int $index, SectionSpot $entry): AllowTarget
    {
        $context = $entry->displayAllowEntry($source, $index);

        if (!self::isLongForm($entry)) {
            return new AllowTarget(CarriedValueForm::parseSelector(CarriedValueForm::selector($source, $index, $entry), $context, $entry));
        }

        [$written, $allowCrossInstance, $tokens, $relations, $allowCycle] = LongFormAllowEntryNormalizer::normalize($source, $index, $entry);

        return new AllowTarget(
            CarriedValueForm::parseSelector($written, $context, $entry->child('target')),
            self::relationTypes($tokens, $relations, $context),
            $allowCrossInstance,
            $allowCycle,
        );
    }

    /** A mark on a pattern would lift the cycle check from directions nobody named. */
    private static function requireNamedDirection(LayerSelector $source, AllowTarget $target, SectionSpot $entry): void
    {
        if ($source->isExact() && $target->target->isExact()) {
            return;
        }

        throw $entry->refusal(\sprintf(
            '%s: "allow_cycle" marks one direction between two layers, but "%s -> %s" is a pattern. '
            . 'Write the intended return direction as its own entry that names both layers exactly.',
            $entry->display(),
            $source->originalString(),
            $target->target->originalString(),
        ));
    }

    /**
     * An unmarked entry for the same direction would keep the cycle closed.
     *
     * @param array<string, bool> $marks Exact target name => whether an earlier entry marks it.
     */
    private static function requireOneMark(array $marks, AllowTarget $target, SectionSpot $entry): void
    {
        $name = $target->target->originalString();
        if (($marks[$name] ?? $target->allowCycle) !== $target->allowCycle) {
            throw $entry->refusal(\sprintf(
                '%s: "%s" is listed both with and without "allow_cycle: true". Mark every entry for this target or none.',
                $entry->display(),
                $name,
            ));
        }
    }

    private static function isLongForm(SectionSpot $entry): bool
    {
        $value = $entry->value();

        return \is_array($value) && !array_is_list($value);
    }
}
