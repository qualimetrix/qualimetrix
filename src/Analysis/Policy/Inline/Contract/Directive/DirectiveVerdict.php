<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Contract\Directive;

use InvalidArgumentException;

/**
 * One authored directive and what it did.
 *
 * A contract because Run names it: the pipeline sorts the two halves of an
 * audit into one list and says so in the comparator's signature. Its three
 * component types became contracts on the same rule and not a step earlier —
 * when the command that renders a verdict began naming them in code. A list
 * held in an `array` crosses the boundary in a shape neither PHP nor the
 * manifest checker can see, and it is the naming, not the holding, that makes
 * a public surface.
 */
final readonly class DirectiveVerdict
{
    /**
     * @param ?DirectiveUnmeasurableReason $reason non-null exactly when the effect is
     *                                             {@see DirectiveEffect::Unmeasured}
     * @param ?DirectiveSite $maskedBy the directive that covers this one, filled only alongside
     *                                 {@see DirectiveUnmeasurableReason::Masked}
     * @param bool $boundaryObservable whether an unfulfilled promise here could have been seen at
     *                                 all. False exactly when the addressed rule reported on a
     *                                 subject this directive covers and published no boundary with
     *                                 it: an {@see DirectiveEffect::Inert} verdict then cannot be
     *                                 told from a boundary the measured value had already passed.
     *                                 Vacuously true when the rule reported nothing there, because
     *                                 a promise nothing tested was not broken. Produced by the
     *                                 threshold half only; the suppression half leaves it true,
     *                                 having no boundary to speak of.
     * @param ?InertLimit $limit what an {@see DirectiveEffect::Inert} threshold does to the limit in
     *                           force; null when the rule judged none of its subjects, or when
     *                           `$boundaryObservable` is false and the directive only tightens
     * @param list<DirectiveVerdictRefusal> $refusals nonempty exactly for a refused directive
     */
    public function __construct(
        public DirectiveSite $site,
        public DirectiveEffect $effect,
        public ?DirectiveUnmeasurableReason $reason = null,
        public ?DirectiveSite $maskedBy = null,
        public bool $boundaryObservable = true,
        public array $refusals = [],
        public ?InertLimit $limit = null,
    ) {
        if (($effect === DirectiveEffect::Refused) !== ($refusals !== [])) {
            throw new InvalidArgumentException('Refused directives require refusals, and no other effect may carry them');
        }
        if ($limit !== null && $effect !== DirectiveEffect::Inert) {
            throw new InvalidArgumentException('Only an inert directive explains its limit');
        }
    }
}
