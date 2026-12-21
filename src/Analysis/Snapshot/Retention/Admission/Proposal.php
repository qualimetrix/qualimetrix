<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission;

use InvalidArgumentException;

final readonly class Proposal
{
    public function __construct(public string $project, public Record $record)
    {
        if ($project === '') {
            throw new InvalidArgumentException('Snapshot publication requires a project key.');
        }
    }
}
