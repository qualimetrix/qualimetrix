<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\GraphExport;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Core\Pattern\NamespacePattern;
use Qualimetrix\Infrastructure\Console\Invocation\CliSelectorDecoder;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Reporting\GraphProjection\Contract\DependencyGraphProjectionInterface;
use Qualimetrix\Reporting\GraphProjection\Contract\GraphDirection;
use Qualimetrix\Reporting\GraphProjection\Contract\GraphExportFormat;
use Qualimetrix\Reporting\GraphProjection\Contract\GraphProjectionRequest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Defines graph-export input and judges its projection selectors.
 *
 * @qmx-threshold coupling.instability 0.857143 -- DOT selectors bind the console spellings to the graph projection vocabulary.
 */
final readonly class GraphExportInput
{
    public function __construct(private readonly CliSelectorDecoder $selectorDecoder = new CliSelectorDecoder()) {}

    public static function addDotOptions(Command $command): void
    {
        $command->addOption(
            'direction',
            null,
            InputOption::VALUE_REQUIRED,
            \sprintf(
                'Graph direction (%s)',
                implode(', ', array_map(static fn(GraphDirection $direction): string => $direction->value, GraphDirection::cases())),
            ),
        )
            ->addOption(
                'no-clusters',
                null,
                InputOption::VALUE_NONE,
                'Do not group by namespace',
            )
            ->addOption(
                'namespace',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Include only these namespaces (a value matching no analyzed class is refused with exit code 3)',
            )
            ->addOption(
                'exclude-namespace',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Exclude these namespaces (a value matching no analyzed class is refused with exit code 3)',
            );
    }

    public static function direction(InputInterface $input): GraphDirection
    {
        return self::resolveDirection(CommandLineSpelling::option($input, 'direction') ?? GraphDirection::LR->value);
    }

    /** @throws ConfigurationRefusal */
    private static function resolveDirection(string $rawDirection): GraphDirection
    {
        $direction = GraphDirection::tryFrom($rawDirection);
        if ($direction === null) {
            throw ConfigurationRefusal::aboutCommandLineInput(
                '--direction',
                \sprintf(
                    'Unknown direction "%s". Supported directions: %s.',
                    $rawDirection,
                    implode(', ', array_map(static fn(GraphDirection $d): string => $d->value, GraphDirection::cases())),
                ),
            );
        }

        return $direction;
    }

    public function projectionRequest(InputInterface $input, GraphExportFormat $format, GraphDirection $direction): GraphProjectionRequest
    {
        $includeNamespaces = CommandLineSpelling::options($input, 'namespace');
        $excludeNamespaces = CommandLineSpelling::options($input, 'exclude-namespace');

        return new GraphProjectionRequest(
            format: $format,
            direction: $direction,
            groupByNamespace: $input->getOption('no-clusters') !== true,
            includeNamespaces: $includeNamespaces !== [] ? array_values(array_map(
                fn(string $value): NamespacePattern => $this->selectorDecoder->decodeNamespace($value, '--namespace'),
                $includeNamespaces,
            )) : null,
            excludeNamespaces: array_values(array_map(
                fn(string $value): NamespacePattern => $this->selectorDecoder->decodeNamespace($value, '--exclude-namespace'),
                $excludeNamespaces,
            )),
        );
    }

    /** @throws ConfigurationRefusal */
    public static function assertGraphFiltersBind(DependencyGraphProjectionInterface $projection, DependencyGraphInterface $graph, GraphProjectionRequest $request): void
    {
        $unbound = $projection->unboundIncludeNamespaces($graph, $request);
        if ($unbound !== []) {
            throw ConfigurationRefusal::aboutCommandLineInput(
                '--namespace',
                \sprintf(
                    'No analyzed class belongs to %s: %s.',
                    \count($unbound) === 1 ? 'namespace' : 'namespaces',
                    implode(', ', array_map(static fn(string $namespace): string => '"' . $namespace . '"', $unbound)),
                ),
            );
        }

        $unboundExcludes = $projection->unboundExcludeNamespaces($graph, $request);
        if ($unboundExcludes === []) {
            return;
        }

        $written = implode(', ', array_map(
            static fn(array $entry): string => '"' . $entry['selector'] . '"',
            $unboundExcludes,
        ));
        $suggestions = array_values(array_filter(array_map(
            static fn(array $entry): ?string => $entry['suggestion'] === null
                ? null
                : \sprintf('For "%s", did you mean "%s"?', $entry['selector'], $entry['suggestion']),
            $unboundExcludes,
        )));

        throw ConfigurationRefusal::aboutCommandLineInput(
            '--exclude-namespace',
            \sprintf(
                'No analyzed class belongs to excluded %s: %s.%s',
                \count($unboundExcludes) === 1 ? 'namespace' : 'namespaces',
                $written,
                $suggestions === [] ? '' : ' ' . implode(' ', $suggestions),
            ),
        );
    }
}
