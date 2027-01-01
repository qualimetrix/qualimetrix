<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedListInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;

/** The same typed projection is available before and after Architecture is installed. */
final class RequiredRootsDecoder
{
    /** @return array<string, RequiredRoots> only views with obligations */
    public static function fromSection(?ResolvedValueInterface $section): array
    {
        if ($section === null) {
            return [];
        }
        if (!$section instanceof ResolvedMapInterface) {
            $section->refuse('Expected a resolved architecture map.');
        }

        $named = $section->get('views');
        if ($named instanceof ResolvedMapInterface) {
            self::rejectMixedViews($section, $named);
        }
        $views = $named instanceof ResolvedMapInterface ? $named->entries() : ['default' => $section];
        $result = [];
        foreach ($views as $name => $view) {
            if ($view instanceof ResolvedMapInterface && ($view->get('required_roots') !== null || $view->get('required_root_exceptions') !== null)) {
                $result[$name] = self::decode($view);
            }
        }

        return $result;
    }

    private static function rejectMixedViews(ResolvedMapInterface $section, ResolvedMapInterface $named): void
    {
        foreach (['layers', 'allow', 'coverage', 'forbid_reach', 'required_roots', 'required_root_exceptions', 'require_use'] as $key) {
            $other = $section->get($key);
            if ($other !== null) {
                throw Provenance::refusalOf([...$other->contributors(), ...$named->contributors()], \sprintf(
                    'Cannot combine "architecture.%s" with "architecture.views". Move the single-view settings into a named view.',
                    $key,
                ));
            }
        }
    }

    private static function decode(ResolvedMapInterface $view): RequiredRoots
    {
        $directories = $view->get('required_roots');
        [$roots, $sources] = self::directories($directories, $view->get('layers'));
        $exceptions = $writers = [];
        foreach (self::entries($view->get('required_root_exceptions')) as $file => $reason) {
            $exceptions[$file] = (string) $reason->plain();
            $writers[$file] = $reason->contributors()[0];
        }
        $policy = new RequiredRoots($roots, $exceptions, $sources, $writers);
        foreach ($writers as $file => $writer) {
            if ($policy->deepestRoot($file) === null) {
                throw Provenance::refusalOf(
                    [...($directories?->contributors() ?? []), $writer],
                    \sprintf('Exception "%s" is outside all required roots of this view.', $file),
                    $writer->position(),
                );
            }
        }

        return $policy;
    }

    /** @return array{array<string, non-empty-list<string>>, array<string, Provenance>} */
    private static function directories(?ResolvedValueInterface $directories, ?ResolvedValueInterface $layers): array
    {
        $known = array_values(array_filter(
            array_column($layers?->plain() ?? [], 'name'),
            static fn(string $name): bool => !str_contains($name, '{'),
        ));
        $allowed = array_fill_keys($known, true);
        $roots = $sources = [];
        foreach (self::entries($directories) as $path => $list) {
            \assert($list instanceof ResolvedListInterface);
            foreach ($list->items() as $item) {
                $name = (string) $item->plain();
                if (!isset($allowed[$name])) {
                    $writer = $item->contributors()[0];
                    throw Provenance::refusalOf(
                        [...($layers?->contributors() ?? []), $writer],
                        \sprintf('Required root "%s" names unknown layer "%s". Declare a concrete layer in this view.', $path, $name),
                        $writer->position($name, $known),
                    );
                }
                $roots[$path][] = $name;
            }
            $sources[$path] = $list->contributors()[0];
        }

        return [$roots, $sources];
    }

    /** @return array<string, ResolvedValueInterface> */
    private static function entries(?ResolvedValueInterface $map): array
    {
        return $map instanceof ResolvedMapInterface ? $map->entries() : [];
    }
}
