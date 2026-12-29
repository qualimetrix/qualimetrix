<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCommand;

/** @extends SnapshotCommand<QueryAnswer> */
abstract class FixedQuestionCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addHistoryOptions();
    }
}
