<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Metrics;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final readonly class MetricInput
{
    public string $id;
    public int $limit;

    public function __construct(private InputInterface $input)
    {
        $this->id = $this->requiredOption('snapshot');
        $this->limit = (int) $input->getOption('limit');
    }

    public static function snapshotOption(): InputOption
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
            'level' => $this->requiredOption('level'),
            'minimum' => CommandLineSpelling::option($this->input, 'min'),
            'consumers' => CommandLineSpelling::option($this->input, 'consumers'),
            'marked' => CommandLineSpelling::option($this->input, 'marked'),
        ];
    }

    private function requiredOption(string $name): string
    {
        $value = CommandLineSpelling::option($this->input, $name);
        if ($value === null || trim($value) === '') {
            throw ConfigurationRefusal::aboutCommandLineInput('--' . $name, 'Expected a non-empty value for --' . $name . '.');
        }

        return $value;
    }
}
