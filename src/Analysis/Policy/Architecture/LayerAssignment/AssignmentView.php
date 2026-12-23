<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;

/** Only immutable concrete layers and scalar policy facts survive the binding. */
final readonly class AssignmentView
{
    /** @var list<LayerDefinition> */
    public array $layers;
    /** @var array<string, mixed> */
    public array $policy;
    /** @var array{hasDeclaredEntries:bool,emptyTemplates:list<string>,layers:list<string>,provisional:bool} */
    public array $metadata;

    /**
     * @param array<string,true> $provisional
     * @param 0|1 $recordPasses Only capture needs to reserve the future read.
     */
    public function __construct(ViewDefinition $view, array $provisional, AssignmentWork $work, int $names, int $recordPasses = 0)
    {
        $work->reserve($names);
        // Admission, shadow sizing, ordered names and the two definition comparisons.
        $work->reserve(\count($view->layers()), 5);
        $work->reserve(\count($view->emptyTemplateNames()), 3);
        $work->bytes(\strlen($view->name()) + \strlen($view->refines() ?? ''));
        foreach ($view->emptyTemplateNames() as $empty) {
            $work->bytes(\strlen($empty));
        }
        $membership = new MembershipWork($work);
        foreach ($view->layers() as $layer) {
            $work->bytes(\strlen($layer->name));
            $work->bytes(\strlen($layer->declarationName()));
            $membership->evaluation($layer, $names);
        }
        $membership->shadows($view->layers(), $names);
        $this->layers = $view->layers();
        $this->metadata = [
            'hasDeclaredEntries' => !$view->isEmpty(),
            'emptyTemplates' => $view->emptyTemplateNames(),
            'layers' => $view->registry()->layerNames(),
            'provisional' => isset($provisional[$view->name()]),
        ];
        $this->policy = [
            'coverage' => $view->coverage()->value,
            'acyclic' => $view->acyclic(),
            'provenAcyclic' => $view->policy()->provenAcyclic,
            'refines' => $view->refines(),
            'allow' => self::permissions($view, $work),
            'forbidReach' => self::bans($view, $work, $recordPasses),
            'entries' => self::entries($view, $work, $recordPasses),
        ];
    }

    /** @return list<array{name:string,from:string,to:string,via:string}> */
    private static function bans(ViewDefinition $view, AssignmentWork $work, int $recordPasses): array
    {
        $count = \count($view->policy()->forbidReach);
        $work->reserve($count, 3 + $recordPasses);
        $work->bytes(\strlen('forbidReach'), $count * $recordPasses);
        $bans = [];
        foreach ($view->policy()->forbidReach as $ban) {
            $from = $ban['from']->originalString();
            $to = $ban['to']->originalString();
            $work->bytes(\strlen($ban['name']) + \strlen($from) + \strlen($to) + \strlen($ban['via']), 3 + $recordPasses);
            $bans[] = ['name' => $ban['name'], 'from' => $from, 'to' => $to, 'via' => $ban['via']];
        }

        return $bans;
    }

    /** @return list<array<string,mixed>> */
    private static function entries(ViewDefinition $view, AssignmentWork $work, int $recordPasses): array
    {
        // Project once, then compare against the live binding and closed replay.
        $work->reserve(\count($view->entries), 3 + $recordPasses);
        $entries = [];
        foreach ($view->entries as $entry) {
            $template = $entry instanceof TemplateLayerDefinition;
            $name = $template ? $entry->nameTemplate : $entry->name;
            $lifecycle = $template ? null : $entry->lifecycle->name;
            $work->bytes(\strlen($name), 3 + $recordPasses);
            $work->bytes(\strlen('entry') + \strlen($lifecycle ?? ''), $recordPasses);
            if ($template && $recordPasses !== 0) {
                $work->reserve(1);
                $work->bytes(\strlen('expansion'));
                (new MembershipWork($work))->compilation(\strlen($name), 1);
            }
            $entries[] = [
                'name' => $name,
                'template' => $template,
                'lifecycle' => $lifecycle,
            ] + self::rules($entry, $work, $recordPasses);
        }

        return $entries;
    }

    /** @return list<array<string,mixed>> */
    private static function permissions(ViewDefinition $view, AssignmentWork $work): array
    {
        $allow = [];
        foreach ($view->policy()->entries() as $entry) {
            $work->reserve(1 + \count($entry->targets));
            $work->bytes(\strlen($entry->source->originalString()));
            $targets = [];
            foreach ($entry->targets as $target) {
                $work->reserve(\count($target->relations ?? []));
                $work->bytes(\strlen($target->target->originalString()));
                $targets[] = [
                    'target' => $target->target->originalString(),
                    'relations' => LayerPolicy::relationNames($target),
                    'allowCrossInstance' => $target->allowCrossInstance,
                ];
            }
            $allow[] = ['source' => $entry->source->originalString(), 'targets' => $targets];
        }

        return $allow;
    }

    /** @return list<array<string,mixed>> */
    public function definitions(): array
    {
        return array_map(static fn(LayerDefinition $layer): array => [
            'name' => $layer->name,
            'declaration' => $layer->declarationName(),
            'lifecycle' => $layer->lifecycle->name,
        ] + self::rules($layer), $this->layers);
    }

    /** @return array<string,mixed> */
    private static function rules(LayerDefinition|TemplateLayerDefinition $entry, ?AssignmentWork $work = null, int $recordPasses = 0): array
    {
        // Static layer expansion already pays for one complete predicate scan and compilation.
        $compilations = $entry instanceof TemplateLayerDefinition ? 3 : 0;

        return self::membership($entry->membership, $work, $recordPasses === 0 ? null : $compilations)
            + ['exposes' => self::exposures($entry, $work, $recordPasses)];
    }

    /** @return list<string>|null */
    private static function exposures(LayerDefinition|TemplateLayerDefinition $entry, ?AssignmentWork $work, int $recordPasses): ?array
    {
        $patterns = $entry instanceof TemplateLayerDefinition ? $entry->exposedPatterns : $entry->exposes();
        if ($patterns === null) {
            return null;
        }
        $reader = null;
        if ($work !== null) {
            $work->reserve(\count($patterns), 3 + $recordPasses);
            $work->bytes(\strlen('value'), \count($patterns) * $recordPasses);
            $reader = new MembershipWork($work);
        }
        $exposes = [];
        foreach ($patterns as $pattern) {
            $raw = \is_string($pattern) ? $pattern : $pattern->rawPattern;
            $work?->bytes(\strlen($raw), 3 + $recordPasses);
            $reader?->compilation(\strlen($raw), $recordPasses);
            $exposes[] = $raw;
        }

        return $exposes;
    }

    /**
     * @param list<MembershipSpec> $clauses
     * @param array<string,ClassContext|null> $contexts
     * @param array<string,true> $ends
     * @param 0|1 $recordPasses Capture reserves one read; restoration already paid through AssignmentInput.
     */
    public static function entryPoints(array $clauses, array $contexts, array $ends, int $limit, AssignmentWork $work, int $recordPasses = 0): EntryAssignments
    {
        if ($clauses === []) {
            return new EntryAssignments([], [], [], $limit);
        }
        $names = \count($contexts) - \count($ends);
        if ($recordPasses !== 0) {
            $chunks = 1 + intdiv(\count($clauses) - 1, EntryAssignments::CHUNK_BYTES);
            $work->reserve(\count($clauses));
            $work->bytes(\strlen('entryPoint'), \count($clauses));
            $work->reserve(1 + $chunks, $names);
            $work->bytes(\strlen('entryClass') + \count($clauses), $names);
            $work->bytes(\strlen('entryOutcomes'), $names, $chunks);
        }
        $work->reserve($names, 2); // Ordered declaration index and compact answer map.
        $work->reserve(\count($clauses), 1 + $names);
        $work->bytes(\count($clauses), $names);
        $membership = new MembershipWork($work);
        $criteria = [];
        foreach ($clauses as $clause) {
            $membership->criteria($clause, $names);
            $criteria[] = self::membership($clause, $work, $recordPasses === 0 ? null : 1);
        }

        return new EntryAssignments($criteria, $clauses, array_diff_key($contexts, $ends), $limit);
    }

    /** @return array{membership:array<string,mixed>,exclude:array<string,mixed>|null} */
    private static function membership(MembershipSpec $spec, ?AssignmentWork $work, ?int $compilations): array
    {
        return [
            'membership' => self::criteria($spec, $work, $compilations),
            'exclude' => $spec->exclude === null ? null : self::criteria($spec->exclude, $work, $compilations),
        ];
    }

    /**
     * @param int|null $compilations Extra pattern passes on read. Null means the record was already charged.
     *
     * @return array<string,mixed>
     */
    private static function criteria(MembershipSpec|ExcludeSpec $spec, ?AssignmentWork $work, ?int $compilations): array
    {
        $lists = [
            'patterns' => $spec->patterns,
            'suffix' => $spec->suffix,
            'attributes' => $spec->attributes,
            'memberAttributes' => $spec->memberAttributes,
            'implements' => $spec->implements,
            'extends' => $spec->extends,
        ];
        if ($work !== null) {
            $recordPasses = (int) ($compilations !== null);
            $copies = $compilations > 0 ? 4 : 3;
            $membership = new MembershipWork($work);
            $work->reserve($recordPasses);
            $work->bytes(\strlen('criteria') + \strlen($spec->mode->value), $recordPasses);
            foreach ($lists as $kind => $values) {
                $work->reserve(\count($values), $copies);
                $work->bytes(\strlen('value'), \count($values) * $recordPasses);
                foreach ($values as $value) {
                    $work->bytes(\strlen($value), $copies);
                    if ($kind === 'patterns' && $compilations > 0) {
                        $membership->compilation(\strlen($value), $compilations);
                    }
                }
            }
        }

        return ['mode' => $spec->mode->value] + $lists;
    }

    public function equivalentTo(self $other): bool
    {
        return $this->metadata === $other->metadata && $this->policy === $other->policy
            && $this->definitions() === $other->definitions();
    }
}
