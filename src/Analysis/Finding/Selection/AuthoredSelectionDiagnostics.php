<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Selection;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ConfigurationDiagnostic;
use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedWriteHistoryInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\IndependentRefusals;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelUniverseInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\FrameworkOptionKeys;
use Qualimetrix\Analysis\Finding\RuleConfiguration\Selection\RuleNameJudge;
use Qualimetrix\Core\ProductIdentity;

/** Judges authored selector and namespace-channel spelling with its writers. */
final class AuthoredSelectionDiagnostics
{
    /**
     * @param array<string, ?string> $unsuppressibleProducerDocsPages producer whose every channel is out of reach of a per-rule suppression => its docs page
     *
     * @return list<ConfigurationDiagnostic>
     */
    public static function forDocument(
        ResolvedDocument $document,
        ChannelUniverseInterface $channels,
        array $unsuppressibleProducerDocsPages,
    ): array {
        $judge = new RuleNameJudge($channels->ruleNames());
        [$diagnosticSources] = IndependentRefusals::each([
            static fn(): array => self::selectorDiagnostics($document, $judge, $channels),
            static function () use ($document, $judge, $channels): array {
                self::judgeNamespaceChannels($document, $judge, $channels);

                return [];
            },
            static function () use ($document, $unsuppressibleProducerDocsPages): array {
                self::judgeUnsuppressibleProducers($document, $unsuppressibleProducerDocsPages);

                return [];
            },
        ], static fn(Closure $check): array => $check());
        $diagnostics = [];
        foreach ($diagnosticSources as $message => $writers) {
            usort($writers, static fn(Provenance $a, Provenance $b): int => $a->layerIndex <=> $b->layerIndex);
            $diagnostics[] = new ConfigurationDiagnostic($message, $writers);
        }
        return $diagnostics;
    }

    /** @return array<string, non-empty-list<Provenance>> */
    private static function selectorDiagnostics(ResolvedDocument $document, RuleNameJudge $judge, ChannelUniverseInterface $channels): array
    {
        $writes = [];
        foreach (['only_rules', 'disabled_rules'] as $root) {
            $node = $document->get($root);
            if ($node instanceof ResolvedWriteHistoryInterface) {
                array_push($writes, ...$node->writes());
            }
        }

        return array_merge_recursive(...IndependentRefusals::each(
            $writes,
            static fn(array $write): array => self::selectorListDiagnostics($write, $judge, $channels),
        ));
    }

    /**
     * @param array{value: mixed, provenance: Provenance} $write
     *
     * @return array<string, non-empty-list<Provenance>>
     */
    private static function selectorListDiagnostics(array $write, RuleNameJudge $judge, ChannelUniverseInterface $channels): array
    {
        if (!\is_array($write['value']) || !array_is_list($write['value'])) {
            throw new LogicException('A rule selector write must be a declared list.');
        }
        $sources = [];
        IndependentRefusals::each($write['value'], static function (mixed $selector, int $index) use ($write, $judge, $channels, &$sources): void {
            if (!\is_string($selector)) {
                throw new LogicException('A rule selector write must contain strings.');
            }
            $writer = self::atIndex($write['provenance'], $index);
            $problem = $judge->selector($selector, $channels);
            if ($problem !== null) {
                throw Provenance::refusalOf([$writer], $problem->summary);
            }
            $message = RetiredRuleNames::diagnosticFor($selector);
            if ($message !== null) {
                $sources[$message][] = $writer;
            }
        });

        return $sources;
    }

    private static function judgeNamespaceChannels(ResolvedDocument $document, RuleNameJudge $judge, ChannelUniverseInterface $channels): void
    {
        $rules = $document->get('rules');
        if (!$rules instanceof ResolvedMapInterface) {
            return;
        }
        IndependentRefusals::each($rules->entries(), static function (ResolvedValueInterface $rule, string $producer) use ($judge, $channels): void {
            $keys = $rule instanceof ResolvedMapInterface ? $rule->get(FrameworkOptionKeys::NAMESPACE_CHANNELS) : null;
            if ($keys instanceof ResolvedMapInterface) {
                self::judgeNamespaceKeys($producer, $keys, $judge, $channels);
            }
        });
    }

    private static function judgeNamespaceKeys(string $producer, ResolvedMapInterface $keys, RuleNameJudge $judge, ChannelUniverseInterface $channels): void
    {
        IndependentRefusals::each($keys->entries(), static function (ResolvedValueInterface $patterns, string $selector) use ($producer, $judge, $channels): void {
            if (!$patterns instanceof ResolvedWriteHistoryInterface) {
                throw new LogicException('A namespace channel key must carry its selector-list writers.');
            }
            $problem = $judge->namespaceChannel($producer, $selector, $channels);
            if ($problem !== null) {
                $writers = array_map(static fn(array $write): Provenance => $write['provenance'], $patterns->writes());
                throw Provenance::refusalOf($writers, $problem->summary);
            }
        });
    }

    /**
     * A per-rule selector on a producer whose every channel is out of its reach
     * would be accepted and then do nothing.
     *
     * @param array<string, ?string> $unsuppressibleProducerDocsPages
     */
    private static function judgeUnsuppressibleProducers(ResolvedDocument $document, array $unsuppressibleProducerDocsPages): void
    {
        $rules = $document->get('rules');
        if (!$rules instanceof ResolvedMapInterface) {
            return;
        }
        IndependentRefusals::each($rules->entries(), static function (ResolvedValueInterface $rule, string $producer) use ($unsuppressibleProducerDocsPages): void {
            if (!$rule instanceof ResolvedMapInterface || !\array_key_exists($producer, $unsuppressibleProducerDocsPages)) {
                return;
            }
            $page = $unsuppressibleProducerDocsPages[$producer];
            IndependentRefusals::each([FrameworkOptionKeys::NAMESPACES, FrameworkOptionKeys::PATHS], static function (string $key) use ($rule, $producer, $page): void {
                $selectors = $rule->get($key);
                if ($selectors === null || \in_array($selectors->plain(), [[], null], true)) {
                    return;
                }
                throw Provenance::refusalOf($selectors->contributors(), \sprintf(
                    'Option "%s" for rule "%s" can never apply: no finding of this rule can be removed by a path or namespace written under it.'
                    . ' Remove the option.%s',
                    str_replace('-', '_', $key),
                    $producer,
                    $page === null ? '' : ' See ' . ProductIdentity::docsPageUrl($page) . '.',
                ));
            });
        });
    }

    private static function atIndex(Provenance $writer, int $index): Provenance
    {
        return new Provenance($writer->origin, $writer->path === null ? null : [...$writer->path, (string) $index], $writer->layerIndex, $writer->line);
    }
}
