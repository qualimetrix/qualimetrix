<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\View\PolicySource;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRootsDecoder;
use Qualimetrix\Core\Symbol\SymbolLevel;

final readonly class RootObligations
{
    /**
     * @param list<PolicyObligation> $items
     * @param array<string, RequiredRoots> $displaced
     */
    public function __construct(public array $items = [], public array $displaced = []) {}

    public static function resolve(?ResolvedValueInterface $project, ?ResolvedValueInterface $effective, ?string $disabled): self
    {
        [$declared, $sizes] = $original = self::preflight($project);
        [$active, , $remaining] = $effective === $project ? $original : self::preflight($effective);
        if ($declared === [] && $active === []) {
            return new self();
        }
        $reasons = self::displaced($declared, $active, self::layers($project), self::layers($effective), $disabled);
        // Displaced project answers and the invocation's local answers coexist.
        if (array_sum(array_intersect_key($sizes, $reasons)) > $remaining) {
            $effective?->refuse(RootWork::REFUSAL);
        }
        return new self(self::reconcile($declared, $active, $reasons), array_intersect_key($declared, $reasons));
    }

    /** @return array{array<string, RequiredRoots>, array<string, int>, int} Views, per-view costs and remaining mandatory bytes. */
    private static function preflight(?ResolvedValueInterface $section): array
    {
        $remaining = RootWork::MANDATORY_BYTES;
        if ($section === null) {
            return [[], [], $remaining];
        }
        $views = RequiredRootsDecoder::fromSection($section);
        $sizes = [];
        foreach ($views as $view => $policy) {
            $before = $remaining;
            foreach ($policy->roots as $root => $allowed) {
                // Key and label each name the view and root. Only the label lists layers.
                RootWork::charge($remaining, 1024 + RootWork::ESCAPED * (2 * \strlen($view) + 2 * \strlen($root)), $section);
                foreach ($allowed as $layer) {
                    RootWork::charge($remaining, RootWork::ESCAPED * (2 + \strlen($layer)), $section);
                }
            }
            foreach ($policy->exceptions as $file => $reason) {
                RootWork::charge($remaining, self::exceptionBytes($policy, $view, $file, $reason), $section);
            }
            $sizes[$view] = $before - $remaining;
        }
        return [$views, $sizes, $remaining];
    }

    private static function exceptionBytes(RequiredRoots $policy, string $view, string $file, string $reason): int
    {
        $writer = $policy->exceptionSources[$file];
        $path = 0;
        foreach ($writer->path ?? [] as $segment) {
            $path += 2 + \strlen($segment);
        }
        // A stale warning can also appear in violations, grouped violations and top issues.
        $fields = \strlen($view) + \strlen($policy->deepestRoot($file) ?? '') + \strlen($file) + \strlen($reason) + \strlen(PolicySource::label($writer));
        return 4096 + RootWork::ESCAPED * ($path + 4 * $fields + 3 * \strlen($view));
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
