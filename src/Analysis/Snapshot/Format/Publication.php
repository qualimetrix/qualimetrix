<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use TypeError;
use UnexpectedValueException;

/** The stable part of the last line can be checked without decoding the payload. */
final readonly class Publication
{
    private const string DIGEST = '/\A[0-9a-f]{64}\z/';

    public function __construct(
        public string $project,
        public string $scope,
        public string $build,
        public string $id,
        public int $created,
        public HistoryCategory $category,
        public ?string $pin,
    ) {
        foreach ([$project, $scope, $build] as $digest) {
            if (preg_match(self::DIGEST, $digest) !== 1) {
                throw new UnexpectedValueException('Invalid snapshot fingerprint.');
            }
        }
        if ($created < 0 || !self::validId($id) || !str_starts_with($id, self::minute($created))) {
            throw new UnexpectedValueException('Invalid snapshot identity.');
        }
        if (($category === HistoryCategory::Pin) !== ($pin !== null)
            || ($pin !== null && preg_match('/\A[^\x00-\x1f\x7f]{1,128}\z/u', $pin) !== 1)
        ) {
            throw new UnexpectedValueException('Invalid snapshot pin.');
        }
    }

    public static function validId(string $id): bool
    {
        return preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}-[0-9]{2}Z-[0-9a-f]{12}-[0-9a-f]{32}\z/', $id) === 1;
    }

    public static function newId(int $created, string $scope, string $rosterDigest): string
    {
        return self::minute($created) . '-' . substr(hash('sha256', $scope . $rosterDigest), 0, 12) . '-' . bin2hex(random_bytes(16));
    }

    private static function minute(int $timestamp): string
    {
        return gmdate('Y-m-d\TH-i\Z', $timestamp);
    }

    /** Order is allocated under the project lock, after the last line has been sealed. */
    public function suffix(): string
    {
        return $this->scope . '-' . $this->build . '-' . $this->category->name . '-' . $this->id . '.qmx';
    }

    /** Read from the filename alone, before any record. The trailer must still agree with it. */
    public static function buildOf(string $suffix): ?string
    {
        return explode('-', $suffix, 3)[1] ?? null;
    }

    public function terminal(string $bodyDigest): string
    {
        $fields = ['end', $this->project, $this->scope, $this->build, $this->id, $this->created, $this->category->name, $this->pin, $bodyDigest];

        return RecordLine::encode([...$fields, hash('sha256', RecordLine::encode($fields))]);
    }

    /** A null digest verifies terminal metadata only, for maintenance and fixed questions. */
    public static function read(string $line, ?string $bodyDigest): self
    {
        $row = RecordLine::decode($line);
        if (\count($row) !== 10 || $row[0] !== 'end' || !\is_string($row[8]) || preg_match(self::DIGEST, $row[8]) !== 1
            || ($bodyDigest !== null && $row[8] !== $bodyDigest)
        ) {
            throw new UnexpectedValueException('Invalid snapshot trailer or payload digest.');
        }
        try {
            $publication = new self($row[1], $row[2], $row[3], $row[4], $row[5], self::category($row[6]), $row[7]);
        } catch (TypeError) {
            throw new UnexpectedValueException('Invalid snapshot metadata.');
        }
        if ($publication->terminal($row[8]) !== $line) {
            throw new UnexpectedValueException('Snapshot metadata checksum mismatch.');
        }

        return $publication;
    }

    private static function category(string $name): HistoryCategory
    {
        foreach (HistoryCategory::cases() as $category) {
            if ($category->name === $name) {
                return $category;
            }
        }

        throw new UnexpectedValueException('Unknown snapshot category.');
    }
}
