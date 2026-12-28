<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\RepositoryEntrypoints;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Subprocess\ChildProcess;
use RuntimeException;

require_once \dirname(__DIR__, 2) . '/scripts/subprocess/ChildProcess.php';

final class AggregateCheckTest extends TestCase
{
    #[Test]
    public function itRoutesFreshnessOraclesExactlyOnceThroughAggregateCheck(): void
    {
        $this->assertFreshnessScriptGraph($this->composer());
    }

    /** @param array{scripts: array<string, string|list<string>>} $composer */
    private function assertFreshnessScriptGraph(array $composer): void
    {
        $scripts = $composer['scripts'];
        $expectedLeaves = [
            'check-leaks',
            'cs-check',
            'test:aggregate',
            'dangling-names',
            'test:js',
            'test:cross-tool',
            'phpstan',
            'docs:check',
            'enumeration:directives:check',
            'suppression-snapshot:check',
            'html-bundle:check',
            'configuration:merge-table:check',
            'configuration:schema:check',
            'selfcheck',
            'directives:audit',
        ];
        $leafCounts = array_count_values($this->expandedLeafScripts($scripts, 'check'));
        foreach ($expectedLeaves as $leaf) {
            self::assertSame(1, $leafCounts[$leaf] ?? 0, \sprintf('%s must run exactly once through aggregate check.', $leaf));
        }
        foreach ($leafCounts as $leaf => $count) {
            self::assertSame(1, $count, \sprintf('%s must not run twice through aggregate check.', $leaf));
        }

        $checkSteps = $this->scriptSteps($scripts, 'check');
        self::assertSame('@check-leaks', $checkSteps[0], 'Private leak scan must run before other aggregate checks.');
        self::assertContains('@check:code:tests', $checkSteps);
        self::assertContains('@check:parallel', $checkSteps);
        self::assertLessThan(
            array_search('@check:parallel', $checkSteps, true),
            array_search('@check:code:tests', $checkSteps, true),
            'Cheap code tests must precede parallel checks.',
        );

        foreach ([
            'test',
            'test:aggregate',
            'benchmark:check',
            'benchmark:update',
            'gate',
            'gate:phar',
            'directives:narrow-control',
            'check:gate',
            'check:parallel',
            'check:remaining',
        ] as $script) {
            self::assertSame('Composer\\Config::disableProcessTimeout', $this->scriptSteps($scripts, $script)[0]);
        }

        self::assertSame(
            ['Composer\\Config::disableProcessTimeout', 'phpunit --no-coverage --exclude-group=benchmark'],
            $scripts['test'],
        );
        self::assertSame(
            'php bin/qmx check src/ --baseline=qmx-baseline.json --fail-on=warning --memory-limit=512M',
            $scripts['selfcheck'],
        );
        self::assertSame(
            [
                'python3 --version',
                "python3 -m unittest discover -s scripts/cross-tool-comparison/tests -p 'test_*.py'",
                'python3 scripts/check-code-parallel/check-code-parallel.py --python-tests',
            ],
            $this->scriptSteps($scripts, 'test:cross-tool'),
        );
        self::assertSame(
            [
                'Composer\\Config::disableProcessTimeout',
                'phpunit --configuration=phpunit.xml.dist --no-coverage --group=finding-gate-e2e',
            ],
            $scripts['check:gate'],
        );
    }

    /**
     * Models script references and the parallel coordinator; raw-command duplicates and Composer built-ins are outside this census.
     *
     * @param array<string, string|list<string>> $scripts
     * @param list<string> $ancestors
     *
     * @return list<string>
     */
    private function expandedLeafScripts(array $scripts, string $name, array $ancestors = []): array
    {
        self::assertNotContains($name, $ancestors, 'Composer script graph must not cycle.');
        $ancestors[] = $name;
        $children = [];
        foreach ($this->scriptSteps($scripts, $name) as $step) {
            if (str_starts_with($step, '@')) {
                $children[] = substr($step, 1);
            } elseif ($step === 'python3 scripts/check-code-parallel/check-code-parallel.py') {
                array_push($children, ...$this->coordinatorScripts());
            }
        }

        if ($children === []) {
            return [$name];
        }

        $leaves = [];
        foreach ($children as $child) {
            array_push($leaves, ...$this->expandedLeafScripts($scripts, $child, $ancestors));
        }

        return $leaves;
    }

    /** @return list<string> */
    private function coordinatorScripts(): array
    {
        $parser = <<<'PY'
import ast
import json
import sys

with open(sys.argv[1], encoding='utf-8') as source:
    tree = ast.parse(source.read())

def commands_for(name):
    assignments = [
        node.value
        for node in tree.body
        if isinstance(node, ast.Assign)
        and any(isinstance(target, ast.Name) and target.id == name for target in node.targets)
    ]
    if len(assignments) != 1:
        raise ValueError(f'Expected one literal {name} assignment')
    return ast.literal_eval(assignments[0])

expected = tuple(
    ('python3', '-m', 'unittest', 'discover', '-s', f'scripts/{name}/tests', '-p', 'test_*.py')
    for name in ('phpunit-aggregate', 'check-code-parallel')
)
if tuple(command for _, command in commands_for('PYTHON_TESTS')) != expected:
    raise ValueError('Expected both coordinator test discoveries in failure priority order')

scripts = []
for _, command in commands_for('COMMANDS'):
    if len(command) != 2 or command[0] != 'composer':
        raise ValueError('Expected a composer script command')
    scripts.append(command[1])
print(json.dumps(scripts))
PY;
        [$exitCode, $output] = $this->runProcess([
            'python3',
            '-c',
            $parser,
            $this->root() . '/scripts/check-code-parallel/check-code-parallel.py',
        ]);
        self::assertSame(0, $exitCode, $output);
        $decoded = json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return array_values(array_map(
            static function (mixed $script): string {
                self::assertIsString($script);

                return $script;
            },
            $decoded,
        ));
    }

    /** @return array{scripts: array<string, string|list<string>>} */
    private function composer(): array
    {
        $contents = file_get_contents($this->root() . '/composer.json');
        self::assertIsString($contents);
        $composer = json_decode($contents, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertArrayHasKey('scripts', $composer);
        self::assertIsArray($composer['scripts']);

        return $composer;
    }

    /**
     * @param array<string, string|list<string>> $scripts
     *
     * @return list<string>
     */
    private function scriptSteps(array $scripts, string $name): array
    {
        self::assertArrayHasKey($name, $scripts);
        $steps = $scripts[$name];

        return \is_string($steps) ? [$steps] : $steps;
    }

    /** @param list<string> $command
     * @return array{int, string}
     */
    private function runProcess(array $command): array
    {
        try {
            $result = ChildProcess::run($command, $this->root());
        } catch (RuntimeException $exception) {
            self::fail($exception->getMessage());
        }

        return [$result['exitCode'], $result['stdout'] . $result['stderr']];
    }

    private function root(): string
    {
        $root = realpath(__DIR__ . '/../../');
        self::assertIsString($root);

        return $root;
    }
}
