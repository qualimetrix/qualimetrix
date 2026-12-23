<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Installation;

use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallAnswer;
use Qualimetrix\Core\Symbol\ClassType;
use UnexpectedValueException;

/** One exact request followed by its ordered interface and trait names. */
final class InstallAnswerRecord
{
    /** @return iterable<list<mixed>> */
    public static function encode(string $name, InstallAnswer $read): iterable
    {
        $answer = $read->answer;
        yield [
            'answer', $name, $read->path, $read->length, $read->digest, $answer->placed,
            $answer->declaredSpelling, $answer->classType?->value, $answer->parent,
            $answer->declaresToString, $answer->aliasesTraitMethodAsToString, $answer->unreadable,
            \count($answer->interfaces), \count($answer->traits),
        ];
        foreach ($answer->interfaces as $interface) {
            yield ['interface', $interface];
        }
        foreach ($answer->traits as $trait) {
            yield ['trait', $trait];
        }
    }

    /** @return array{string, InstallAnswer} */
    public static function decode(InstallRecordStream $stream): array
    {
        $record = $stream->take('answer', 14);
        [, $name, $path, $length, $digest, $placed] = $record;
        if (!\is_string($name) || $name === '' || !self::optionalText($path) || !self::fingerprint($length, $digest)) {
            throw new UnexpectedValueException('Invalid installation source.');
        }
        if ($placed !== ($path !== null) || (!$placed && $length !== null)) {
            throw new UnexpectedValueException('Inconsistent installation placement.');
        }
        $answer = self::declaration($stream, $record, $name, $length, $path);
        self::checkAncestry($answer);

        return [$name, new InstallAnswer($answer, $path, $length, $digest)];
    }

    /** @param list<mixed> $record */
    private static function declaration(InstallRecordStream $stream, array $record, string $name, ?int $length, ?string $path): ExternalSupertypes
    {
        [$spelling, $type, $parent, $declares, $alias, $reason, $interfaces, $traits] = \array_slice($record, 6);
        if (!self::optionalText($spelling) || !self::optionalText($parent) || !self::optionalText($reason)
            || !\is_bool($declares) || !\is_bool($alias)
        ) {
            throw new UnexpectedValueException('Invalid external declaration.');
        }
        $classType = self::classType($type, $name, $spelling, $length);
        $implemented = $stream->strings('interface', $interfaces);
        $used = $stream->strings('trait', $traits);
        try {
            return new ExternalSupertypes($path !== null, $spelling, $classType, $parent, $implemented, $used, $declares, $alias, $reason);
        } catch (InvalidArgumentException) {
            throw new UnexpectedValueException('Invalid external answer.');
        }
    }

    private static function checkAncestry(ExternalSupertypes $answer): void
    {
        if (($answer->classType !== ClassType::Class_ && $answer->parent !== null)
            || ($answer->aliasesTraitMethodAsToString && $answer->traits === [])
        ) {
            throw new UnexpectedValueException('Inconsistent external ancestry.');
        }
        if ($answer->classType === null && ($answer->declaresToString || $answer->interfaces !== [] || $answer->traits !== [])) {
            throw new UnexpectedValueException('Missing declaration for external ancestry.');
        }
    }

    private static function classType(mixed $type, string $name, ?string $spelling, ?int $length): ?ClassType
    {
        if ($type === null && $spelling === null) {
            return null;
        }
        if (!\is_string($type) || $spelling === null || $length === null || strcasecmp(ltrim($name, '\\'), $spelling) !== 0) {
            throw new UnexpectedValueException('Inconsistent external declaration identity.');
        }

        return ClassType::tryFrom($type) ?? throw new UnexpectedValueException('Invalid external declaration kind.');
    }

    /** @phpstan-assert-if-true string|null $value */
    private static function optionalText(mixed $value): bool
    {
        return $value === null || (\is_string($value) && $value !== '');
    }

    /**
     * @phpstan-assert-if-true int|null $length
     * @phpstan-assert-if-true string|null $digest
     */
    public static function fingerprint(mixed $length, mixed $digest): bool
    {
        return ($length === null && $digest === null)
            || (\is_int($length) && $length >= 0 && \is_string($digest) && preg_match('/\A[0-9a-f]{64}\z/', $digest) === 1);
    }
}
