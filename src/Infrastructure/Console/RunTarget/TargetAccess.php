<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use LogicException;

use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Infrastructure\Console\Publication\ProcessStreams;
use Symfony\Component\Console\Input\InputInterface;

/** The access verdict available before a console run opens its target. */
final class TargetAccess
{
    public static function reportAtBindingFailure(InputInterface $input): ?TargetIdentity
    {
        // Symfony retains the last parsed value, including grouped short options.
        // If binding stopped earlier, only a standalone spelling is observable.
        $bound = $input->hasOption('output') ? $input->getOption('output') : null;
        return self::observe($bound ?? $input->getParameterOption(['--output', '-o'], null, true));
    }

    public static function observe(mixed $spelling): ?TargetIdentity
    {
        if (\is_int($spelling)) {
            $spelling = (string) $spelling;
        }
        if (!\is_string($spelling) || $spelling === '' || str_contains($spelling, "\0")) {
            return null;
        }
        try {
            return self::input($spelling);
        } catch (FileTargetFailure) {
            // Normal target judgement retains its place in the refusal order.
            return null;
        }
    }

    public static function input(string $spelling): TargetIdentity
    {
        return self::identity(TargetPath::resolve($spelling));
    }

    /**
     * @param array<string, ResolvedTarget> $judged
     *
     * @return array<string, TargetIdentity>
     */
    public static function identities(array $judged): array
    {
        return array_map(self::identity(...), $judged);
    }

    public static function identity(ResolvedTarget $target): TargetIdentity
    {
        return new TargetIdentity(
            $target->spelling,
            $target->path,
            $target->descriptor,
            $target->descriptor === null ? $target->identity : null,
        );
    }

    public static function inspect(string $spelling): ResolvedTarget
    {
        if (str_ends_with($spelling, '/')) {
            throw new FileTargetFailure(FileTargetFailureKind::Directory, $spelling, 'target is a directory');
        }

        $target = TargetPath::resolve($spelling);
        if ($target->kind === TargetKind::Descriptor) {
            self::assertDescriptorAccessible($target);
        } else {
            self::assertPathAccessible($target);
        }

        return $target;
    }

    private static function assertDescriptorAccessible(ResolvedTarget $target): void
    {
        $fd = $target->descriptor ?? throw new LogicException('Descriptor target has no descriptor');
        if (ProcessStreams::identity($fd) === null) {
            throw new FileTargetFailure(FileTargetFailureKind::ForeignDescriptor, $target->spelling, 'descriptor is not open in this process');
        }
        if (ProcessStreams::isWritable($fd) === false) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $target->spelling, 'descriptor is open only for reading');
        }
    }

    private static function assertPathAccessible(ResolvedTarget $target): void
    {
        $path = $target->path?->value() ?? throw new LogicException('Path target has no path');
        if ($target->kind === TargetKind::Absent) {
            self::assertParentCanCreate($target->spelling, $path);

            return;
        }

        if (!is_writable($path)) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $target->spelling, 'target is not writable');
        }
    }

    private static function assertParentCanCreate(string $spelling, string $path): void
    {
        $parent = \dirname($path);
        if (!is_writable($parent) || !is_executable($parent)) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $spelling, 'parent directory cannot create the target', $parent);
        }
    }
}
