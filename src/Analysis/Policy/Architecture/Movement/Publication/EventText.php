<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Publication;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\MoveObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\NewObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingOrigin;
use Qualimetrix\Core\SourceText\SourceBytes;

final class EventText
{
    private const string SCOPE = 'Selected Git changes in the analysed working context';

    public static function move(MoveObservation $move, ClassLikeDeclaration $base): string
    {
        return \sprintf(
            '%s: in view "%s", %s (%s) became %s (%s). Pairing: %s; %s.',
            self::SCOPE,
            $move->view,
            self::describe($base),
            self::owner($move->before),
            self::describe($move->entry->head),
            self::owner($move->after),
            $move->entry->basis->value,
            $move->entry->origin === PairingOrigin::Direct ? 'direct change' : 'indirect change in an unchanged file',
        );
    }

    public static function addition(NewObservation $addition): string
    {
        $views = [];
        foreach ($addition->assignments as $view => $owner) {
            $views[] = $view . ': ' . self::owner($owner);
        }

        return \sprintf('%s: new %s under the declaration pairing rules. %s.', self::SCOPE, self::describe($addition->entry->head), implode('; ', $views));
    }

    private static function describe(ClassLikeDeclaration $fact): string
    {
        $path = $fact->declaration;
        return \sprintf('%s %s in %s', $fact->type->value, self::display($path->logical->toString()), self::display($path->file->value()));
    }

    private static function owner(string|false|null $owner): string
    {
        return match ($owner) {
            false => 'unknown',
            null => 'unassigned',
            default => 'layer "' . self::display($owner) . '"',
        };
    }

    private static function display(string $value): string
    {
        return addcslashes(SourceBytes::escapeInvalid($value), "\000..\037\177\"");
    }
}
