<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use InvalidArgumentException;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final readonly class MetricInput
{
    public string $id;
    public int $limit;

    public function __construct(private InputInterface $input)
    {
        $this->id = CommandLineSpelling::option($input, 'snapshot') ?? throw new InvalidArgumentException('A full --snapshot=ID is required.');
        $this->limit = (int) $input->getOption('limit');
    }

    public static function show(InputDefinition $definition): void
    {
        $definition->addOption(self::snapshotOption());
        $definition->addArgument(new InputArgument('subject', InputArgument::REQUIRED, 'Canonical subject from a metrics report or ranking'));
    }

    public static function rank(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('metric', InputArgument::REQUIRED, 'Exact metric key'));
        $definition->addOptions([
            self::snapshotOption(),
            new InputOption('level', null, InputOption::VALUE_REQUIRED, 'Required: project, namespace, file, class, method or function'),
            new InputOption('min', null, InputOption::VALUE_REQUIRED, 'Inclusive minimum recorded value'),
            new InputOption('consumers', null, InputOption::VALUE_REQUIRED, 'Rank class declarations by distinct other consumer layers in this view'),
            new InputOption('marked', null, InputOption::VALUE_REQUIRED, 'Limit class declarations to sources of marked sites in this view (excludes --consumers)'),
        ]);
    }

    private static function snapshotOption(): InputOption
    {
        return new InputOption('snapshot', null, InputOption::VALUE_REQUIRED, 'Required: full snapshot ID to read offline');
    }

    public function subject(): string
    {
        return CommandLineSpelling::requiredArgument($this->input, 'subject');
    }

    /** @return array{key:string, level:string, minimum:?string, consumers:?string, marked:?string} */
    public function criteria(): array
    {
        return [
            'key' => CommandLineSpelling::requiredArgument($this->input, 'metric'),
            'level' => CommandLineSpelling::option($this->input, 'level')
                ?? throw new InvalidArgumentException('--level is required: project, namespace, file, class, method or function.'),
            'minimum' => CommandLineSpelling::option($this->input, 'min'),
            'consumers' => CommandLineSpelling::option($this->input, 'consumers'),
            'marked' => CommandLineSpelling::option($this->input, 'marked'),
        ];
    }
}
