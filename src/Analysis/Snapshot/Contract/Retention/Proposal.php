<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Record;

final readonly class Proposal
{
    public function __construct(public string $project, public Record $record)
    {
        if ($project === '') {
            throw new InvalidArgumentException('Snapshot publication requires a project key.');
        }
    }
}
