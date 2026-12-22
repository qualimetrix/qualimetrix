<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\Observation;

use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Infrastructure\Console\Invocation\CliSelectorDecoder;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Input\InputInterface;

/** One reset and one successful configuration of the requested invocation. */
final class ObservedConfiguration
{
    private bool $reset = false;
    private bool $invalid = false;
    private ?RunConfiguration $configured = null;
    private ?ResolvedArchitecturePolicyInterface $policy = null;
    private ?string $fingerprint = null;
    /** @var array{paths: list<string>, namespaces: list<string>} */
    private array $suppressions = ['paths' => [], 'namespaces' => []];

    public function __construct(private readonly InputInterface $input) {}

    public function reset(): void
    {
        $this->invalid = $this->invalid || $this->reset;
        $this->reset = true;
    }

    public function invalidate(): void
    {
        $this->invalid = true;
    }

    public function bind(ConfigurationDocument $document, RunConfiguration $run, InputInterface $input, ?ResolvedArchitecturePolicyInterface $policy): void
    {
        if ($policy === null || !$this->reset || $this->configured !== null || $input !== $this->input
            || (CommandLineSpelling::option($input, 'report') ?? '') !== ''
        ) {
            $this->invalid = true;

            return;
        }
        $this->configured = $run;
        $this->policy = $policy;
        $this->fingerprint = $document->observationFingerprint();
        $this->suppressions = [
            'paths' => CommandLineSpelling::options($input, 'suppress-path'),
            'namespaces' => CommandLineSpelling::options($input, 'suppress-namespace'),
        ];
    }

    public function matchesPolicy(object $policy): bool
    {
        return $policy instanceof AssignmentCaptureInterface && $this->policy !== null && $policy->usesConfiguration($this->policy);
    }

    /** @return array{string, array{paths: list<string>, namespaces: list<string>}}|null */
    public function identity(RunConfiguration $effective): ?array
    {
        $run = $this->configured;
        if ($this->invalid || $this->fingerprint === null || $run === null || !self::sameInputs($effective, $run)) {
            return null;
        }
        $decoder = new CliSelectorDecoder();
        $expected = $run->withNamespaceSuppressionValues(array_map(
            static fn(string $value) => $decoder->decodeNamespace($value, '--suppress-namespace')->definition,
            $this->suppressions['namespaces'],
        ));

        return $effective->hasLiteralNamespaceSuppression === $expected->hasLiteralNamespaceSuppression
            ? [$this->fingerprint, $this->suppressions] : null;
    }

    private static function sameInputs(RunConfiguration $effective, RunConfiguration $run): bool
    {
        return $effective->sourceVersions === [] && $effective->projectScope === $run->projectScope
            && $effective->projectRoot === $run->projectRoot && $effective->pathExcludes === $run->pathExcludes
            && $effective->authoredPathExcludes === $run->authoredPathExcludes
            && $effective->generatedFilePolicy === $run->generatedFilePolicy && $effective->autoloadDevPolicy === $run->autoloadDevPolicy;
    }
}
