<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\HypotheticalPolicy;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\PolicyTest\PolicyTestCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Infrastructure\Console\Support\RandomArchitecture;
use Qualimetrix\Tests\Infrastructure\Console\Support\SplitStreamConsoleOutput;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/** Compare the answers of the two commands on the same dependencies. */
#[CoversClass(PolicyTestCommand::class)]
#[CoversClass(HypotheticalPolicy::class)]
final class PolicyTestAgainstCheckTest extends TestCase
{
    private const array RULES = ['architecture.layer-violation', 'architecture.internal-access', 'architecture.contract-leak', 'architecture.group-cycle', 'architecture.forbidden-reach'];

    /** What tells the messages of the rules apart when two of them object to one route. */
    private const array WORDS = [
        'architecture.layer-violation' => ' must not depend on ',
        'architecture.internal-access' => ' does not expose ',
        'architecture.contract-leak' => ' depends on an internal type ',
        'architecture.group-cycle' => ' participates in a group cycle ',
        'architecture.forbidden-reach' => ': forbidden route ',
    ];

    /** Seeds that told earlier forms of the command from `check`. */
    private const array SEEDS = [2, 13, 15, 27, 28, 47, 65, 87, 114, 123, 320, 373];

    /** In the first two only a package leads to the unstated class, and a doubt about attributes once hid that. */
    private const array UNSTATED_SEEDS = [5939696, 11319083];

    private string $cwd;
    private Application $app;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $root = \constant('QMX_TEST_PROCESS_ROOT') . '/policy-against-check-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($root, 0o700, true));
        self::assertTrue(chdir($root));
        $this->app = Application::forProduct(
            static fn(ConsoleDiagnostics $diagnostics) => (new ContainerFactory())->create($diagnostics),
            OutOfMemoryHint::register(),
        );
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
    }

    #[Test]
    public function itAcceptsTheRefusalsOfCheckAndReportsThemForAllowed(): void
    {
        RandomArchitecture::installProbePackages();
        // The second seed changes all four template answers and reverses the package permission.
        foreach (self::seeds([5000, 5196]) as $seed) {
            $entries = RandomArchitecture::writeProbes($seed);
            $check = $this->report('check', '--no-snapshot', '--no-cache', '--all', '--only-rule=architecture.*');
            self::assertArrayHasKey('violations', $check, "seed {$seed}");
            $rules = $messages = [];
            foreach ($check['violations'] as $finding) {
                if (\in_array($finding['channel'], self::RULES, true)) {
                    $rules[$finding['symbol']] = $finding['channel'];
                    $messages[] = $finding['message'];
                }
            }

            $cases = $refusals = [];
            foreach ($entries as $index => $entry) {
                // The route finding is on its last step. All other links are direct.
                $route = explode(' -> ', $entry['edge']);
                $source = $route[\count($route) - 2];
                $cases[] = $entry + ['expect' => $rules[$source] ?? 'allowed'];
                if (isset($rules[$source])) {
                    $refusals[$index] = $rules[$source];
                }
            }
            $accepted = $this->policy($cases);
            self::assertSame([], $accepted['failures'], "seed {$seed}");
            self::assertSame(0, $accepted['exit_code']);
            self::assertSame(\count($entries), $accepted['judged']['cases']);

            $test = $this->policy(array_map(static fn(array $entry): array => $entry + ['expect' => 'allowed'], $entries));
            self::assertSame(2, $test['exit_code']);
            self::assertSame($refusals, array_column($test['failures'], 'actual', 'entry'), "seed {$seed}");
            $answers = [];
            foreach ($test['failures'] as $failure) {
                array_push($answers, ...array_column($failure['objections'], 'message'));
            }
            self::assertSame(self::comparable($messages), self::comparable($answers), "seed {$seed}");
        }
    }

    #[Test]
    public function itKeepsADescendantPrivateWhenOnlyTheParentNameIsExposed(): void
    {
        file_put_contents('sample.php', <<<'PHP'
            <?php
            namespace App\Billing { class Invoice {} }
            namespace App\Billing\Invoice { class Internal {} }
            namespace App { class Reader {
                public function read(Billing\Invoice $invoice, Billing\Invoice\Internal $private) {}
            } }
            PHP);
        file_put_contents('qmx.yaml', <<<'YAML'
            paths: [sample.php]
            failOn: warning
            architecture:
              layers:
                - {name: reader, patterns: 'class(App\Reader)'}
                - {name: billing, patterns: 'App\Billing', exposes: ['class(App\Billing\Invoice)']}
              allow:
                reader: [billing]
            YAML);
        $check = $this->report('check', '--no-snapshot', '--no-cache', '--only-rule=architecture.*');
        self::assertArrayHasKey('violations', $check, $check['error'] ?? '');
        self::assertSame(['architecture.internal-access'], array_column($check['violations'], 'channel'));
        self::assertStringContainsString('App\Billing\Invoice\Internal', $check['violations'][0]['message']);
        $cases = $this->policy([
            ['edge' => 'App\Reader -> App\Billing\Invoice', 'expect' => 'allowed'],
            ['edge' => 'App\Reader -> App\Billing\Invoice\Internal', 'expect' => 'architecture.internal-access'],
        ]);
        self::assertSame([], $cases['failures']);
        self::assertSame(0, $cases['exit_code']);
    }

    #[Test]
    public function itLeavesAnUnstatedProjectTraitOpenWhenItsLayerDependsOnStringable(): void
    {
        RandomArchitecture::installProbePackages();
        $entries = RandomArchitecture::writeProbes(5000);
        $trait = array_find($entries, static fn(array $entry): bool => $entry['kind'] === 'trait_use');
        self::assertNotNull($trait);
        // Now the target's layer also depends on Stringable. Leave the project trait unstated.
        $config = Yaml::parseFile('qmx.yaml');
        array_unshift($config['architecture']['layers'], ['name' => 'stringable', 'implements' => ['\Stringable']]);
        file_put_contents('qmx.yaml', Yaml::dump($config, 12));
        $test = $this->policy([$trait + ['expect' => 'allowed']]);
        self::assertSame(['undecided'], array_column($test['failures'], 'actual'));
        self::assertStringContainsString('App\Text', $test['failures'][0]['note']);
    }

    #[Test]
    public function itRefusesToReplaceALinkedPackageClassWithStatedFacts(): void
    {
        RandomArchitecture::installProbePackages();
        $entries = RandomArchitecture::writeProbes(5000);
        $linked = array_find($entries, static fn(array $entry): bool => str_contains($entry['edge'], 'Lib\Linked\Port'));
        self::assertNotNull($linked);
        $test = $this->policy([$linked + ['given' => ['Lib\Linked\Port' => []], 'expect' => 'allowed']]);
        self::assertSame(3, $test['exit_code']);
        self::assertStringContainsString('the facts of this class come from its package', $test['error']);
    }

    /**
     * @param list<array<string, mixed>> $entries
     *
     * @return array<string, mixed>
     */
    private function policy(array $entries): array
    {
        file_put_contents('policy-tests.yaml', Yaml::dump($entries, 5));

        return $this->report('architecture:test-policy', 'policy-tests.yaml');
    }

    #[Test]
    public function itJudgesARandomProjectAsCheckDoes(): void
    {
        $seen = array_fill_keys([...self::RULES, 'silent'], 0);
        $differences = [];
        // Add a refused configuration, a silent project and a contract leak to the regression seeds.
        foreach (self::seeds([...self::SEEDS, 1003, 1006, 1013]) as $seed) {
            [$check, $test] = $this->judge(new RandomArchitecture($seed));
            if ($check !== $test) {
                $differences[$seed] = ['check' => $check, 'test' => $test];
            }
            $rules = array_unique(array_map(static fn(string $said): string => explode(' ', $said)[0], $check));
            foreach (array_intersect_key($seen, array_flip($check === [] ? ['silent'] : $rules)) as $rule => $times) {
                $seen[$rule] = $times + 1;
            }
        }

        self::assertSame([], $differences);
        self::assertNotContains(0, $seen, 'The seeds have to reach every rule.');
    }

    /**
     * An answer given with classes left unstated has to stand when `check` reads them all.
     *
     * The unstated classes have links of their own, which only `check` sees. So whatever
     * the command says has to be said by `check`, and whatever `check` says about links
     * the command was told of has to be said by the command.
     */
    #[Test]
    public function itAnswersNothingWrongAboutUnstatedClasses(): void
    {
        $closed = $open = 0;
        $differences = [];
        // Both regression seeds stay open. Keep a definite answer and a configuration refusal too.
        foreach (self::seeds([...self::UNSTATED_SEEDS, 1001, 1003]) as $seed) {
            $architecture = new RandomArchitecture($seed);
            $forgotten = $architecture->forgotten();
            [$check, $test] = $this->judge($architecture, $forgotten);
            if (str_starts_with($check[0] ?? '', 'Configuration error') || str_starts_with($test[0] ?? '', 'refused')) {
                self::assertSame($check, $test);
                continue;
            }
            foreach (array_keys($architecture->configuration['architecture']['views']) as $view) {
                $ofView = static fn(string $said): bool => explode(' ', $said)[1] === $view;
                [$said, $answered] = [array_values(array_filter($check, $ofView)), array_values(array_filter($test, $ofView))];
                if (array_any($answered, static fn(string $answer): bool => str_starts_with($answer, 'undecided'))) {
                    ++$open;
                    continue;
                }
                ++$closed;
                $told = array_filter($said, static fn(string $finding): bool => self::isTold($finding, $architecture->route, $forgotten));
                $wrong = array_diff(self::verdicts($answered), self::verdicts($said));
                $missed = array_diff(self::verdicts($told), self::verdicts($answered));
                if ($wrong !== [] || $missed !== []) {
                    $differences["{$seed} {$view}"] = ['wrong' => $wrong, 'missed' => $missed];
                }
            }
        }

        self::assertSame([], $differences);
        self::assertGreaterThan(0, $open);
        self::assertGreaterThan(0, $closed);
    }

    /**
     * Whether the command knew every link a finding is about.
     *
     * @param list<string> $route
     * @param list<string> $forgotten
     */
    private static function isTold(string $finding, array $route, array $forgotten): bool
    {
        // A cycle can close over links of any class, and its message names one of them.
        if (str_contains($finding, ' group cycle ') && $forgotten !== []) {
            return false;
        }
        if (str_starts_with($finding, 'architecture.forbidden-reach')) {
            $classes = explode(' → ', self::between($finding, '": forbidden route "ban": ', '. Static dependencies'));
            $kind = 'asked';
        } else {
            [$link, $kind] = explode(', ', self::between($finding, '(', ')')) + [1 => ''];
            $classes = explode(' → ', $link);
        }
        for ($step = 1; $step < \count($classes); ++$step) {
            $place = array_search($classes[$step - 1], $route, true);
            $isAsked = $place !== false && ($route[$place + 1] ?? null) === $classes[$step] && !\in_array($kind, ['extends class', 'implements interface', 'uses attribute'], true);
            if (!$isAsked && \in_array($classes[$step - 1], $forgotten, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Findings without what depends on links and facts the command was not told of:
     * the criteria that matched, the reasons of a cycle and the way a route takes.
     *
     * @param array<int, string> $findings
     *
     * @return list<string>
     */
    private static function verdicts(array $findings): array
    {
        return array_values(array_unique(array_map(static function (string $finding): string {
            if (!str_starts_with($finding, 'architecture.forbidden-reach')) {
                return substr($finding, 0, (int) strpos($finding, ')') + 1);
            }
            $classes = explode(' → ', self::between($finding, '": forbidden route "ban": ', '. Static dependencies'));

            return implode(' ', [...\array_slice(explode(' ', $finding), 0, 2), $classes[0], end($classes)]);
        }, $findings)));
    }

    /**
     * @param non-empty-string $before
     * @param non-empty-string $after
     */
    private static function between(string $text, string $before, string $after): string
    {
        return explode($after, explode($before, $text, 2)[1], 2)[0];
    }

    /**
     * @param list<int> $kept
     *
     * @return list<int>
     */
    private static function seeds(array $kept): array
    {
        $more = getenv('QMX_POLICY_SEEDS');
        if ($more === false) {
            return $kept;
        }
        [$from, $count] = array_map(intval(...), explode(':', $more));

        return range($from, $from + $count - 1);
    }

    /**
     * @param list<string> $forgotten
     *
     * @return array{list<string>, list<string>} what the rules about links said: `rule view message`
     */
    private function judge(RandomArchitecture $architecture, array $forgotten = []): array
    {
        (new Filesystem())->remove(['src', 'vendor']);
        mkdir('src');
        mkdir('vendor/composer', 0o700, true);
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents('vendor/composer/installed.json', '{"packages":[{"install-path":"../acme/lib","autoload":{"psr-4":{"Lib\\\\":""}}}]}');
        $architecture->write();
        $configuration = $architecture->configuration;
        foreach ($configuration['architecture']['views'] as $name => $view) {
            foreach ($view['layers'] as $index => $layer) {
                if (isset($layer['exposes'])) {
                    $configuration['architecture']['views'][$name]['layers'][$index]['encapsulation'] = 'strict';
                }
            }
        }
        file_put_contents('qmx.yaml', Yaml::dump($configuration, 12));
        file_put_contents('policy-tests.yaml', Yaml::dump([$architecture->expectation($forgotten)], 1, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE));

        $check = $this->report('check', '--no-snapshot', '--no-cache', '--all', '--only-rule=architecture.*');
        $test = $this->report('architecture:test-policy', 'policy-tests.yaml');
        // A drawn policy can be refused at load, and then both refuse it in the same words.
        if (isset($check['error'])) {
            return [[$check['error']], [$test['error'] ?? 'not refused']];
        }
        $said = $answered = [];
        foreach ($check['violations'] as $violation) {
            if (\in_array($violation['channel'], self::RULES, true)) {
                $said[] = "{$violation['channel']} {$violation['view']} {$violation['message']}";
            }
        }
        foreach ($test['failures'] ?? [['actual' => 'refused', 'view' => '', 'objections' => [], 'note' => $test['error']]] as $failure) {
            foreach ($failure['objections'] as $objection) {
                $rule = array_find(explode(', ', $failure['actual']), static fn(string $rule): bool => str_contains($objection['message'], self::WORDS[$rule]));
                $answered[] = "{$rule} {$failure['view']} {$objection['message']}";
            }
            if (\in_array($failure['actual'], ['undecided', 'refused'], true)) {
                $answered[] = "{$failure['actual']} {$failure['view']} {$failure['note']}";
            }
        }

        return [self::comparable($said), self::comparable($answered)];
    }

    /**
     * A hypothetical class has no file to point at, and a route names one of the
     * parallel links between two classes, the first by line.
     *
     * @param list<string> $said
     *
     * @return list<string>
     */
    private static function comparable(array $said): array
    {
        $said = array_unique((array) preg_replace('/—\[\w+ [\w\/]+\.php:\d+\]→/u', '→', $said));
        sort($said);

        return $said;
    }

    /** @return array<string, mixed> */
    private function report(string ...$arguments): array
    {
        $output = new SplitStreamConsoleOutput(stderrDecorated: false);
        $this->app->doRun(new ArgvInput(['qmx', ...array_values($arguments), '--format=json']), $output);

        return (array) json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
