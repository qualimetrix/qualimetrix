<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Core\Symbol\SymbolLevel;

final class RootObligations
{
    /** @return list<PolicyObligation> */
    public static function resolve(?ResolvedValueInterface $project, ?ResolvedValueInterface $effective, ?string $disabled): array
    {
        [$declared, $sizes] = RootWork::preflight($project);
        [$active, , $remaining] = RootWork::preflight($effective);
        if ($declared === [] && $active === []) {
            return [];
        }
        $reasons = self::displaced($declared, $active, self::layers($project), self::layers($effective), $disabled);
        // Displaced project answers and the invocation's local answers coexist.
        if (array_sum(array_intersect_key($sizes, $reasons)) > $remaining) {
            $effective?->refuse(RootWork::REFUSAL);
        }
        return self::reconcile($declared, $active, $reasons);
    }

    /**
     * @param array<string, RequiredRoots> $declared
     * @param array<string, RequiredRoots> $active
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return array<string, string>
     */
    private static function displaced(array $declared, array $active, array $before, array $after, ?string $disabled): array
    {
        $reasons = [];
        foreach ($declared as $name => $policy) {
            $reason = $disabled ?? self::replacement($policy, $active[$name] ?? null, $before[$name] ?? null, $after[$name] ?? null);
            if ($reason !== null) {
                $reasons[$name] = $reason;
            }
        }
        return $reasons;
    }

    /**
     * @param array<string, RequiredRoots> $declared
     * @param array<string, RequiredRoots> $active
     * @param array<string, string> $reasons
     *
     * @return list<PolicyObligation>
     */
    private static function reconcile(array $declared, array $active, array $reasons): array
    {
        $local = $active;
        $items = [];
        foreach ($declared as $name => $policy) {
            $reason = $reasons[$name] ?? null;
            if ($reason === null) {
                unset($local[$name]);
            }
            array_push($items, ...self::items($name, $policy, $reason));
        }
        foreach ($local as $name => $policy) {
            array_push($items, ...self::items($name, $policy, null, 'local:'));
        }
        return $items;
    }

    /** @return array<string, mixed> */
    private static function layers(?ResolvedValueInterface $section): array
    {
        $values = $section?->plain();
        $layers = [];
        foreach ($values['views'] ?? ['default' => $values] as $name => $view) {
            $layers[$name] = $view['layers'] ?? null;
        }
        return $layers;
    }

    private static function replacement(RequiredRoots $project, ?RequiredRoots $active, mixed $before, mixed $after): ?string
    {
        return $active?->roots === $project->roots && $active->exceptions === $project->exceptions && $before === $after
            ? null : 'The invocation replaced the required roots, exceptions or layers of this view.';
    }

    public static function key(string $view, string $path): string
    {
        return \strlen($view) . ':' . $view . ':' . $path;
    }

    /** @return list<PolicyObligation> */
    private static function items(string $view, RequiredRoots $policy, ?string $reason, string $prefix = ''): array
    {
        $items = [];
        foreach ($policy->roots as $root => $allowed) {
            $items[] = new PolicyObligation(
                ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME,
                $prefix . self::key($view, $root),
                new FindingChannel(ArchitectureChannels::REQUIRED_ROOT),
                SymbolLevel::Project,
                "View $view, required root $root: " . implode(', ', $allowed),
                $prefix !== '',
                $reason,
            );
        }
        return $items;
    }
}
