<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Encapsulation;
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
    /** @var array{hasDeclaredEntries:bool,emptyTemplates:list<string>,absorbedBindings:list<array{name:string,template:string,takenBy:list<string>}>,layers:list<string>,provisional:bool} */
    public array $metadata;

    /**
     * @param array<string,true> $provisional
     * @param list<array{name:string,template:string,takenBy:list<string>}>|null $absorbed
     */
    public function __construct(ViewDefinition $view, array $provisional, AssignmentWork $work, int $names, ?array $absorbed = null)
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
            if ($layer->encapsulation !== Encapsulation::Default) {
                $work->bytes(\strlen($layer->encapsulation->value), 3);
            }
            $membership->evaluation($layer, $names);
        }
        $membership->shadows($view->layers(), $names);
        $this->layers = $view->layers();
        $work->checkMemory(32 * \count($this->layers));
        $this->metadata = [
            'hasDeclaredEntries' => !$view->isEmpty(),
            'emptyTemplates' => $view->emptyTemplateNames(),
            'absorbedBindings' => $absorbed ?? self::absorbed($view, $work),
            'layers' => $view->registry()->layerNames(),
            'provisional' => isset($provisional[$view->name()]),
        ];
        $this->policy = [
            'coverage' => $view->coverage()->value,
            'acyclic' => $view->acyclic(),
            'provenAcyclic' => $view->policy()->provenAcyclic,
            'refines' => $view->refines(),
            'allow' => self::permissions($view, $work),
            'forbidReach' => self::bans($view, $work),
            ...AssignmentRoots::project($view->declarations->requiredRoots, $work->reserve(...), $work->bytes(...)),
            'directionUses' => (new AssignmentDirections($work->reserve(...), $work->bytes(...), $membership))->project($view->declarations, $view->policy()),
            'entries' => self::entries($view, $work),
        ];
    }

    /** @return list<array{name:string,template:string,takenBy:list<string>}> */
    private static function absorbed(ViewDefinition $view, AssignmentWork $work): array
    {
        $bindings = $view->templates->absorbedBindings($work->checkpoint);
        // One projection and the two definition comparisons.
        $work->reserve(\count($bindings), 3);
        foreach ($bindings as $binding) {
            $work->reserve(\count($binding['takenBy']), 3, 32 * \count($binding['takenBy']));
            $work->bytes(\strlen($binding['name']) + \strlen($binding['template']) + array_sum(array_map(\strlen(...), $binding['takenBy'])), 3);
        }

        return $bindings;
    }

    /** @return list<array{name:string,from:string,to:string,via:string}> */
    private static function bans(ViewDefinition $view, AssignmentWork $work): array
    {
        $work->reserve(\count($view->policy()->forbidReach), 3);
        $bans = [];
        foreach ($view->policy()->forbidReach as $ban) {
            $work->appending(\count($bans));
            $from = $ban['from']->originalString();
            $to = $ban['to']->originalString();
            $work->bytes(\strlen($ban['name']) + \strlen($from) + \strlen($to) + \strlen($ban['via']), 3);
            $bans[] = ['name' => $ban['name'], 'from' => $from, 'to' => $to, 'via' => $ban['via']];
        }

        return $bans;
    }

    /** @return list<array<string,mixed>> */
    private static function entries(ViewDefinition $view, AssignmentWork $work): array
    {
        // Project once, then compare against the live binding and closed replay.
        $work->reserve(\count($view->entries), 3);
        $entries = [];
        foreach ($view->entries as $entry) {
            $template = $entry instanceof TemplateLayerDefinition;
            $name = $template ? $entry->nameTemplate : $entry->name;
            $work->bytes(\strlen($name), 3);
            $rules = self::rules($entry, $work);
            $work->appending(\count($entries));
            $entries[] = [
                'name' => $name,
                'template' => $template,
                'lifecycle' => $template ? null : $entry->lifecycle->name,
            ] + $rules;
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
                $work->appending(\count($targets));
                $work->reserve(\count($target->relations ?? []));
                $work->bytes(\strlen($target->target->originalString()));
                $targets[] = [
                    'target' => $target->target->originalString(),
                    'relations' => LayerPolicy::relationNames($target),
                    'allowCrossInstance' => $target->allowCrossInstance,
                    'allowCycle' => $target->allowCycle,
                ];
            }
            $work->appending(\count($allow));
            $allow[] = ['source' => $entry->source->originalString(), 'targets' => $targets];
        }

        return $allow;
    }

    /**
     * @param array<string,self> $views
     * @param (Closure(int):void)|null $checkpoint
     *
     * @return array<string,array<int,LayerDefinition>> Layers whose explanation can fail after their row succeeded.
     */
    public static function fallibleLayers(array $views, ?Closure $checkpoint): array
    {
        $checkpoint?->__invoke(80 * \count($views));
        $fallible = [];
        foreach ($views as $name => $view) {
            $checkpoint?->__invoke(80 * \count($view->layers));
            $fallible[$name] = array_filter($view->layers, static fn(LayerDefinition $layer): bool => $layer->evaluatesRegex());
        }

        return $fallible;
    }

    /** @return list<array<string,mixed>> */
    public function definitions(): array
    {
        return array_map(self::definition(...), $this->layers);
    }

    /** @return array<string,mixed> */
    private static function definition(LayerDefinition $layer): array
    {
        return [
            'name' => $layer->name,
            'declaration' => $layer->declarationName(),
            'lifecycle' => $layer->lifecycle->name,
        ] + self::rules($layer);
    }

    /** @return array<string,mixed> */
    private static function rules(LayerDefinition|TemplateLayerDefinition $entry, ?AssignmentWork $work = null): array
    {
        $patterns = $entry instanceof TemplateLayerDefinition ? $entry->exposedPatterns : $entry->exposes();
        $exposes = null;
        if ($patterns !== null) {
            $work?->reserve(\count($patterns), 3, 32 * \count($patterns));
            $exposes = [];
            foreach ($patterns as $pattern) {
                $raw = \is_string($pattern) ? $pattern : $pattern->rawPattern;
                $work?->bytes(\strlen($raw), 3);
                $exposes[] = $raw;
            }
        }

        $rules = self::membership($entry->membership, $work) + ['exposes' => $exposes];
        if ($entry->encapsulation !== Encapsulation::Default) {
            $work?->bytes(\strlen($entry->encapsulation->value), 3);
            $rules['encapsulation'] = $entry->encapsulation->value;
        }

        return $rules;
    }

    /**
     * @param list<MembershipSpec> $clauses
     * @param array<string,ClassContext|null> $contexts
     * @param array<string,true> $ends
     * @param (Closure(string,int):string)|null $outcomes
     */
    public static function entryPoints(array $clauses, array $contexts, array $ends, int $limit, AssignmentWork $work, ?Closure $outcomes = null): EntryAssignments
    {
        if ($clauses === []) {
            return new EntryAssignments([], [], [], $limit);
        }
        $names = \count($contexts) - \count($ends);
        $work->reserve($names, 2); // Ordered declaration index and compact answer map.
        $work->reserve(\count($clauses), 1 + $names);
        $work->bytes(\count($clauses), $names);
        $membership = new MembershipWork($work);
        $criteria = [];
        foreach ($clauses as $clause) {
            $membership->criteria($clause, $names);
            $work->appending(\count($criteria));
            $criteria[] = self::membership($clause, $work);
        }

        $work->checkMemory(80 * \count($contexts));

        return new EntryAssignments($criteria, $clauses, array_diff_key($contexts, $ends), $limit, $work->checkpoint, $outcomes);
    }

    /** @return array{membership:array<string,mixed>,exclude:array<string,mixed>|null} */
    private static function membership(MembershipSpec $spec, ?AssignmentWork $work): array
    {
        return [
            'membership' => self::criteria($spec, $work),
            'exclude' => $spec->exclude === null ? null : self::criteria($spec->exclude, $work),
        ];
    }

    /** @return array<string,mixed> */
    private static function criteria(MembershipSpec|ExcludeSpec $spec, ?AssignmentWork $work): array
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
            foreach ($lists as $values) {
                $work->reserve(\count($values), 3);
                foreach ($values as $value) {
                    $work->bytes(\strlen($value), 3);
                }
            }
        }

        return ['mode' => $spec->mode->value] + $lists;
    }

    /** @param (Closure(int):void)|null $checkpoint */
    public function equivalentTo(self $other, ?Closure $checkpoint = null): bool
    {
        if ($this->metadata !== $other->metadata || $this->policy !== $other->policy || \count($this->layers) !== \count($other->layers)) {
            return false;
        }
        foreach ($this->layers as $index => $layer) {
            $peer = $other->layers[$index];
            $checkpoint?->__invoke(32 * (\count((array) $layer->exposes()) + \count((array) $peer->exposes())));
            if (self::definition($layer) !== self::definition($peer)) {
                return false;
            }
        }

        return true;
    }
}
