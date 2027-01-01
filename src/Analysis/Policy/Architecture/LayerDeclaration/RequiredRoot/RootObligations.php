<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRootsDecoder;
use Qualimetrix\Core\Symbol\SymbolLevel;

final class RootObligations
{
    /** @return list<PolicyObligation> */
    public static function resolve(?ResolvedValueInterface $project, ?ResolvedValueInterface $effective, ?string $disabled): array
    {
        $declared = RequiredRootsDecoder::fromSection($project);
        $active = RequiredRootsDecoder::fromSection($effective);
        if ($declared === [] && $active === []) {
            return [];
        }
        self::checkSize($declared, $project);
        self::checkSize($active, $effective);
        return self::reconcile($declared, $active, self::layers($project), self::layers($effective), $disabled);
    }

    /**
     * @param array<string, RequiredRoots> $declared
     * @param array<string, RequiredRoots> $active
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<PolicyObligation>
     */
    private static function reconcile(array $declared, array $active, array $before, array $after, ?string $disabled): array
    {
        $local = $active;
        $items = [];
        foreach ($declared as $name => $policy) {
            $reason = $disabled ?? self::replacement(
                $policy,
                $active[$name] ?? null,
                $before[$name] ?? null,
                $after[$name] ?? null,
            );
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

    /** @param array<string, RequiredRoots> $views */
    private static function checkSize(array $views, ?ResolvedValueInterface $section): void
    {
        // Even a refused run must be able to publish every unanswered key and exception.
        $bytes = 0;
        foreach ($views as $name => $policy) {
            foreach ($policy->roots as $root => $allowed) {
                $bytes += 1024 + 6 * (2 * \strlen($name) + 3 * \strlen($root) + \strlen(implode(', ', $allowed)));
            }
            foreach ($policy->exceptions as $file => $reason) {
                $bytes += 1024 + 6 * (\strlen($name) + 3 * \strlen($file) + \strlen($reason));
            }
            if ($bytes > 4_194_304) {
                $section?->refuse('Required root answers and exceptions exceed the policy report budget.');
            }
        }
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
