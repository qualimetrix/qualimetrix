<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use DateTimeImmutable;
use DateTimeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotBatchCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\SnapshotDiffCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\SnapshotMetricsRankCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\SnapshotMetricsShowCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(QuestionCommand::class)]
#[CoversClass(SnapshotBatchCommand::class)]
#[CoversClass(SnapshotMetricsRankCommand::class)]
#[CoversClass(SnapshotMetricsShowCommand::class)]
#[CoversClass(SnapshotDiffCommand::class)]
final class SnapshotQueriesTest extends TestCase
{
    private string $root;
    private string $project;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-questions-' . bin2hex(random_bytes(12));
        $this->project = $this->root . '/project';
        mkdir($this->project . '/src', 0o700, true);
        file_put_contents($this->project . '/composer.json', '{}');
        file_put_contents($this->project . '/qmx.yaml', <<<'YAML'
            paths: [src]
            architecture:
              views:
                modules:
                  layers:
                    - {name: requests, patterns: ['App\Request']}
                    - {name: readers, patterns: ['App\Reader']}
                    - {name: other, patterns: ['**']}
            YAML);
        file_put_contents($this->project . '/src/A.php', <<<'PHP'
            <?php
            namespace App;
            class Request { function invoke() { new Reader; new Reader; } }
            class Handler { public Reader $reader; function invoke() { new Reader; } }
            class Reader { function parse() { new Token; } }
            class Token { function issue() { new Request; } }
            PHP);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itRefusesNullRequiredQuestionArgumentsBeforeResolvingLiveInputs(): void
    {
        $app = Application::forProduct(
            static fn(ConsoleDiagnostics $diagnostics) => (new ContainerFactory())->create($diagnostics),
            OutOfMemoryHint::register(),
        );
        $app->setAutoExit(false);
        $tester = new ApplicationTester($app);
        foreach ([
            'class' => ['command' => 'snapshot:graph:deps'],
            'from' => ['command' => 'snapshot:graph:path', 'to' => 'App\Reader'],
            'to' => ['command' => 'snapshot:graph:path', 'from' => 'App\Request'],
        ] as $name => $input) {
            $code = $tester->run($input + [
                $name => null, '--working-dir' => $this->project, '--cache-dir' => '../cache', '--workers' => '0',
            ]);
            self::assertSame(3, $code, $tester->getDisplay());
            self::assertStringContainsString('Invalid ' . $name . ' value of type null', $tester->getDisplay());
            self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
        }
    }

    #[Test]
    public function itAnswersInOrderLikeSeparateOfflineCommandsAcrossViewsAndRepeatedQuestions(): void
    {
        file_put_contents($this->project . '/qmx.yaml', <<<'YAML'

                  allow:
                    requests: [readers]
                    readers: [other]
                    other: [{target: requests, allow_cycle: true}]
                whole:
                  layers: [{name: app, patterns: ['App\**']}]
            YAML, \FILE_APPEND);
        $id = $this->json(0, 'create', '--workers=0')['id'];
        (new Filesystem())->remove([$this->project . '/src', $this->project . '/qmx.yaml', $this->project . '/composer.json']);
        $fixed = '--snapshot=' . $id;
        $subject = 'declaration:class:App\Reader@src/A.php';
        $rank = ['metrics:rank', 'complexity.wmc', 'class', 'min=1'];
        $cli = ['metrics:rank', 'complexity.wmc', '--level=class', '--min=1', $fixed];
        $cases = [
            [['show'], ['show', $id]],
            [['deps', 'App\Request'], ['graph:deps', 'App\Request', $fixed]],
            [['metrics:show', $subject], ['metrics:show', $subject, $fixed]],
            [[...$rank, 'consumers=modules'], [...$cli, '--consumers=modules']],
            [[...$rank, 'consumers=whole'], [...$cli, '--consumers=whole']],
            [[...$rank, 'marked=modules'], [...$cli, '--marked=modules']],
        ];
        $asks = $expected = [];
        foreach ($cases as [$question, $arguments]) {
            $asks[] = '--ask=' . json_encode($question, \JSON_THROW_ON_ERROR);
            $expected[] = self::stableAnswer($this->json(0, ...[...$arguments, '--limit=1']));
        }
        self::assertSame(['App\Reader'], array_column($expected[1]['items'], 'name'));
        self::assertSame(2, $expected[3]['rows']['items'][0]['join']['count']);
        self::assertSame(1, $expected[5]['join']['directions']['total']);
        $batch = $this->json(0, 'batch', $id, '--limit=1', ...[...$asks, $asks[3]]);
        self::assertSame($id, $batch['id']);
        self::assertTrue($batch['complete']);
        self::assertSame(ProductIdentity::meta($batch['meta']['timestamp']), $batch['meta']);
        self::assertSame([...$expected, $expected[3]], array_map(self::stableAnswer(...), $batch['answers']));

        $text = $this->runCli('batch', $id, $asks[0], $asks[1], $asks[0]);
        self::assertSame(0, $text['exitCode'], $text['stderr']);
        $show = $this->runCli('show', $id)['stdout'];
        $deps = $this->runCli('graph:deps', 'App\Request', $fixed)['stdout'];
        $age = '/^(\S+  )\d+s ago  /m';
        self::assertSame(preg_replace($age, '$1', $show . $deps . $show), preg_replace($age, '$1', $text['stdout']));
    }

    /**
     * @param array<string,mixed> $answer
     *
     * @return array<string,mixed>
     */
    private static function stableAnswer(array $answer): array
    {
        self::assertSame('fixed snapshot', $answer['status']);
        self::assertNotFalse(DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $answer['meta']['timestamp']));
        self::assertIsInt($answer['ageSeconds']);
        self::assertGreaterThanOrEqual(0, $answer['ageSeconds']);
        unset($answer['meta']['timestamp'], $answer['ageSeconds']);

        return $answer;
    }

    #[Test]
    public function itWarnsAboutIncompleteCoverageAndPreservesItInEachAnswer(): void
    {
        file_put_contents($this->project . '/src/Bad.php', '<?php class {');
        $id = $this->json(0, 'create', '--workers=0')['id'];
        $result = $this->runCli('batch', $id, '--ask=["show"]', '--ask=["deps","App\\\\Request"]', '--ask=["metrics:rank","complexity.wmc","class"]', '--format=json');
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertStringContainsString('incomplete analysis', $result['stderr']);
        $batch = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertFalse($batch['complete']);
        self::assertSame([false, false, false], array_column($batch['answers'], 'complete'));
    }

    #[Test]
    public function itPublishesOnlyTheFirstRefusalWhenAMetricFailsMidway(): void
    {
        $id = $this->json(0, 'create', '--workers=0')['id'];
        $args = ['batch', $id, '--ask=["show"]', '--ask=["metrics:rank","unknown.key","class"]', '--ask=["deps","Missing"]'];
        $failure = $this->json(3, ...$args);
        self::assertStringContainsString('Question 2:', $failure['error']);
        self::assertStringContainsString('Unknown metric', $failure['error']);
        self::assertArrayNotHasKey('answers', $failure);
        $text = $this->runCli(...$args);
        self::assertSame(3, $text['exitCode']);
        self::assertSame('', $text['stdout']);
        self::assertStringContainsString('Question 2:', $text['stderr']);
    }

    #[Test]
    public function itBoundsTheBatchAndRefusesMalformedOrUnsupportedQuestions(): void
    {
        $id = $this->json(0, 'create', '--workers=0')['id'];
        $show = '["show"]';
        $maximum = str_pad($show, 16_384);
        $answers = $this->json(0, 'batch', $id, '--ask=' . $maximum, ...array_fill(0, 31, '--ask=' . $show));
        self::assertCount(32, $answers['answers']);
        $this->json(3, 'batch', $id);
        $this->json(3, 'batch', $id, ...array_fill(0, 33, '--ask=' . $show));
        foreach (['--verify', '--no-refresh', '--limit=0', 'src'] as $extra) {
            $this->json(3, 'batch', $id, '--ask=' . $show, $extra);
        }
        $app = Application::forProduct(
            static fn(ConsoleDiagnostics $diagnostics) => (new ContainerFactory())->create($diagnostics),
            OutOfMemoryHint::register(),
        );
        $app->setAutoExit(false);
        $tester = new ApplicationTester($app);
        foreach ([
            '[', '[]', '{"0":"show"}', '["deps",1]', '["deps"," "]', '["show","src"]',
            '["batch"]', '["validate"]', '["export"]', '["metrics:show"]', $maximum . ' ',
            '["metrics:rank","complexity.wmc","class","min=1","min=2"]',
            '["metrics:rank","complexity.wmc","class","consumers=modules","marked=modules"]',
            '["metrics:rank","complexity.wmc","class","limit=5"]',
            '["metrics:rank","complexity.wmc","class","consumers= "]',
        ] as $invalid) {
            $code = $tester->run([
                'command' => 'snapshot:batch', 'id' => $id, '--ask' => [$show, $invalid],
                '--format' => 'json', '--working-dir' => $this->project, '--cache-dir' => '../cache',
            ], ['capture_stderr_separately' => true]);
            self::assertSame(3, $code, $tester->getDisplay());
            $failure = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertStringContainsString('Question 2:', $failure['error'], trim($invalid));
            self::assertArrayNotHasKey('answers', $failure);
        }
    }

    #[Test]
    public function itRequiresFixedMetricInputsAndRejectsLiveOptionsWithoutAnalysis(): void
    {
        $fixed = '--snapshot=' . $this->json(0, 'create', '--workers=0')['id'];
        $before = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($before);
        self::assertCount(1, $before);
        self::assertStringContainsString('required', $this->json(3, 'metrics:show', 'class:App\Reader')['error']);
        self::assertStringContainsString('required', $this->json(3, 'metrics:rank', 'complexity.wmc', $fixed)['error']);
        foreach ([
            ['metrics:show', 'class:App\Reader', '--snapshot='],
            ['metrics:rank', 'complexity.wmc', '--level=class'],
            ['metrics:rank', 'complexity.wmc', '--level=class', '--snapshot=short'],
            ['metrics:rank', 'complexity.wmc', '--level=class', $fixed, '--limit=01'],
            ['metrics:rank', 'complexity.wmc', '--level=class', $fixed, '--verify'],
            ['metrics:show', 'class:App\Reader', $fixed, '--no-refresh'],
            ['metrics:rank', 'complexity.wmc', '--level=class', $fixed, 'src'],
        ] as $arguments) {
            self::assertArrayHasKey('error', $this->json(3, ...$arguments));
        }
        self::assertSame($before, glob($this->root . '/cache/snapshots/*/*.qmx'));
    }

    #[Test]
    public function itReusesTheRankedSubjectAndBothViewsWithoutCheckoutInputs(): void
    {
        file_put_contents($this->project . '/qmx.yaml', "\n      allow:\n        requests: [readers]\n        readers: [other]\n        other: [{target: requests, allow_cycle: true}]\n", \FILE_APPEND);
        $id = $this->json(0, 'create', '--workers=0')['id'];
        $fixed = '--snapshot=' . $id;
        (new Filesystem())->remove([$this->project . '/src', $this->project . '/qmx.yaml', $this->project . '/composer.json']);
        $args = ['metrics:rank', 'complexity.wmc', '--level=class', '--min=1', $fixed, '--limit=1'];
        $rank = $this->json(0, ...$args);
        self::assertSame($id, $rank['id']);
        self::assertSame('fixed snapshot', $rank['status']);
        self::assertSame('available', $rank['measurement']['status']);
        self::assertSame(4, $rank['totals']['population']);
        self::assertSame(4, $rank['totals']['eligible']);
        self::assertSame(3, $rank['rows']['omitted']);
        $row = $rank['rows']['items'][0];
        $show = $this->json(0, 'metrics:show', $row['subject'], $fixed, '--limit=500');
        self::assertSame($row['subject'], $show['subject']);
        self::assertSame($row['value'], array_column($show['metrics']['items'], 'value', 'key')['complexity.wmc']);
        $consumers = $this->json(0, ...[...$args, '--consumers=modules']);
        self::assertSame(2, $consumers['rows']['items'][0]['join']['count']);
        $marked = $this->json(0, ...[...$args, '--marked=modules']);
        self::assertSame(1, $marked['rows']['total']);
        self::assertSame(1, $marked['join']['directions']['total']);
        $text = $this->runCli(...$args);
        self::assertSame(0, $text['exitCode'], $text['stderr']);
        self::assertStringContainsString('population=4', $text['stdout']);
        self::assertStringContainsString('rows omitted 3', $text['stdout']);
        $this->json(3, 'metrics:show', 'App\Reader', $fixed);
        $this->json(3, 'metrics:rank', 'unknown.key', '--level=class', $fixed);
        $this->json(3, 'metrics:rank', 'complexity.wmc', '--level=class', '--min=1e9999', $fixed);
        $this->json(3, ...[...$args, '--consumers=modules', '--marked=modules']);
    }

    #[Test]
    #[TestWith(['covered', 'covered', null])]
    #[TestWith(['partial', 'covered', null])]
    #[TestWith(['named', 'narrowed', 'explicit-files'])]
    #[TestWith(['excluded', 'covered', 'exclude'])]
    #[TestWith(['root', 'unknown', 'no-declared-code'])]
    #[TestWith(['subset', 'unmeasured', 'no-declared-code'])]
    public function itKeepsTheObservedScopeIndependentOfCompletenessAndCallerCounts(string $selection, string $scope, ?string $reason): void
    {
        $src = $this->project . '/src';
        file_put_contents($src . '/A.php', '<?php namespace App; class Reader { function read() {} }');
        file_put_contents($src . '/B.php', '<?php namespace App; class Request { function run() { new Reader; } }');
        if ($selection === 'partial') {
            file_put_contents($src . '/bad.php', '<?php class {');
        }
        if (!\in_array($selection, ['root', 'subset'], true)) {
            file_put_contents($this->project . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        }
        if ($selection === 'excluded') {
            file_put_contents($this->project . '/qmx.yaml', "\nexclude: [{exact: src/B.php}]\n", \FILE_APPEND);
        }
        $paths = match ($selection) {
            'root' => ['.'],
            'named' => ['src/A.php'],
            default => [],
        };
        $id = $this->json(0, 'create', '--workers=0', ...$paths)['id'];
        $outside = \in_array($selection, ['named', 'excluded'], true);
        foreach (['consumers', 'marked'] as $mode) {
            $result = $this->runCli('metrics:rank', 'complexity.wmc', '--level=class', '--' . $mode . '=modules', '--snapshot=' . $id, '--format=json');
            self::assertSame(0, $result['exitCode'], $result['stderr']);
            $answer = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame($selection !== 'partial', $answer['complete']);
            self::assertSame($selection === 'partial', str_contains($result['stderr'], 'incomplete analysis'));
            self::assertSame($scope, $answer['measurement']['scope']);
            self::assertSame($reason === null ? [] : [$reason], $answer['measurement']['reasons']['items']);
            self::assertSame(['excluded' => 0, 'generated' => 0], $answer['measurement']['recordedExclusions']);
            self::assertSame($outside ? 0 : 1, $answer['join']['total']);
            if ($mode === 'consumers') {
                self::assertSame($outside ? 0 : 1, $answer['join']['positive']);
                self::assertSame(1, $answer['join']['zero']);
            }
        }
    }

    #[Test]
    public function itKeepsInconclusiveDepthAndSaturationSeparateFromObservedZeros(): void
    {
        $branches = str_repeat('if ($flag) { ++$n; }', 31);
        file_put_contents($this->project . '/src/Bounds.php', '<?php namespace App; class Deep extends Missing {'
            . 'public function walk(bool $flag): int { $n = 0;' . $branches . 'return $n; }}');
        $id = $this->json(0, 'create', '--workers=0')['id'];
        $fixed = '--snapshot=' . $id;
        $depth = $this->json(0, 'metrics:rank', 'design.dit', '--level=class', $fixed, '--limit=1');
        self::assertSame(5, $depth['totals']['finite']);
        self::assertSame('lower-bound', $depth['rows']['items'][0]['quality']);
        self::assertSame(4, $depth['rows']['omitted']);
        $filtered = $this->json(0, 'metrics:rank', 'design.dit', '--level=class', $fixed, '--min=2');
        self::assertSame(1, $filtered['totals']['inconclusiveQuality']['lower-bound']);
        self::assertSame(0, $filtered['rows']['total']);

        $paths = ['metrics:rank', 'complexity.npath', '--level=method', $fixed];
        $capped = $this->json(0, ...[...$paths, '--min=1000000000']);
        self::assertSame('saturated', $capped['rows']['items'][0]['quality']);
        $above = $this->runCli(...[...$paths, '--min=1000000001']);
        self::assertSame(0, $above['exitCode'], $above['stderr']);
        self::assertStringContainsString('inconclusive=1', $above['stdout']);
        self::assertStringContainsString('saturated=1', $above['stdout']);
        self::assertStringContainsString('rows: 0 of 0', $above['stdout']);
    }

    #[Test]
    public function itReportsUnavailableMeasurementsWithoutRefreshingAGraphOnlyCheck(): void
    {
        $check = ChildProcess::run([
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', '--snapshot', '--only-rule=architecture.layer-violation',
            '--format=json', '--workers=0', '--fail-on=none', '--cache-dir=../cache',
        ], $this->project);
        self::assertSame(0, $check['exitCode'], $check['stdout'] . $check['stderr']);
        self::assertSame(1, preg_match('/^Snapshot: (\S+)$/m', $check['stderr'], $match), $check['stderr']);
        $fixed = '--snapshot=' . $match[1];
        foreach (['--consumers=', '--marked='] as $option) {
            $args = ['metrics:rank', 'complexity.wmc', '--level=class', $fixed];
            $unavailable = $this->json(0, ...[...$args, $option . 'modules']);
            self::assertSame('unavailable', $unavailable['measurement']['status']);
            self::assertStringContainsString('view', $this->json(3, ...[...$args, $option . 'absent'])['error']);
        }
        foreach ([['metrics:show', 'class:App\Reader', $fixed], ['metrics:rank', 'complexity.wmc', '--level=class', $fixed]] as $args) {
            $answer = $this->json(0, ...$args);
            self::assertSame('fixed snapshot', $answer['status']);
            self::assertSame('unavailable', $answer['measurement']['status']);
            self::assertSame('none', $answer['measurement']['mode']);
            self::assertNotEmpty($answer['measurement']['reason']);
            self::assertArrayNotHasKey('totals', $answer);
            self::assertStringContainsString('snapshot:create', $answer['guidance']);
            $text = $this->runCli(...$args);
            self::assertSame(0, $text['exitCode'], $text['stderr']);
            self::assertStringContainsString('status=unavailable', $text['stdout']);
            self::assertStringContainsString('snapshot:create', $text['stdout']);
        }
    }

    #[Test]
    public function itTraversesTheSameObservationOfflineAndBoundsEveryPreview(): void
    {
        $first = $this->json(0, 'graph:dependents', 'App\Reader', '--workers=0');
        self::assertSame('refreshed', $first['status']);
        self::assertSame(['App\Handler', 'App\Request'], array_column($first['items'], 'name'));
        self::assertSame('fresh', $this->json(0, 'graph:cycles', '--no-refresh')['status']);
        $fixed = '--snapshot=' . $first['id'];
        (new Filesystem())->remove([$this->project . '/src', $this->project . '/qmx.yaml', $this->project . '/composer.json']);
        $one = $this->json(0, 'graph:dependents', 'App\Token', $fixed);
        self::assertSame(['App\Reader'], array_column($one['items'], 'name'));
        $typed = $this->json(0, 'graph:deps', 'App\Handler', '--kind=type_reference', $fixed);
        self::assertSame(['App\Reader'], array_column($typed['items'], 'name'));
        $deps = $this->json(0, 'graph:deps', 'App\Request', '--depth=2', '--kind=new', '--limit=1', $fixed);
        self::assertSame(1, $deps['omitted']);
        $path = $this->json(0, 'graph:path', 'App\Request', 'App\Token', $fixed);
        self::assertSame(['App\Reader', 'App\Token'], array_column($path['items'][0]['steps'], 'to'));
        $edges = $this->json(0, 'graph:edges', '--view=modules', '--from=requests', '--to=readers', $fixed);
        self::assertCount(2, $edges['items']);
        $cycles = $this->json(0, 'graph:cycles', '--level=view:modules', $fixed);
        self::assertCount(1, $cycles['items']);
        $assigned = $this->json(0, 'views:assignment', '--view=modules', '--limit=1', $fixed);
        self::assertSame(3, $assigned['assignments']['omitted']);
        $explanation = $this->json(0, 'views:explain', 'App\Reader', '--view=modules', $fixed);
        self::assertCount(3, $explanation['layers']['items']);
        $this->json(3, 'views:assignment', 'App\Reade', $fixed);
        $this->json(3, 'views:explain', 'App\Reader', '--view=missing', $fixed);
        $text = $this->runCli('graph:dependents', 'App\Reader', '--limit=1', $fixed);
        self::assertSame(0, $text['exitCode'], $text['stderr']);
        self::assertStringContainsString('fixed snapshot', $text['stdout']);
        self::assertStringContainsString("\nApp\Handler -> App\Reader  src/A.php:4 new\n  Truncated: sites omitted 1; use --limit=2.\nTruncated: classes omitted 1; use --limit=2.\n", $text['stdout']);
        // A printed name works as the next argument without editing.
        $printed = explode(' -> ', explode("\n", $text['stdout'])[1])[0];
        self::assertSame(0, $this->json(0, 'graph:deps', $printed, $fixed)['omitted']);
    }

    #[Test]
    public function itComparesBothHeldOperandsAndRefusesAnInvalidOne(): void
    {
        $before = $this->json(0, 'create', '--workers=0')['id'];
        file_put_contents($this->project . '/src/B.php', '<?php namespace App; class Isolated {}');
        $after = $this->json(0, 'create', '--workers=0')['id'];
        $diff = $this->json(0, 'diff', $before, $after);
        self::assertCount(1, $diff['declarations']['added']);
        self::assertSame([], $diff['dependencies']['added']);
        self::assertSame([], $this->json(0, 'diff', $after, $after)['nodes']['removed']);
        foreach ([$before, $after] as $left) {
            $full = $this->runCli('diff', $left, $after);
            self::assertSame(0, $full['exitCode']);
            self::assertStringNotContainsString('Truncated:', $full['stdout']);
            self::assertSame($left === $after, str_contains($full['stdout'], "\nNo changes in recorded facts.\n"));
        }
        file_put_contents($this->project . '/src/C.php', '<?php namespace App; class Extra {}');
        $third = $this->json(0, 'create', '--workers=0')['id'];
        $preview = $this->runCli('diff', $before, $third, '--limit=1');
        self::assertSame(0, $preview['exitCode']);
        self::assertStringContainsString('Truncated:', $preview['stdout']);
        self::assertStringContainsString("\n+ class App\Extra  src/C.php:1\n", $preview['stdout']);
        self::assertStringContainsString('Truncated: added declarations omitted 1; use --limit=2.', $preview['stdout']);
        $this->json(3, 'diff', $before, 'missing');
    }

    #[Test]
    public function itDoesNotCallTheSameSettingsWrittenElsewhereDifferentSettings(): void
    {
        $configured = $this->json(0, 'create', '--workers=0')['id'];
        $argued = $this->json(0, 'create', 'src', '--workers=0')['id'];
        $text = $this->runCli('diff', $configured, $argued)['stdout'];
        self::assertStringContainsString("\nConfiguration changed: recorded values or the places that write them differ, so the scope may differ too.\nNo changes in recorded facts.\n", $text);
        self::assertStringNotContainsString('Scope changed', $text);
    }

    #[Test]
    public function itKeepsRedirectedLiveAnswersOutOfDependencyInputs(): void
    {
        $lock = $this->project . '/composer.lock';
        file_put_contents($lock, '{"packages":[]}');
        link($lock, $this->project . '/alias');
        $this->json(0, 'create', '--workers=0');
        foreach (['snapshot:show', 'snapshot:export'] as $command) {
            $run = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$@" >> alias 2>&1', 'sh',
                \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', $command, '--format=json', '--cache-dir=../cache', '--no-refresh',
            ], $this->project);
            self::assertSame(3, $run['exitCode']);
            self::assertSame('{"packages":[]}', file_get_contents($lock));
        }
    }

    #[Test]
    public function itAcceptsAnExplicitAssignmentScopeWithoutAClass(): void
    {
        file_put_contents($this->project . '/src/Other.php', '<?php namespace App; class Other {}');
        $selected = $this->json(0, 'views:assignment', '--path=src/A.php', '--workers=0');
        self::assertCount(4, $selected['assignments']['items']);
        $this->json(3, 'views:assignment', '--path=src/A.php', '--snapshot=' . $selected['id']);
        $this->json(3, 'views:assignment', 'App\Reader', 'src', '--path=src/A.php');
    }

    #[Test]
    public function itRejectsInvalidQuestionsBeforeAnyRefresh(): void
    {
        $this->json(3, 'graph:deps', 'App\Reader', '--depth=0');
        $this->json(3, 'graph:deps', 'App\Reader', '--kind=unknown');
        $this->json(3, 'graph:cycles', '--level=namespace:0');
        $this->json(3, 'graph:cycles', '--propose-cut=App');
        $this->json(3, 'graph:path', 'App\Reader', 'App\Token', '--max-paths=-1');
        $this->json(3, 'graph:edges', '--from=requests', '--to=readers');
        $this->json(3, 'graph:edges');
        $this->json(3, 'graph:edges', '--view=modules', '--from=requests');
        $this->json(3, 'views:explain', 'App\Reader');
        $this->json(3, 'views:assignment', '--snapshot=missing', '--verify');
        self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
    }

    #[Test]
    #[TestWith(['--level=class', '--propose-cut=App'])]
    #[TestWith(['--level=namespace:1', '--propose-cut= '])]
    public function itNamesTheProposalOptionInTheRefusalSource(string $level, string $option): void
    {
        $refusal = $this->json(3, 'graph:cycles', $level, $option);
        self::assertSame([['kind' => 'cli', 'name' => '--propose-cut', 'imported_by' => null]], $refusal['source']);
        self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
    }

    #[Test]
    public function itReplaysTheRecordedMarksAfterTheLivePolicyChanges(): void
    {
        $file = $this->project . '/qmx.yaml';
        $before = (string) file_get_contents($file);
        file_put_contents($file, $before . "\n      allow:\n        requests: [readers]\n        readers: [other]\n        other: [{target: requests, allow_cycle: true}]\n");
        $args = ['graph:cycles', '--level=view:modules', '--propose-cut=REQUESTS'];
        $live = $this->json(0, ...[...$args, '--workers=0']);
        self::assertSame('proposed', $live['outcome']);
        self::assertSame('proven', $live['minimality']);
        self::assertSame(['classPairs' => 1, 'references' => 1], $live['cost']);
        self::assertSame([['other', 'requests', 1, 1]], self::directions($live['excluded']));
        self::assertSame([['readers', 'other', 1, 1]], self::directions($live['cut']));
        file_put_contents($file, $before);
        $fixed = '--snapshot=' . $live['id'];
        $offline = $this->json(0, ...[...$args, $fixed]);
        foreach (['component', 'cut', 'excluded', 'excludedReferences', 'minimality', 'cost', 'outcome', 'cutScope'] as $field) {
            self::assertSame($live[$field], $offline[$field]);
        }
        $text = $this->runCli(...[...$args, $fixed])['stdout'];
        self::assertStringContainsString('References excluded by allow_cycle: 1.', $text);
        self::assertStringContainsString('Minimality: proven.', $text);
        self::assertStringContainsString('readers -> other  pairs 1, references 1', $text);
        self::assertCount(4, $this->json(0, 'graph:cycles', '--level=view:modules', $fixed)['items'][0]['crossings']['items']);
        file_put_contents($this->project . '/src/Bad.php', '<?php class {');
        $changed = $this->json(0, ...[...$args, '--workers=0']);
        self::assertSame(0, $changed['excludedReferences']);
        self::assertFalse($changed['complete']);
        self::assertSame('proposed', $changed['outcome']);
    }

    #[Test]
    public function itVerifiesEveryRemainingComponentAfterAPartialChange(): void
    {
        $file = $this->project . '/src/A.php';
        $code = <<<'PHP'
            <?php
            namespace A; class One { function f(\B\Two $b) {new \B\Two;} }
            namespace B; class Two { function f(\A\One $a, \C\Three $c) {new \A\One; new \C\Three;} }
            namespace C; class Three { function f(\B\Two $b) {new \B\Two;} }
            PHP;
        file_put_contents($file, $code);
        $args = ['graph:cycles', '--level=namespace:1', '--propose-cut=A', '--limit=1'];
        $before = $this->json(0, ...[...$args, '--workers=0']);
        self::assertSame(2, $before['component']['omitted']);
        self::assertSame(1, $before['cut']['omitted']);
        self::assertSame(1, $before['cut']['items'][0]['kindsOmitted']);
        self::assertSame(['classPairs' => 2, 'references' => 4], $before['cost']);
        $text = $this->runCli(...[...$args, '--snapshot=' . $before['id']])['stdout'];
        foreach (['members omitted 2; use --limit=3', 'directions omitted 1; use --limit=2', 'kinds omitted 1; use --limit=2', 'incomplete preview'] as $part) {
            self::assertStringContainsString($part, $text);
        }
        file_put_contents($file, str_replace('namespace A; class One { function f(\B\Two $b) {new \B\Two;} }', 'namespace A; class One {}', $code));
        $after = $this->json(0, ...[...$args, '--workers=0']);
        self::assertSame('no_cycle', $after['outcome']);
        self::assertSame('proposed', $this->json(0, 'graph:cycles', '--level=namespace:1', '--propose-cut=B', '--snapshot=' . $after['id'])['outcome']);
    }

    #[Test]
    public function itPrintsTheGroupMatrixAndTheLinksOfAGroupCycle(): void
    {
        $matrix = $this->json(0, 'graph:edges', '--view=modules', '--workers=0');
        $fixed = '--snapshot=' . $matrix['id'];
        self::assertSame([
            ['other', 'readers', 1, 2], ['other', 'requests', 1, 1], ['readers', 'other', 1, 1], ['requests', 'readers', 1, 2],
        ], self::directions($matrix['crossings']));
        self::assertSame([0, 0, false], [$matrix['externalReferences'], $matrix['unassignedClasses'], $matrix['uncertain']]);
        $cycle = $this->json(0, 'graph:cycles', '--level=view:modules', $fixed)['items'][0];
        self::assertSame([
            ['other', 'requests', 1, 1], ['readers', 'other', 1, 1], ['other', 'readers', 1, 2], ['requests', 'readers', 1, 2],
        ], self::directions($cycle['crossings']));
        self::assertArrayNotHasKey('crossings', $this->json(0, 'graph:cycles', $fixed)['items'][0]);
        $text = $this->runCli('graph:cycles', '--level=view:modules', '--limit=1', $fixed)['stdout'];
        self::assertStringContainsString(<<<'TEXT'

            Cycle of 3: other
              Truncated: members omitted 2; use --limit=3.
              other -> requests  pairs 1, references 1  App\Token -> App\Request  src/A.php:6 new
              Truncated: directions omitted 3; use --limit=4.

            TEXT, $text);
        foreach (['--from=requests', '--to=readers'] as $half) {
            self::assertStringContainsString('or neither for the group matrix', $this->json(3, 'graph:edges', '--view=modules', $half, $fixed)['error']);
        }
    }

    #[Test]
    public function itBuildsTheNamespaceMatrixWithoutViewsFromDeclaredClassesOnly(): void
    {
        file_put_contents($this->project . '/qmx.yaml', "paths: [src]\n");
        file_put_contents($this->project . '/src/Global.php', <<<'PHP'
            <?php
            class Bridge { function run(App\Reader $reader) {} }
            interface Gate { function open(Bridge $bridge, Vendor\Tool $tool); }
            PHP);
        file_put_contents($this->project . '/src/B.php', '<?php namespace App; class User { function run(\Bridge $b) {} } class Broken extends \RuntimeException {}');
        $matrix = $this->json(0, 'graph:edges', '--group-by=namespace:1', '--workers=0');
        self::assertSame([['(global)', 'App', 1, 1], ['App', '(global)', 1, 1]], self::directions($matrix['crossings']));
        // Vendor\Tool, and RuntimeException despite sharing (global) with the declared Bridge.
        self::assertSame(2, $matrix['externalReferences']);
        self::assertSame(0, $matrix['unassignedClasses']);
        $fixed = '--snapshot=' . $matrix['id'];
        $links = $this->json(0, 'graph:edges', '--group-by=namespace:1', '--from=App', '--to=(global)', $fixed);
        self::assertContains('Bridge', array_column($links['items'], 'to'));
        // One cycle joins both groups, so it holds the same directions as the matrix.
        $cycles = $this->json(0, 'graph:cycles', '--level=namespace:1', $fixed);
        self::assertSame([['(global)', 'App']], array_column($cycles['items'], 'members'));
        self::assertSame($matrix['crossings'], $cycles['items'][0]['crossings']);
        $proposal = $this->json(0, 'graph:cycles', '--level=namespace:1', '--propose-cut=App', $fixed);
        self::assertSame(['classPairs' => 1, 'references' => 1], $proposal['cost']);
        self::assertSame(0, $proposal['excludedReferences']);
        // Without the link to Bridge only an external class shares (global): it cannot close the cycle.
        file_put_contents($this->project . '/src/B.php', '<?php namespace App; class Broken extends \RuntimeException {}');
        $open = $this->json(0, 'graph:edges', '--group-by=namespace:1', '--workers=0');
        self::assertSame([['(global)', 'App', 1, 1]], self::directions($open['crossings']));
        self::assertSame([], $this->json(0, 'graph:cycles', '--level=namespace:1', '--snapshot=' . $open['id'])['items']);
        self::assertSame('no_cycle', $this->json(0, 'graph:cycles', '--level=namespace:1', '--propose-cut=App', '--snapshot=' . $open['id'])['outcome']);
    }

    /**
     * @param array{items:list<array<string,mixed>>,omitted:int} $crossings
     *
     * @return list<array{string,string,int,int}>
     */
    private static function directions(array $crossings): array
    {
        return array_map(static fn(array $row): array => [$row['from'], $row['to'], $row['classPairs'], $row['references']], $crossings['items']);
    }

    /** @return array<string,mixed> */
    private function json(int $code, string $command, string ...$arguments): array
    {
        $result = $this->runCli($command, ...[...$arguments, '--format=json']);
        self::assertSame($code, $result['exitCode'], $result['stdout'] . $result['stderr']);
        self::assertStringNotContainsString($this->root, $result['stdout']);

        return json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array{exitCode:int,stdout:string,stderr:string} */
    private function runCli(string $command, string ...$arguments): array
    {
        return ChildProcess::run([
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'snapshot:' . $command, ...array_values($arguments), '--cache-dir=../cache',
        ], $this->project);
    }
}
