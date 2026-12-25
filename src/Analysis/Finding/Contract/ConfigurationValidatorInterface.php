<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;

use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;

/**
 * The second kind of finding producer: one that reports on the configuration
 * it was handed rather than on the code it analysed.
 *
 * The distinction is the producer's type rather than a flag a channel
 * declaration carries, so that a rule cannot classify its own findings as
 * unacceptable-as-debt while remaining, in every other respect, a rule.
 * Whatever a validator declares is a configuration error, whatever a rule
 * declares is not, and no third answer is representable. The reclassifying
 * wither on {@see ChannelDeclaration} is applied once, where the registry is
 * assembled and the declaring type is known.
 *
 * **A validator is not free-standing — it belongs to a rule.**
 * {@see producerRuleName()} names that rule, and it is the name under which
 * the validator's channels are registered, addressed by `--disable-rule` and
 * `only_rules`, and resolved for a description, a documentation page and a
 * remediation estimate. The validator also runs in the producer's slot in the
 * execution order and answers to the producer's `enabled` option.
 *
 * **Only rule selection silences a validator's finding.** Its channel or its
 * producer can be disabled, and an `only_rules` list can leave it out unless
 * the channel is exempt from that filter: both say that the check is not
 * wanted in this run. No suppression removes the finding: not
 * `@qmx-ignore`, not `suppress_paths` or `suppress_namespaces` at the root or
 * under the producer, not a baseline, not a report narrowed to a git range.
 * {@see \Qualimetrix\Analysis\Finding\FindingPublication} holds this for the
 * options under a rule, the report projection for everything after it.
 *
 * A validator's findings are ordinary {@see Finding}s. A second finding type
 * would have to be carried through every formatter and the exit code
 * separately, and each of those passes would be a new place for the two to
 * diverge.
 */
interface ConfigurationValidatorInterface
{
    /**
     * The rule this validator belongs to — its owner for selection,
     * options, presentation and execution order.
     */
    public static function producerRuleName(): string;

    /**
     * What every channel this validator declares means for baseline purposes
     * (ADR 0031 / {@see ChannelShape}) — one answer for the whole validator,
     * not per channel. Registry assembly refuses a value that disagrees with
     * {@see producerRuleName()}'s own rule, and refuses a channel here whose
     * direction disagrees with it.
     */
    public static function shape(): ChannelShape;

    /**
     * The diagnostic channels this validator emits, keyed by channel name.
     * Every one of them is registered as a configuration error by that fact
     * alone.
     *
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array;

    /**
     * Holds the same statelessness contract as
     * {@see \Qualimetrix\Analysis\Finding\Rule\RuleInterface::analyze()}: it
     * runs in its producer's slot, as often as that rule does.
     *
     * @return list<Finding>
     */
    public function validate(AnalysisContext $context): array;
}
