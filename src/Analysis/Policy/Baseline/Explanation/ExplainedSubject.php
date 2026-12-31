<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\Explanation;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;

use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertBaselineEntry;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * What a run knows about the symbol `bin/qmx baseline:explain` was asked
 * about: which identities are worth reporting on, and which typed subject
 * and location the run measured for it.
 *
 * This is the question asked *before* an explanation can be built, and it is
 * answered out of the baseline, the measured findings and the repository
 * alone — no boundary, no annotation and no configured threshold enters
 * here. {@see BoundaryExplanationService} is the consumer and owns the other
 * half.
 *
 * The methods are static because the answer is a pure function of the run
 * data handed in; the class holds no state of its own.
 *
 * @phpstan-type SubjectRecord array{subject: ?MetricSubject, location: ?array{0: RelativePath, 1: int}}
 */
final readonly class ExplainedSubject
{
    public static function possible(string $key): bool
    {
        try {
            MetricSubject::levelOfCanonical($key);
        } catch (InvalidArgumentException) {
            return false;
        }
        if (str_starts_with($key, 'declaration:')) {
            $parts = explode('@', substr($key, \strlen('declaration:')), 2);
            if (preg_match('/^[^#]+(?:#[1-9][0-9]*)?$/D', $parts[1] ?? '') !== 1) {
                return false;
            }
            $key = $parts[0];
        }
        [$kind, $body] = explode(':', $key, 2);
        return match ($kind) {
            'project' => $body === '',
            'ns' => true,
            'func' => preg_match('/^(?::[^:]|.+::.).*$/sD', $body) === 1,
            'callable' => preg_match('/^.+::.+$/sD', $body) === 1,
            default => $body !== '',
        };
    }

    /**
     * Every identity worth reporting on: every baseline entry for this
     * symbol — including one the loader could read the identity of but not
     * apply, which `check` names as inert and which must not be denied here —
     * plus every channel currently firing for it, narrowed to one
     * channel when `$channelFilter` is given. When neither source has
     * anything and a channel was explicitly asked for, a bare identity with
     * no edge is still returned — `qmx.yaml` and the annotation may have
     * something to say about a channel that simply is not breaching right
     * now.
     *
     * @param list<Finding> $measuredFindings
     * @param list<FindingChannel> $controls
     *
     * @return list<BaselineIdentity>
     */
    public static function identities(
        string $symbolKey,
        ?FindingChannel $channelFilter,
        ?Baseline $baseline,
        array $measuredFindings,
        array $controls = [],
    ): array {
        $candidates = [
            ...array_map(static fn(FindingChannel $channel): BaselineIdentity => new BaselineIdentity($symbolKey, $channel), $controls),
            ...array_map(static fn(BaselineEntry $entry): BaselineIdentity => $entry->identity, $baseline->entries ?? []),
            ...array_filter(array_map(
                static fn(InertBaselineEntry $entry): ?BaselineIdentity => $entry->identity,
                $baseline->inertEntries ?? [],
            )),
            ...array_map(BaselineIdentity::forFinding(...), array_filter(
                $measuredFindings,
                static fn(Finding $finding): bool => $finding->subject->toCanonical() === $symbolKey,
            )),
        ];

        /** @var array<string, BaselineIdentity> $byKey */
        $byKey = [];

        foreach ($candidates as $identity) {
            if ($identity->subjectKey === $symbolKey && ($channelFilter === null || $identity->channel->equals($channelFilter))) {
                $byKey[$identity->key()] ??= $identity;
            }
        }

        if ($byKey === [] && $channelFilter !== null) {
            $bare = new BaselineIdentity($symbolKey, $channelFilter);
            $byKey[$bare->key()] = $bare;
        }

        return array_values($byKey);
    }

    /**
     * The lines about this symbol whose identity could not be read at all:
     * no boundary can be built for them, yet they are lines of the file about
     * this subject, and `check` names them.
     *
     * @return list<InertBaselineEntry>
     */
    public static function unidentifiedEntries(
        string $symbolKey,
        ?FindingChannel $channelFilter,
        ?Baseline $baseline,
    ): array {
        if ($baseline === null) {
            return [];
        }

        return array_values(array_filter(
            $baseline->inertEntries,
            static fn(InertBaselineEntry $inert): bool => $inert->identity === null
                && $inert->subjectKey === $symbolKey
                && ($channelFilter === null || $inert->channelKey === $channelFilter->code),
        ));
    }

    /**
     * @return array<string, SubjectRecord>
     */
    public static function index(?MetricRepositoryInterface $repository): array
    {
        if ($repository === null) {
            return [];
        }

        $index = [];
        foreach ([$repository->allDeclarations(), $repository->allCallables()] as $symbols) {
            $exactRows = iterator_to_array($symbols);
            array_walk($exactRows, static function ($info) use (&$index): void {
                $subject = $info->subject ?? throw new InvalidArgumentException(
                    'Exact repository rows must retain their typed subject.',
                );
                $index[$subject->toCanonical()] ??= self::record($subject, $info->file, $info->line);
            });
        }

        foreach (self::projectedSources($repository) as $symbols) {
            foreach ($symbols as $info) {
                $key = $info->subject?->toCanonical() ?? $info->symbolPath->toCanonical();
                $index[$key] ??= self::record($info->subject, $info->file, $info->line);
            }
        }

        return $index;
    }

    /** @return list<iterable<\Qualimetrix\Core\Symbol\SymbolInfo>> */
    private static function projectedSources(MetricRepositoryInterface $repository): array
    {
        $sources = [$repository->allLogicalClasses()];
        foreach (SymbolLevel::cases() as $level) {
            if ($level !== SymbolLevel::Class_) {
                $sources[] = $repository->all($level);
            }
        }

        return $sources;
    }

    /**
     * @param array<string, SubjectRecord> $index
     *
     * @return ?SubjectRecord
     */
    public static function recordFor(string $subjectKey, array $index): ?array
    {
        return $index[$subjectKey] ?? null;
    }

    /**
     * The exact typed subject an identity is about: a current finding first,
     * repository evidence second. A logical projection never invents a
     * declaration subject.
     *
     * @param list<Finding> $measuredFindings
     * @param ?SubjectRecord $repositoryRecord
     */
    public static function subjectFor(
        BaselineIdentity $identity,
        array $measuredFindings,
        ?array $repositoryRecord,
    ): ?MetricSubject {
        foreach ($measuredFindings as $finding) {
            if ($finding->subject->toCanonical() === $identity->subjectKey) {
                return $finding->subject;
            }
        }

        return $repositoryRecord['subject'] ?? null;
    }

    /** @return SubjectRecord */
    private static function record(?MetricSubject $subject, ?RelativePath $file, ?int $line): array
    {
        return [
            'subject' => $subject,
            'location' => $file !== null && $line !== null ? [$file, $line] : null,
        ];
    }
}
