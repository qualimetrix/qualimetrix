<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerBootstrap;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerSettings;

/**
 * @implements Task<bool, mixed, mixed>
 */
final readonly class WorkerProbeTask implements Task
{
    public function __construct(private WorkerSettings $settings) {}

    public function run(Channel $channel, Cancellation $cancellation): bool
    {
        $cancellation->throwIfRequested();
        WorkerBootstrap::getFileProcessor($this->settings);
        return true;
    }
}
