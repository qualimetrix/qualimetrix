<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceBinding;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceProof;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SensitiveParameter;
use TypeError;
use UnexpectedValueException;
use ValueError;

/** One private observation. Ordinals are local to the attempt identified by correlation. */
final class SourceRecord
{
    /** @return list<mixed> */
    public static function encode(SourceOutcome $outcome): array
    {
        $slot = $outcome->slot;
        $binding = $slot->binding;
        $proof = $outcome->proof;

        return [
            $slot->correlation,
            $slot->ordinal,
            $slot->lexicalPath->value(),
            $slot->publishedPath->value(),
            $binding === null ? null : [
                $binding->canonicalPath, $binding->device, $binding->inode,
                $binding->size, $binding->mtime, $binding->ctime,
            ],
            $outcome->failure?->value,
            $proof === null ? null : [$proof->sha256, $proof->length, $proof->generated],
        ];
    }

    /**
     * @param array<array-key, mixed> $record
     *
     * @throws UnexpectedValueException
     */
    public static function decode(#[SensitiveParameter] array $record): SourceOutcome
    {
        try {
            [$correlation, $ordinal, $lexical, $published, $sample, $failure, $proof] = self::tuple($record, 7);
            $slot = self::slot($correlation, $ordinal, $lexical, $published, $sample);

            return SourceOutcome::forResult(
                $slot,
                $failure === null ? null : FileProcessingFailureKind::from($failure),
                $proof === null ? null : self::proof($proof, $slot->binding),
            ) ?? throw new LogicException();
        } catch (LogicException|TypeError|ValueError) {
            // Path and enum diagnostics can contain the private input.
            throw new UnexpectedValueException('Invalid source record.');
        }
    }

    private static function slot(string $correlation, int $ordinal, string $lexical, string $published, mixed $sample): SourceSlot
    {
        if (\strlen($correlation) !== 16 || $ordinal < 0) {
            throw new LogicException();
        }
        $absolute = self::absolute($lexical);
        $relative = RelativePath::fromString($published);
        if ($relative->value() !== $published || str_contains($published, "\0")
            || !str_ends_with($lexical, '/' . $relative->basename())) {
            throw new LogicException();
        }

        return new SourceSlot($correlation, $ordinal, $absolute, $relative, $sample === null ? null : self::binding($sample));
    }

    private static function absolute(string $path): AbsolutePath
    {
        $absolute = AbsolutePath::fromString($path);
        if ($absolute->value() !== $path || $path === '/' || str_contains($path, "\0")) {
            throw new LogicException();
        }

        return $absolute;
    }

    private static function binding(mixed $sample): SourceBinding
    {
        $binding = new SourceBinding(...self::tuple($sample, 6));
        self::absolute($binding->canonicalPath);
        if ($binding->inode === 0 || $binding->size < 0) {
            throw new LogicException();
        }

        return $binding;
    }

    private static function proof(mixed $proof, ?SourceBinding $binding): SourceProof
    {
        [$digest, $length, $generated] = self::tuple($proof, 3);

        return new SourceProof($digest, $length, $generated, $binding ?? throw new LogicException());
    }

    /** @return list<mixed> */
    private static function tuple(mixed $value, int $size): array
    {
        if (!\is_array($value) || \count($value) !== $size || !array_is_list($value)) {
            throw new LogicException();
        }

        return $value;
    }
}
