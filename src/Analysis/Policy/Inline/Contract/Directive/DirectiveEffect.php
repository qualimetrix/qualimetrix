<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Contract\Directive;

/**
 * What an authored inline directive did in one run.
 *
 * Four effects are measurements; Refused is a rejected request, and `Unmeasured` is the absence of one, and
 * keeping it distinct from `Inert` is the whole reason this is an enum rather
 * than a boolean. A directive addressing a rule that never ran did not fail to
 * do anything — nobody asked it.
 */
enum DirectiveEffect: string
{
    /**
     * It changed what the rules produced: a finding was silenced, or a verdict
     * moved.
     *
     * **Produced, not published — and the report is built from the second.**
     * Between the two stand the per-rule exclusion ledger, channel selection,
     * the ratchet and the git scope, each of which can drop a finding this
     * directive silenced first. Measured on a fixture: under
     * `rules.code-smell.boolean-argument.suppress_paths` covering the annotated
     * file, removing the directive changes the report by not one byte, and the
     * verdict in that same run is this one. It is the honest answer to "what
     * did this annotation do", which is the question the audit is asked; it is
     * not an answer to "will the report change if I delete it".
     *
     * A separate verdict for "effective, and publishes nothing" is a subject of
     * its own size — the audit would have to be handed the published set beside
     * the produced one — and is deliberately not part of this enum.
     */
    case Effective = 'effective';

    /**
     * It applied and moved no finding, and the measured value has already
     * passed a boundary it sets. Either the boundary the finding names moved,
     * or the directive tightened one the finding does not name: a finding
     * names the boundary of its own severity only. Produced by the threshold
     * half only.
     *
     * The name describes the common case, a raised boundary the value passes
     * anyway, rather than every one. This verdict does not tell a raised
     * boundary from a tightened one.
     *
     * **Not because the direction is unknown.** The audit compares limits to
     * recognize a {@see self::Guard}. What is missing is an occasion: sweeping
     * this tree yields only effective directives, so a split verdict would sort
     * a population nobody has observed. Re-measure with
     * `bin/qmx directives src/` before building it.
     *
     * That measurement is one tree, and no mechanism is known that would keep
     * the outcome away from another one — it is a reason not to build the
     * split now, not evidence that the split is unnecessary. What the verdict
     * states exactly is: applied, a boundary it sets is passed, and no finding
     * appeared, disappeared or changed severity.
     */
    case Overrun = 'overrun';

    /**
     * It is stricter than the limit in force without it, and no measured value
     * has reached a boundary it made stricter. Removing it moves no finding and still drops a promise
     * the author made. Produced by the threshold half only.
     */
    case Guard = 'guard';

    /**
     * Removing it moves nothing, and it is not a guard: it silences no
     * finding, or its limit is looser than the one in force without it, looser
     * on one boundary, or equal to it.
     */
    case Inert = 'inert';

    /** No answer is available; {@see DirectiveUnmeasurableReason} says why. */
    case Unmeasured = 'unmeasured';

    /** Its reader refused to carry out the authored request. */
    case Refused = 'refused';
}
