<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Measurement;

use LogicException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolType;

/** Both streams enumerate the same repository order without retaining a second subject list. */
final class MeasurementSubjects
{
    /** @return iterable<SymbolInfo> */
    public static function ordered(MetricRepositoryInterface $repository): iterable
    {
        yield from $repository->allLogicalClasses();
        yield from $repository->allClassDeclarations();
        yield from $repository->allCallables();
        foreach ([SymbolLevel::File, SymbolLevel::Namespace_, SymbolLevel::Project] as $level) {
            yield from $repository->all($level);
        }
    }

    /** @return iterable<array{int, string, string, ?int, array{?string, ?string, ?string, ?string, ?int, ?int, ?string, ?string, bool}}> */
    public static function rows(MetricRepositoryInterface $repository): iterable
    {
        $id = 0;
        $logical = [];
        $aliases = self::aliases($repository);
        foreach (self::ordered($repository) as $info) {
            ++$id;
            $path = $info->symbolPath;
            $subject = $info->subject ?? MetricSubject::aggregate($path);
            $kind = $path->getType()->value;
            $link = null;
            if ($subject->logicalClassPath() !== null) {
                $kind = 'logical';
                $logical[$path->toString()] = $id;
            } elseif ($path->getType() === SymbolType::Class_) {
                $name = $path->toString();
                $link = $logical[$aliases[$name] ?? $name] ?? throw new LogicException('Missing logical class for declaration.');
            }
            yield [$id, $subject->toCanonical(), $kind, $link, self::metadata($info)];
        }
    }

    /**
     * Only mixed spellings need a lookup. The repository has already chosen
     * the spelling under which the logical metrics were stored.
     *
     * @return array<string,string>
     */
    private static function aliases(MetricRepositoryInterface $repository): array
    {
        $aliases = [];
        foreach ($repository->mixedSpellings() as $group) {
            if ($group->kind === 'class') {
                foreach ($group->spellings as $name) {
                    $aliases[$name] = $group->canonical;
                }
            }
        }

        return $aliases;
    }

    /** @return array{?string, ?string, ?string, ?string, ?int, ?int, ?string, ?string, bool} */
    private static function metadata(SymbolInfo $info): array
    {
        $path = $info->symbolPath;
        $declaration = $info->subject?->declarationPath();

        return [
            $path->namespace, $path->type, $path->member,
            ($declaration->file ?? $path->filePath ?? $info->file)?->value(),
            $info->line, $declaration?->ordinal->value, $info->callableKind?->value,
            $info->classAggregationOwner?->toCanonical(), $info->anonymousClassContext,
        ];
    }
}
