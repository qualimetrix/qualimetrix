<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\Refusal;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Tests\Infrastructure\Console\Support\SplitStreamConsoleOutput;
use RuntimeException;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * The three outcomes a run can end on, and where each one is written.
 *
 * A {@see ConfigurationRefusal} and a bare `InvalidArgumentException`-shaped
 * fallback both answer exit code 3, an internal error answers 1; a JSON
 * format gets the `{error, exit_code, position, source, manual, further_errors}` envelope on stdout, anything else gets
 * one framed sentence on stderr; every write survives `-q`; a trace is added
 * only for an internal error and only from `VERBOSITY_VERBOSE` up.
 */
#[CoversClass(RefusalPresenter::class)]
final class RefusalPresenterTest extends TestCase
{
    #[Test]
    public function itKeepsDistinctInputBytesInTheJsonRefusalEnvelope(): void
    {
        $output = self::terminalOutput();
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, "--name\xFF"),
            "unknown value K\xFE and literal 50%",
        );
        self::assertSame(3, $this->presenter()->refusal($output, 'json', $refusal));
        self::assertSame('', $output->errorOutputContent());
        $envelope = json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('Configuration error: unknown value K%FE and literal 50%25', $envelope['error']);
        self::assertSame('--name%FF', $envelope['source'][0]['name']);
        self::assertSame(2, $envelope['invalidUtf8Replaced']);
    }

    #[Test]
    public function itAnswersAConfigurationRefusalOnStderrWithCodeThree(): void
    {
        $output = self::terminalOutput();
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--group'),
            'unknown group "bogus"',
        );

        $exit = $this->presenter()->refusal($output, null, $refusal);

        self::assertSame(3, $exit);
        self::assertSame('', $output->standardOutputContent());
        self::assertStringContainsString('Configuration error: unknown group "bogus"', $output->errorOutputContent());
    }

    #[Test]
    public function itClassifiesEveryFileTargetFailureKindIntoItsRefusalFamily(): void
    {
        $configurationKinds = [
            FileTargetFailureKind::UnsupportedScheme,
            FileTargetFailureKind::Directory,
            FileTargetFailureKind::DirectoryMissing,
            FileTargetFailureKind::ForeignDescriptor,
        ];

        foreach (FileTargetFailureKind::cases() as $kind) {
            $output = self::terminalOutput();
            $exit = $this->presenter()->unhandled($output, 'json', new FileTargetFailure($kind, '/tmp/target', 'failed'));
            $envelope = json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR);

            self::assertSame(3, $exit, $kind->name);
            self::assertSame('', $output->errorOutputContent(), $kind->name);
            self::assertStringContainsString('/tmp/target', $envelope['error'], $kind->name);
            self::assertStringStartsWith(
                \in_array($kind, $configurationKinds, true) ? 'Configuration error:' : 'Environment error:',
                $envelope['error'],
                $kind->name,
            );
            self::assertSame(\in_array($kind, $configurationKinds, true) ? 'resolved' : null, $envelope['source'][0]['kind'] ?? null, $kind->name);
        }
    }

    #[Test]
    public function itKeepsAnEnvironmentFailureAfterPublishedReportOnStderr(): void
    {
        $output = self::terminalOutput();
        $presenter = $this->presenter();
        $presenter->beginInvocation()->commit();
        $exit = $presenter->unhandled(
            $output,
            'json',
            new FileTargetFailure(FileTargetFailureKind::PartialWrite, '/tmp/profile.json', 'wrote 4 of 8 bytes'),
        );

        self::assertSame(3, $exit);
        self::assertSame('', $output->standardOutputContent());
        self::assertStringContainsString('Environment error:', $output->errorOutputContent());
        self::assertStringContainsString('/tmp/profile.json', $output->errorOutputContent());
    }

    #[Test]
    #[TestWith(['json'])]
    #[TestWith(['sarif'])]
    #[TestWith(['gitlab'])]
    #[TestWith(['metrics'])]
    #[TestWith(['suppressed'])]
    public function itAnswersAConfigurationRefusalAsAnEnvelopeOnEveryJsonFormat(string $format): void
    {
        $output = self::terminalOutput();
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--group'),
            'unknown group "bogus"',
        );

        $exit = $this->presenter()->refusal($output, $format, $refusal);

        self::assertSame(3, $exit);
        self::assertSame('', $output->errorOutputContent());
        self::assertSame(
            ['error' => 'Configuration error: unknown group "bogus"', 'exit_code' => 3, 'position' => null, 'source' => [['kind' => 'cli', 'name' => '--group', 'imported_by' => null]], 'manual' => 'qmx man', 'further_errors' => []],
            json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * `health` is the case that was missed: its formatter prints a text table,
     * and an envelope written into that stream left a reader of the table a
     * JSON document instead of the sentence on stderr.
     */
    #[Test]
    #[TestWith(['text'])]
    #[TestWith(['summary'])]
    #[TestWith(['health'])]
    #[TestWith(['checkstyle'])]
    #[TestWith(['github'])]
    #[TestWith(['html'])]
    public function itAnswersAConfigurationRefusalOnStderrUnderEveryNonJsonFormat(string $format): void
    {
        $output = self::terminalOutput();
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--group'),
            'unknown group "bogus"',
        );

        $exit = $this->presenter()->refusal($output, $format, $refusal);

        self::assertSame(3, $exit);
        self::assertSame('', $output->standardOutputContent());
        self::assertStringContainsString('Configuration error: unknown group "bogus"', $output->errorOutputContent());
    }

    /**
     * One exit code, one framing. The fallback stays a separate method so the
     * inputs still reaching it remain a call count, but a reader of the
     * message cannot tell the two paths apart and has no reason to: both are
     * the same refusal of what they typed.
     */
    #[Test]
    public function itFramesAFallbackRefusalLikeACarriedOne(): void
    {
        $fallback = self::terminalOutput();
        $carried = self::terminalOutput();

        $exit = $this->presenter()->fallbackRefusal($fallback, null, new RuntimeException('bad value'));
        $this->presenter()->refusal(
            $carried,
            null,
            ConfigurationRefusal::aboutInput(ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--x'), 'bad value'),
        );

        self::assertSame(3, $exit);
        self::assertStringContainsString('Configuration error: bad value', $fallback->errorOutputContent());
        self::assertSame(
            strtok($carried->errorOutputContent(), "\n"),
            strtok($fallback->errorOutputContent(), "\n"),
        );
        self::assertStringContainsString('Source: option --x.', $carried->errorOutputContent());
        self::assertStringNotContainsString('Source:', $fallback->errorOutputContent());
    }

    #[Test]
    public function itNamesThePresetThatWroteARefusedWinnerEvenUnderQuiet(): void
    {
        $output = self::terminalOutput(OutputInterface::VERBOSITY_QUIET);
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::Preset, 'strict'),
            'parallel.workers must be a non-negative integer.',
        );

        $this->presenter()->refusal($output, 'text', $refusal);

        self::assertStringContainsString('Source: preset "strict".', $output->errorOutputContent());
        self::assertSame('', $output->standardOutputContent());
    }

    #[Test]
    public function itNamesEveryContributorIncludingItsImporterWithoutRepeatingMentionedSources(): void
    {
        $output = self::terminalOutput();
        $preset = ConfigurationOrigin::of(ConfigurationSource::Preset, 'strict');
        $file = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, '/p/shared.yaml')->importedThrough(
            ConfigurationOrigin::of(ConfigurationSource::ConfigFile, '/p/qmx.yaml'),
        );
        $refusal = ConfigurationRefusal::acrossLayers([$preset, $file], null, 'Values from preset "strict" conflict.');

        $this->presenter()->refusal($output, null, $refusal);

        self::assertSame(1, substr_count($output->errorOutputContent(), 'preset "strict"'));
        self::assertStringContainsString(
            'Source: configuration file "/p/shared.yaml" (imported by configuration file "/p/qmx.yaml").',
            $output->errorOutputContent(),
        );
    }

    #[Test]
    public function itPrintsEveryIndependentRefusalWithItsSourceAndTheirNumber(): void
    {
        $output = self::terminalOutput(OutputInterface::VERBOSITY_QUIET);
        $refusal = ConfigurationRefusal::aboutCommandLineInput('--x', 'first <fg=bogus>tag</>')->followedBy([
            ConfigurationRefusal::aboutConfigFileDocument('qmx.yaml', 'second <fg=bogus>tag</>'),
            ConfigurationRefusal::aboutConfigFileDocument('qmx.yaml', 'third of configuration file "qmx.yaml"'),
        ]);

        self::assertSame(3, $this->presenter()->refusal($output, null, $refusal));

        self::assertSame(
            [
                'Configuration error: first <fg=bogus>tag</>',
                'Source: option --x.',
                'Configuration error: second <fg=bogus>tag</>',
                'Source: configuration file "qmx.yaml".',
                'Configuration error: third of configuration file "qmx.yaml"',
                '3 configuration errors. Later checks did not run, so more may follow once these are fixed.',
                ProductIdentity::pointerText(),
            ],
            explode("\n", rtrim($output->errorOutputContent())),
        );
    }

    #[Test]
    public function itAddsNoNumberToASingleRefusal(): void
    {
        $output = self::terminalOutput();

        $this->presenter()->refusal($output, null, ConfigurationRefusal::aboutCommandLineInput('--x', 'only'));

        self::assertSame(
            ['Configuration error: only', 'Source: option --x.', ProductIdentity::pointerText()],
            explode("\n", rtrim($output->errorOutputContent())),
        );
    }

    #[Test]
    public function itListsTheOtherRefusalsInTheEnvelopeEachWithItsPositionAndSource(): void
    {
        $output = self::terminalOutput();
        $imported = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'base.yaml')
            ->importedThrough(ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'qmx.yaml'));
        $refusal = ConfigurationRefusal::aboutCommandLineInput('--x', 'first')->followedBy([
            ConfigurationRefusal::at($imported, RefusedPosition::closed(['format'], 'nope', ['json']), 'second'),
        ]);

        $this->presenter()->refusal($output, 'json', $refusal);

        $root = ['kind' => 'file', 'name' => 'qmx.yaml', 'imported_by' => null];
        self::assertSame(
            [
                'error' => 'Configuration error: first',
                'exit_code' => 3,
                'position' => null,
                'source' => [['kind' => 'cli', 'name' => '--x', 'imported_by' => null]],
                'manual' => 'qmx man',
                'further_errors' => [[
                    'error' => 'Configuration error: second',
                    'position' => ['path' => ['format'], 'written' => 'nope', 'accepted' => ['json'], 'closed' => true],
                    'source' => [['kind' => 'file', 'name' => 'base.yaml', 'imported_by' => $root]],
                    'manual' => 'qmx man config format',
                ]],
            ],
            json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function itAnswersAnInternalErrorWithTheInternalHeaderAndCodeFive(): void
    {
        $output = self::terminalOutput();

        $exit = $this->presenter()->unhandled($output, null, new RuntimeException('boom'));

        self::assertSame(5, $exit);
        self::assertStringContainsString('Internal error: boom', $output->errorOutputContent());
    }

    #[Test]
    public function itAnswersAnInternalErrorAsAnEnvelopeUnderAJsonFormat(): void
    {
        $output = self::terminalOutput();

        $exit = $this->presenter()->unhandled($output, 'json', new RuntimeException('boom'));

        self::assertSame(5, $exit);
        self::assertSame(
            ['error' => 'Internal error: boom', 'exit_code' => 5, 'position' => null, 'source' => null, 'manual' => 'qmx man', 'further_errors' => []],
            json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function itOmitsTheTraceBelowVerboseVerbosity(): void
    {
        $output = self::terminalOutput(OutputInterface::VERBOSITY_NORMAL);

        $this->presenter()->unhandled($output, null, new RuntimeException('boom'));

        self::assertStringNotContainsString('Stack trace', $output->errorOutputContent());
    }

    #[Test]
    public function itPrintsTheTraceFromVerboseUpwardsForAnInternalErrorOnly(): void
    {
        $output = self::terminalOutput(OutputInterface::VERBOSITY_VERBOSE);

        $this->presenter()->unhandled($output, null, new RuntimeException('boom'));

        self::assertStringContainsString('Stack trace', $output->errorOutputContent());
    }

    #[Test]
    public function itNeverPrintsATraceForARefusal(): void
    {
        $output = self::terminalOutput(OutputInterface::VERBOSITY_VERY_VERBOSE);
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--group'),
            'unknown group "bogus"',
        );

        $this->presenter()->refusal($output, null, $refusal);

        self::assertStringNotContainsString('Stack trace', $output->errorOutputContent());
    }

    #[Test]
    public function itKeepsTheRefusalSentenceVisibleUnderQuiet(): void
    {
        // The message that ends the run is not payload `-q` may swallow — only
        // the report and the progress frame are.
        $output = self::terminalOutput(OutputInterface::VERBOSITY_QUIET);
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--group'),
            'unknown group "bogus"',
        );

        $this->presenter()->refusal($output, null, $refusal);

        self::assertStringContainsString('Configuration error: unknown group "bogus"', $output->errorOutputContent());
    }

    #[Test]
    public function itKeepsTheEnvelopeVisibleUnderQuiet(): void
    {
        $output = self::terminalOutput(OutputInterface::VERBOSITY_QUIET);
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--group'),
            'unknown group "bogus"',
        );

        $exit = $this->presenter()->refusal($output, 'json', $refusal);

        self::assertSame(3, $exit);
        self::assertSame(
            ['error' => 'Configuration error: unknown group "bogus"', 'exit_code' => 3, 'position' => null, 'source' => [['kind' => 'cli', 'name' => '--group', 'imported_by' => null]], 'manual' => 'qmx man', 'further_errors' => []],
            json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * A refusal message can embed raw CLI input the
     * user typed (an option value quoted back into the message, e.g.
     * `snapshot:export --format=dot --direction=<garbage>`), and PHP argv bytes are not
     * guaranteed valid UTF-8. Before the fix, `json_encode(...,
     * JSON_THROW_ON_ERROR)` on such a message threw a `JsonException` out of
     * `writeEnvelope()`, escaping the command's own `catch
     * (ConfigurationRefusal)` block and landing in the outer ladder as an
     * internal error — exit code 1 instead of the exit code 3 this refusal
     * had already committed to returning. `JSON_INVALID_UTF8_SUBSTITUTE`
     * keeps the envelope valid JSON instead.
     */
    #[Test]
    public function itKeepsTheEnvelopeParseableForAMessageContainingInvalidUtf8(): void
    {
        $output = self::terminalOutput();
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--direction'),
            "Unknown direction \"\xff\xfe\". Supported directions: LR, TB, RL, BT.",
        );

        $exit = $this->presenter()->refusal($output, 'json', $refusal);

        self::assertSame(3, $exit);
        $decoded = json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(3, $decoded['exit_code']);
        self::assertStringContainsString('Configuration error: Unknown direction', $decoded['error']);
    }

    /**
     * The sibling of the invalid-UTF-8 case above. A refusal quotes what the
     * user typed and, for a git scope, what git printed — and git prints
     * commit subjects, which repository authors write. A well-formed console
     * tag with a bad value makes the formatter throw; the ladder above then
     * reports the formatter's complaint and the refusal is lost.
     */
    #[Test]
    public function itKeepsTheRefusalSentenceIntactForAMessageCarryingConsoleMarkup(): void
    {
        $output = self::terminalOutput();

        $exit = $this->presenter()->fallbackRefusal(
            $output,
            null,
            new RuntimeException('Git reference "<fg=bogus>x" does not resolve to a commit.'),
        );

        self::assertSame(3, $exit);
        self::assertStringContainsString(
            'Git reference "<fg=bogus>x" does not resolve to a commit.',
            $output->errorOutputContent(),
        );
    }

    #[Test]
    public function itKeepsTheEnvelopeParseableForAMessageCarryingConsoleMarkup(): void
    {
        $output = self::terminalOutput();
        $message = 'Git reference "a6e7" does not resolve to a commit. git: hint: subj <fg=bogus> 422';

        $exit = $this->presenter()->fallbackRefusal($output, 'json', new RuntimeException($message));

        self::assertSame(3, $exit);
        $decoded = json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(3, $decoded['exit_code']);
        self::assertSame('Configuration error: ' . $message, $decoded['error']);
    }

    /**
     * The free-text stderr shape gains the documentation pointer; the JSON
     * envelope stays closed at `{error, exit_code}` (covered separately
     * below).
     */
    #[Test]
    public function itAppendsTheDocumentationPointerOnAConfigurationRefusal(): void
    {
        $output = self::terminalOutput();
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--group'),
            'unknown group "bogus"',
        );

        $this->presenter()->refusal($output, null, $refusal);

        self::assertStringContainsString(ProductIdentity::pointerText(), $output->errorOutputContent());
    }

    #[Test]
    public function itAppendsTheDocumentationPointerOnAFallbackRefusal(): void
    {
        $output = self::terminalOutput();

        $this->presenter()->fallbackRefusal($output, null, new RuntimeException('bad value'));

        self::assertStringContainsString(ProductIdentity::pointerText(), $output->errorOutputContent());
    }

    #[Test]
    public function itAppendsTheDocumentationPointerOnAnInternalError(): void
    {
        $output = self::terminalOutput();

        $this->presenter()->unhandled($output, null, new RuntimeException('boom'));

        self::assertStringContainsString(ProductIdentity::pointerText(), $output->errorOutputContent());
    }

    /**
     * {@see self::itKeepsTheRefusalSentenceVisibleUnderQuiet()}'s sibling for
     * the pointer specifically: `--quiet` does not apply to a refusal, and
     * that includes the pointer riding along with it.
     */
    #[Test]
    public function itKeepsTheDocumentationPointerVisibleUnderQuiet(): void
    {
        $output = self::terminalOutput(OutputInterface::VERBOSITY_QUIET);
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--group'),
            'unknown group "bogus"',
        );

        $this->presenter()->refusal($output, null, $refusal);

        self::assertStringContainsString(ProductIdentity::pointerText(), $output->errorOutputContent());
    }

    /**
     * A refusal addressed to a position publishes it: the path as segments,
     * what was written there, and the spellings accepted there.
     */
    #[Test]
    public function itPublishesTheRefusedPositionInTheEnvelope(): void
    {
        $output = self::terminalOutput();
        $refusal = ConfigurationRefusal::atResolvedKey(
            RefusedPosition::closed(['computed_metrics', 'health', 'nope'], 'nope', ['complexity', 'cohesion']),
            'unknown dimension',
        );

        $this->presenter()->refusal($output, 'json', $refusal);

        self::assertSame(
            ['path' => ['computed_metrics', 'health', 'nope'], 'written' => 'nope', 'accepted' => ['complexity', 'cohesion'], 'closed' => true],
            json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR)['position'],
        );
    }

    /**
     * The document has one shape whatever ended the run: a refusal with no
     * position, the fallback and an internal error all carry `position: null`.
     */
    #[Test]
    public function itCarriesANullPositionWhenTheRunEndedWithoutOne(): void
    {
        $presenter = $this->presenter();
        $outputs = [self::terminalOutput(), self::terminalOutput(), self::terminalOutput()];

        $presenter->refusal($outputs[0], 'json', ConfigurationRefusal::aboutResolvedInput('no position', 'paths'));
        $presenter->fallbackRefusal($outputs[1], 'json', new RuntimeException('fallback'));
        $presenter->unhandled($outputs[2], 'json', new RuntimeException('defect'));

        foreach ($outputs as $output) {
            $envelope = json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(['error', 'exit_code', 'position', 'source', 'manual', 'further_errors'], array_keys($envelope));
            self::assertNull($envelope['position']);
        }
    }

    /**
     * `source` names what a configuration refusal is about — one entry, or
     * every contributing layer, with the importing file of an imported one —
     * and is null for the outcomes that are not configuration refusals.
     */
    #[Test]
    public function itPublishesEverySourceARefusalNames(): void
    {
        $presenter = $this->presenter();
        $outputs = [self::terminalOutput(), self::terminalOutput(), self::terminalOutput()];
        $file = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, '/p/qmx.yaml');
        $shared = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, '/p/shared.yaml')->importedThrough($file);

        $presenter->refusal($outputs[0], 'json', ConfigurationRefusal::acrossLayers(
            [ConfigurationOrigin::of(ConfigurationSource::Preset, 'strict'), $shared],
            null,
            'cycle',
        ));
        $presenter->fallbackRefusal($outputs[1], 'json', new RuntimeException('fallback'));
        $presenter->unhandled($outputs[2], 'json', new RuntimeException('defect'));

        $sources = array_map(
            static fn(SplitStreamConsoleOutput $output): mixed => json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR)['source'],
            $outputs,
        );

        self::assertSame([
            [
                ['kind' => 'preset', 'name' => 'strict', 'imported_by' => null],
                ['kind' => 'file', 'name' => '/p/shared.yaml', 'imported_by' => ['kind' => 'file', 'name' => '/p/qmx.yaml', 'imported_by' => null]],
            ],
            null,
            null,
        ], $sources);
    }

    /** The importer chain is published to its end, not to a fixed depth. */
    #[Test]
    public function itPublishesAnImporterChainTwoLevelsDeep(): void
    {
        $output = self::terminalOutput();
        $root = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'qmx.yaml');
        $middle = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'cfg/team.yaml')->importedThrough($root);
        $leaf = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'cfg/base.yaml')->importedThrough($middle);

        $this->presenter()->refusal($output, 'json', ConfigurationRefusal::aboutDocument($leaf, 'not found'));

        self::assertSame(
            [['kind' => 'file', 'name' => 'cfg/base.yaml', 'imported_by' => ['kind' => 'file', 'name' => 'cfg/team.yaml', 'imported_by' => ['kind' => 'file', 'name' => 'qmx.yaml', 'imported_by' => null]]]],
            json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR)['source'],
        );
    }

    /**
     * The JSON envelope carries the command as a value of its own, not the
     * line a person reads.
     */
    #[Test]
    public function itKeepsTheDocumentationPointerOutOfTheJsonEnvelope(): void
    {
        $output = self::terminalOutput();
        $refusal = ConfigurationRefusal::aboutInput(
            ConfigurationOrigin::of(ConfigurationSource::CommandLine, '--group'),
            'unknown group "bogus"',
        );

        $this->presenter()->refusal($output, 'json', $refusal);

        self::assertSame(
            ['error', 'exit_code', 'position', 'source', 'manual', 'further_errors'],
            array_keys(json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR)),
        );
        self::assertStringNotContainsString('qualimetrix.dev', $output->standardOutputContent());
    }

    /**
     * Once a command has published its document on stdout, a second document
     * there would leave neither parseable: what ends the run is a sentence on
     * stderr, whatever the format, with the code of its kind.
     */
    #[Test]
    public function itKeepsStdoutToThePublishedReportWhenTheRunEndsAfterIt(): void
    {
        $refused = self::terminalOutput();
        $failed = self::terminalOutput();

        $presenter = $this->presenter();
        $presenter->beginInvocation()->commit();
        $refusalExit = $presenter->unhandled(
            $refused,
            'json',
            ConfigurationRefusal::aboutCommandLineInput('--profile', 'Failed to write the export'),
        );
        $failureExit = $presenter->unhandled($failed, 'json', new RuntimeException('boom'));

        self::assertSame(3, $refusalExit);
        self::assertSame('', $refused->standardOutputContent());
        self::assertStringContainsString('Configuration error: Failed to write the export', $refused->errorOutputContent());
        self::assertSame(5, $failureExit);
        self::assertSame('', $failed->standardOutputContent());
        self::assertStringContainsString('Internal error: boom', $failed->errorOutputContent());
    }

    #[Test]
    public function itReportsAJsonRefusalOnStderrWhenStdoutCannotBeWritten(): void
    {
        $readOnly = fopen('php://temp', 'rb');
        $stderr = fopen('php://temp', 'w+b');
        self::assertIsResource($readOnly);
        self::assertIsResource($stderr);

        $output = new class ($readOnly, $stderr) extends StreamOutput implements ConsoleOutputInterface {
            /** @var array<int, ConsoleSectionOutput> */
            private array $sections = [];

            private OutputInterface $errorOutput;

            /**
             * @param resource $stdout
             * @param resource $stderr
             */
            public function __construct($stdout, $stderr)
            {
                parent::__construct($stdout);
                $this->errorOutput = new StreamOutput($stderr);
            }

            public function getErrorOutput(): OutputInterface
            {
                return $this->errorOutput;
            }

            public function setErrorOutput(OutputInterface $error): void
            {
                $this->errorOutput = $error;
            }

            public function section(): ConsoleSectionOutput
            {
                if (!$this->errorOutput instanceof StreamOutput) {
                    throw new LogicException('Error output has no stream');
                }

                return new ConsoleSectionOutput($this->errorOutput->getStream(), $this->sections, $this->getVerbosity(), false, $this->getFormatter());
            }
        };

        $previousHandler = static fn(int $severity, string $message): bool => true;
        set_error_handler($previousHandler);
        $activeHandler = null;
        try {
            $exit = $this->presenter()->refusal($output, 'json', ConfigurationRefusal::aboutCommandLineInput('--output', 'cannot publish report'));
            $activeHandler = set_error_handler($previousHandler);
            restore_error_handler();
            rewind($stderr);
            $diagnostic = stream_get_contents($stderr);

            self::assertSame($previousHandler, $activeHandler);
            self::assertSame(3, $exit);
            self::assertIsString($diagnostic);
            self::assertStringContainsString('Configuration error: cannot publish report', $diagnostic);
        } finally {
            if ($activeHandler !== null && $activeHandler !== $previousHandler) {
                restore_error_handler();
            }
            restore_error_handler();
            fclose($readOnly);
            fclose($stderr);
        }
    }

    #[Test]
    public function itStopsALiveProgressFrameBeforePresenting(): void
    {
        $output = self::terminalOutput();
        $errorStream = new ErrorStream();
        $before = $errorStream->progressSection($output);
        self::assertInstanceOf(ConsoleSectionOutput::class, $before);

        (new RefusalPresenter($errorStream))->unhandled($output, null, new RuntimeException('boom'));

        // stopProgress() forgets the section; asking again draws a fresh one
        // rather than handing back the frame that was live during the write.
        $after = $errorStream->progressSection($output);
        self::assertNotSame($before, $after);
    }

    #[Test]
    public function itRevokesASavedFallbackBetweenMessages(): void
    {
        $stream = new ErrorStream();
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        $saved = $stream->boundWriter($output);
        $messages = static function () use ($stream): iterable {
            yield 'first';
            $stream->channels()->requireSeparateWriter();
            yield 'second';
        };
        $saved->write($messages());
        $stream->reset();
        $saved->write('stale');
        self::assertSame('first', $output->fetch());
    }

    #[Test]
    public function itRevokesSavedWritersAndProgressWithoutErasingTheFrame(): void
    {
        $stream = new ErrorStream();
        $presenter = new RefusalPresenter($stream);
        $output = new SplitStreamConsoleOutput(stderrDecorated: true, verbosity: OutputInterface::VERBOSITY_VERBOSE);
        $presenter->beginInvocation();
        $saved = $stream->writer($output);
        $frame = $stream->progressSection($output);
        self::assertNotNull($frame);
        $frame->overwrite('visible');
        $before = $output->errorOutputContent();
        $presenter->channels()->blockDiagnostics();
        $presenter->channels()->protectAnswer();
        $saved->writeln('late');
        $frame->clear();
        $frame->overwrite('redraw');
        $stream->diagnostic('worker');
        $stream->reset();
        self::assertNull($stream->progressSection($output));
        self::assertSame(5, $presenter->unhandled($output, 'json', new LogicException('failure')));
        self::assertSame($before, $output->errorOutputContent());
        self::assertSame('', $output->standardOutputContent());
        $presenter->endInvocation();

        $presenter->beginInvocation();
        $saved->writeln('stale');
        $stream->write($output, 'fresh');
        self::assertStringNotContainsString('stale', $output->errorOutputContent());
        self::assertStringContainsString('fresh', $output->errorOutputContent());
        $presenter->endInvocation();
    }

    #[Test]
    public function itKeepsOneAnswerThroughNestedFinalizationAndResetsAtTheNextEntry(): void
    {
        $presenter = $this->presenter();
        $output = self::terminalOutput(OutputInterface::VERBOSITY_VERBOSE);
        $presenter->beginInvocation();
        $presenter->beginInvocation();
        $presenter->fallbackRefusal($output, 'json', new RuntimeException('original'));
        $presenter->endInvocation();
        self::assertFalse($presenter->channels()->envelopeAvailable());
        $presenter->unhandled($output, 'json', new LogicException('loader failed'));
        self::assertSame(3, json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
        self::assertStringContainsString('loader failed', $output->errorOutputContent());
        self::assertStringContainsString('Stack trace', $output->errorOutputContent());
        $presenter->endInvocation();
        $presenter->beginInvocation();
        self::assertTrue($presenter->channels()->envelopeAvailable());
        $presenter->endInvocation();
    }

    private function presenter(): RefusalPresenter
    {
        return new RefusalPresenter(new ErrorStream());
    }

    private static function terminalOutput(int $verbosity = OutputInterface::VERBOSITY_NORMAL): SplitStreamConsoleOutput
    {
        return new SplitStreamConsoleOutput(stderrDecorated: false, verbosity: $verbosity);
    }
}
