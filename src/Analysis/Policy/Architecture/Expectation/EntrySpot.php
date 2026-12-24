<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;

/** The place in an expectation file a refusal names. */
final readonly class EntrySpot
{
    public function __construct(private string $source, public int $entry) {}

    public function refusal(?string $key, string $problem): ConfigurationRefusal
    {
        return ConfigurationRefusal::aboutConfigFileDocument(
            $this->source,
            \sprintf('%s [%d]%s: %s', $this->source, $this->entry, $key === null ? '' : '.' . $key, $problem),
        );
    }

    public function text(mixed $written, string $key): string
    {
        return \is_string($written) && trim($written) !== '' ? trim($written) : throw $this->refusal($key, 'write a nonempty string.');
    }
}
