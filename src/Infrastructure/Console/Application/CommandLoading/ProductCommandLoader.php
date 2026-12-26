<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Application\CommandLoading;

use Closure;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Infrastructure\Console\Baseline\ChannelRename\BaselineRenameChannelsCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Explanation\BaselineExplainCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateCommand;
use Qualimetrix\Infrastructure\Console\CacheLifecycle\CacheRunLifecycle;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\Console\Hook\HookInstallCommand;
use Qualimetrix\Infrastructure\Console\Hook\HookStatusCommand;
use Qualimetrix\Infrastructure\Console\Hook\HookUninstallCommand;
use Qualimetrix\Infrastructure\Console\Manual\ManCommand;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestCommand;
use Qualimetrix\Infrastructure\Console\RuleListing\RulesCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCreateCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotListCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotPruneCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotShowCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotCyclesCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotDependentsCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotDepsCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotEdgesCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph\SnapshotPathCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotConsumersCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotUnreachedCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\SnapshotDiffCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotAssignmentCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotExplainCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ExceptionInterface as DependencyInjectionException;
use Throwable;

/**
 * @qmx-threshold coupling.cbo 40 -- A single explicit lazy map keeps the full command family discoverable without container construction.
 */
final class ProductCommandLoader implements CommandLoaderInterface
{
    /** @var array<string, class-string<Command>> */
    public const array NAMES = [
        'check' => CheckCommand::class,
        'architecture:test-policy' => PolicyTestCommand::class,
        'baseline:generate' => BaselineGenerateCommand::class,
        'baseline:update' => BaselineUpdateCommand::class,
        'baseline:cleanup' => BaselineCleanupCommand::class,
        'baseline:explain' => BaselineExplainCommand::class,
        'baseline:rename-channels' => BaselineRenameChannelsCommand::class,
        'directives' => DirectivesCommand::class,
        'hook:install' => HookInstallCommand::class,
        'hook:uninstall' => HookUninstallCommand::class,
        'hook:status' => HookStatusCommand::class,
        'man' => ManCommand::class,
        'rules' => RulesCommand::class,
        'snapshot:create' => SnapshotCreateCommand::class,
        'snapshot:list' => SnapshotListCommand::class,
        'snapshot:prune' => SnapshotPruneCommand::class,
        'snapshot:show' => SnapshotShowCommand::class,
        'snapshot:diff' => SnapshotDiffCommand::class,
        'snapshot:export' => SnapshotExportCommand::class,
        'snapshot:graph:deps' => SnapshotDepsCommand::class,
        'snapshot:graph:dependents' => SnapshotDependentsCommand::class,
        'snapshot:graph:path' => SnapshotPathCommand::class,
        'snapshot:graph:consumers' => SnapshotConsumersCommand::class,
        'snapshot:graph:unreached' => SnapshotUnreachedCommand::class,
        'snapshot:graph:edges' => SnapshotEdgesCommand::class,
        'snapshot:graph:cycles' => SnapshotCyclesCommand::class,
        'snapshot:views:assignment' => SnapshotAssignmentCommand::class,
        'snapshot:views:explain' => SnapshotExplainCommand::class,
    ];

    private ?ContainerInterface $container = null;

    /** @param Closure(): ContainerInterface $containerFor */
    public function __construct(private readonly Closure $containerFor) {}

    public function has(string $name): bool
    {
        return isset(self::NAMES[$name]);
    }

    public function getNames(): array
    {
        return array_keys(self::NAMES);
    }

    /** @throws ContainerBuildFailure */
    public function get(string $name): Command
    {
        if (!$this->has($name)) {
            throw new CommandNotFoundException(\sprintf('Command "%s" does not exist.', $name));
        }

        try {
            $command = $this->container()->get(self::NAMES[$name]);
        } catch (DependencyInjectionException $failure) {
            if ($failure instanceof RefusalInterface || $failure instanceof EnvironmentFailureInterface) {
                throw $failure;
            }
            throw new ContainerBuildFailure($failure->getMessage(), 0, $failure);
        }

        if (!$command instanceof Command) {
            throw new ContainerBuildFailure(\sprintf('Service for command "%s" is not a command.', $name));
        }
        $pointer = ManCommand::pointerTo($name);
        if (!str_ends_with($command->getHelp(), $pointer)) {
            $command->setHelp(ltrim($command->getHelp() . "\n\n" . $pointer));
        }

        return $command;
    }

    public function manifestSnapshot(): ManifestSnapshotControlInterface
    {
        $snapshot = $this->container()->get(ManifestSnapshotControlInterface::class);
        if (!$snapshot instanceof ManifestSnapshotControlInterface) {
            throw new ContainerBuildFailure('The product container has no manifest snapshot control.');
        }

        return $snapshot;
    }

    public function finishInvocation(): void
    {
        if ($this->container === null) {
            return;
        }

        $runtime = $this->container->get(CacheRunLifecycle::class);
        if (!$runtime instanceof CacheRunLifecycle) {
            throw new ContainerBuildFailure('The product container has no cache lifecycle.');
        }
        $runtime->finishRun();
    }

    private function container(): ContainerInterface
    {
        if ($this->container !== null) {
            return $this->container;
        }

        try {
            return $this->container = ($this->containerFor)();
        } catch (Throwable $failure) {
            throw new ContainerBuildFailure($failure->getMessage(), 0, $failure);
        }
    }
}
