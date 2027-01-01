<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Configuration;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;

use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowListEntry;
use Qualimetrix\Analysis\Policy\Architecture\Allow\DirectionGrants;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\Document\SectionSpot;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureConfigurationWarning;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\View\DirectionUse;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRootPath;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRootsDecoder;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDeclarations;

/** @qmx-threshold coupling.instability 0.833334 -- Both policy preflight and view preparation must validate grants, root references and provenance through the same decoder. */
final class DirectionUsesDecoder
{
    /** @return array<string, non-empty-list<DirectionUse>> Only views with selected directions. */
    public static function fromSection(?ResolvedValueInterface $section): array
    {
        $roots = RequiredRootsDecoder::fromSection($section);
        $architecture = SectionSpot::section('architecture', $section);
        $named = $architecture->child('views');
        $result = [];
        foreach ($named->isWritten() ? $named->keys() : ['default'] as $name) {
            $spot = $named->isWritten() ? $named->child($name) : $architecture;
            if (!$spot->child('require_use')->isWritten()) {
                continue;
            }
            $grants = new DirectionGrants();
            $warnings = [];
            $names = array_column($spot->child('layers')->value() ?? [], 'name');
            (new AllowValidator())->validate($spot->child('allow'), $names, $warnings, $grants);
            $result[$name] = self::decode($spot, $roots[$name] ?? new RequiredRoots(), $grants);
        }

        return $result;
    }

    /**
     * @param list<string> $names
     * @param list<ArchitectureConfigurationWarning> $warnings
     *
     * @return array{list<AllowListEntry>, ViewDeclarations}
     */
    public static function permissions(AllowValidator $validator, SectionSpot $view, array $names, array &$warnings, ViewDeclarations $declarations): array
    {
        $grants = $view->child('require_use')->isWritten() ? new DirectionGrants() : null;
        $entries = $validator->validate($view->child('allow'), $names, $warnings, $grants);
        if ($grants !== null) {
            $declarations = new ViewDeclarations(
                $declarations->requiredRoots,
                $declarations->layerWriters,
                self::decode($view, $declarations->requiredRoots, $grants),
            );
        }

        return [$entries, $declarations];
    }

    /** @return non-empty-list<DirectionUse> */
    private static function decode(SectionSpot $view, RequiredRoots $roots, DirectionGrants $grants): array
    {
        $selection = $view->child('require_use');
        $list = $selection->child('directions');
        if (!$list->isWritten()) {
            throw $selection->refusal('require_use requires "directions" in this view.');
        }
        $reserves = self::reserves($selection->child('reserves'));
        $uses = [];
        $allow = $view->child('allow');
        foreach ($list->keys() as $index) {
            $item = $list->child($index);
            $from = (string) $item->child('from')->value();
            $to = (string) $item->child('to')->value();
            $reserve = $reserves[$from][$to] ?? null;
            unset($reserves[$from][$to]);
            $uses[] = self::selection($item, $allow, $grants, $roots, $reserve);
        }
        foreach ($reserves as $targets) {
            foreach ($targets as $unused) {
                throw SectionSpot::refusalAcross([$unused, $list], $unused->display() . ': reserve must name a selected direction in this view.');
            }
        }
        \assert($uses !== []);

        return $uses;
    }

    private static function selection(SectionSpot $item, SectionSpot $allow, DirectionGrants $grants, RequiredRoots $roots, ?SectionSpot $reserve): DirectionUse
    {
        $from = (string) $item->child('from')->value();
        $to = (string) $item->child('to')->value();
        $paths = self::paths($item->child('roots'), $roots, $from);
        $grant = $grants->unique($from, $to);
        if ($grant === null) {
            throw SectionSpot::refusalAcross([$item, $allow], \sprintf(
                '%s: "%s -> %s" requires exactly one explicit allow entry and no overlapping selectors.',
                $item->display(),
                $from,
                $to,
            ));
        }
        [$writer, $target] = $grant;
        \assert($writer !== null);
        $relations = LayerPolicy::relationNames($target);
        if ($relations !== null) {
            sort($relations, \SORT_STRING);
        }
        return new DirectionUse(
            $from,
            $to,
            $paths,
            $reserve?->child('reason')->value(),
            $relations,
            [$item->provenance(), $writer, $reserve?->provenance()],
        );
    }

    /** @return non-empty-list<string> */
    private static function paths(SectionSpot $list, RequiredRoots $roots, string $from): array
    {
        $paths = RequiredRootPath::references($list->value());
        \assert($paths !== null);
        foreach ($paths as $index => $path) {
            if (!\in_array($from, $roots->roots[$path] ?? [], true)) {
                throw $list->child($index)->refusal(\sprintf('Required root "%s" must allow source layer "%s" in this view.', $path, $from));
            }
        }
        sort($paths, \SORT_STRING);

        return $paths;
    }

    /** @return array<string, array<string, SectionSpot>> */
    private static function reserves(SectionSpot $list): array
    {
        $reserves = [];
        foreach ($list->keys() as $index) {
            $item = $list->child($index);
            $reserves[(string) $item->child('from')->value()][(string) $item->child('to')->value()] = $item;
        }

        return $reserves;
    }
}
