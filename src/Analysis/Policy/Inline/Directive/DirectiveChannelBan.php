<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Directive;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelIdentityInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\NameSelector;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\InlineDirectivePolicyInterface;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;

/**
 * The channels an inline directive may neither address nor silence, one entry
 * each because each is banned for a different reason.
 *
 * `annotation.unused-directive` reports the directives that did nothing this
 * run. A directive silencing it hides the answer to the question the channel
 * exists to ask — about itself as readily as about its neighbours — so the
 * arrangement is not debt an author may accept in place: the directive is
 * refused where it is written.
 *
 * `duplication.clone` reports a finding on a copy of a duplicate block, with
 * its file as the subject and the block content and copy position as
 * its occurrence identity
 * ({@see \Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationRule::channelDeclarations()}
 * declares {@see \Qualimetrix\Core\Symbol\SymbolLevel::File}). A symbol
 * directive binds to a declaration, not the file aggregate. A file or
 * next-line directive could silence only the nearby copy while other copies
 * still report the block and name the silenced one. The silenced
 * copy would never reach a baseline, so a copy pasted with such a directive
 * could pass unseen. Every inline form that reaches this channel is refused.
 *
 * **Two questions, one list, and that is why they live together.** Can this
 * target be addressed at all ({@see problemWith()}, read by the two halves that
 * judge an authored directive), and could a directive have silenced this
 * finding ({@see covers()}, read by the publication filter). The second exists
 * because the first cannot reach the form without a rule filter: it names no
 * channel, so there is nothing to refuse, and it silenced the channel today by
 * covering everything. Two spellings of a channel's identity would be two
 * chances to ban one of them and not the other.
 *
 * What the ban is **not**: an exemption from the report. A finding on either
 * channel is ordinary debt — ratchetable, dropped by the top-level
 * `suppress_paths`, inside a git scope like any other — and passes every stage
 * after suppression. Only the configuration errors are lifted out of the
 * pipeline, and neither channel is one. A file aggregate has no namespace
 * for `suppress_namespaces` to match. Suppression written under
 * `annotation.directive` runs inside rule execution, before
 * `annotation.unused-directive` is assembled, so it is refused at
 * load. The working path for `duplication.clone` is
 * channel-level: `disabled_rules: [duplication.clone]` /
 * `--disable-rule=duplication.clone`, or accepting the block — all of
 * its copies — in the baseline.
 */
final readonly class DirectiveChannelBan
{
    /**
     * Raw string rather than an imported `CodeDuplicationRule::NAME`: Inline
     * depends on Finding's contracts, never on another evidence capability's
     * rule class. The name is pinned by
     * {@see \Qualimetrix\Governance\RuleDeclaration\RuleIdentifierLiteralGuardTest::itRequiresEveryNamedFileToStillEarnItsEntry()},
     * whose staleness check resolves this literal to its live owning
     * capability through the container and fails if a rename on the rule's
     * side leaves this file's copy unowned.
     */
    private const string INTERFILE_DUPLICATION_NAME = 'duplication.clone';

    public function __construct(
        private ChannelIdentityInterface $identity,
    ) {}

    /** Whether a finding is on a banned channel. */
    public static function covers(string $code): bool
    {
        return $code === InlineDirectivePolicyInterface::UNUSED_DIRECTIVE_NAME
            || $code === self::INTERFILE_DUPLICATION_NAME;
    }

    /**
     * The refusal for a target that reaches a banned channel, or null.
     *
     * Answered against the expansion rather than against the authored text, so
     * the group form is refused for the same reason the exact name is: the
     * question is which channels a directive would silence, and only the
     * expansion knows. It reads {@see ChannelIdentityInterface::expand()} and
     * does not narrow it — the configuration family asks the same object the
     * same question, and a narrowed expansion would silently shrink the
     * `annotation.*` spelling of a `suppress_namespace_channels` key.
     */
    public function problemWith(string $raw, NameSelector $selector): ?string
    {
        foreach ($this->identity->expand($selector) as $channel) {
            if (!self::covers($channel->code)) {
                continue;
            }

            return self::message($raw, $channel->code);
        }

        return null;
    }

    /**
     * The wording for one banned channel, kept out of {@see problemWith()} so
     * that method reads {@see covers()} — the same predicate the publication
     * filter reads — rather than repeating the two names beside it. Only
     * ever called with a code {@see covers()} already accepted; the `default`
     * arm is unreachable by that contract and exists so a third banned name
     * added to `covers()` without a wording here fails loudly at runtime
     * instead of falling through to one of the two existing messages.
     */
    private static function message(string $raw, string $code): string
    {
        return match ($code) {
            InlineDirectivePolicyInterface::UNUSED_DIRECTIVE_NAME => \sprintf(
                'Suppression "%s" addresses "%s", which no directive may silence: that channel reports the'
                . ' directives that did nothing, so silencing it would hide the answer. Delete the directive'
                . ' it complains about, or accept the finding in the baseline. A reason goes after "%s".',
                $raw,
                InlineDirectivePolicyInterface::UNUSED_DIRECTIVE_NAME,
                Suppression::REASON_SEPARATOR,
            ),
            self::INTERFILE_DUPLICATION_NAME => \sprintf(
                'Suppression "%s" addresses "%s", which reports each copy of a block computed across the'
                . ' selected file set on its own file: a symbol directive cannot bind to that file aggregate, and a file or'
                . ' next-line directive would silence one copy while the others still report the block.'
                . ' Disable the rule instead: "disabled_rules: [%s]" in the configuration, or'
                . ' "--disable-rule=%s", or accept the block in the baseline. A reason goes after "%s".',
                $raw,
                self::INTERFILE_DUPLICATION_NAME,
                self::INTERFILE_DUPLICATION_NAME,
                self::INTERFILE_DUPLICATION_NAME,
                Suppression::REASON_SEPARATOR,
            ),
            default => throw new LogicException(\sprintf(
                'DirectiveChannelBan::covers() accepted "%s" but message() has no wording for it.',
                $code,
            )),
        };
    }
}
