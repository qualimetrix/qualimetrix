<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\DirectionUse;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\DirectionUsesDecoder;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\View\DirectionUse;
use Qualimetrix\Analysis\Policy\Architecture\View\PolicySource;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * Project obligations survive local policy changes, even when the effective list is empty.
 *
 * @qmx-threshold coupling.instability 0.818182 -- Only the producer options and validator reconcile authored permissions with the project ledger.
 */
final class DirectionObligations
{
    private const int MANDATORY_BYTES = 4_194_304;

    public static function key(string $view, DirectionUse $use): string
    {
        return \strlen($view) . ':' . $view . ':directions:' . \strlen($use->from) . ':' . $use->from . ':' . $use->to;
    }

    /** @return list<PolicyObligation> */
    public static function resolve(?ResolvedValueInterface $project, ?ResolvedValueInterface $effective, ?string $disabled): array
    {
        if ($project === null && $effective === null) {
            return [];
        }
        $original = DirectionUsesDecoder::fromSection($project);
        $active = $effective === $project ? $original : DirectionUsesDecoder::fromSection($effective);
        if ([$original, $active] === [[], []]) {
            return [];
        }
        return self::reconcile($original, $active, $project?->plain() ?? [], $effective?->plain() ?? [], $disabled);
    }

    /**
     * @param array<string, list<DirectionUse>> $original
     * @param array<string, list<DirectionUse>> $active
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<PolicyObligation>
     */
    private static function reconcile(array $original, array $active, array $before, array $after, ?string $disabled): array
    {
        $remaining = self::MANDATORY_BYTES;
        $items = [];
        foreach ($original as $name => $uses) {
            $reason = $disabled ?? self::replacement($before, $after, $name);
            if ($reason === null) {
                unset($active[$name]);
            }
            foreach ($uses as $use) {
                $items[] = self::item($name, $use, $remaining, '', $reason);
            }
        }
        foreach ($active as $name => $uses) {
            foreach ($uses as $use) {
                $items[] = self::item($name, $use, $remaining, 'local:', null);
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function replacement(array $before, array $after, string $name): ?string
    {
        $original = $before['views'][$name] ?? $before;
        $current = $after['views'][$name] ?? $after;
        foreach (['layers', 'required_roots', 'required_root_exceptions', 'allow', 'require_use'] as $field) {
            if (($original[$field] ?? null) !== ($current[$field] ?? null)) {
                return "The invocation changed $field for the selected direction.";
            }
        }

        return self::limitChange($before, $after);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function limitChange(array $before, array $after): ?string
    {
        return ($before['max_expanded_layers'] ?? null) === ($after['max_expanded_layers'] ?? null)
            ? null : 'The invocation changed the layer expansion limit.';
    }

    private static function item(string $view, DirectionUse $use, int &$remaining, string $prefix, ?string $reason): PolicyObligation
    {
        // The fixed allowance includes a selection cause of up to 256 bytes before escaping.
        \assert($use->source !== null && $use->grantSource !== null);
        $source = PolicySource::position($use->source);
        $grantSource = PolicySource::position($use->grantSource);
        $reserveSource = $use->reserveSource === null ? null : PolicySource::position($use->reserveSource);
        $names = \strlen($view) + \strlen($use->from) + \strlen($use->to);
        $bytes = 8 * $names + \strlen($use->reserve ?? '') + \strlen($source) + \strlen($grantSource) + \strlen($reserveSource ?? '');
        foreach ($use->roots as $root) {
            $bytes += 3 + \strlen($root);
        }
        if (($remaining -= 4096 + 6 * $bytes) < 0) {
            throw Provenance::refusalOf([$use->source], 'Selected direction answers exceed the policy report budget.');
        }

        return new PolicyObligation(
            ArchitectureChannels::DIRECTION_USE,
            $prefix . self::key($view, $use),
            new FindingChannel(ArchitectureChannels::DIRECTION_USE),
            SymbolLevel::Project,
            "View $view, direction {$use->from} → {$use->to}",
            $prefix !== '',
            $reason,
            [
                'category' => 'directions', 'view' => $view, 'from' => $use->from, 'to' => $use->to,
                'roots' => $use->roots, 'relations' => $use->relations, 'source' => $source,
                'grantSource' => $grantSource, 'reserveSource' => $reserveSource, 'reserve' => $use->reserve,
            ],
        );
    }
}
