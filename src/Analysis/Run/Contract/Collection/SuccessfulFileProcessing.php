<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionOwner;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Serializable facts produced by successful processing of one file. */
final readonly class SuccessfulFileProcessing
{
    /**
     * @param list<CallableWithMetrics> $callableMetrics
     * @param list<ClassLikeDeclaration> $classLikeDeclarations
     * @param array<string, array{subject: MetricSubject, metrics: MetricBag, line: int, start: int}> $classMetrics
     * @param array<string, array{symbolPath: SymbolPath, metrics: MetricBag, line: int}> $namespaceMetrics
     * @param list<Dependency> $dependencies
     * @param list<Suppression> $suppressions
     * @param list<ThresholdOverride> $thresholdOverrides
     * @param list<ThresholdDiagnostic> $thresholdDiagnostics
     *
      * @qmx-threshold code-smell.long-parameter-list 10 -- Metrics, declaration identities and directives originate in one successful file collection and must be attributed to that same file.
     */
    public function __construct(
        public MetricBag $fileBag,
        public array $classLikeDeclarations,
        public array $callableMetrics = [],
        public array $classMetrics = [],
        public array $namespaceMetrics = [],
        public array $dependencies = [],
        public array $suppressions = [],
        public array $thresholdOverrides = [],
        public array $thresholdDiagnostics = [],
    ) {}

    public function assertMode(CollectionMode $mode, RelativePath $path): void
    {
        $expected = [];
        if ($mode === CollectionMode::Declarations) {
            foreach (TraitCompositionOwner::cases() as $owner) {
                $expected[] = ['owner' => $owner->value, 'file' => $path->value()];
            }
        }
        if ($this->fileBag->entries(TraitCompositionOwner::FILE_COMPLETION) !== $expected) {
            throw new LogicException('Incomplete collection evidence for ' . $path->value());
        }
        if ($mode === CollectionMode::Declarations) {
            $this->verifyDeclarations($path);
        }
    }

    private function verifyDeclarations(RelativePath $path): void
    {
        $roster = [];
        foreach ($this->classLikeDeclarations as $class) {
            $key = MetricSubject::declaration($class->declaration)->toCanonical();
            if (!$class->declaration->file->equals($path) || isset($roster[$key]) || !isset($this->classMetrics[$key]) || $this->classMetrics[$key]['subject']->toCanonical() !== $key) {
                throw new LogicException("Invalid declaration evidence: $key");
            }
            $roster[$key] = true;
        }
        if (\count($roster) !== \count($this->classMetrics) || $this->callableMetrics !== []) {
            throw new LogicException('Unexpected declaration evidence for ' . $path->value());
        }
    }
}
