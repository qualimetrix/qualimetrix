<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerFields;

/** A durable description of the original decision, without authority to execute it. */
final readonly class PublicationWork
{
    public WorkHeader $header;
    /** @var list<array{string, int}> */
    public array $files;
    /** @var list<string> */
    public array $directories;

    /**
     * @param array<mixed> $files
     * @param array<mixed> $directories
     */
    public function __construct(
        public string $phase,
        public string $publisher,
        public int $order,
        array $files,
        array $directories,
    ) {
        $this->header = new WorkHeader($phase, $publisher, $order, \count($files), \count($directories));
        if (!array_is_list($files) || !array_is_list($directories)) {
            throw new InvalidLedger();
        }
        $this->files = self::copyFiles($files);
        $keys = [];
        foreach ($directories as $directory) {
            $keys[] = LedgerFields::hex($directory);
        }
        $this->directories = $keys;
    }

    /**
     * @param list<mixed> $files
     *
     * @return list<array{string, int}>
     */
    private static function copyFiles(array $files): array
    {
        $copy = [];
        foreach ($files as $pair) {
            if (!\is_array($pair) || !array_is_list($pair) || \count($pair) !== 2) {
                throw new InvalidLedger();
            }
            $copy[] = [LedgerFields::hex($pair[0]), LedgerFields::number($pair[1])];
        }

        return $copy;
    }
}
