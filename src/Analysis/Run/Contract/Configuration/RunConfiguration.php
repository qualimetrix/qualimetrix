<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Configuration;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Pattern\PathPattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use Qualimetrix\Core\Pattern\SelectorKind;

/** Immutable execution input; the coverage verdict is derived from the measured paths. */
final class RunConfiguration
{
    /** @var array<string, SourceVersionInterface> */
    public private(set) array $sourceVersions = [];

    /** @var list<AbsolutePath> */
    public readonly array $paths;

    public readonly bool $coversProjectScope;

    /**
     * @param list<PathPattern> $pathExcludes
     * @param list<AuthoredExclude> $authoredPathExcludes
     * @param bool $hasLiteralNamespaceSuppression whether a literal namespace suppression or limit will ask what removed code declares
     */
    public function __construct(
        public readonly array $pathExcludes,
        public readonly AbsolutePath $projectRoot,
        public readonly GeneratedFilePolicy $generatedFilePolicy,
        public readonly ProjectScopeMeasurement $projectScope,
        public readonly array $authoredPathExcludes,
        public readonly AutoloadDevPolicy $autoloadDevPolicy,
        public readonly bool $hasLiteralNamespaceSuppression = false,
    ) {
        $sameRoot = $projectRoot->equals($projectScope->universe->projectRoot);
        foreach ($projectScope->universe->pathResolutions as $resolution) {
            $sameRoot = $sameRoot || ($projectRoot->equals($resolution['written']) && $projectScope->universe->projectRoot->equals($resolution['path']));
        }
        if (!$sameRoot) {
            throw new LogicException('Run configuration requires the measured project root or a captured alias of it');
        }

        $this->paths = $projectScope->paths;
        $this->coversProjectScope = $projectScope->state()->coversProjectScope();
    }

    /** @param array<string, SourceVersionInterface> $sourceVersions */
    public function withSourceVersions(array $sourceVersions): self
    {
        if ($sourceVersions === $this->sourceVersions) {
            return $this;
        }
        $copy = clone $this;
        $copy->sourceVersions = $sourceVersions;

        return $copy;
    }

    /**
     * Counts namespace suppression values the invocation adds beside the
     * document, such as `--suppress-namespace`, so that a literal one funds
     * the removed-code survey as a configured one does.
     *
     * @param list<SelectorDefinition> $namespaceSelectors
     */
    public function withNamespaceSuppressionValues(array $namespaceSelectors): self
    {
        foreach ($namespaceSelectors as $selector) {
            if ($selector->kind !== SelectorKind::Regex) {
                return $this->withScopeAndSuppression($this->projectScope, true);
            }
        }

        return $this;
    }

    public function withProjectScope(ProjectScopeMeasurement $measurement): self
    {
        return $this->withScopeAndSuppression($measurement, $this->hasLiteralNamespaceSuppression);
    }

    private function withScopeAndSuppression(ProjectScopeMeasurement $measurement, bool $hasLiteralNamespaceSuppression): self
    {
        return (new self(
            pathExcludes: $this->pathExcludes,
            projectRoot: $this->projectRoot,
            generatedFilePolicy: $this->generatedFilePolicy,
            projectScope: $measurement,
            authoredPathExcludes: $this->authoredPathExcludes,
            autoloadDevPolicy: $this->autoloadDevPolicy,
            hasLiteralNamespaceSuppression: $hasLiteralNamespaceSuppression,
        ))->withSourceVersions($this->sourceVersions);
    }
}
