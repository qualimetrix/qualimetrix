<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\LayerAssignment;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Console\Invocation\Configuration\Diagnostics\AnalysisPreflightProfile;
use Qualimetrix\Infrastructure\Console\LayerAssignment\LayerAssignmentCommand;
use Qualimetrix\Infrastructure\Console\LayerAssignment\LayerAssignmentJsonPresenter;
use Qualimetrix\Infrastructure\Console\LayerAssignment\LayerAssignmentResolver;
use Qualimetrix\Infrastructure\Console\LayerAssignment\LayerAssignmentTextPresenter;
use Qualimetrix\Infrastructure\Console\Refusal\ConsoleExitCode;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Functional tests for {@see LayerAssignmentCommand}.
 *
 * Tests cover the exit-code contract: SUCCESS for any informational outcome
 * about an analysed class
 * (including "no layer matches"), `ConsoleExitCode::Refusal` (3) for
 * malformed input, an FQN naming no analysed class, or a configuration-load
 * error recognised as the user's to fix, FAILURE for anything else the
 * configuration step throws.
 *
 * The "command-vs-runtime agreement" regression test pins the key invariant:
 * the command MUST report the same layer assignment the runtime
 * ({@see LayerRegistry::resolveLayer()}) would resolve. Since the command
 * delegates to {@see LayerRegistry::resolveAll()} (whose first entry is the
 * same value `resolveLayer()` returns), they agree by construction — this
 * test guards against future refactors that would re-introduce a parallel
 * matching path inside the command.
 */
#[CoversClass(LayerAssignmentCommand::class)]
#[CoversClass(LayerAssignmentJsonPresenter::class)]
#[CoversClass(LayerAssignmentTextPresenter::class)]
#[CoversClass(LayerAssignmentResolver::class)]
final class LayerAssignmentCommandTest extends TestCase
{
    private static ?ContainerBuilder $container = null;

    public static function tearDownAfterClass(): void
    {
        self::$container = null;
    }

    private static function container(): ContainerBuilder
    {
        $container = self::$container ??= (new ContainerFactory())->create();
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        if (!$manifest instanceof ManifestSnapshotControlInterface) {
            throw new LogicException('The command fixture has no manifest snapshot lifetime owner.');
        }
        $manifest->beginInvocation();

        return $container;
    }
    private string $tempDir;

    private string $originalMemoryLimit = '';

    private string $originalWorkingDirectory = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qmx-debug-layer-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o755, true);
        $workingDirectory = getcwd();
        self::assertNotFalse($workingDirectory);
        $this->originalWorkingDirectory = $workingDirectory;
        chdir($this->tempDir);
        $current = \ini_get('memory_limit');
        $this->originalMemoryLimit = $current !== false ? $current : '-1';
    }

    protected function tearDown(): void
    {
        chdir($this->originalWorkingDirectory);
        if (is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
        // Restore the original memory_limit so tests that exercise the
        // RuntimeConfigurator hook don't leak ini state into subsequent tests.
        ini_set('memory_limit', $this->originalMemoryLimit);
    }

    #[Test]
    public function itProjectsAllViewsInDeclarationOrderOrOnlyTheRequestedView(): void
    {
        $this->declareClasses(['App\\Service\\Foo']);
        $config = $this->tempDir . '/views.yaml';
        file_put_contents($config, <<<'YAML'
            paths: [source]
            architecture:
              views:
                roles:
                  layers: [{name: service, patterns: ['App\Service\**']}]
                contexts:
                  layers: [{name: service, patterns: ['Other\**']}]
            YAML);
        $args = ['fqn' => 'app\\service\\foo', '--config' => $config];
        $tester = $this->newTester();
        self::assertSame(Command::SUCCESS, $tester->execute($args + ['--format' => 'json']), $tester->getDisplay());
        $all = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('App\\Service\\Foo', $all['fqn']);
        self::assertSame(['roles', 'contexts'], array_column($all['views'], 'view'));
        self::assertSame('service', $all['views'][0]['assigned']['layer']);
        self::assertNull($all['views'][1]['assigned']);

        $tester = $this->newTester();
        self::assertSame(Command::SUCCESS, $tester->execute($args + ['--view' => 'contexts', '--format' => 'json']));
        $selected = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([$all['views'][1]], $selected['views']);

        $tester = $this->newTester();
        self::assertSame(Command::SUCCESS, $tester->execute($args));
        self::assertStringContainsString('View "roles":', $tester->getDisplay());
        self::assertStringContainsString('View "contexts":', $tester->getDisplay());
        self::assertSame(1, substr_count($tester->getDisplay(), 'Docs:'));

        $tester = $this->newTester();
        self::assertSame(ConsoleExitCode::Refusal->value, $tester->execute($args + ['--view' => 'Roles', '--format' => 'json']));
        $error = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $error);
        self::assertArrayNotHasKey('views', $error);
    }

    #[Test]
    public function itReportsAUniqueAssignmentForAClassMatchingOneLayer(): void
    {
        $configPath = $this->writeConfig([
            ['controller', ['App\\Controller\\**']],
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['App\\Service\\UserService']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Service\\UserService',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Class: App\\Service\\UserService', $output);
        self::assertStringContainsString('Assigned to: service', $output);
        self::assertStringContainsString('Matched by: pattern "App\\Service\\**"', $output);
        self::assertStringContainsString('Would also match (in declaration order):', $output);
        self::assertStringContainsString('(none', $output);
        self::assertStringNotContainsString('Diagnostic hint:', $output);
    }

    #[Test]
    public function itAcceptsTheStrictPresetBeforeResolvingAnAssignment(): void
    {
        $config = $this->writeConfig([['service', ['App\\Service\\**']]]);
        $this->declareClasses(['App\\Service\\UserService']);
        $tester = $this->newTester();

        self::assertSame(Command::SUCCESS, $tester->execute([
            'fqn' => 'App\\Service\\UserService', '--config' => $config, '--preset' => ['strict'],
        ]), $tester->getDisplay());
        self::assertStringContainsString('Assigned to: service', $tester->getDisplay());
    }

    #[Test]
    public function itReportsTheAssignmentAndShadowedLayersForAClassMatchingMultipleLayers(): void
    {
        // any-foo declared first → it captures App\Service\Foo before service has a chance.
        $configPath = $this->writeConfig([
            ['any-foo', ['App\\**\\Foo']],
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['App\\Service\\Foo']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Service\\Foo',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Class: App\\Service\\Foo', $output);
        self::assertStringContainsString('Assigned to: any-foo', $output);
        self::assertStringContainsString('Matched by: pattern "App\\**\\Foo"', $output);
        self::assertStringContainsString('Would also match (in declaration order):', $output);
        self::assertStringContainsString('service', $output);
        self::assertStringContainsString("matched by: 'pattern \"App\\Service\\**\"'", $output);
        self::assertStringContainsString('Diagnostic hint:', $output);
        self::assertStringContainsString("would have matched 'service'", $output);
        self::assertStringContainsString('architecture.potential-shadow', $output);
    }

    #[Test]
    public function itReportsAClassMatchingNoLayerAsUnclassifiedAndSuggestsACatchAllPattern(): void
    {
        $configPath = $this->writeConfig([
            ['controller', ['App\\Controller\\**']],
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['Other\\Place\\Thing']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'Other\\Place\\Thing',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Class: Other\\Place\\Thing', $output);
        self::assertStringContainsString('Assigned to: (no layer)', $output);
        self::assertStringContainsString("'**'", $output);
        self::assertStringContainsString('catch-all', $output);
    }

    /**
     * The pair the cure is about: two facts that used to share one form.
     *
     * `Other\Place\Thing` was analysed and matched no layer — an informational
     * answer, exit 0, and the report is the one it always was.
     * `Zzz\Nope\Missing` was never analysed — nothing can be said about its
     * layer, so it is refused with exit 3. Both run against one configuration
     * inside one test, because the defect was that the two were
     * indistinguishable, not that either one was wrong on its own.
     */
    #[Test]
    public function itRefusesAnUnanalysedFqnWhileStillReportingNoLayerForAnAnalysedOne(): void
    {
        $configPath = $this->writeConfig([
            ['controller', ['App\\Controller\\**']],
        ]);
        $this->declareClasses(['Other\\Place\\Thing']);

        $analysed = $this->newTester();
        $analysedExit = $analysed->execute([
            'fqn' => 'Other\\Place\\Thing',
            '--config' => $configPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $analysedExit);
        self::assertStringContainsString('Assigned to: (no layer)', $analysed->getDisplay());
        self::assertSame('', $analysed->getErrorOutput());

        $unanalysed = $this->newTester();
        $unanalysedExit = $unanalysed->execute([
            'fqn' => 'Zzz\\Nope\\Missing',
            '--config' => $configPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(ConsoleExitCode::Refusal->value, $unanalysedExit);
        self::assertSame('', $unanalysed->getDisplay());
        self::assertStringContainsString('Configuration error:', $unanalysed->getErrorOutput());
        self::assertStringContainsString('Zzz\\Nope\\Missing', $unanalysed->getErrorOutput());
        self::assertStringContainsString('is not among the', $unanalysed->getErrorOutput());
        // The refusal must not be reported as the informational answer it
        // replaces — that spelling is exactly what made the two facts one.
        self::assertStringNotContainsString('(no layer)', $unanalysed->getErrorOutput());
    }

    /**
     * Same mechanism as {@see self::itKeepsTheEmptyFqnRefusalVisibleUnderQuiet()},
     * for the new unanalysed-class route: it is raised deep in the resolver
     * rather than at the command's front door, so its survival under `-q` is
     * worth its own probe.
     */
    #[Test]
    public function itKeepsTheUnanalysedFqnRefusalVisibleUnderQuiet(): void
    {
        $configPath = $this->writeConfig([
            ['controller', ['App\\Controller\\**']],
        ]);
        $this->declareClasses(['Other\\Place\\Thing']);

        $tester = $this->newTester();
        $exit = $tester->execute(
            ['fqn' => 'Zzz\\Nope\\Missing', '--config' => $configPath],
            ['verbosity' => OutputInterface::VERBOSITY_QUIET, 'capture_stderr_separately' => true],
        );

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        self::assertStringContainsString('is not among the', $tester->getErrorOutput());
    }

    #[Test]
    public function itReturnsAnErrorEnvelopeForAnUnanalysedFqnInJsonFormat(): void
    {
        $configPath = $this->writeConfig([
            ['controller', ['App\\Controller\\**']],
        ]);
        $this->declareClasses(['Other\\Place\\Thing']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'Zzz\\Nope\\Missing',
            '--config' => $configPath,
            '--format' => 'json',
        ]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $decoded);
        self::assertStringContainsString('Zzz\\Nope\\Missing', $decoded['error']);
        self::assertSame(ConsoleExitCode::Refusal->value, $decoded['exit_code']);
        // An agent reading `--format=json` must not find an assignment
        // document for a class the run never analysed.
        self::assertArrayNotHasKey('assigned', $decoded);
    }

    /**
     * A leading backslash is normalised before anything else, so the refusal
     * is no more sensitive to the spelling than the report was: the same FQN
     * written both ways gets the same verdict and the same normalised name in
     * the message.
     */
    #[Test]
    public function itRefusesAnUnanalysedFqnIdenticallyWithAndWithoutALeadingBackslash(): void
    {
        $configPath = $this->writeConfig([
            ['controller', ['App\\Controller\\**']],
        ]);
        $this->declareClasses(['Other\\Place\\Thing']);

        $bare = $this->newTester();
        $bareExit = $bare->execute(
            ['fqn' => 'Zzz\\Nope\\Missing', '--config' => $configPath],
            ['capture_stderr_separately' => true],
        );
        $prefixed = $this->newTester();
        $prefixedExit = $prefixed->execute(
            ['fqn' => '\\Zzz\\Nope\\Missing', '--config' => $configPath],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(ConsoleExitCode::Refusal->value, $bareExit);
        self::assertSame($bareExit, $prefixedExit);
        self::assertSame($bare->getErrorOutput(), $prefixed->getErrorOutput());
        self::assertStringNotContainsString('"\\Zzz', $prefixed->getErrorOutput());
    }

    /**
     * PHP identity lookup folds ASCII case, while layer matching uses the
     * spelling of the declaration the run observed.
     */
    #[Test]
    public function itFindsAnAnalysedClassSpelledInAnotherCase(): void
    {
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['App\\Service\\UserService']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'app\\service\\userservice',
            '--config' => $configPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('Class: App\\Service\\UserService', $tester->getDisplay());
        self::assertStringContainsString('Assigned to: service', $tester->getDisplay());
        self::assertSame('', $tester->getErrorOutput());
    }

    #[Test]
    public function itAcceptsADeclaredClassWhoseNameContainsHighBytes(): void
    {
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['App\\Service\\Café']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Service\\Café',
            '--config' => $configPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exit, $tester->getErrorOutput());
        self::assertStringContainsString('Class: App\\Service\\Café', $tester->getDisplay());
        self::assertStringContainsString('Assigned to: service', $tester->getDisplay());
    }

    #[Test]
    public function itAnswersForAClassSeenOnlyAtAGraphEdgeEnd(): void
    {
        $configPath = $this->writeConfig([
            ['vendor', ['Vendor\\Lib\\**']],
            ['specific', ['Vendor\\Lib\\Thing']],
        ]);
        $this->declareClassExtending('App\\Child', 'Vendor\\Lib\\Thing');

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'Vendor\\Lib\\Thing',
            '--config' => $configPath,
            '--format' => 'json',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exit, $tester->getErrorOutput());
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('Vendor\\Lib\\Thing', $decoded['fqn']);
        self::assertSame('vendor', $decoded['views'][0]['assigned']['layer']);
        self::assertTrue($decoded['edgeEndOnly']);
        self::assertSame('specific', $decoded['views'][0]['shadowed'][0]['layer']);
        self::assertFalse($decoded['views'][0]['shadowed'][0]['reported']);

        $text = $this->newTester();
        self::assertSame(Command::SUCCESS, $text->execute(['fqn' => 'Vendor\\Lib\\Thing', '--config' => $configPath]));
        self::assertStringContainsString('specific', $text->getDisplay());
        self::assertStringNotContainsString('architecture.potential-shadow', $text->getDisplay());

        $this->declareClasses(['Vendor\\Lib\\Thing']);
        $local = $this->newTester();
        self::assertSame(Command::SUCCESS, $local->execute([
            'fqn' => 'Vendor\\Lib\\Thing',
            '--config' => $configPath,
            '--format' => 'json',
        ], ['capture_stderr_separately' => true]));
        $declared = json_decode($local->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertFalse($declared['edgeEndOnly']);
        self::assertTrue($declared['views'][0]['shadowed'][0]['reported']);
    }

    /**
     * The analysed set is class-level in the metric sense — interfaces, traits
     * and enums included. Pinned because narrowing it to `class` declarations
     * would turn every interface, trait and enum the user asks about into a
     * refusal.
     */
    #[Test]
    public function itAcceptsAnAnalysedInterfaceTraitAndEnum(): void
    {
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
        ]);
        file_put_contents(
            $this->sourcePath() . '/Kinds.php',
            "<?php\n\nnamespace App\\Service;\n\ninterface Contract {}\ntrait Helper {}\nenum Mode { case On; }\n",
        );

        foreach (['App\\Service\\Contract', 'App\\Service\\Helper', 'App\\Service\\Mode'] as $fqn) {
            $tester = $this->newTester();
            $exit = $tester->execute([
                'fqn' => $fqn,
                '--config' => $configPath,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(Command::SUCCESS, $exit, $tester->getErrorOutput());
            self::assertStringContainsString('Assigned to: service', $tester->getDisplay());
        }
    }

    #[Test]
    public function itNormalisesALeadingBackslashInTheFqnArgument(): void
    {
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['App\\Service\\Foo']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => '\\App\\Service\\Foo',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        // Header reports the normalised form (no leading backslash).
        self::assertStringContainsString('Class: App\\Service\\Foo', $output);
        self::assertStringNotContainsString('Class: \\App', $output);
        self::assertStringContainsString('Assigned to: service', $output);
    }

    #[Test]
    public function itExitsInvalidForAnEmptyFqn(): void
    {
        $tester = $this->newTester();
        $exit = $tester->execute(['fqn' => '']);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        self::assertStringContainsString('must not be empty', $tester->getDisplay());
    }

    /**
     * The empty-FQN check used to write through the command's own
     * `writeln()`/`reportError()`
     * at the default verbosity, which `-q` (`VERBOSITY_QUIET`) suppresses —
     * exit 3, zero bytes on both streams. Now routed through
     * `RefusalPresenter::fallbackRefusal()`, whose write survives `-q` like
     * every other refusal in the tool.
     */
    #[Test]
    public function itKeepsTheEmptyFqnRefusalVisibleUnderQuiet(): void
    {
        $tester = $this->newTester();
        $exit = $tester->execute(
            ['fqn' => ''],
            ['verbosity' => OutputInterface::VERBOSITY_QUIET, 'capture_stderr_separately' => true],
        );

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        self::assertStringContainsString('must not be empty', $tester->getErrorOutput());
    }

    /**
     * Same mechanism as {@see self::itKeepsTheEmptyFqnRefusalVisibleUnderQuiet()},
     * for the unknown-`--format` route.
     */
    #[Test]
    public function itKeepsTheUnknownFormatRefusalVisibleUnderQuiet(): void
    {
        $tester = $this->newTester();
        $exit = $tester->execute(
            ['fqn' => 'App\\Service\\Foo', '--format' => 'yaml'],
            ['verbosity' => OutputInterface::VERBOSITY_QUIET, 'capture_stderr_separately' => true],
        );

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        self::assertStringContainsString('Unknown format', $tester->getErrorOutput());
    }

    #[Test]
    public function itExitsInvalidForAWhitespaceOnlyFqn(): void
    {
        $tester = $this->newTester();
        $exit = $tester->execute(['fqn' => "   \t  "]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        self::assertStringContainsString('must not be empty', $tester->getDisplay());
    }

    #[Test]
    public function itExitsInvalidForAnFqnWithAnEmbeddedSpace(): void
    {
        $configPath = $this->writeConfig([['service', ['App\\Service\\**']]]);
        $this->declareClasses(['App\\Service\\Known']);
        $tester = $this->newTester();
        $exit = $tester->execute(['fqn' => 'App\\Service Foo', '--config' => $configPath]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        self::assertStringContainsString('is not among the declarations and graph ends', $tester->getDisplay());
        self::assertStringNotContainsString('whitespace', $tester->getDisplay());
    }

    #[Test]
    public function itExitsInvalidForAnFqnWithAnInvalidIdentifierCharacter(): void
    {
        $configPath = $this->writeConfig([['service', ['App\\Service\\**']]]);
        $this->declareClasses(['App\\Service\\Known']);
        $tester = $this->newTester();
        $exit = $tester->execute(['fqn' => 'App\\Service-Foo', '--config' => $configPath]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        self::assertStringContainsString('is not among the declarations and graph ends', $tester->getDisplay());
        self::assertStringNotContainsString('not a valid PHP', $tester->getDisplay());
    }

    #[Test]
    public function itKeepsUnknownNamesRefusedWhenTheArchitecturePolicyIsDisabled(): void
    {
        $configPath = $this->writeConfig([['service', ['App\\Service\\**']]]);
        $this->disableEveryArchitectureProducer($configPath);
        $this->declareClasses(['App\\Service\\Known']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'Nope\\Missing',
            '--config' => $configPath,
        ]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        self::assertStringContainsString('is not among the declarations and graph ends', $tester->getDisplay());
        self::assertStringNotContainsString('policy disabled', $tester->getDisplay());
    }

    #[Test]
    public function itKeepsMatchesAndExemptionsWithoutReportingShadowsWhenLayerDeclarationIsDisabled(): void
    {
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
            ['specific', ['App\\Service\\Known']],
            ['all', ['App\\**']],
        ]);
        file_put_contents($configPath, "rules:\n  architecture.layer-declaration:\n    enabled: false\n", \FILE_APPEND);
        $this->declareClasses(['App\\Service\\Known']);
        $arguments = ['fqn' => 'App\\Service\\Known', '--config' => $configPath];

        $text = $this->newTester();
        self::assertSame(Command::SUCCESS, $text->execute($arguments));
        $output = $text->getDisplay();
        self::assertStringContainsString('Assigned to: service', $output);
        self::assertStringContainsString('- specific', $output);
        self::assertStringContainsString('all: narrower-declared-first', $output);
        self::assertStringNotContainsString('Diagnostic hint:', $output);
        self::assertStringNotContainsString('architecture.potential-shadow', $output);

        $json = $this->newTester();
        self::assertSame(Command::SUCCESS, $json->execute($arguments + ['--format' => 'json']));
        $decoded = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertFalse($decoded['policyDisabled']);
        self::assertSame('service', $decoded['views'][0]['shadowedBy']);
        self::assertSame([
            ['layer' => 'specific', 'criteria' => ['pattern "App\\Service\\Known"'], 'reported' => false],
            ['layer' => 'all', 'criteria' => ['pattern "App\\**"'], 'reported' => false, 'exemption' => 'narrower-declared-first'],
        ], $decoded['views'][0]['shadowed']);
    }

    #[Test]
    public function itReportsAKnownClassWhenTheArchitecturePolicyIsDisabled(): void
    {
        $configPath = $this->writeConfig([
            ['all', ['App\\**']],
            ['service', ['App\\Service\\**']],
        ]);
        $this->disableEveryArchitectureProducer($configPath);
        $this->declareClasses(['App\\Service\\Known']);

        $arguments = [
            'fqn' => 'App\\Service\\Known',
            '--config' => $configPath,
        ];
        $text = $this->newTester();
        self::assertSame(Command::SUCCESS, $text->execute($arguments));
        self::assertStringContainsString('policy is disabled in this configuration', $text->getDisplay());
        self::assertStringNotContainsString('Diagnostic hint:', $text->getDisplay());
        self::assertStringNotContainsString('Docs:', $text->getDisplay());

        $json = $this->newTester();
        self::assertSame(Command::SUCCESS, $json->execute($arguments + ['--format' => 'json']));
        $decoded = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($decoded['policyDisabled']);
        self::assertSame([
            ['layer' => 'service', 'criteria' => ['pattern "App\\Service\\**"']],
        ], $decoded['views'][0]['shadowed']);
    }

    #[Test]
    public function itRefusesAProfileWithoutFindingConfigurationBeforeResolution(): void
    {
        $configPath = $this->writeConfig([['service', ['App\\Service\\**']]]);
        $this->declareClasses(['App\\Service\\Known']);

        $tester = new CommandTester($this->buildCommand(AnalysisPreflightProfile::graph()));
        $exit = $tester->execute(['fqn' => 'App\\Service\\Known', '--config' => $configPath]);

        self::assertSame(5, $exit);
        self::assertStringContainsString('completed finding enablement', $tester->getDisplay());
        self::assertStringNotContainsString('Assigned to:', $tester->getDisplay());
    }

    #[Test]
    public function itRefusesAFindingConfigurationWithoutFinalEnablement(): void
    {
        $selection = new ReflectionMethod(LayerAssignmentCommand::class, 'activeProducers');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('completed finding enablement');

        $selection->invoke(null, FindingConfiguration::none());
    }

    #[Test]
    public function itExitsFailureForANonExistentConfigPath(): void
    {
        $missing = $this->tempDir . '/does-not-exist.yaml';
        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Service\\Foo',
            '--config' => $missing,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        // This route is the `ConfigurationRefusal` carrier caught by the
        // command's own clause and handed to `RefusalPresenter::refusal()`,
        // which writes the human form to stderr. The shared presenter also
        // handles the early-return routes above, so stdout is empty here for
        // the same reason it is empty on those.
        self::assertSame('', $tester->getDisplay());
        // Pin the presenter's exact frame here: this command has its own
        // refusal route and must not rely on coverage from another command.
        self::assertStringContainsString('Configuration error:', $tester->getErrorOutput());
        self::assertStringContainsString($missing, $tester->getErrorOutput());
    }

    #[Test]
    public function itHandlesAClassInTheGlobalNamespace(): void
    {
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['GlobalClass']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'GlobalClass',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Class: GlobalClass', $output);
        self::assertStringContainsString('Assigned to: (no layer)', $output);
    }

    #[Test]
    public function itReportsNoLayerWithoutACatchAllSuggestionWhenNoLayersAreDeclared(): void
    {
        // Config file exists but has no architecture section. The source tree
        // holds only the class under test, so the command's full Discovery +
        // Collection phases run in milliseconds.
        $emptyPath = $this->sourcePath();
        $this->declareClasses(['Anything\\At\\All']);
        $configPath = $this->tempDir . '/qmx-empty.yaml';
        file_put_contents($configPath, "paths: ['{$emptyPath}']\n");

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'Anything\\At\\All',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Assigned to: (no layer)', $output);
        self::assertStringContainsString('no layers are declared', $output);
    }

    #[Test]
    public function itIsRegisteredAndDiscoverableOnAConsoleApplication(): void
    {
        // Smoke test: the command can be registered on an Application by name
        // and surfaces under `list` output. This guards against accidental
        // removal of the #[AsCommand] attribute or the command-loader entry.
        $application = new Application();
        $application->addCommand($this->buildCommand());

        self::assertTrue($application->has('debug:layer-assignment'));
        $command = $application->get('debug:layer-assignment');
        self::assertSame('debug:layer-assignment', $command->getName());
        self::assertNotSame('', $command->getDescription());

        $commandConstructor = (new ReflectionClass(LayerAssignmentCommand::class))->getConstructor();
        $resolverConstructor = (new ReflectionClass(LayerAssignmentResolver::class))->getConstructor();
        self::assertNotNull($commandConstructor);
        self::assertNotNull($resolverConstructor);
        self::assertCount(4, $commandConstructor->getParameters());
        self::assertCount(5, $resolverConstructor->getParameters());
    }

    /**
     * Regression test for the command-vs-runtime agreement invariant.
     *
     * Builds a {@see LayerRegistry} from the same overlapping configuration
     * the command will load, asks the registry directly what layer
     * `App\Service\Foo` resolves to ({@see LayerRegistry::resolveLayer()} —
     * the value the runtime {@see \Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule}
     * sees on every dependency edge), runs the command against the same
     * config, and asserts both agree.
     *
     * The command MUST report the layer the rule would observe at runtime —
     * any drift would make `debug:layer-assignment` actively misleading.
     * Because the command delegates to `LayerRegistry::resolveAll()` and
     * `resolveLayer()` reads the first entry from the same shared cache,
     * they cannot disagree without a regression in `LayerRegistry` itself.
     */
    #[Test]
    public function itAgreesWithTheRuntimeLayerRegistryOnAnOverlappingAssignment(): void
    {
        // Two overlapping layers — order matters. Runtime assignment is `any-foo`.
        $layers = [
            new LayerDefinition('any-foo', new MembershipSpec(['App\\**\\Foo'])),
            new LayerDefinition('service', new MembershipSpec(['App\\Service\\**'])),
        ];
        $registry = new LayerRegistry($layers);

        $fqn = 'App\\Service\\Foo';
        $runtimeAssignment = $registry->resolveLayer(SymbolPath::fromClassFqn($fqn));

        // Make sure the runtime invariant we are pinning is itself live —
        // both layers must match, runtime picks the first one in order.
        $allMatches = $registry->resolveAll(SymbolPath::fromClassFqn($fqn));
        self::assertCount(2, $allMatches);
        self::assertSame('any-foo', $runtimeAssignment);
        self::assertSame('any-foo', $allMatches[0]->layerName);
        self::assertSame('service', $allMatches[1]->layerName);

        // Now drive the same config through the command and compare.
        $configPath = $this->writeConfig([
            ['any-foo', ['App\\**\\Foo']],
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses([$fqn]);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => $fqn,
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString(
            'Assigned to: ' . $runtimeAssignment,
            $output,
            'Command-reported assignment must match runtime LayerRegistry::resolveLayer().',
        );
    }

    /**
     * The command must apply
     * `paths.excludes` AND filter `@generated` files during its own Discovery
     * phase, exactly like {@see \Qualimetrix\Analysis\Run\Pipeline\AnalysisPipeline::analyze()}.
     *
     * Without these filters the command's class set drifts from `qmx check`'s,
     * which silently changes template-layer expansion: excluded/generated
     * classes spawn extra layers, breaking byte-for-byte parity with the
     * analysis command.
     *
     * The probe uses a template layer (`name: 'mod-{module}'` with
     * `pattern: 'App\\{module}\\**'`) so layer existence is observable per
     * input class: a class is only assigned a layer when its module was
     * present in the discovered class set. Excluded and generated files MUST
     * NOT contribute to that set — and, since they contribute nothing, asking
     * about one of them is asking about a class the run never analysed, which
     * the command refuses rather than reports as unclassified.
     */
    #[Test]
    public function itExcludesConfiguredAndGeneratedFilesFromDiscoveryBeforeAssignment(): void
    {
        $sourceRoot = $this->tempDir . '/src';
        mkdir($sourceRoot . '/Service', 0o755, true);
        mkdir($sourceRoot . '/Excluded', 0o755, true);
        mkdir($sourceRoot . '/Generated', 0o755, true);

        file_put_contents(
            $sourceRoot . '/Service/Foo.php',
            "<?php\nnamespace App\\Service;\nfinal class Foo {}\n",
        );
        file_put_contents(
            $sourceRoot . '/Excluded/Bar.php',
            "<?php\nnamespace App\\Excluded;\nfinal class Bar {}\n",
        );
        file_put_contents(
            $sourceRoot . '/Generated/Gen.php',
            "<?php\n\n// @generated by tests\n\nnamespace App\\Generated;\nfinal class Gen {}\n",
        );

        // Template layer + exclude. The template captures every observed
        // top-level module under `App\`, so each discovered namespace becomes
        // its own layer. Whether `App\Excluded\Bar` and `App\Generated\Gen`
        // get layers expanded is the direct probe for discovery filtering.
        // YAML single-quoted strings pass backslashes through literally, so
        // `'App\\{module}\\**'` here (one PHP escape per backslash) writes the
        // YAML scalar `App\{module}\**`, which is the pattern format the
        // matcher expects.
        $configPath = $this->tempDir . '/qmx-discovery.yaml';
        file_put_contents(
            $configPath,
            "paths: ['src']\n"
            . "exclude:\n"
            . "  - subtree: src/Excluded\n"
            . "architecture:\n"
            . "  layers:\n"
            . "    - name: 'mod-{module}'\n"
            . "      patterns: ['App\\{module}\\**']\n"
            . "  allow:\n"
            . "    'mod-{module}': []\n"
            . "  coverage: ignore\n",
        );

        $workingDirectory = getcwd();
        self::assertNotFalse($workingDirectory);
        chdir($this->tempDir);

        try {
            // 1. Regular class — its module should have been discovered and the
            //    template should have expanded a matching `mod-Service` layer.
            $tester = $this->newTester();
            $exit = $tester->execute([
                'fqn' => 'App\\Service\\Foo',
                '--config' => $configPath,
            ]);
            self::assertSame(Command::SUCCESS, $exit);
            self::assertStringContainsString('Assigned to: mod-Service', $tester->getDisplay());

            // 2. Class inside an excluded directory — file MUST NOT have entered
            //    the class set. The file exists on disk, so the answer is about
            //    the analysed set and not about the filesystem: a refusal, with
            //    no `mod-Excluded` layer expanded anywhere in it.
            $tester = $this->newTester();
            $exit = $tester->execute([
                'fqn' => 'App\\Excluded\\Bar',
                '--config' => $configPath,
            ], ['capture_stderr_separately' => true]);
            self::assertSame(ConsoleExitCode::Refusal->value, $exit);
            self::assertStringContainsString('is not among the', $tester->getErrorOutput());
            self::assertStringNotContainsString('mod-Excluded', $tester->getErrorOutput());

            // 3. Class in a file with `@generated` annotation — same: MUST NOT
            //    have entered the class set, so the FQN names nothing analysed.
            $tester = $this->newTester();
            $exit = $tester->execute([
                'fqn' => 'App\\Generated\\Gen',
                '--config' => $configPath,
            ], ['capture_stderr_separately' => true]);
            self::assertSame(ConsoleExitCode::Refusal->value, $exit);
            self::assertStringContainsString('is not among the', $tester->getErrorOutput());
            self::assertStringNotContainsString('mod-Generated', $tester->getErrorOutput());

            file_put_contents(
                $configPath,
                file_get_contents($configPath) . "include_generated: true\n",
            );
            $tester = $this->newTester();
            $exit = $tester->execute([
                'fqn' => 'App\\Generated\\Gen',
                '--config' => $configPath,
            ]);
            self::assertSame(Command::SUCCESS, $exit);
            self::assertStringContainsString('Assigned to: mod-Generated', $tester->getDisplay());
        } finally {
            chdir($workingDirectory);
        }
    }

    /**
     * `debug:layer-assignment` runs a full Discovery + Collection
     * pass (matching `qmx check` byte-for-byte), but the per-run
     * {@see \Qualimetrix\Infrastructure\Console\RunSetup\RuntimeConfigurator::configure()}
     * hook — which applies the YAML `memory_limit` to the PHP runtime before
     * the parallel-worker pool spins up — was wired only into `CheckCommand`.
     * On any non-trivial codebase the workers exhausted the default 128MB
     * limit and crashed mid-collection.
     *
     * Functional smoke verified the symptom on qualimetrix self, symfony-demo,
     * and composer; the workaround
     * `php -d memory_limit=1G bin/qmx debug:layer-assignment …` confirmed the
     * root cause was the missing `configure()` call.
     *
     * The test pins the fix by configuring an unusual `memory_limit` via
     * `qmx.yaml` and asserting that `\ini_get('memory_limit')` reflects it
     * after the command runs. Without
     * `RuntimeConfigurator::configure()` being invoked from
     * {@see LayerAssignmentCommand::resolveLayerMatches()} the ini value
     * stays at its pre-run default, so the assertion fails — that's the
     * regression guard.
     */
    #[Test]
    public function itAppliesTheConfiguredMemoryLimitBeforeCollectionRuns(): void
    {
        // Pick an obvious sentinel that ini_get() will return verbatim and
        // that is well below any realistic PHP test runner default (so the
        // assertion can't pass by coincidence on a wildly different baseline).
        $sentinelLimit = '513M';
        self::assertNotSame(
            $sentinelLimit,
            \ini_get('memory_limit'),
            'Pre-condition: chosen memory_limit must differ from current ini value to prove the configurator ran.',
        );

        // A source tree of one class, so the command's Discovery + Collection
        // pass is all but a no-op — we are exercising the configurator hook,
        // not the collector machinery. The class has to be there: the command
        // refuses an FQN it never analysed, and the refusal returns before the
        // assertion below could observe the ini value.
        $emptyPath = $this->sourcePath();
        $this->declareClasses(['Anything\\At\\All']);
        $configPath = $this->tempDir . '/qmx-memory.yaml';
        file_put_contents(
            $configPath,
            "paths: ['{$emptyPath}']\nmemory_limit: '{$sentinelLimit}'\n",
        );

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'Anything\\At\\All',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame(
            $sentinelLimit,
            \ini_get('memory_limit'),
            'LayerAssignmentCommand must invoke RuntimeConfigurator::configure() so the YAML memory_limit reaches PHP before Collection.',
        );
    }

    #[Test]
    public function itValidatesDynamicComputedSelectorsFromYamlBeforeResolvingAssignment(): void
    {
        foreach (['computed', 'health.complexity', 'health.*'] as $selector) {
            $configPath = $this->writeConfigWithComputedSelector($selector);
            $this->declareClasses(['App\\Service\\UserService']);
            $tester = $this->newTester();
            $exit = $tester->execute([
                'fqn' => 'App\\Service\\UserService',
                '--config' => $configPath,
            ]);

            self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
            self::assertStringContainsString('Assigned to: service', $tester->getDisplay());
        }

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Service\\UserService',
            '--config' => $this->writeConfigWithComputedSelector('computed.stale'),
        ], ['capture_stderr_separately' => true]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        // Thrown as the `ConfigurationRefusal` carrier and presented on
        // stderr — see the note in `itExitsFailureForANonExistentConfigPath`.
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('does not match any registered', $tester->getErrorOutput());
    }

    /**
     * Pins the JSON schema: exact field set, nullability of `assigned` on a
     * shadowed (non-empty) match, and that `shadowed` preserves declaration
     * order. Any field addition/removal/rename must update this literal
     * expected array, keeping the schema change visible in review.
     */
    #[Test]
    public function itReturnsTheFixedJsonSchemaWithShadowedEntriesWhenLayersOverlap(): void
    {
        // Same overlap as itReportsTheAssignmentAndShadowedLayersForAClassMatchingMultipleLayers:
        // any-foo declared first shadows service for App\Service\Foo.
        $configPath = $this->writeConfig([
            ['any-foo', ['App\\**\\Foo']],
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['App\\Service\\Foo']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Service\\Foo',
            '--config' => $configPath,
            '--format' => 'json',
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        // `meta` carries a run timestamp, so it is compared on its own.
        self::assertIsArray($decoded['meta'] ?? null);
        unset($decoded['meta']);

        self::assertSame([
            'fqn' => 'App\\Service\\Foo',
            'policyDisabled' => false,
            'edgeEndOnly' => false,
            'views' => [[
                'view' => 'default',
                'assigned' => [
                    'layer' => 'any-foo',
                    'criteria' => ['pattern "App\\**\\Foo"'],
                ],
                'contendingMatches' => [],
                'shadowed' => [
                    [
                        'layer' => 'service',
                        'criteria' => ['pattern "App\\Service\\**"'],
                        'reported' => true,
                    ],
                ],
                'shadowedBy' => 'any-foo',
                'undecided' => [],
                'contenders' => [],
                'chainStopsAt' => [],
                'hasLayers' => true,
            ]],
        ], $decoded);
    }

    /**
     * Structural parity check (DoD #5): drives the *same* configuration
     * through both projectors and asserts the JSON payload names every fact
     * the text report names — assigned layer, its matched criterion, the
     * shadowed layer, and its criterion — without parsing the text output
     * into structured data. Both assertions are made against the config's
     * own known layer names/patterns, so agreement between them proves the
     * two projections read one `resolve()` result rather than diverging
     * logic.
     */
    #[Test]
    public function itCoversEveryFactTheTextReportPrintsInTheJsonPayload(): void
    {
        $configPath = $this->writeConfig([
            ['any-foo', ['App\\**\\Foo']],
            ['service', ['App\\Service\\**']],
        ]);
        $fqn = 'App\\Service\\Foo';
        $this->declareClasses([$fqn]);

        $textTester = $this->newTester();
        $textTester->execute(['fqn' => $fqn, '--config' => $configPath]);
        $textOutput = $textTester->getDisplay();

        $jsonTester = $this->newTester();
        $jsonTester->execute(['fqn' => $fqn, '--config' => $configPath, '--format' => 'json']);
        $decoded = json_decode($jsonTester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);

        // Facts the text report prints (pinned by
        // itReportsTheAssignmentAndShadowedLayersForAClassMatchingMultipleLayers).
        self::assertStringContainsString('Assigned to: any-foo', $textOutput);
        self::assertStringContainsString('pattern "App\\**\\Foo"', $textOutput);
        self::assertStringContainsString('service', $textOutput);
        self::assertStringContainsString('pattern "App\\Service\\**"', $textOutput);

        // Same facts, read from the JSON payload.
        self::assertSame('any-foo', $decoded['views'][0]['assigned']['layer']);
        self::assertSame(['pattern "App\\**\\Foo"'], $decoded['views'][0]['assigned']['criteria']);
        self::assertSame('service', $decoded['views'][0]['shadowed'][0]['layer']);
        self::assertSame(['pattern "App\\Service\\**"'], $decoded['views'][0]['shadowed'][0]['criteria']);
    }

    #[Test]
    public function itReturnsNullAssignedAndEmptyShadowedWhenNothingMatches(): void
    {
        $configPath = $this->writeConfig([
            ['controller', ['App\\Controller\\**']],
        ]);
        $this->declareClasses(['Other\\Place\\Thing']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'Other\\Place\\Thing',
            '--config' => $configPath,
            '--format' => 'json',
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        // `meta` carries a run timestamp, so it is compared on its own.
        self::assertIsArray($decoded['meta'] ?? null);
        unset($decoded['meta']);

        self::assertSame([
            'fqn' => 'Other\\Place\\Thing',
            'policyDisabled' => false,
            'edgeEndOnly' => false,
            'views' => [[
                'view' => 'default',
                'assigned' => null,
                'contendingMatches' => [],
                'shadowed' => [],
                'shadowedBy' => null,
                'undecided' => [],
                'contenders' => [],
                'chainStopsAt' => [],
                'hasLayers' => true,
            ]],
        ], $decoded);
    }

    #[Test]
    public function itReportsAnEmptyViewListWhenNoLayersAreDeclared(): void
    {
        $emptyPath = $this->sourcePath();
        $this->declareClasses(['Anything\\At\\All']);
        $configPath = $this->tempDir . '/qmx-empty-json.yaml';
        file_put_contents($configPath, "paths: ['{$emptyPath}']\n");

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'Anything\\At\\All',
            '--config' => $configPath,
            '--format' => 'json',
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('Anything\\At\\All', $decoded['fqn']);
        self::assertSame([], $decoded['views']);

        foreach (['default', 'other'] as $view) {
            $tester = $this->newTester();
            self::assertSame(ConsoleExitCode::Refusal->value, $tester->execute([
                'fqn' => 'Anything\\At\\All', '--config' => $configPath, '--view' => $view,
            ]));
            self::assertStringContainsString('Unknown architecture view "' . $view . '"', $tester->getDisplay());
        }
    }

    #[Test]
    public function itMatchesExplicitTextFormatWhenTheFormatOptionIsOmitted(): void
    {
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['App\\Service\\Foo']);

        $default = $this->newTester();
        $default->execute(['fqn' => 'App\\Service\\Foo', '--config' => $configPath]);

        $explicit = $this->newTester();
        $explicit->execute(['fqn' => 'App\\Service\\Foo', '--config' => $configPath, '--format' => 'text']);

        self::assertSame($default->getDisplay(), $explicit->getDisplay());
        self::assertStringNotContainsString('{', $default->getDisplay());
    }

    #[Test]
    public function itExitsInvalidWithoutRunningResolutionForAnUnknownFormat(): void
    {
        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Service\\Foo',
            '--format' => 'yaml',
        ]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        self::assertStringContainsString('Unknown format "yaml"', $tester->getDisplay());
        self::assertStringContainsString('text, json', $tester->getDisplay());
    }

    #[Test]
    public function itReturnsAnErrorEnvelopeForAnInvalidFqnInJsonFormat(): void
    {
        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => '',
            '--format' => 'json',
        ]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $decoded);
        self::assertStringContainsString('must not be empty', $decoded['error']);
        self::assertSame(ConsoleExitCode::Refusal->value, $decoded['exit_code']);
    }

    #[Test]
    public function itReturnsAnErrorEnvelopeWithTheFailureExitCodeForAConfigErrorInJsonFormat(): void
    {
        $missing = $this->tempDir . '/does-not-exist.yaml';
        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Service\\Foo',
            '--config' => $missing,
            '--format' => 'json',
        ]);

        self::assertSame(ConsoleExitCode::Refusal->value, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $decoded);
        self::assertStringContainsString('Configuration error', $decoded['error']);
        self::assertStringContainsString($missing, $decoded['error']);
        self::assertSame(ConsoleExitCode::Refusal->value, $decoded['exit_code']);
    }

    #[Test]
    public function itSeparatesAnUndecidedMembershipFromAnAnsweredNonMatch(): void
    {
        // `App\Web\OrderController extends Vendor\Lib\Middle extends
        // Vendor\Lib\Base`, with only the child inside `paths`. The walk stops
        // at Middle, so the `extends: [Vendor\Lib\Base]` criterion is not
        // answered. `architecture.coverage-gap` says so; this reader used to
        // print the same `(no layer)` it prints for a class every criterion
        // answered "no" about.
        $configPath = $this->writeUndecidableConfig();
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');
        $this->declareClasses(['App\\Web\\Plain']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Web\\OrderController',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringNotContainsString('(no layer)', $output);
        self::assertStringContainsString('Assigned to: (undecided)', $output);
        self::assertStringContainsString('Could not be decided: web', $output);
        self::assertStringContainsString('outside the analysed paths', $output);
        self::assertStringContainsString('The chain stops at: Vendor\\Lib\\Middle', $output);
        // A later layer, a catch-all included, would assign this class — an
        // unanswered layer does not withdraw a later match — but only as a
        // guess. Offering it as the cure for an unclassified class, or saying
        // it cannot help, are both wrong here.
        self::assertStringNotContainsString("catch-all layer with pattern '**'", $output);
        self::assertStringNotContainsString('will not cover', $output);
        self::assertStringContainsString('guess', $output);
    }

    #[Test]
    public function itKeepsReportingAnAnsweredNonMatchAsUnclassified(): void
    {
        // The control for the case above, on the same configuration: a class
        // with no parent at all is a decided non-match, and must keep the
        // `(no layer)` answer and the catch-all suggestion.
        $configPath = $this->writeUndecidableConfig();
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');
        $this->declareClasses(['App\\Web\\Plain']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Web\\Plain',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Assigned to: (no layer)', $output);
        self::assertStringContainsString("catch-all layer with pattern '**'", $output);
        self::assertStringNotContainsString('Could not be decided', $output);
    }

    #[Test]
    public function itPublishesAnUndecidedLayerBesideAnAssignmentThatStands(): void
    {
        // The third state: a layer the run could not answer, plus a later one
        // that matched outright. The assignment is not withdrawn
        // (`LayerRegistry::undecidedLayers()` says why), so the report shows
        // both — an assignment printed alone would hide that an
        // earlier-declared layer might have owned the class.
        $configPath = $this->writeUndecidableConfig(withWebPattern: true);
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Web\\OrderController',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Assigned to: catch-all', $output);
        self::assertStringContainsString('Could not be decided: web', $output);
        self::assertStringContainsString('The chain stops at: Vendor\\Lib\\Middle', $output);
    }

    #[Test]
    public function itDoesNotDoubtAnAssignmentOverALayerDeclaredAfterIt(): void
    {
        // First match wins: a layer the run could not answer, declared after
        // the one that assigned the class, cannot change the assignment, so
        // "it can change" would be false here. `architecture.coverage-gap`
        // and `architecture.doubted-assignment` do not count such a class
        // either, and the two readers of one fact must agree.
        $sourcePath = $this->sourcePath();
        $configPath = $this->tempDir . '/qmx-' . bin2hex(random_bytes(6)) . '.yaml';
        file_put_contents($configPath, "paths: ['{$sourcePath}']\narchitecture:\n  layers:\n"
            . "    - name: app\n      patterns: ['App\\**']\n"
            . "    - name: vendorish\n      extends: ['Vendor\\Lib\\Base']\n"
            . "  allow:\n    app: []\n    vendorish: []\n");
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Web\\OrderController',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Assigned to: app', $output);
        self::assertStringNotContainsString('Could not be decided', $output);
        self::assertStringNotContainsString('it can change', $output);

        $json = $this->newTester();
        $json->execute([
            'fqn' => 'App\\Web\\OrderController',
            '--config' => $configPath,
            '--format' => 'json',
        ]);
        $decoded = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame([], $decoded['views'][0]['undecided']);
        self::assertSame([], $decoded['views'][0]['chainStopsAt']);
    }

    #[Test]
    public function itShowsAnAssignmentWhoseExcludeCannotBeAnsweredWithItsDoubt(): void
    {
        // The positive pattern caught the class and the `exclude:` clause
        // cannot be answered past the vendor parent. The class stays in the
        // layer, and the report names the doubt about that same layer.
        $sourcePath = $this->sourcePath();
        $configPath = $this->tempDir . '/qmx-' . bin2hex(random_bytes(6)) . '.yaml';
        file_put_contents($configPath, "paths: ['{$sourcePath}']\narchitecture:\n  layers:\n"
            . "    - name: web\n      patterns: ['App\\Web\\**']\n      exclude:\n        extends: ['Vendor\\Lib\\Base']\n"
            . "  allow:\n    web: []\n");
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Web\\OrderController',
            '--config' => $configPath,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Assigned to: web', $output);
        self::assertStringContainsString('Could not be decided: web', $output);
        self::assertStringContainsString('The chain stops at: Vendor\\Lib\\Middle', $output);
    }

    #[Test]
    public function itDoesNotCallAMatchShadowedWhileAnUnansweredExcludeDecidesWhoOwnsTheClass(): void
    {
        // `repos` owns the class if `app`'s clause answers "yes", so "app
        // shadows repos" is not a conclusion the run reached, and `check`
        // reports no such shadow. The report names who could own the class.
        $configPath = $this->writeCarveOutConfig(withLegacy: false);
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');

        $text = $this->newTester();
        self::assertSame(Command::SUCCESS, $text->execute(['fqn' => 'App\\Web\\OrderController', '--config' => $configPath]));
        $output = $text->getDisplay();
        self::assertStringContainsString('Could be owned by: app, repos', $output);
        self::assertStringNotContainsString('Class is shadowed', $output);
        self::assertStringNotContainsString('architecture.potential-shadow', $output);

        $json = $this->newTester();
        $json->execute(['fqn' => 'App\\Web\\OrderController', '--config' => $configPath, '--format' => 'json']);
        $decoded = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame([], $decoded['views'][0]['shadowed']);
        self::assertNull($decoded['views'][0]['shadowedBy']);
        self::assertSame(['app', 'repos'], $decoded['views'][0]['contenders']);
    }

    #[Test]
    public function itNamesTheShadowThatHoldsWhateverAnUnansweredExcludeAnswers(): void
    {
        // `legacy` loses the class to `app` or to `repos`, whichever way the
        // clause answers, and `check` reports `repos` → `legacy`. The report
        // names that pair, not the one through the doubted `app`.
        $configPath = $this->writeCarveOutConfig(withLegacy: true);
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');

        $text = $this->newTester();
        $text->execute(['fqn' => 'App\\Web\\OrderController', '--config' => $configPath]);
        self::assertStringContainsString(
            "Class is shadowed: would have matched 'legacy' if 'repos' was declared later.",
            $text->getDisplay(),
        );

        $json = $this->newTester();
        $json->execute(['fqn' => 'App\\Web\\OrderController', '--config' => $configPath, '--format' => 'json']);
        $decoded = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('app', $decoded['views'][0]['assigned']['layer']);
        self::assertSame('repos', $decoded['views'][0]['shadowedBy']);
        self::assertSame(
            [['layer' => 'legacy', 'criteria' => ['pattern "App\\Web\\OrderController"'], 'reported' => true]],
            $decoded['views'][0]['shadowed'],
        );
    }

    #[Test]
    public function itNamesALaterMatchWhoseExcludeWentUnansweredInBothProjections(): void
    {
        // `web` owns the class for certain, and `infra` behind it loses the
        // class whatever its clause answers. The text lists it and JSON keeps
        // it as a non-reported contending match, because `infra` may not match
        // at all and therefore has no established shadow verdict.
        $sourcePath = $this->sourcePath();
        $configPath = $this->tempDir . '/qmx-' . bin2hex(random_bytes(6)) . '.yaml';
        file_put_contents($configPath, "paths: ['{$sourcePath}']\narchitecture:\n  layers:\n"
            . "    - name: web\n      patterns: ['App\\Web\\**']\n"
            . "    - name: infra\n      patterns: ['App\\**']\n      exclude:\n        extends: ['Vendor\\Lib\\Base']\n"
            . "  allow:\n    web: []\n    infra: []\n  coverage: ignore\n");
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');

        $text = $this->newTester();
        $text->execute(['fqn' => 'App\\Web\\OrderController', '--config' => $configPath]);
        self::assertStringContainsString('- infra', $text->getDisplay());
        self::assertStringNotContainsString('architecture.potential-shadow', $text->getDisplay());

        $json = $this->newTester();
        $json->execute(['fqn' => 'App\\Web\\OrderController', '--config' => $configPath, '--format' => 'json']);
        $decoded = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertNull($decoded['views'][0]['shadowedBy']);
        self::assertSame([], $decoded['views'][0]['shadowed']);
        self::assertSame(
            [['layer' => 'infra', 'criteria' => ['pattern "App\\**"'], 'reported' => false]],
            $decoded['views'][0]['contendingMatches'],
        );
        self::assertSame([], $decoded['views'][0]['contenders']);
    }

    #[Test]
    public function itListsEveryMatchInFrontOfTheShadowWithItsCriteriaInJson(): void
    {
        // `repo2` matched the class under an `exclude:` the run cannot answer,
        // exactly as `app` did, and `repos` owns it if both clauses answer
        // "yes". The text lists both with the criterion that matched; a JSON
        // consumer must be able to tell them from `hand`, which did not match.
        $sourcePath = $this->sourcePath();
        $configPath = $this->tempDir . '/qmx-' . bin2hex(random_bytes(6)) . '.yaml';
        file_put_contents($configPath, "paths: ['{$sourcePath}']\narchitecture:\n  layers:\n"
            . "    - name: hand\n      implements: ['App\\Contracts\\Handler']\n"
            . "    - name: app\n      patterns: ['App\\**']\n      exclude:\n        extends: ['Vendor\\Lib\\Base']\n"
            . "    - name: repo2\n      patterns: ['App\\Web\\OrderController']\n      exclude:\n        implements: ['Some\\Iface']\n"
            . "    - name: repos\n      patterns: ['App\\Web\\**']\n"
            . "    - name: legacy\n      patterns: ['App\\Web\\Order*']\n"
            . "  allow:\n    hand: []\n    app: []\n    repo2: []\n    repos: []\n    legacy: []\n  coverage: ignore\n");
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');

        $text = $this->newTester();
        $text->execute(['fqn' => 'App\\Web\\OrderController', '--config' => $configPath]);
        self::assertStringContainsString("- repo2  (matched by: 'pattern \"App\\Web\\OrderController\"')", $text->getDisplay());

        $json = $this->newTester();
        $json->execute(['fqn' => 'App\\Web\\OrderController', '--config' => $configPath, '--format' => 'json']);
        $decoded = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('app', $decoded['views'][0]['assigned']['layer']);
        self::assertSame([
            ['layer' => 'repo2', 'criteria' => ['pattern "App\\Web\\OrderController"'], 'reported' => false],
            ['layer' => 'repos', 'criteria' => ['pattern "App\\Web\\**"'], 'reported' => false],
        ], $decoded['views'][0]['contendingMatches']);
        self::assertSame('repos', $decoded['views'][0]['shadowedBy']);
        self::assertSame(
            [['layer' => 'legacy', 'criteria' => ['pattern "App\\Web\\Order*"'], 'reported' => true]],
            $decoded['views'][0]['shadowed'],
        );
        self::assertSame(['hand', 'app', 'repo2', 'repos'], $decoded['views'][0]['contenders']);
    }

    #[Test]
    public function itDoesNotPointAtPotentialShadowForABroaderLayerDeclaredLater(): void
    {
        // Narrow before broad is how declaration order is meant to be used,
        // and `architecture.potential-shadow` stays silent about it; the
        // report must not send the reader there.
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
            ['catch-all', ['**']],
        ]);
        $this->declareClasses(['App\\Service\\Foo']);

        $text = $this->newTester();
        $text->execute(['fqn' => 'App\\Service\\Foo', '--config' => $configPath]);
        self::assertStringNotContainsString('architecture.potential-shadow', $text->getDisplay());
        self::assertStringContainsString('- catch-all', $text->getDisplay());

        $json = $this->newTester();
        $json->execute(['fqn' => 'App\\Service\\Foo', '--config' => $configPath, '--format' => 'json']);
        $decoded = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame([
            [
                'layer' => 'catch-all',
                'criteria' => ['pattern "**"'],
                'reported' => false,
                'exemption' => 'narrower-declared-first',
            ],
        ], $decoded['views'][0]['shadowed']);
    }

    #[Test]
    public function itNamesTheReceivesWhatItLeavesShadowExemption(): void
    {
        $sourcePath = $this->sourcePath();
        $configPath = $this->tempDir . '/qmx-' . bin2hex(random_bytes(6)) . '.yaml';
        file_put_contents($configPath, "paths: ['{$sourcePath}']\narchitecture:\n  layers:\n"
            . "    - name: preferred\n      patterns: ['App\\**']\n      exclude:\n        suffix: ['Legacy']\n"
            . "    - name: remainder\n      patterns: ['App\\**']\n"
            . "  allow:\n    preferred: []\n    remainder: []\n  coverage: ignore\n");
        $this->declareClasses(['App\\Current']);

        $text = $this->newTester();
        self::assertSame(Command::SUCCESS, $text->execute(['fqn' => 'App\\Current', '--config' => $configPath]));
        self::assertStringContainsString('receives-what-it-leaves', $text->getDisplay());
        self::assertStringNotContainsString('architecture.potential-shadow', $text->getDisplay());

        $json = $this->newTester();
        self::assertSame(Command::SUCCESS, $json->execute([
            'fqn' => 'App\\Current',
            '--config' => $configPath,
            '--format' => 'json',
        ]));
        $decoded = json_decode($json->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('receives-what-it-leaves', $decoded['views'][0]['shadowed'][0]['exemption']);
        self::assertFalse($decoded['views'][0]['shadowed'][0]['reported']);
    }

    #[Test]
    public function itNamesUndecidedLayersInJsonToo(): void
    {
        // Both projections read one resolution; a JSON consumer that branched
        // on `assigned === null` alone would read "no layer claims this class"
        // from a run that never answered.
        $configPath = $this->writeUndecidableConfig();
        $this->declareClassExtending('App\\Web\\OrderController', 'Vendor\\Lib\\Middle');
        $this->declareClasses(['App\\Web\\Plain']);

        $tester = $this->newTester();
        $exit = $tester->execute([
            'fqn' => 'App\\Web\\OrderController',
            '--config' => $configPath,
            '--format' => 'json',
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertNull($decoded['views'][0]['assigned']);
        self::assertSame(['web'], $decoded['views'][0]['undecided']);
        self::assertSame(['Vendor\\Lib\\Middle'], $decoded['views'][0]['chainStopsAt']);

        $control = $this->newTester();
        $control->execute([
            'fqn' => 'App\\Web\\Plain',
            '--config' => $configPath,
            '--format' => 'json',
        ]);
        $decodedControl = json_decode($control->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertNull($decodedControl['views'][0]['assigned']);
        self::assertSame([], $decodedControl['views'][0]['undecided']);
        self::assertSame([], $decodedControl['views'][0]['chainStopsAt']);
    }

    /**
     * A configuration whose first layer is decided by an inheritance chain,
     * so a class whose chain leaves the analysed set cannot be answered.
     *
     * Written out rather than built by {@see writeConfig()} because that helper
     * only emits `patterns`, and `patterns` is decidable by construction.
     */
    private function writeUndecidableConfig(bool $withWebPattern = false): string
    {
        $sourcePath = $this->sourcePath();
        $catchAll = $withWebPattern
            ? "    - name: catch-all\n      patterns: ['App\\Web\\**']\n"
            : "    - name: elsewhere\n      patterns: ['App\\Other\\**']\n";
        $allow = $withWebPattern ? "    catch-all: []\n" : "    elsewhere: []\n";

        $yaml = "paths: ['{$sourcePath}']\narchitecture:\n  layers:\n"
            . "    - name: web\n      extends: ['Vendor\\Lib\\Base']\n"
            . $catchAll
            . "  allow:\n    web: []\n" . $allow
            . "  coverage: ignore\n";

        $path = $this->tempDir . '/qmx-' . bin2hex(random_bytes(6)) . '.yaml';
        file_put_contents($path, $yaml);

        return $path;
    }

    /**
     * `app` carves `App\**` out with an `exclude:` the run cannot answer past
     * an unread vendor parent, and `repos` — plus, optionally, a narrower
     * `legacy` — is declared after it.
     */
    private function writeCarveOutConfig(bool $withLegacy): string
    {
        $sourcePath = $this->sourcePath();
        $yaml = "paths: ['{$sourcePath}']\narchitecture:\n  layers:\n"
            . "    - name: app\n      patterns: ['App\\**']\n      exclude:\n        extends: ['Vendor\\Lib\\Base']\n"
            . "    - name: repos\n      patterns: ['App\\Web\\**']\n"
            . ($withLegacy ? "    - name: legacy\n      patterns: ['App\\Web\\OrderController']\n" : '')
            . "  allow:\n    app: []\n    repos: []\n" . ($withLegacy ? "    legacy: []\n" : '')
            . "  coverage: ignore\n";

        $path = $this->tempDir . '/qmx-' . bin2hex(random_bytes(6)) . '.yaml';
        file_put_contents($path, $yaml);

        return $path;
    }

    /**
     * Materialises a class whose parent is never declared in the source tree,
     * so the recorded chain stops one link short of what a criterion names.
     */
    private function declareClassExtending(string $fqn, string $parentFqn): void
    {
        $position = strrpos($fqn, '\\');
        $namespace = $position === false ? null : substr($fqn, 0, $position);
        $shortName = $position === false ? $fqn : substr($fqn, $position + 1);
        $body = "<?php\n"
            . ($namespace === null ? '' : "\nnamespace {$namespace};\n")
            . "\nfinal class {$shortName} extends \\{$parentFqn} {}\n";
        file_put_contents(
            $this->sourcePath() . '/' . str_replace('\\', '_', $fqn) . '.php',
            $body,
        );
    }

    /**
     * The text presenter has several internal assignment exits (matched,
     * no-layer, undecided and unique-match among them), but its public render
     * operation appends the pointer after that body. This pins that the
     * pointer reaches all of them by covering the matched case here and the
     * no-layer case below.
     */
    #[Test]
    public function itPrintsTheDocsPointerAfterATextReportForAMatchedClass(): void
    {
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['App\\Service\\UserService']);

        $tester = $this->newTester();
        $tester->execute(['fqn' => 'App\\Service\\UserService', '--config' => $configPath]);

        self::assertStringContainsString('Docs: ' . ProductIdentity::docsUrl(), $tester->getDisplay());
    }

    #[Test]
    public function itPrintsTheDocsPointerAfterATextReportForAnUnmatchedClass(): void
    {
        $configPath = $this->writeConfig([
            ['controller', ['App\\Controller\\**']],
        ]);
        $this->declareClasses(['App\\Service\\UserService']);

        $tester = $this->newTester();
        $tester->execute(['fqn' => 'App\\Service\\UserService', '--config' => $configPath]);

        self::assertStringContainsString('Assigned to: (no layer)', $tester->getDisplay());
        self::assertStringContainsString('Docs: ' . ProductIdentity::docsUrl(), $tester->getDisplay());
    }

    /**
     * JSON uses its own whole-assignment presenter, so this is the negative
     * half of the same regression: an agent parsing `--format=json` output
     * must never see the text presenter's pointer mixed into the document.
     */
    #[Test]
    public function itOmitsTheDocsPointerFromJsonOutput(): void
    {
        $configPath = $this->writeConfig([
            ['service', ['App\\Service\\**']],
        ]);
        $this->declareClasses(['App\\Service\\UserService']);

        $tester = $this->newTester();
        $tester->execute([
            'fqn' => 'App\\Service\\UserService',
            '--config' => $configPath,
            '--format' => 'json',
        ]);

        $output = $tester->getDisplay();
        self::assertStringNotContainsString('Docs:', $output);
        json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function newTester(): CommandTester
    {
        return new CommandTester($this->buildCommand());
    }

    private function buildCommand(?AnalysisPreflightProfile $profile = null): LayerAssignmentCommand
    {
        $factory = new ContainerFactory();
        if ($profile === null) {
            $container = self::container();
        } else {
            $container = $factory->configure();
            $container->getDefinition(AnalysisPreflightProfile::class)->setSynthetic(true)->setPublic(true);
            $container->compile();
            $container->set(AnalysisPreflightProfile::class, $profile);
        }
        $command = $container->get(LayerAssignmentCommand::class);
        \assert($command instanceof LayerAssignmentCommand);

        return $command;
    }

    /**
     * Writes a qmx.yaml with the given ordered list of layers to the temp
     * directory and returns its absolute path.
     *
     * Uses the current schema: `architecture.layers` is an ordered list
     * of `{name, patterns}` entries (declaration order matters), with a
     * matching `allow: { name: [] }` map and `coverage: ignore`.
     *
     * @param list<array{0: string, 1: list<string>}> $layers Ordered list of
     *                                                        `[layerName, [patterns…]]` tuples.
     */
    private function writeConfig(array $layers): string
    {
        $layerYaml = '';
        $allowYaml = '';
        foreach ($layers as [$name, $patterns]) {
            $patternList = implode(', ', array_map(static fn(string $p): string => "'{$p}'", $patterns));
            $layerYaml .= \sprintf("    - name: %s\n      patterns: [%s]\n", $name, $patternList);
            $allowYaml .= \sprintf("    %s: []\n", $name);
        }

        // A dedicated tiny source tree, not the repository: the per-class match
        // is independent of the file set, so the tree holds only the classes a
        // test declares through `declareClasses()` and discovery stays fast.
        $sourcePath = $this->sourcePath();
        $yaml = "paths: ['{$sourcePath}']\narchitecture:\n  layers:\n{$layerYaml}  allow:\n{$allowYaml}  coverage: ignore\n";

        $path = $this->tempDir . '/qmx-' . bin2hex(random_bytes(6)) . '.yaml';
        file_put_contents($path, $yaml);

        return $path;
    }

    /**
     * The source tree every config in this class points `paths` at.
     */
    private function sourcePath(): string
    {
        $sourcePath = $this->tempDir . '/source';
        if (!is_dir($sourcePath)) {
            mkdir($sourcePath, 0o755, true);
        }

        return $sourcePath;
    }

    /**
     * Materialises one PHP file per FQN in the source tree.
     *
     * The command answers for the set it analysed, so a test asking about a
     * class must first make that class exist — an FQN naming no analysed
     * declaration is refused, not reported (`refuseUnknownClass()`).
     *
     * @param list<string> $fqns
     */
    private function declareClasses(array $fqns): void
    {
        foreach ($fqns as $fqn) {
            $position = strrpos($fqn, '\\');
            $namespace = $position === false ? null : substr($fqn, 0, $position);
            $shortName = $position === false ? $fqn : substr($fqn, $position + 1);
            $body = "<?php\n"
                . ($namespace === null ? '' : "\nnamespace {$namespace};\n")
                . "\nfinal class {$shortName} {}\n";
            file_put_contents(
                $this->sourcePath() . '/' . str_replace('\\', '_', $fqn) . '.php',
                $body,
            );
        }
    }

    private function writeConfigWithComputedSelector(string $selector): string
    {
        $path = $this->writeConfig([
            ['service', ['App\\Service\\**']],
        ]);
        file_put_contents(
            $path,
            (string) file_get_contents($path)
            . "computed_metrics:\n"
            . "  computed.local:\n"
            . "    formula: '1'\n"
            . "    levels: [class]\n"
            . "only_rules: ['{$selector}']\n",
        );

        return $path;
    }

    private function disableEveryArchitectureProducer(string $configPath): void
    {
        $rules = "rules:\n";
        foreach (ArchitectureChannels::PRODUCERS as $producer) {
            $setting = $producer === ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME ? 'mode: ignore' : 'enabled: false';
            $rules .= "  {$producer}:\n    {$setting}\n";
        }
        file_put_contents($configPath, $rules, \FILE_APPEND);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff((scandir($dir) !== false ? scandir($dir) : []), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
