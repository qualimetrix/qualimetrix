<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\CheckScope;

use Closure;
use Qualimetrix\Analysis\Policy\Baseline\DocumentAccess\BaselineDocumentReader;
use Qualimetrix\Infrastructure\Console\Invocation\CliSelectorDecoder;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\RunSetup\Observation\ObservedConfiguration;
use Qualimetrix\Infrastructure\Git\GitScopeResolution;
use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusions;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionOptions;
use Symfony\Component\Console\Input\InputInterface;

/** @phpstan-import-type ProjectionConfirmation from ObservedConfiguration */
final readonly class FindingProjectionOptionsResolver
{
    public function __construct(private BaselineDocumentReader $documentReader) {}

    /** @param ProjectionConfirmation|null $confirmProjection */
    public function resolve(
        ConfiguredFindingExclusions $configuredExclusions,
        InputInterface $input,
        GitScopeResolution $scope,
        ?Closure $confirmProjection = null,
    ): FindingProjectionOptions {
        $cliExcludePaths = CommandLineSpelling::options($input, 'suppress-path');
        $cliExcludeNamespaces = CommandLineSpelling::options($input, 'suppress-namespace');
        [$exclusions, $firstLiteral] = self::exclusions($configuredExclusions, $cliExcludePaths, $cliExcludeNamespaces);

        $baselinePath = CommandLineSpelling::option($input, 'baseline');

        $options = new FindingProjectionOptions(
            baselineDocument: $baselinePath !== null && $baselinePath !== ''
                ? $this->documentReader->preflight($baselinePath)
                : null,
            exclusions: $exclusions,
            annotationSuppressionDisabled: (bool) $input->getOption('no-suppression-annotations'),
            gitScope: $scope->request,
        );
        $confirmProjection?->__invoke($input, $cliExcludePaths, $cliExcludeNamespaces, $scope->request, $firstLiteral);

        return $options;
    }

    /**
     * Release duplicate compiled selectors before the baseline document is loaded.
     *
     * @param list<string> $cliPaths
     * @param list<string> $cliNamespaces
     *
     * @return array{ConfiguredFindingExclusions, ?string}
     */
    private static function exclusions(ConfiguredFindingExclusions $configured, array $cliPaths, array $cliNamespaces): array
    {
        $decoder = new CliSelectorDecoder();
        $paths = array_map(static fn(string $value) => $decoder->decodePath($value, '--suppress-path'), $cliPaths);
        $namespaces = [];
        $firstLiteral = null;
        foreach ($cliNamespaces as $value) {
            $pattern = $decoder->decodeNamespace($value, '--suppress-namespace');
            $namespaces[] = $pattern;
            if ($firstLiteral === null && CliSelectorDecoder::isLiteralNamespace($pattern)) {
                $firstLiteral = $value;
            }
        }

        return [$configured->withCommandLine($paths, '--suppress-path', $namespaces, '--suppress-namespace'), $firstLiteral];
    }
}
