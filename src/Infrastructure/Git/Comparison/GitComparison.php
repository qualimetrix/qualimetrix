<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\ChangeListing\ChangedFile;
use Qualimetrix\Infrastructure\Git\ChangeListing\NameStatusRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\GitReportOptions;
use Qualimetrix\Reporting\FindingProjection\Contract\GitScopeRequest;

/**
 * One report's frozen listing, optional movement observation and proved patch candidates.
 *
 * @qmx-threshold coupling.instability 0.800001 -- This snapshot joins the listing, movement pairs and line evidence under one endpoint identity. Separate captures could observe different revisions.
 */
final readonly class GitComparison
{
    /**
     * @param list<ChangedFile> $files
     * @param list<DiffRecord>|null $movement Null if unrequested or unavailable.
     * @param array<string, DiffRecord> $sites Indexed by repository-relative right path.
     */
    public function __construct(
        public AbsolutePath $root,
        public DiffEndpoints $endpoints,
        public array $files,
        public ?array $movement,
        public array $sites,
        private GitReportOptions $options,
    ) {}

    /**
     * @param list<ChangedFile> $files
     * @param list<NameStatusRecord> $listing
     */
    public static function capture(
        DiffObservation $observation,
        AbsolutePath $projectRoot,
        array $files,
        array $listing,
        GitReportOptions $options,
        LoggerInterface $logger,
    ): self {
        $root = $observation->root;
        $endpoints = $observation->endpoints;
        if (!$options->movement && !$options->lines) {
            return new self($root, $endpoints, $files, null, [], $options);
        }

        $paths = ChangedPaths::listed($listing);
        $pairs = $options->movement ? MovementPairs::read($paths, $observation) : null;
        $sites = $options->lines
            ? SiteCandidates::read($paths->forLines($files, $root, $projectRoot), $observation, $pairs, $logger)
            : [];

        return new self($root, $endpoints, $files, $pairs, $sites, $options);
    }

    public function request(AbsolutePath $projectRoot, ?MovementRequest $movement = null): GitScopeRequest
    {
        $paths = [];
        $candidates = [];
        foreach ($this->files as $file) {
            if ($file->isDeleted() || !$file->isPhp()) {
                continue;
            }
            $path = $file->path->value();
            $paths[$path] = $file->path;
            $site = $this->site($file, $projectRoot);
            if ($site?->right?->id !== null && $site->addedLines !== null) {
                $candidates[$path] = ['version' => $site->right->id, 'lines' => $site->addedLines];
            }
        }

        return new GitScopeRequest(
            $this->endpoints->scope,
            $projectRoot,
            $this->options->includeParentNamespaces,
            array_values($paths),
            $candidates,
            movement: $movement,
        );
    }

    private function site(ChangedFile $file, AbsolutePath $projectRoot): ?DiffRecord
    {
        if ($this->sites === []) {
            return null;
        }

        $name = $file->repositoryName($this->root, $projectRoot);

        return $name === null ? null : ($this->sites[$name] ?? null);
    }
}
