<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionChecks;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionEvidence;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Observation\SelectionScope;

/** One preparation invocation. Never retain the files or the movement replay ledger. */
final class SelectionReconciliation
{
    private ?SelectionEvidence $selection = null;
    private readonly SelectionScope $scope;

    /** @var array{maxEntries:int, maxBytes:int}|null */
    private readonly ?array $limits;

    public function __construct(private readonly RunConfiguration $run, ?ObservedPreparation $observation = null)
    {
        $this->limits = $observation?->graphLimits;
        $this->scope = new SelectionScope($run, $this->limits);
    }

    public function discover(ProjectFilesInterface $files): DiscoveredProjectFiles
    {
        $pair = $this->scope->discover($files);
        if ($pair instanceof DiscoveredProjectFiles) {
            return $pair;
        }
        $this->selection = $pair->evidence;

        return $pair->files;
    }

    public function canCollect(DiscoveryResult $result): bool
    {
        return $this->limits === null || ($this->selection !== null && self::fits($result, ...$this->limits));
    }

    /**
     * Prepay a full attempt before requesting slots. A retry replaces the
     * survivor list; its rows plus all earlier removals fit the same envelope.
     */
    private static function fits(DiscoveryResult $discovery, int $maxEntries, int $maxBytes): bool
    {
        // Request, slot, binding, proof, outcome, reply and reconciliation
        // indexes, including rejected rows, inspection and final ordering.
        if (\count($discovery->eligiblePaths) > intdiv($maxEntries, 16)
            || \count($discovery->eligiblePaths) !== \count($discovery->publishedByInput)) {
            return false;
        }
        foreach ($discovery->publishedByInput as $input => $published) {
            // Coordinator and reply physical routes can differ from lexical
            // inputs. Reserve the platform bound, correlation and SHA-256.
            $fixed = 4 * \PHP_MAXPATHLEN + 2 * (16 + 64);
            if ($fixed > $maxBytes) {
                return false;
            }
            $maxBytes -= $fixed;
            foreach ([[$input, 4], [$published->value(), 8]] as [$value, $copies]) {
                $length = \strlen($value);
                if ($length > intdiv($maxBytes, $copies)) {
                    return false;
                }
                $maxBytes -= $length * $copies;
            }
        }

        return true;
    }

    public function finish(DiscoveryResult $result, ?CollectionEvidence $collection): PreparedSelection|CollectionEvidence|null
    {
        $selection = $this->selection;
        $this->selection = null;
        if ($selection === null) {
            return $collection;
        }
        $problem = $selection->problem;
        if (!$this->scope->confirmed()) {
            if ($this->limits !== null) {
                return null;
            }
            $problem ??= 'changed-configuration';
        }
        $names = [];
        foreach ($result->skippedFailures as $failure) {
            $names[] = $failure->path->value();
        }
        $problem ??= (new SelectionChecks())->recheck($selection, $this->run->projectRoot, $this->run->paths, $names);

        return PreparedSelection::reconcile($this->run->generatedFilePolicy, $selection, $result, $collection, $problem);
    }
}
