<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph;

use Override;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:graph:cycles', description: 'Show cyclic components of classes, or of groups with the links between them')]
final class SnapshotCyclesCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addOption('level', null, InputOption::VALUE_REQUIRED, 'class, view:name or namespace:N', 'class');
        $this->addOption('propose-cut', null, InputOption::VALUE_REQUIRED, 'Propose links to remove for the cycle containing this group (view or namespace level)');
    }

    #[Override]
    protected function validateQuestion(array $arguments): void
    {
        $member = $arguments['proposeCut'] ?? null;
        if ($member !== null && ($arguments['level'] === 'class' || trim($member) === '')) {
            throw ConfigurationRefusal::aboutCommandLineInput('--propose-cut', 'Use --propose-cut=GROUP with --level=view:NAME or --level=namespace:N.');
        }
    }

    protected function lines(array $answer): iterable
    {
        return GraphText::cycles($answer);
    }
}
