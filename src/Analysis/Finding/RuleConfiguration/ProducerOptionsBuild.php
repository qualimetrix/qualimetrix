<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\RuleConfiguration;

use InvalidArgumentException;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\IndependentRefusals;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Finding\Contract\Rule\DocumentRuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\FrameworkOptionKeys;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionRefusal;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleMetadata;
use Qualimetrix\Analysis\Finding\Contract\RuleSuppression;
use Qualimetrix\Analysis\Finding\Contract\Selection\StatedEnablement;

/** Constructs one registered producer's options and suppression together. */
final readonly class ProducerOptionsBuild
{
    private RuleSuppressionSelectorDecoder $suppressionSelectors;

    public function __construct()
    {
        $this->suppressionSelectors = new RuleSuppressionSelectorDecoder();
    }

    /**
     * The options of one rule do not depend on another's, so every rule whose
     * options are refused is named, not only the first.
     *
     * @param iterable<RuleMetadata> $producers
     *
     * @return array{array<string, RuleOptionsInterface>, array<string, RuleSuppression>} each by producer name
     */
    public function buildEach(FindingConfiguration $configuration, StatedEnablement $stated, iterable $producers): array
    {
        $options = [];
        $suppressions = [];
        IndependentRefusals::each($producers, function (RuleMetadata $producer) use ($configuration, $stated, &$options, &$suppressions): void {
            [$options[$producer->name], $suppressions[$producer->name]] = $this->build($configuration, $stated, $producer);
        });

        return [$options, $suppressions];
    }

    /** @return array{RuleOptionsInterface, RuleSuppression} */
    private function build(FindingConfiguration $configuration, StatedEnablement $stated, RuleMetadata $producer): array
    {
        $ruleName = $producer->name;
        $optionsClass = self::optionsClass($producer);
        $values = (new ResolvedRuleOptionValues($configuration->document, $ruleName))
            ->withEnabled($stated->isEnabled($ruleName));
        try {
            $suppression = $this->suppression($ruleName, $values);
            if (is_a($optionsClass, DocumentRuleOptionsInterface::class, true)) {
                $section = $optionsClass::sectionKey();
                $options = $optionsClass::fromDocument(
                    $values,
                    $configuration->document->projectPolicy()->roots()[$section] ?? null,
                    $configuration->document->roots()[$section] ?? null,
                );
            } else {
                $options = $optionsClass::fromResolved($values);
            }
            return [$options, $suppression];
        } catch (RuleOptionRefusal $refusal) {
            self::refuseValue($configuration, $ruleName, $refusal);
        }
    }

    /** @return class-string<RuleOptionsInterface> */
    private static function optionsClass(RuleMetadata $producer): string
    {
        $optionsClass = $producer->optionsClass;
        if (!class_exists($optionsClass)) {
            throw new InvalidArgumentException(\sprintf('Options class %s does not exist', $optionsClass));
        }
        if (!is_a($optionsClass, RuleOptionsInterface::class, true)) {
            throw new InvalidArgumentException(\sprintf('Options class %s must implement %s', $optionsClass, RuleOptionsInterface::class));
        }
        return $optionsClass;
    }

    private function suppression(string $ruleName, ResolvedRuleOptionValues $values): RuleSuppression
    {
        $paths = $values->list(FrameworkOptionKeys::PATHS);
        $namespaces = $values->list(FrameworkOptionKeys::NAMESPACES);
        $channels = $values->map(FrameworkOptionKeys::NAMESPACE_CHANNELS);

        return new RuleSuppression(
            paths: $this->suppressionSelectors->optionalPaths($ruleName, 'suppress_paths', $paths),
            namespaces: $this->suppressionSelectors->optionalNamespaces($ruleName, 'suppress_namespaces', $namespaces),
            namespaceChannels: $this->suppressionSelectors->channels($ruleName, $channels),
            pathWriters: $paths === null ? null : self::writersOf($paths),
            namespaceWriters: $namespaces === null ? null : self::writersOf($namespaces),
            namespaceChannelWriters: array_map(self::writersOf(...), $channels?->entries() ?? []),
        );
    }

    private static function writersOf(ResolvedValueInterface $node): ConfiguredValueWriters
    {
        return ConfiguredValueWriters::fromProvenance($node->contributors());
    }

    private static function refuseValue(FindingConfiguration $configuration, string $ruleName, RuleOptionRefusal $refusal): never
    {
        if ($refusal->projectPolicy) {
            $configuration = new FindingConfiguration($configuration->document->projectPolicy());
        }
        if ($refusal->bandValues !== []) {
            ThresholdBandRefusal::refuse($configuration, $ruleName, $refusal);
        }
        $node = $configuration->document->get('rules', $ruleName, ...$refusal->optionPath)
            ?? throw new LogicException('A rule option refusal must address a written document node.', previous: $refusal);
        $node->refuse($refusal->getMessage());
    }
}
