<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Export\Document;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\GraphExport\GraphExportInput;
use Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\AnalysisReportCommandDefinition;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Reporting\GraphProjection\Contract\GraphExportFormat;
use Qualimetrix\Reporting\GraphProjection\Contract\GraphProjectionRequest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final readonly class ExportInput
{
    private function __construct(
        public ?string $id,
        public string $format,
        public int $limit,
        public ?GraphProjectionRequest $dot,
        public ?string $destination,
        public ?string $cache,
    ) {}

    public static function configure(Command $command): void
    {
        AnalysisReportCommandDefinition::addOptions($command);
        AnalysisReportCommandDefinition::addCacheOptions($command);
        AnalysisReportCommandDefinition::addWorkersOption($command);
        $definition = $command->getDefinition();
        $options = $definition->getOptions();
        $options['format'] = new InputOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: text (preview), json or dot (complete)', 'text');
        $definition->setOptions($options);
        $command->addArgument('id', InputArgument::OPTIONAL, 'Full snapshot ID for an offline read')
            ->addOption('path', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Live analysis path (repeatable)')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Hash every source when checking freshness')
            ->addOption('no-refresh', null, InputOption::VALUE_NONE, 'Refuse missing or stale snapshots without rebuilding')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum entries per list in text previews', '50')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Output file (default: stdout)')
            ->setHelp("Direction, clusters and namespace filters apply only to DOT.\n\n" . ProductIdentity::pointerText());
        GraphExportInput::addDotOptions($command);
    }

    public static function read(InputInterface $input): self
    {
        $id = CommandLineSpelling::argument($input, 'id');
        if ($id !== null) {
            self::checkFixed($input, $id);
        }
        $limit = CommandLineSpelling::option($input, 'limit');
        if ((string) (int) $limit !== $limit || (int) $limit < 1) {
            throw ConfigurationRefusal::aboutCommandLineInput('--limit', 'Expected a positive integer for --limit.');
        }
        $format = CommandLineSpelling::option($input, 'format');
        if (!\in_array($format, ['text', 'json', 'dot'], true)) {
            throw ConfigurationRefusal::aboutCommandLineInput('--format', 'Expected --format=text, --format=json or --format=dot.');
        }

        $cache = CommandLineSpelling::option($input, 'cache-dir');
        if ($cache !== null && (trim($cache) === '' || str_contains($cache, "\0"))) {
            throw ConfigurationRefusal::aboutCommandLineInput('--cache-dir', 'Expected a non-empty cache directory.');
        }

        return new self($id, $format, (int) $limit, self::projection($input, $format), CommandLineSpelling::option($input, 'output'), $cache);
    }

    private static function checkFixed(InputInterface $input, string $id): void
    {
        if (trim($id) === '') {
            throw ConfigurationRefusal::aboutCommandLineInput('id', 'Expected a full snapshot ID.');
        }
        if (CommandLineSpelling::options($input, 'path') !== []) {
            throw ConfigurationRefusal::aboutCommandLineInput('--path', 'A fixed snapshot cannot use live paths.');
        }
        foreach (['verify', 'no-refresh', 'config', 'preset', 'workers', 'no-cache'] as $name) {
            if (!\in_array($input->getOption($name), [false, null, []], true)) {
                throw ConfigurationRefusal::aboutCommandLineInput('--' . $name, 'A fixed snapshot cannot use live analysis options.');
            }
        }
    }

    private static function projection(InputInterface $input, string $format): ?GraphProjectionRequest
    {
        if ($format === 'dot') {
            return (new GraphExportInput())->projectionRequest($input, GraphExportFormat::Dot, GraphExportInput::direction($input));
        }
        foreach (['direction', 'no-clusters', 'namespace', 'exclude-namespace'] as $name) {
            if (!\in_array($input->getOption($name), [false, null, []], true)) {
                throw ConfigurationRefusal::aboutCommandLineInput('--' . $name, 'Graph projection options require --format=dot.');
            }
        }

        return null;
    }
}
