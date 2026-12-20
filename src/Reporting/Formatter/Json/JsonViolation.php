<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Json;

use JsonSerializable;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;

/** Project one row while the encoder visits it, without retaining every expanded record. */
final readonly class JsonViolation implements JsonSerializable
{
    public function __construct(
        private Finding $finding,
        private JsonFindingSection $section,
        private FormatterContext $context,
        private FileNamespaceIndex $fileNamespaces,
        private bool $changed,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $record = $this->section->formatFinding($this->finding, $this->context, $this->fileNamespaces);
        if ($this->changed) {
            $record['changed'] = true;
        }

        return $record;
    }
}
