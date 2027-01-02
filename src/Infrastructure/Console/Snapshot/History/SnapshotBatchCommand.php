<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\FixedQuestionCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @qmx-threshold coupling.instability 0.800001 -- This fixed-ID adapter connects the batch grammar and protected answer to the history session.
 */
#[AsCommand(name: 'snapshot:batch', description: 'Answer several questions about one exact snapshot offline')]
final class SnapshotBatchCommand extends FixedQuestionCommand
{
    protected function configure(): void
    {
        parent::configure();
        BatchInput::define($this->getDefinition());
        $this->setHelp($this->getHelp() . "\n\n" . <<<'HELP'
                Repeat --ask in the desired order. Examples:
                  --ask='["show"]'
                  --ask='["deps","App\\Order"]'
                  --ask='["metrics:show","declaration:class:App\\Order@src/Order.php"]'
                  --ask='["metrics:rank","complexity.wmc","class","min=30","consumers=default"]'

                deps follows one hop. Use a canonical subject for metrics:show.
                Ranking requires a metric key and level. Optionally add min=VALUE
                and, for class rankings, either consumers=VIEW or marked=VIEW.
                --limit applies to each question. All answers together must fit
                in 16 MiB including their final line feeds. A failure discards all answers.
                HELP);
    }

    protected function summary(InputInterface $input, OutputInterface $output, SnapshotRuntime $runtime): QueryAnswer
    {
        $batch = new BatchInput($input);
        $answers = new BatchAnswers($batch, $runtime->signal);

        return $this->session->questions($runtime, $batch->id, $answers->render(...));
    }
}
