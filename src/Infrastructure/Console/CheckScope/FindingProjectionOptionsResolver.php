<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\CheckScope;

use Qualimetrix\Analysis\Policy\Baseline\DocumentAccess\BaselineDocumentReader;
use Qualimetrix\Infrastructure\Console\Invocation\CliSelectorDecoder;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Git\GitScopeResolution;
use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusions;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionOptions;
use Symfony\Component\Console\Input\InputInterface;

final readonly class FindingProjectionOptionsResolver
{
    public function __construct(private BaselineDocumentReader $documentReader) {}

    public function resolve(
        ConfiguredFindingExclusions $configuredExclusions,
        InputInterface $input,
        GitScopeResolution $scope,
    ): FindingProjectionOptions {
        $cliExcludePaths = CommandLineSpelling::options($input, 'suppress-path');
        $cliExcludeNamespaces = CommandLineSpelling::options($input, 'suppress-namespace');
        $decoder = new CliSelectorDecoder();
        $exclusions = $configuredExclusions->withCommandLine(
            array_map(fn(string $value) => $decoder->decodePath($value, '--suppress-path'), $cliExcludePaths),
            '--suppress-path',
            array_map(fn(string $value) => $decoder->decodeNamespace($value, '--suppress-namespace'), $cliExcludeNamespaces),
            '--suppress-namespace',
        );

        $baselinePath = CommandLineSpelling::option($input, 'baseline');

        return new FindingProjectionOptions(
            baselineDocument: $baselinePath !== null && $baselinePath !== ''
                ? $this->documentReader->preflight($baselinePath)
                : null,
            exclusions: $exclusions,
            annotationSuppressionDisabled: (bool) $input->getOption('no-suppression-annotations'),
            gitScope: $scope->request,
        );
    }
}
