<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\ConfigurationVocabulary;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelIdentityInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\InlineDirectivePolicyInterface;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Selection and suppression doors for every configuration diagnostic.
 * Switching a channel or its producer off silences any of them; no suppression
 * option does. The architecture validators are also exempt from
 * `only_rules`, while the inline diagnostics keep their selectable role.
 * The registry census prevents a diagnostic from escaping this enumeration.
 */
final class ConfigurationValidatorSilencingPathsTest extends TestCase
{
    /** The ones that report on the layer declaration; none carries a file. */
    private const array LAYER_DIAGNOSTICS = [
        ArchitectureChannels::COVERAGE_DIAGNOSTIC_NAME,
        ArchitectureChannels::UNREACHABLE_LAYER_DIAGNOSTIC_NAME,
        ArchitectureChannels::PENDING_LAYER_MATCHED_DIAGNOSTIC_NAME,
        ArchitectureChannels::POTENTIAL_SHADOW_DIAGNOSTIC_NAME,
        ArchitectureChannels::EMPTY_TEMPLATE_DIAGNOSTIC_NAME,
        ArchitectureChannels::VIEW_REFINEMENT,
        ArchitectureChannels::REQUIRED_ROOT,
    ];

    private const array FILTER_EXEMPT = [...self::LAYER_DIAGNOSTICS, ArchitectureChannels::DIRECTION_USE];

    /** The ones that report on an inline directive; each carries its file. */
    private const array DIRECTIVE_DIAGNOSTICS = [
        InlineDirectivePolicyInterface::UNRESOLVED_DIRECTIVE_NAME,
        InlineDirectivePolicyInterface::UNSUPPORTED_THRESHOLD_NAME,
        InlineDirectivePolicyInterface::INVALID_THRESHOLD_NAME,
    ];

    private const string LAYER_PRODUCER = ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME;

    private const string DIRECTIVE_PRODUCER = InlineDirectivePolicyInterface::PRODUCER_RULE_NAME;

    private const array LIMIT_DIAGNOSTICS = [
        'coupling.cbo' => 'coupling.unmatched-cbo-limit',
        'coupling.ce' => 'coupling.unmatched-ce-limit',
    ];

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qmx-silencing-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src/Controller', 0777, true);
        mkdir($this->tempDir . '/src/Repository', 0777, true);
        mkdir($this->tempDir . '/src/Orphan', 0777, true);
        file_put_contents($this->tempDir . '/composer.json', json_encode(['autoload' => ['psr-4' => ['Silencing\\' => 'src/']]], \JSON_THROW_ON_ERROR));

        // A class outside every layer feeds `architecture.coverage-gap`.
        file_put_contents($this->tempDir . '/src/Orphan/Loner.php', <<<'PHP'
            <?php

            namespace Silencing\Orphan;

            class Loner
            {
            }
            PHP);

        // Matched by both `controller` and the narrower `controller-exact`
        // declared after it (potential shadow) and by the pending `future`.
        file_put_contents($this->tempDir . '/src/Controller/UserController.php', <<<'PHP'
            <?php

            namespace Silencing\Controller;

            class UserController
            {
                public function run(): void
                {
                }
            }
            PHP);

        // The three broken directives, all on one file.
        file_put_contents($this->tempDir . '/src/Repository/Directives.php', <<<'PHP'
            <?php

            namespace Silencing\Repository;

            class Directives
            {
                /**
                 * @qmx-ignore no.such.rule -- names a rule that does not exist
                 */
                public function unresolved(): void
                {
                }

                /**
                 * @qmx-threshold code-smell.goto warning=1 error=2 -- retunes a rule with no threshold
                 */
                public function unsupported(): void
                {
                }

                /**
                 * @qmx-threshold complexity.ccn warning=notanumber -- unparseable value
                 */
                public function invalid(): void
                {
                }
            }
            PHP);

        file_put_contents($this->tempDir . '/qmx.yaml', <<<'YAML'
            rules:
              coupling.cbo:
                namespace: {selection: all, limits: {'exact:Silencing\Missing': {warning: 2, error: 3}}}
              coupling.ce:
                namespace: {selection: named, limits: {'subtree:Silencing\Missing': {warning: 2, error: 3}}}
            architecture:
              views:
                permissions:
                  layers:
                    - {name: controller, patterns: ['Silencing\Controller\**']}
                    - {name: repository, patterns: ['Silencing\Repository\**']}
                  allow: {controller: [repository]}
                  required_roots: {src/Controller: [controller]}
                  require_use:
                    directions: [{from: controller, to: repository, roots: [src/Controller]}]
                roles:
                  required_roots: {missing: [controller]}
                  layers:
                    - name: controller
                      patterns: ['Silencing\Controller\**']
                    - name: controller-exact
                      patterns: ['Silencing\Controller\User*']
                    - name: repository
                      patterns: ['Silencing\Repository\**']
                    - name: nowhere
                      patterns: ['Silencing\NoSuchPlace\**']
                    - name: future
                      patterns: ['Silencing\Controller\*']
                      pending: true
                    - name: 'mod-{m}'
                      patterns: ['Silencing\NoTemplate\{m}\**']
                  allow:
                    controller: []
                    controller-exact: []
                    repository: []
                  coverage: error
                subjects:
                  refines: roles
                  layers:
                    - name: orphan
                      patterns: ['Silencing\Orphan\**']
            YAML);
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->tempDir);
    }

    /**
     * The enumeration below is the whole point of this file, so it is checked
     * against the registry rather than trusted: a diagnostic the container
     * classifies as a configuration error and this file does not list would
     * otherwise be silently untested.
     */
    #[Test]
    public function itVerifiesTheEnumeratedChannelsAreExactlyTheConfigurationErrorChannels(): void
    {
        $registry = (new ContainerFactory())->create()->get(ChannelDeclarationRegistryInterface::class);
        self::assertInstanceOf(ChannelDeclarationRegistryInterface::class, $registry);

        $fromRegistry = [];
        foreach ($registry->staticDeclarations() as $key => $declaration) {
            if ($declaration->isConfigurationError()) {
                $fromRegistry[] = new FindingChannel($key)->code;
            }
        }
        sort($fromRegistry);

        $enumerated = self::allDiagnostics();
        sort($enumerated);

        self::assertSame($fromRegistry, $enumerated);
    }

    /**
     * The binding itself, read off the assembled universe.
     *
     * Every one of them resolves to the producer that owns it, and that
     * one answer is what `--disable-rule`, the channel description, the
     * documentation page and the remediation estimate are all looked up
     * through. A validator that named a different producer would move them
     * all at once, silently.
     */
    /**
     * @param list<string> $owned
     */
    #[Test]
    #[DataProvider('provideProducers')]
    public function itResolvesEveryDiagnosticToTheProducerThatOwnsIt(string $producer, array $owned): void
    {
        $universe = (new ContainerFactory())->create()->get(ChannelIdentityInterface::class);
        self::assertInstanceOf(ChannelIdentityInterface::class, $universe);

        foreach ($owned as $diagnostic) {
            self::assertSame($producer, $universe->producerOf($diagnostic), $diagnostic);
        }
    }

    #[Test]
    public function itReportsEveryDiagnosticWhenNothingSilencesIt(): void
    {
        self::assertSame(self::allDiagnostics(), $this->diagnosticsFrom([]));
    }

    /**
     * Path 1: the diagnostic's own name. It is a channel selector, so it
     * reaches exactly one of them.
     */
    #[Test]
    #[DataProvider('provideDiagnostics')]
    public function itSilencesEachDiagnosticBySelectingItsOwnNameOff(string $diagnostic): void
    {
        $remaining = $this->diagnosticsFrom(['--disable-rule' => [$diagnostic]]);

        self::assertNotContains($diagnostic, $remaining);
        self::assertSame(
            array_values(array_diff(self::allDiagnostics(), [$diagnostic])),
            $remaining,
            'Disabling one diagnostic must not disturb its siblings.',
        );
    }

    /**
     * Path 2: the producer's name. This is the binding a validator declares,
     * and disabling the producer takes its validator with it.
     */
    /**
     * @param list<string> $owned
     */
    #[Test]
    #[DataProvider('provideProducers')]
    public function itSilencesEveryDiagnosticAProducerOwnsBySelectingTheProducerOff(string $producer, array $owned): void
    {
        self::assertSame(
            array_values(array_diff(self::allDiagnostics(), $owned)),
            $this->diagnosticsFrom(['--disable-rule' => [$producer]]),
        );
    }

    /**
     * The other direction of path 1, and the one whose mechanism the
     * extraction actually moved.
     *
     * `--disable-rule` compares the selector against the producer name alone;
     * `only_rules` resolves it through `channelsProducedBy()`, i.e. through
     * the very map the validator's channels are newly written into. An
     * implementation that registered them under some identity of the
     * validator's own would keep every negative-selection assertion in this
     * file green and still break `only_rules: [architecture.coverage-gap]`.
     *
     * The remaining set is asserted exactly, not by presence: a selection that
     * left a sibling standing is the failure this closes.
     */
    #[Test]
    #[DataProvider('provideDiagnostics')]
    public function itKeepsFilterExemptLayersWhenSelectingOneDiagnostic(string $diagnostic): void
    {
        self::assertSame(
            \in_array($diagnostic, self::FILTER_EXEMPT, true) ? self::FILTER_EXEMPT : [...self::FILTER_EXEMPT, $diagnostic],
            $this->diagnosticsFrom(['--only-rule' => [$diagnostic]]),
            'A diagnostic filter cannot narrow the filter-exempt layer channels.',
        );
    }

    /**
     * The other direction of path 2. Selecting the producer on selects every
     * diagnostic it owns — the rule's own and its validator's alike, because
     * both are registered under the one producer name.
     *
     * @param list<string> $owned
     */
    #[Test]
    #[DataProvider('provideProducers')]
    public function itLeavesExactlyTheDiagnosticsAProducerOwnsWhenSelectingTheProducerOn(string $producer, array $owned): void
    {
        self::assertSame(
            array_values(array_unique([...self::FILTER_EXEMPT, ...$owned])),
            $this->diagnosticsFrom(['--only-rule' => [$producer]]),
            'Only the selected producer and filter-exempt diagnostics should remain.',
        );
    }

    /**
     * Paths 3 and 4: `suppress_paths` and `suppress_namespaces` keyed by the
     * producer. None of these producers has a finding they could remove, so both are
     * refused at load rather than accepted and inert.
     */
    #[Test]
    #[DataProvider('provideProducerSuppressions')]
    public function itRefusesPerRuleSuppressionOnProjectAndDirectiveProducers(string $producer, string $option, string $value): void
    {
        self::assertStringContainsString(
            \sprintf('Option "%s" for rule "%s" can never apply', $option, $producer),
            $this->refusalFrom(['--rule-opt' => [\sprintf('%s:%s=%s', $producer, $option, $value)]]),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideProducerSuppressions(): iterable
    {
        foreach ([self::LAYER_PRODUCER, ArchitectureChannels::DIRECTION_USE, self::DIRECTIVE_PRODUCER] as $producer) {
            yield $producer . ' paths' => [$producer, 'suppress_paths', 'regex:.*'];
            yield $producer . ' namespaces' => [$producer, 'suppress_namespaces', 'subtree:Silencing'];
        }
    }

    /**
     * Path 5 by count, fourth by kind: the producer's own `enabled` option.
     * The validator answers to the producer's options, so switching the
     * producer off switches its diagnostics off — which is what the rule
     * class used to do with an early return.
     */
    /**
     * @param list<string> $owned
     */
    #[Test]
    #[DataProvider('provideProducers')]
    public function itSilencesEveryDiagnosticAProducerOwnsWhenDisablingTheProducerByOption(string $producer, array $owned): void
    {
        self::assertSame(
            array_values(array_diff(self::allDiagnostics(), $owned)),
            $this->diagnosticsFrom(['--rule-opt' => [$producer . ':enabled=false']]),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDiagnostics(): iterable
    {
        foreach (self::allDiagnostics() as $diagnostic) {
            yield $diagnostic => [$diagnostic];
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideProducers(): iterable
    {
        yield self::LAYER_PRODUCER => [self::LAYER_PRODUCER, self::LAYER_DIAGNOSTICS];
        yield ArchitectureChannels::DIRECTION_USE => [ArchitectureChannels::DIRECTION_USE, [ArchitectureChannels::DIRECTION_USE]];
        yield self::DIRECTIVE_PRODUCER => [self::DIRECTIVE_PRODUCER, self::DIRECTIVE_DIAGNOSTICS];
        foreach (self::LIMIT_DIAGNOSTICS as $producer => $channel) {
            yield $producer => [$producer, [$channel]];
        }
    }

    /**
     * @return list<string>
     */
    private static function allDiagnostics(): array
    {
        return [...self::FILTER_EXEMPT, ...self::DIRECTIVE_DIAGNOSTICS, ...array_values(self::LIMIT_DIAGNOSTICS)];
    }

    /**
     * The diagnostics a run reports, in the enumeration's own order so a
     * comparison names what is missing rather than what moved.
     *
     * @param array<string, mixed> $extraOptions
     *
     * @return list<string>
     */
    private function diagnosticsFrom(array $extraOptions): array
    {
        $tester = $this->executeCheck($extraOptions);

        $report = json_decode(self::extractJsonObject($tester->getDisplay()), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['violations'] ?? null);

        $reported = [];
        foreach ($report['violations'] as $finding) {
            $reported[] = new FindingChannel($finding['channel'])->code;
        }

        return array_values(array_filter(
            self::allDiagnostics(),
            static fn(string $diagnostic): bool => \in_array($diagnostic, $reported, true),
        ));
    }

    /**
     * The refusal text of a run that must be refused at load: exit 3, nothing analysed.
     *
     * @param array<string, mixed> $extraOptions
     */
    private function refusalFrom(array $extraOptions): string
    {
        $tester = $this->executeCheck($extraOptions);
        $output = $tester->getDisplay() . $tester->getErrorOutput();
        self::assertSame(3, $tester->getStatusCode(), $output);
        $document = json_decode(self::extractJsonObject($tester->getDisplay()), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsString($document['error'] ?? null, $output);

        return $document['error'];
    }

    /**
     * @param array<string, mixed> $extraOptions
     */
    private function executeCheck(array $extraOptions): CommandTester
    {
        /** @var CheckCommand $command */
        $command = (new ContainerFactory())->create()->get(CheckCommand::class);
        $application = new Application();
        $application->addCommand($command);
        $tester = new CommandTester($command);

        // The project root is read from the working directory; the fixture's
        // own composer.json makes this run cover its project.
        $previous = (string) getcwd();
        chdir($this->tempDir);

        try {
            $tester->execute([
                '--config' => $this->tempDir . '/qmx.yaml',
                '--format' => 'json',
                '--workers' => 0,
                '--no-cache' => true,
                '--no-progress' => true,
                '--fail-on' => 'none',
                ...$extraOptions,
            ], ['capture_stderr_separately' => true]);
        } finally {
            chdir($previous);
        }

        return $tester;
    }

    /**
     * Configuration warnings may precede the document on the same stream.
     */
    private static function extractJsonObject(string $output): string
    {
        foreach (str_split($output) as $offset => $char) {
            if ($char !== '{') {
                continue;
            }

            $candidate = substr($output, $offset);
            json_decode($candidate, true);
            if (json_last_error() === \JSON_ERROR_NONE) {
                return $candidate;
            }
        }

        return $output;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        foreach (array_diff($entries === false ? [] : $entries, ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }
}
