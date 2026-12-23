<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Random\RandomException;

final readonly class RootState
{
    public const int MAX_BYTES = 512;

    private function __construct(
        public string $generation,
        public bool $frozen,
        public int $directory,
        public int $writers,
        public int $catalog,
    ) {
        $inodes = [$directory, $writers, $catalog];
        if (preg_match('/\A[0-9a-f]{32}\z/', $generation) !== 1
            || \in_array(0, $inodes, true)
            || \count(array_unique($inodes)) !== 3
        ) {
            throw new RootFailure(RootRefusal::Invalid);
        }
    }

    public static function active(int $directory, int $writers, int $catalog): self
    {
        try {
            $generation = bin2hex(random_bytes(16));
        } catch (RandomException $error) {
            throw new RootFailure(RootRefusal::Unavailable, $error);
        }

        return new self($generation, false, $directory, $writers, $catalog);
    }

    public static function decode(string $bytes): self
    {
        if (\strlen($bytes) > self::MAX_BYTES) {
            throw new RootFailure(RootRefusal::Invalid);
        }

        $lines = explode("\n", $bytes, 8);
        if (\count($lines) !== 8) {
            throw new RootFailure(RootRefusal::Invalid);
        }

        $state = new self($lines[2], $lines[1] === 'frozen', (int) $lines[3], (int) $lines[4], (int) $lines[5]);
        // Exact re-encoding also rejects integer overflow and alternate decimal spellings.
        if ($state->encode() !== $bytes) {
            throw new RootFailure(RootRefusal::Invalid);
        }

        return $state;
    }

    public function encode(): string
    {
        $variant = $this->frozen ? 'frozen' : 'active';
        $body = "qmx-history-v1+ledger2+slots8\n{$variant}\n{$this->generation}\n{$this->directory}\n{$this->writers}\n{$this->catalog}\n";

        return $body . hash('sha256', $body) . "\n";
    }
}
