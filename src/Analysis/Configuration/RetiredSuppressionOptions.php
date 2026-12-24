<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;

/**
 * The retired `exclude*` suppression spellings, and the one refusal that names
 * what replaced them.
 *
 * Four doors accept a configuration key — the document root, a `rules:` block,
 * the `--rule-opt` flag and the rule-option factory behind it — and each of them
 * used to carry its own copy of this family and of the sentence refusing it.
 * The copies had already drifted apart in wording. One text, named once, is
 * what keeps a rename taught to one door from staying unknown to the others;
 * nothing else was holding them together but a test comparing two of the maps.
 *
 * Configuration owns it because the rule layer already imports Configuration
 * and the reverse edge would be a cycle. That constraint decides the direction,
 * not the subject: a configuration key's standing is Configuration's business
 * either way.
 *
 * A refusal answers in the spelling its author wrote. Below the loader
 * `exclude_paths`, `exclude-paths` and `excludePaths` are one key, so the
 * doors that still hold the authored spelling are the only ones that can.
 */
final class RetiredSuppressionOptions
{
    /**
     * @var array<string, string> retired option => its replacement, both normalized;
     *                            the authored spelling is restored per refusal
     */
    private const array REPLACEMENTS = [
        'excludeNamespaceChannels' => 'suppressNamespaceChannels',
        'excludeNamespaces' => 'suppressNamespaces',
        'excludePaths' => 'suppressPaths',
    ];

    /** @return array<string, string> Canonical retired document keys and their replacement wording. */
    public static function documentKeys(): array
    {
        return self::sentences(self::REPLACEMENTS, 'a-b');
    }

    /**
     * The retired keys of the document root, with the same wording.
     *
     * Only a family whose replacement is itself a root key is retired here: a
     * per-rule-only option written at the root is not a rename anyone can act
     * on, and answering it with a root key that does not exist would trade one
     * wrong message for another. It stays an unknown key.
     *
     * @return array<string, string>
     */
    public static function rootKeys(): array
    {
        $liveRootKeys = ConfigSchema::allowedRootKeys();

        return self::sentences(
            array_filter(self::REPLACEMENTS, static fn(string $replacement): bool => \in_array($replacement, $liveRootKeys, true)),
            'a_b',
        );
    }

    /**
     * @param array<string, string> $replacements
     *
     * @return array<string, string>
     */
    private static function sentences(array $replacements, string $style): array
    {
        $sentences = [];
        foreach ($replacements as $old => $replacement) {
            $canonical = ConfigKeySpelling::rewriteLike($old, $style);
            $sentences[$canonical] = self::refusalText($canonical, ConfigKeySpelling::rewriteLike($replacement, $style));
        }

        return $sentences;
    }

    /**
     * Refuses a retired per-rule option spelling instead of letting it fall
     * through to the unknown-key path as a mere warning.
     *
     * A silently-ignored key would keep the rule running while its suppression
     * config stopped applying — findings the user configured away would
     * resurface with nothing but a swallowed log line to explain it (measured:
     * the unknown-key path is a `warning`, not a refusal).
     *
     * Called at the `--rule-opt` door before the option name is normalized,
     * while the spelling is still the author's. The call from the options
     * factory stays behind it as the backstop for options assembled in code
     * rather than typed by a user; the keys it sees are already normalized, and
     * its message says so by printing them.
     *
     * @param array<array-key, mixed> $userConfig option keys as the caller received them
     * @param ConfigurationOrigin|null $origin defaults to the `--rule-opt` door;
     *                                         the factory door passes its own
     *                                         because it validates a merged
     *                                         config-file-plus-CLI map, which
     *                                         cannot be attributed to a single
     *                                         source ({@see ConfigurationSource::Resolved})
     */
    public static function refuseRuleOption(array $userConfig, ?ConfigurationOrigin $origin = null): void
    {
        $origin ??= ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--rule-opt');

        foreach (array_keys($userConfig) as $authored) {
            $refusal = self::refusalFor((string) $authored);
            $authoredString = (string) $authored;

            if ($refusal !== null) {
                throw ConfigurationRefusal::at(
                    $origin,
                    RefusedPosition::open([$authoredString], $authoredString),
                    $refusal,
                );
            }
        }
    }

    /**
     * The one refusal text, for the command-line door — the only one whose
     * retired names (`--exclude-path`, singular) are not configuration keys and
     * so cannot be looked up in the map above.
     *
     * The fork follows the spelling the author used: a reader who typed a flag
     * is told about `--exclude`, a reader who wrote a key about `exclude`. The
     * two are the same mechanism, and neither is the rename.
     */
    public static function refusalText(string $authored, string $replacement): string
    {
        return \sprintf(
            'The "%s" option was retired. To suppress findings the analysis already produces, use "%s". '
            . 'To exclude files from analysis entirely (the finding is never produced), use the "%s" option '
            . 'instead — it is a different mechanism, not a renamed one.',
            $authored,
            $replacement,
            str_starts_with($authored, '--') ? '--exclude' : 'exclude',
        );
    }

    /** @return string|null null when `$authored` names no retired option */
    private static function refusalFor(string $authored): ?string
    {
        $replacement = self::REPLACEMENTS[ConfigKeySpelling::normalize($authored)] ?? null;

        return $replacement === null
            ? null
            : self::refusalText($authored, ConfigKeySpelling::rewriteLike($replacement, $authored));
    }
}
