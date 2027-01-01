<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract;

/** Channel vocabulary and the producers that read prepared layer policy. */
final class ArchitectureChannels
{
    public const string PRODUCER_RULE_NAME = 'architecture.layer-violation';
    public const string INTERNAL_ACCESS = 'architecture.internal-access';
    public const string CONTRACT_LEAK = 'architecture.contract-leak';
    public const string GROUP_CYCLE = 'architecture.group-cycle';
    public const string FORBIDDEN_REACH = 'architecture.forbidden-reach';
    public const string UNREACHED_DECLARATION = 'architecture.unreached-declaration';
    public const string MEMBERSHIP_CHANGE = 'architecture.membership-change';
    public const string NEW_DECLARATION = 'architecture.new-declaration';
    public const string VIEW_REFINEMENT = 'architecture.view-refinement';
    public const string LAYER_DECLARATION_PRODUCER_NAME = 'architecture.layer-declaration';
    public const string REQUIRED_ROOT = 'architecture.required-root';
    public const string DIRECTION_USE = 'architecture.direction-use';
    public const string STALE_ROOT_EXCEPTION = 'architecture.stale-root-exception';
    public const string UNASSIGNED_CLASS_DIAGNOSTIC_NAME = 'architecture.unassigned-class';
    public const string COVERAGE_DIAGNOSTIC_NAME = 'architecture.coverage-gap';
    public const string UNREACHABLE_LAYER_DIAGNOSTIC_NAME = 'architecture.unreachable-layer';
    public const string POTENTIAL_SHADOW_DIAGNOSTIC_NAME = 'architecture.potential-shadow';
    public const string EMPTY_TEMPLATE_DIAGNOSTIC_NAME = 'architecture.empty-template';
    public const string PENDING_LAYER_MATCHED_DIAGNOSTIC_NAME = 'architecture.pending-layer-matched';
    public const string UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME = 'architecture.unmatched-exclude';
    public const string DOUBTED_ASSIGNMENT_DIAGNOSTIC_NAME = 'architecture.doubted-assignment';
    public const string LAYER_OVERLAP_DIAGNOSTIC_NAME = 'architecture.layer-overlap';
    public const string UNMATCHED_TYPE_DIAGNOSTIC_NAME = 'architecture.unmatched-type';

    /** @var list<string> */
    public const array HEAD_PRODUCERS = [
        self::PRODUCER_RULE_NAME,
        self::INTERNAL_ACCESS,
        self::CONTRACT_LEAK,
        self::GROUP_CYCLE,
        self::FORBIDDEN_REACH,
        self::UNREACHED_DECLARATION,
        self::UNASSIGNED_CLASS_DIAGNOSTIC_NAME,
        self::LAYER_DECLARATION_PRODUCER_NAME,
        self::DIRECTION_USE,
    ];

    public const array PRODUCERS = [
        ...self::HEAD_PRODUCERS,
        self::MEMBERSHIP_CHANGE,
        self::NEW_DECLARATION,
    ];

    /**
     * What a policy expectation can name: verdicts about links and classes.
     * The other producers judge declarations against a whole project.
     *
     * @var list<string>
     */
    public const array EXPECTATION_PRODUCERS = [
        self::PRODUCER_RULE_NAME,
        self::INTERNAL_ACCESS,
        self::CONTRACT_LEAK,
        self::GROUP_CYCLE,
        self::FORBIDDEN_REACH,
        self::UNASSIGNED_CLASS_DIAGNOSTIC_NAME,
    ];

    /** Producers whose findings need only graph, declaration and source-control evidence. */
    public const array GRAPH_ONLY_PRODUCERS = self::PRODUCERS;

    /**
     * An uncertain transition can hide a return path anywhere in the graph.
     * This list governs evidence completeness. The edge walk and tally still
     * select the producers and graphs needed by each view.
     *
     * @var list<string>
     */
    public const array RETURN_PATH_CHANNELS = [self::GROUP_CYCLE];

    public const array GRAPH_GAP_CHANNELS = [...self::RETURN_PATH_CHANNELS, self::FORBIDDEN_REACH, self::UNREACHED_DECLARATION, self::STALE_ROOT_EXCEPTION];

    /** @var list<string> Channels exempt from path and namespace suppression. */
    public const array PROJECT_SCOPED_CHANNELS = [
        self::DIRECTION_USE,
        self::REQUIRED_ROOT,
        self::STALE_ROOT_EXCEPTION,
        self::VIEW_REFINEMENT,
        self::COVERAGE_DIAGNOSTIC_NAME,
        self::UNASSIGNED_CLASS_DIAGNOSTIC_NAME,
        self::UNREACHABLE_LAYER_DIAGNOSTIC_NAME,
        self::POTENTIAL_SHADOW_DIAGNOSTIC_NAME,
        self::EMPTY_TEMPLATE_DIAGNOSTIC_NAME,
        self::PENDING_LAYER_MATCHED_DIAGNOSTIC_NAME,
        self::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME,
        self::DOUBTED_ASSIGNMENT_DIAGNOSTIC_NAME,
        self::LAYER_OVERLAP_DIAGNOSTIC_NAME,
        self::UNMATCHED_TYPE_DIAGNOSTIC_NAME,
    ];
}
