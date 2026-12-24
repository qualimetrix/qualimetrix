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

/** With every class of the project stated and every package installed, the command knows what `check` knows. */
#[CoversClass(PolicyTestCommand::class)]
#[CoversClass(HypotheticalPolicy::class)]
final class PolicyTestAgainstCheckTest extends TestCase
{
    private const array RULES = ['architecture.layer-violation', 'architecture.internal-access', 'architecture.group-cycle', 'architecture.forbidden-reach'];

    /** What tells the messages of the rules apart when two of them object to one route. */
    private const array WORDS = [
        'architecture.layer-violation' => ' must not depend on ',
        'architecture.internal-access' => ' does not expose ',
        'architecture.group-cycle' => ' participates in a group cycle ',
        'architecture.forbidden-reach' => ': forbidden route ',
    ];

    /** Seeds that told earlier forms of the command from `check`, and a run of others. */
    private const array SEEDS = [2, 13, 15, 27, 28, 47, 65, 87, 114, 123, 320, 373];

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
    public function itJudgesARandomProjectAsCheckDoes(): void
    {
        $seen = array_fill_keys([...self::RULES, 'silent'], 0);
        $differences = [];
        foreach (self::seeds() as $seed) {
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

    /** @return list<int> */
    private static function seeds(): array
    {
        $more = getenv('QMX_POLICY_SEEDS');
        if ($more === false) {
            return [...self::SEEDS, ...range(1001, 1020)];
        }
        [$from, $count] = array_map(intval(...), explode(':', $more));

        return range($from, $from + $count - 1);
    }

    /** @return array{list<string>, list<string>} what the rules about links said: `rule view message` */
    private function judge(RandomArchitecture $architecture): array
    {
        (new Filesystem())->remove(['src', 'vendor']);
        mkdir('src');
        mkdir('vendor/composer', 0o700, true);
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents('vendor/composer/installed.json', '{"packages":[{"install-path":"../acme/lib","autoload":{"psr-4":{"Lib\\\\":""}}}]}');
        $architecture->write();
        file_put_contents('policy-tests.yaml', Yaml::dump([$architecture->expectation()], 1, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE));

        $check = $this->report('check', '--no-snapshot', '--no-cache', '--all', '--only-rule=architecture.*');
        $test = $this->report('architecture:test', 'policy-tests.yaml');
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
