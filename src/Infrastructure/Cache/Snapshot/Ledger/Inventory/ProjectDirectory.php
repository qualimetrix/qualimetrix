<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

final readonly class ProjectDirectory
{
    public string $key;
    public ?int $inode;

    public function __construct(mixed $key, mixed $inode)
    {
        $this->key = LedgerFields::hex($key);
        $this->inode = $inode === null ? null : LedgerFields::inode($inode);
    }
}
