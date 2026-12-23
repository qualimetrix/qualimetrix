<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Installation;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallAnswer;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use UnexpectedValueException;

/** Ordered installation answers, reference demands and Composer observations. */
final readonly class InstallRecords
{
    private function __construct(private InstallRecordStream $stream, private bool $configured, private bool $reusable) {}

    /** @return iterable<list<mixed>> */
    public static function encode(InstallEvidence $install): iterable
    {
        yield ['install', $install->configured, $install->reusable, \count($install->answers), \count($install->demands), \count($install->metadata)];
        foreach ($install->answers as $name => $answer) {
            foreach (InstallAnswerRecord::encode((string) $name, $answer) as $record) {
                yield $record;
            }
        }
        foreach ($install->demands as $question) {
            yield ['demand', $question];
        }
        foreach ($install->metadata as $kind => $facts) {
            foreach (InstallMetadataRecord::encode($kind, $facts) as $record) {
                yield $record;
            }
        }
    }

    /** @param iterable<mixed> $records */
    public static function decode(iterable $records, int $maxEntries, int $maxBytes): InstallEvidence
    {
        $stream = new InstallRecordStream($records, $maxEntries, $maxBytes);
        [, $configured, $reusable, $answers, $questions, $groups] = $stream->take('install', 6);
        if (!\is_bool($configured) || !\is_bool($reusable)) {
            throw new UnexpectedValueException('Invalid installation flags.');
        }
        $reader = new self($stream, $configured, $reusable);
        $reads = $reader->answers($stream->size($answers));
        $demands = $reader->demands($stream->size($questions), $reads);
        $metadata = $reader->metadata($stream->size($groups));
        $stream->finish();

        return new InstallEvidence($configured, $reads, $demands, $metadata, $reusable);
    }

    /** @return array<string, InstallAnswer> */
    private function answers(int $count): array
    {
        $answers = $sources = [];
        for ($i = 0; $i < $count; ++$i) {
            [$name, $read] = InstallAnswerRecord::decode($this->stream);
            if (isset($answers[$name])) {
                throw new UnexpectedValueException('Duplicate installation answer.');
            }
            if ($read->path !== null) {
                $this->checkSource($read, $sources[$read->path] ??= $read);
            }
            $answers[$name] = $read;
        }

        return $answers;
    }

    private function checkSource(InstallAnswer $read, InstallAnswer $first): void
    {
        if (!$this->configured || ($this->reusable && $read->digest === null)
            || $first->digest !== $read->digest || $first->length !== $read->length
        ) {
            throw new UnexpectedValueException('Inconsistent installation source.');
        }
    }

    /**
     * @param array<string, InstallAnswer> $answers
     *
     * @return list<bool|string>
     */
    private function demands(int $count, array $answers): array
    {
        $demands = [];
        for ($i = 0; $i < $count; ++$i) {
            [, $request] = $this->stream->take('demand', 2);
            if ($request !== $this->configured && !(\is_string($request) && isset($answers[$request]))) {
                throw new UnexpectedValueException('Unanswered installation demand.');
            }
            $demands[] = $request;
        }

        return $demands;
    }

    /** @return array<string, list<array<mixed>>> */
    private function metadata(int $groups): array
    {
        $metadata = [];
        for ($i = 0; $i < $groups; ++$i) {
            [, $kind, $count] = $this->stream->take('metadata', 3);
            if (!\is_string($kind) || isset($metadata[$kind]) || $this->stream->size($count) === 0) {
                throw new UnexpectedValueException('Invalid installation metadata group.');
            }
            for ($j = 0; $j < $count; ++$j) {
                $metadata[$kind][] = InstallMetadataRecord::decode($kind, $this->stream);
            }
        }
        $this->checkMetadata($metadata);

        return $metadata;
    }

    /** @param array<string, list<array<mixed>>> $metadata */
    private function checkMetadata(array $metadata): void
    {
        if (\count($metadata['project'] ?? []) > 1 || \count($metadata['roots'] ?? []) > 1
            || (isset($metadata['roots']) && $this->configured !== ($metadata['roots'][0] !== []))
        ) {
            throw new UnexpectedValueException('Inconsistent installation roots.');
        }
        if ($this->reusable && !self::supportsReuse($metadata)) {
            throw new UnexpectedValueException('Incomplete installation proof.');
        }
    }

    /** @param array<string, list<array<mixed>>> $metadata */
    private static function supportsReuse(array $metadata): bool
    {
        return isset($metadata['project'], $metadata['roots'], $metadata['discovery'])
            && array_intersect(['omissions', 'globs', 'skipped', 'unreadable'], array_keys($metadata)) === []
            && array_all($metadata['files'] ?? [], static fn(array $file): bool => $file[1] !== null);
    }
}
