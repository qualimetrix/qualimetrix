<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use Composer\InstalledVersions;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageEnvelope;
use Qualimetrix\Analysis\Snapshot\Format\ImageFrame;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Core\Version;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseRecords;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCreateCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotPresenter;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotShowCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotValidateCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SQLite3;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotCommand::class)]
#[CoversClass(SnapshotCreateCommand::class)]
#[CoversClass(SnapshotShowCommand::class)]
#[CoversClass(SnapshotValidateCommand::class)]
#[CoversClass(SnapshotSession::class)]
#[CoversClass(SnapshotPresenter::class)]
final class SnapshotCommandsTest extends TestCase
{
    private const string CLI = __DIR__ . '/../../../../bin/qmx';
    private string $root;
    private string $project;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-snapshot-' . bin2hex(random_bytes(12));
        $this->project = $this->root . '/project';
        mkdir($this->project . '/src', 0o700, true);
        mkdir($this->root . '/cache', 0o700);
        file_put_contents($this->project . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents($this->project . '/qmx.yaml', <<<'YAML'
            architecture:
              views:
                roles:
                  layers: [{name: app, patterns: ['App\**']}]
                modules:
                  layers: [{name: module, patterns: ['App\**']}]
            YAML);
        file_put_contents($this->project . '/src/Example.php', <<<'PHP'
            <?php
            namespace App;
            class Example { public function run(): void { new Missing(); new Missing(); } }
            class Isolate {}
            PHP);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    #[Test]
    #[TestWith(['snapshot-v4', false])]
    #[TestWith(['snapshot-v5', false])]
    #[TestWith(['snapshot-v5', true])]
    public function itRefusesEarlierBuildsBeforeLazyReadsEvenWithoutAnyViewRows(string $build, bool $views): void
    {
        if (!$views) {
            unlink($this->project . '/qmx.yaml');
        }
        $created = $this->json(0, 'snapshot:create', 'src', '--workers=0');
        self::assertSame($views, $created['views'] !== []);
        $id = $created['id'];
        $files = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        // The build in the suffix must suffice: no body access or repair is allowed.
        $parts = [$build, Version::get(), \PHP_VERSION, \PCRE_VERSION, (string) \ini_get('short_open_tag'), [100_000_000, 8_589_934_592, 16_777_216]];
        foreach (['qualimetrix/qualimetrix', 'nikic/php-parser'] as $package) {
            $parts[] = InstalledVersions::isInstalled($package) ? InstalledVersions::getReference($package) : null;
        }
        $legacy = hash('sha256', json_encode($parts, \JSON_THROW_ON_ERROR));
        $path = str_replace($this->json(0, 'snapshot:validate', $id)['build'], $legacy, $files[0]);
        self::assertNotSame($files[0], $path);
        rename($files[0], $path);
        file_put_contents($path, 'unreadable body');
        self::assertStringContainsString('Incompatible snapshot', $this->json(3, 'snapshot:batch', $id, '--ask=["show"]')['error']);
        foreach (['snapshot:show', 'snapshot:validate', 'snapshot:export'] as $command) {
            self::assertStringContainsString('Incompatible snapshot', $this->json(3, $command, $id)['error']);
            self::assertSame('unreadable body', file_get_contents($path));
        }
        self::assertSame([$path], glob($this->root . '/cache/snapshots/*/*.qmx'));
    }

    #[Test]
    public function itShowsTheSameSnapshotAfterAllAnalysisInputsDisappear(): void
    {
        $created = $this->json(0, 'snapshot:create', 'src', '--workers=0', '--no-progress', '--pin=<info>sample</info>');
        self::assertSame('created', $created['status']);
        self::assertSame('<info>sample</info>', $created['pin']);
        self::assertTrue($created['complete']);
        self::assertSame(1, $created['files']);
        self::assertSame(2, $created['declarations']);
        self::assertSame(2, $created['dependencies']);
        self::assertSame(['modules', 'roles'], $created['views']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $created['scope']);
        $id = $created['id'];
        self::assertIsString($id);
        self::assertNotSame('', $id);
        unlink($this->project . '/src/Example.php');
        rmdir($this->project . '/src');
        unlink($this->project . '/composer.json');
        unlink($this->project . '/qmx.yaml');

        $created['status'] = 'fixed snapshot';
        $shown = $this->json(0, 'snapshot:show', $id, '-q');
        self::assertSame('https://qualimetrix.dev/llms.txt', $shown['meta']['llmsTxt']);
        self::assertGreaterThanOrEqual(0, $created['ageSeconds']);
        self::assertGreaterThanOrEqual($created['ageSeconds'], $shown['ageSeconds']);
        self::assertLessThanOrEqual(time() - $created['created'], $shown['ageSeconds']);
        unset($created['meta']['timestamp'], $shown['meta']['timestamp'], $created['ageSeconds'], $shown['ageSeconds']);
        self::assertSame($created, $shown);
        $text = $this->invoke('snapshot:show', $id, '--limit=1');
        self::assertSame(0, $text['exitCode'], $text['stderr']);
        self::assertStringStartsWith($id, $text['stdout']);
        self::assertStringContainsString('fixed snapshot', $text['stdout']);
        self::assertStringContainsString('<info>sample</info>', $text['stdout']);
        self::assertStringContainsString('Truncated: views omitted: 1.', $text['stdout']);
        $limited = $this->json(0, 'snapshot:show', $id, '--limit=1');
        self::assertSame(['modules'], $limited['views']);
        self::assertSame(1, $limited['omitted']['views']);
        $checked = $this->json(0, 'snapshot:validate', $id, '--limit=1');
        self::assertSame($id, $checked['id']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $checked['build']);
        self::assertTrue($checked['compatible']);
        self::assertTrue($checked['valid']);
        self::assertTrue($checked['complete']);
        self::assertSame($limited['views'], $checked['views']);
        self::assertSame($limited['omitted'], $checked['omitted']);
        $validation = $this->invoke('snapshot:validate', $id);
        self::assertSame(0, $validation['exitCode']);
        foreach ([$id, 'Build: ' . $checked['build'], 'Compatible: yes', 'Valid: yes', 'Complete: yes'] as $field) {
            self::assertStringContainsString($field, $validation['stdout']);
        }

        rename($this->project, $this->root . '/moved');
        $this->project = $this->root . '/moved';
        $this->json(3, 'snapshot:show', $id);
        $this->json(3, 'snapshot:validate', $id);
        $this->json(3, 'snapshot:batch', $id, '--ask=["show"]');
    }

    #[Test]
    public function itWarnsSeparatelyAndBoundsIncompleteAnswersEvenWhenStreamsAreJoined(): void
    {
        foreach (['BadB.php', 'BadA.php'] as $name) {
            file_put_contents($this->project . '/src/' . $name, '<?php class {');
        }
        $created = $this->invoke('snapshot:create', '--workers=0', '--no-cache', '--format=json', '--limit=1');
        self::assertSame(0, $created['exitCode'], $created['stdout'] . $created['stderr']);
        self::assertStringContainsString('incomplete analysis', $created['stderr']);
        $answer = json_decode($created['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertFalse($answer['complete']);
        self::assertSame('src/BadA.php', $answer['failures'][0][1]);
        self::assertSame(1, $answer['omitted']['failures']);
        $validated = $this->invoke('snapshot:validate', $answer['id'], '--limit=1', '--format=json');
        self::assertSame(0, $validated['exitCode']);
        self::assertStringContainsString('incomplete analysis', $validated['stderr']);
        $partial = json_decode($validated['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($partial['valid']);
        self::assertFalse($partial['complete']);
        self::assertSame($answer['failures'], $partial['failures']);
        self::assertSame($answer['omitted'], $partial['omitted']);
        $joined = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" 2>&1', 'sh',
            \PHP_BINARY, self::CLI, 'snapshot:show', $answer['id'], '--cache-dir=../cache', '--format=json',
        ], $this->project);
        self::assertSame(0, $joined['exitCode'], $joined['stdout']);
        self::assertCount(2, json_decode($joined['stdout'], true, flags: \JSON_THROW_ON_ERROR)['failures']);
    }

    #[Test]
    public function itRefusesInvalidOptionsAndMissingOrPartialIdsBeforeAnalysis(): void
    {
        $this->json(3, 'snapshot:show', '--no-refresh');
        $this->json(3, 'snapshot:show', '2026-03');
        $this->json(3, 'snapshot:validate');
        $this->json(3, 'snapshot:validate', '2026-03');
        $this->json(3, 'snapshot:validate', '2026-03', '--limit=0');
        $this->json(3, 'snapshot:validate', '2026-03', '--verify');
        $this->json(3, 'snapshot:create', '--pin=');
        $this->json(3, 'snapshot:create', '--limit=0');
        $this->json(3, 'snapshot:create', '--limit=' . \PHP_INT_MAX . '0');
        $this->json(3, 'snapshot:create', '--only-rule=nonexistent.rule');
        $result = $this->invoke('snapshot:create', '--format=dot');
        self::assertSame(3, $result['exitCode']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('--format', $result['stderr']);
        self::assertSame(['.', '..'], scandir($this->root . '/cache'));
    }

    #[Test]
    public function itKeepsBothPublicationsAndNeverSubstitutesAnotherIdOnCorruption(): void
    {
        $first = $this->json(0, 'snapshot:create', 'src', '--workers=0', '--pin=keep');
        $second = $this->json(0, 'snapshot:create', 'src', '--workers=0');
        self::assertNotSame($first['id'], $second['id']);
        self::assertSame($first['scope'], $second['scope']);
        self::assertSame('keep', $this->json(0, 'snapshot:show', $first['id'])['pin']);
        $matches = glob($this->root . '/cache/snapshots/*/*-' . $second['id'] . '.qmx');
        self::assertIsArray($matches);
        self::assertCount(1, $matches);
        file_put_contents($matches[0], "[]\n", \FILE_APPEND);
        $this->json(3, 'snapshot:show', $second['id']);
        $this->json(3, 'snapshot:validate', $second['id']);
        self::assertSame($first['id'], $this->json(0, 'snapshot:show', $first['id'])['id']);
        $retained = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($retained);
        self::assertCount(2, $retained);
    }

    #[Test]
    public function itDoesNotAppendAnErrorDocumentAfterStreamingStarts(): void
    {
        $source = '<?php class Example {function run(){' . str_repeat('new Other();', 500) . '}}';
        file_put_contents($this->project . '/src/Example.php', $source);
        $id = $this->json(0, 'snapshot:create', 'src', '--workers=0')['id'];
        // Inject a read refusal while encoding the second pass, after the edge chunks.
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Console\Snapshot\Export\Document {
                function json_encode(...$arguments) {
                    static $pass = 0;
                    if ($arguments[0] === 'meta') {
                        ++$pass;
                    }
                    if ($pass === 2 && $arguments[0] === 'pin') {
                        throw new \Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure('Late read failure.');
                    }
                    return \json_encode(...$arguments);
                }
            }
            namespace {
                $_SERVER['argv'] = $argv = array_slice($argv, 1);
                require $argv[0];
            }
            PHP;
        $command = [\PHP_BINARY, '-r', $script, self::CLI, 'snapshot:export', $id, '--cache-dir=../cache', '--format=json'];
        $streamed = ChildProcess::run($command, $this->project);
        self::assertSame(3, $streamed['exitCode']);
        self::assertGreaterThanOrEqual(65536, \strlen($streamed['stdout']));
        self::assertStringNotContainsString('exit_code', $streamed['stdout']);
        self::assertStringContainsString('Late read failure.', $streamed['stderr']);

        file_put_contents($this->project . '/report', 'old');
        $staged = ChildProcess::run([...$command, '--output=report'], $this->project);
        self::assertSame(3, $staged['exitCode']);
        self::assertSame(3, json_decode($staged['stdout'], true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
        self::assertSame('old', file_get_contents($this->project . '/report'));
    }

    #[Test]
    public function itLeavesPayloadDigestVerificationToStrictReadersForUnusedExposureData(): void
    {
        file_put_contents($this->project . '/qmx.yaml', <<<'YAML'
            architecture:
              layers: [{name: app, patterns: [App], exposes: [App, Unused]}]
            YAML);
        $id = $this->json(0, 'snapshot:create', 'src', '--workers=0')['id'];
        $files = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $bytes = (string) file_get_contents($files[0]);
        $changed = str_replace('["value","Unused"]', '["value","Edited"]', $bytes, $count);
        self::assertGreaterThan(0, $count);
        file_put_contents($files[0], $changed);

        foreach (['snapshot:validate', 'snapshot:export'] as $command) {
            $this->json(3, $command, $id);
        }
        $this->json(3, 'snapshot:diff', $id, $id);
        $fixed = '--snapshot=' . $id;
        $this->json(0, 'snapshot:show', $id);
        $this->json(0, 'snapshot:graph:deps', 'App\Example', $fixed);
        $this->json(0, 'snapshot:views:assignment', $fixed);
        $this->json(0, 'snapshot:metrics:rank', 'complexity.wmc', '--level=class', $fixed);
        $this->json(0, 'snapshot:batch', $id, '--ask=["show"]');
    }

    #[Test]
    public function itDiscardsTheSummaryOnALateGraphReadFailure(): void
    {
        $id = $this->damageLastRecord('outgoing');
        $this->json(0, 'snapshot:batch', $id, '--ask=["show"]');
        $args = ['snapshot:batch', $id, '--ask=["show"]', '--ask=["deps","App\\\\Example"]'];
        $error = $this->json(3, ...$args);
        self::assertArrayNotHasKey('answers', $error);
        $text = $this->invoke(...$args);
        self::assertSame(3, $text['exitCode']);
        self::assertSame('', $text['stdout']);
    }

    #[Test]
    public function itRefusesDamagedGraphRowsBeforePublishingAnyExport(): void
    {
        $id = $this->damageLastRecord('graph');
        self::assertSame($id, $this->json(0, 'snapshot:show', $id)['id']);
        $this->json(3, 'snapshot:validate', $id);
        // A direct question skips the final spelling lookup; deeper traversal replays it.
        $this->json(0, 'snapshot:graph:deps', 'App\Example', '--snapshot=' . $id);
        $this->json(3, 'snapshot:graph:deps', 'App\Example', '--depth=2', '--snapshot=' . $id);
        $this->json(3, 'snapshot:diff', $id, $id);
        foreach (['text', 'dot', 'json'] as $format) {
            $path = $this->project . '/report';
            file_put_contents($path, 'old');
            $result = $this->invoke('snapshot:export', $id, '--output=report', '--format=' . $format);
            self::assertSame(3, $result['exitCode'], $result['stderr']);
            self::assertSame('old', file_get_contents($path));
            if ($format === 'json') {
                self::assertSame(3, json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
            } else {
                self::assertSame('', $result['stdout']);
            }
        }
    }

    #[Test]
    public function itUsesOnlyFilteredGraphNamesForNamespaceQuestions(): void
    {
        file_put_contents($this->project . '/src/Example.php', <<<'PHP'
            <?php
            namespace App;
            class A { public \Lib\B $peer; public \Closure $callback; }
            namespace Lib;
            class B { public \App\A $peer; }
            PHP);
        $id = $this->damageLastRecord('views');
        $fixed = '--snapshot=' . $id;
        $links = $this->json(0, 'snapshot:graph:edges', '--group-by=namespace:1', '--from=App', '--to=Lib', $fixed);
        self::assertContains('Lib\B', array_column($links['items'], 'to'));
        $cut = $this->json(0, 'snapshot:graph:cycles', '--level=namespace:1', '--propose-cut=App', $fixed);
        self::assertSame(['classPairs' => 1, 'references' => 1], $cut['cost']);
        $unknown = $this->json(3, 'snapshot:graph:edges', '--group-by=namespace:1', '--from=App', '--to=(global)', $fixed);
        self::assertStringContainsString('Unknown group', $unknown['error']);
        $this->json(3, 'snapshot:views:assignment', $fixed);
    }

    #[Test]
    public function itRefusesALateExplanationFailureWithoutPrintingThePattern(): void
    {
        file_put_contents($this->project . '/qmx.yaml', <<<'YAML'
            architecture:
              layers: [{name: app, patterns: [App], exposes: [App, Unused]}]
            YAML);
        $id = $this->damageLastRecord('exposure');
        $fixed = '--snapshot=' . $id;
        $this->json(0, 'snapshot:views:assignment', $fixed);
        $failed = $this->json(3, 'snapshot:views:explain', 'App\Example', '--view=default', $fixed);
        self::assertStringNotContainsString('private-invalid-value', $failed['error']);
    }

    #[Test]
    public function itReadsOnlyTheGraphForTextAndDotButChecksAllAssignmentsBeforeJson(): void
    {
        $id = $this->damageLastRecord('views');
        $this->json(0, 'snapshot:graph:deps', 'App\Example', '--snapshot=' . $id);
        foreach (['text', 'dot'] as $format) {
            $result = $this->invoke('snapshot:export', $id, '--format=' . $format);
            self::assertSame(0, $result['exitCode'], $result['stderr']);
            self::assertStringContainsString($id, $result['stdout']);
        }
        file_put_contents($this->project . '/report', 'old');
        $this->json(3, 'snapshot:export', $id, '--output=report');
        self::assertSame('old', file_get_contents($this->project . '/report'));
        $this->json(3, 'snapshot:views:assignment', '--snapshot=' . $id, '--limit=1');
        $this->json(3, 'snapshot:validate', $id);
    }

    private function damageLastRecord(string $section): string
    {
        $id = $this->json(0, 'snapshot:create', 'src', '--workers=0')['id'];
        self::assertIsString($id);
        $files = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $image = ImageFrame::extract(str_split((string) file_get_contents($files[0]), 32768));
        $path = $this->root . '/image';
        file_put_contents($path, implode('', iterator_to_array($image, false)));
        $publication = Publication::read($image->getReturn(), null);
        $db = new SQLite3($path);
        try {
            if ($section === 'exposure') {
                $old = bin2hex("[\"value\",\"Unused\"]\n");
                $new = bin2hex("[\"value\",\"private-invalid-value" . str_repeat('?', 50_000) . "\"]\n");
                self::assertTrue($db->exec("UPDATE records SET payload = x'$new' WHERE payload = x'$old'"));
            } else {
                $base = DatabaseRecords::base($section);
                $end = DatabaseRecords::base(match ($section) {
                    'graph' => 'views',
                    'outgoing' => 'owners',
                    default => 'summary',
                });
                self::assertTrue($db->exec("UPDATE records SET payload = x'00' WHERE id = (SELECT max(id) FROM records WHERE id > $base AND id <= $end)"));
            }
            self::assertSame(1, $db->changes());
        } finally {
            $db->close();
        }
        $bytes = (string) file_get_contents($path);
        $sealed = ImageEnvelope::seal($publication->suffix(), \strlen($bytes), [$bytes], $publication->terminal(...));
        file_put_contents($files[0], implode('', iterator_to_array($sealed->publish([$bytes]), false)));

        return $id;
    }

    #[Test]
    #[TestWith(['snapshot:show'])]
    #[TestWith(['snapshot:batch', '--ask=["show"]'])]
    public function itKeepsSnapshotBytesIntactWhenTheAnswerOrRefusalWouldAppendToThem(string $command, string ...$arguments): void
    {
        $id = $this->json(0, 'snapshot:create', 'src', '--workers=0', '--pin=keep')['id'];
        self::assertIsString($id);
        $matches = glob($this->root . '/cache/snapshots/*/*-' . $id . '.qmx');
        self::assertIsArray($matches);
        self::assertCount(1, $matches);
        $file = $matches[0];
        $alias = $this->root . '/alias';
        self::assertTrue(link($file, $alias));
        foreach (['', 'broken'] as $extra) {
            file_put_contents($file, $extra, \FILE_APPEND);
            $before = file_get_contents($file);
            $result = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$@" >> ../alias 2>&1', 'sh',
                \PHP_BINARY, self::CLI, $command, $id, '--cache-dir=../cache', '--format=json', ...array_values($arguments),
            ], $this->project);
            self::assertSame($before, file_get_contents($file));
            self::assertSame(3, $result['exitCode']);
        }
    }

    #[Test]
    public function itReusesTheConfiguredScopeAndRefreshesOnlyOnceWhenSourcesChange(): void
    {
        $created = $this->json(0, 'snapshot:show', '--workers=0');
        self::assertSame('refreshed', $created['status']);
        self::assertSame('missing', $created['reason']);
        $fresh = $this->json(0, 'snapshot:show', '--no-refresh');
        self::assertSame('fresh', $fresh['status']);
        self::assertSame($created['id'], $fresh['id']);
        $source = $this->project . '/src/Example.php';
        touch($source, time() - 300);
        self::assertSame($created['id'], $this->json(0, 'snapshot:show', '--no-refresh')['id']);
        file_put_contents($source, "<?php namespace App; class Changed {}\n");
        $stale = $this->json(3, 'snapshot:show', '--no-refresh');
        self::assertStringContainsString('src/Example.php', $stale['error']);
        $refreshed = $this->json(0, 'snapshot:show', '--workers=0');
        self::assertSame('refreshed', $refreshed['status']);
        self::assertNotSame($created['id'], $refreshed['id']);
        self::assertSame(1, $refreshed['declarations']);
        self::assertSame(2, $this->json(0, 'snapshot:show', $created['id'])['declarations']);
        $files = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($files);
        self::assertCount(2, $files);
    }

    #[Test]
    public function itVerifiesEqualStatChangesAndRejectsLiveOptionsForFixedHistory(): void
    {
        $created = $this->json(0, 'snapshot:create', '--workers=0');
        $source = $this->project . '/src/Example.php';
        $mtime = filemtime($source);
        self::assertIsInt($mtime);
        file_put_contents($source, str_replace('Isolate', 'Renamed', (string) file_get_contents($source)));
        touch($source, $mtime);
        self::assertSame($created['id'], $this->json(0, 'snapshot:show', '--no-refresh')['id']);
        $this->json(3, 'snapshot:show', '--verify', '--no-refresh');
        $this->json(3, 'snapshot:show', $created['id'], '--verify');
        $this->json(3, 'snapshot:show', $created['id'], '--config=other.yaml');
        self::assertSame('fixed snapshot', $this->json(0, 'snapshot:show', $created['id'])['status']);
    }

    #[Test]
    public function itNeverFallsBackFromCorruptLatestToAnOlderCompatibleFile(): void
    {
        $older = $this->json(0, 'snapshot:create', '--workers=0');
        $latest = $this->json(0, 'snapshot:create', '--workers=0');
        $files = glob($this->root . '/cache/snapshots/*/*' . $latest['id'] . '.qmx');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        file_put_contents($files[0], "corrupt\n");
        $this->json(3, 'snapshot:show', '--no-refresh');
        $refreshed = $this->json(0, 'snapshot:show', '--workers=0');
        self::assertSame('corrupt', $refreshed['reason']);
        self::assertNotContains($refreshed['id'], [$older['id'], $latest['id']]);
        self::assertSame("corrupt\n", file_get_contents($files[0]));
    }

    #[Test]
    public function itRefusesExcessiveRestoredMemoryBeforeExhaustingTheProcess(): void
    {
        $id = $this->json(0, 'snapshot:create', 'src', '--workers=0')['id'];
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite {
                function memory_get_usage($real) { return 47 * 1024 * 1024; }
            }
            namespace {
                $_SERVER['argv'] = $argv = array_slice($argv, 1);
                require $argv[0];
            }
            PHP;
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'memory_limit=48M', '-r', $script, self::CLI, 'snapshot:show', $id, '--cache-dir=../cache', '--format=json',
        ], $this->project);
        self::assertSame(3, $result['exitCode'], $result['stderr']);
        self::assertStringContainsString('memory', json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR)['error']);
    }

    #[Test]
    public function itStreamsScopesLargerThanOneRecord(): void
    {
        $paths = [];
        for ($i = 0; $i < 800; ++$i) {
            $path = 'src/SelectedSourceFile' . $i . '.php';
            $paths[] = $path;
            file_put_contents($this->project . '/' . $path, '<?php');
        }
        $summary = $this->json(0, 'snapshot:create', '--workers=0', ...$paths);
        self::assertSame(800, $summary['files']);
        self::assertSame($summary['scope'], $this->json(0, 'snapshot:show', $summary['id'])['scope']);
    }

    #[Test]
    public function itFindsTheDefaultSnapshotWithoutTheYamlCacheOverride(): void
    {
        mkdir($this->root . '/user', 0o700);
        file_put_contents($this->project . '/qmx.yaml', "\ncache:\n  dir: ../ast\n", \FILE_APPEND);
        $command = ['/usr/bin/env', 'XDG_CACHE_HOME=' . realpath($this->root . '/user'), \PHP_BINARY, self::CLI];
        $created = ChildProcess::run([...$command, 'snapshot:create', 'src', '--workers=0', '--format=json'], $this->project);
        self::assertSame(0, $created['exitCode'], $created['stdout'] . $created['stderr']);
        $id = json_decode($created['stdout'], true, flags: \JSON_THROW_ON_ERROR)['id'];
        self::assertDirectoryExists($this->root . '/user/qmx/snapshots');
        self::assertDirectoryDoesNotExist($this->root . '/ast/snapshots');
        unlink($this->project . '/qmx.yaml');
        $shown = ChildProcess::run([...$command, 'snapshot:show', $id, '--format=json'], $this->project);
        self::assertSame(0, $shown['exitCode'], $shown['stdout'] . $shown['stderr']);
        self::assertSame($id, json_decode($shown['stdout'], true, flags: \JSON_THROW_ON_ERROR)['id']);
    }

    #[Test]
    public function itRefusesAnUnavailableWorkingDirectoryBeforeSelectingHistory(): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Contract {
                function getcwd() { return false; }
            }
            namespace {
                $_SERVER['argv'] = $argv = array_slice($argv, 1);
                require $argv[0];
            }
            PHP;
        foreach ([['snapshot:show', 'unreachable'], ['snapshot:create', 'src']] as $arguments) {
            $result = ChildProcess::run([
                \PHP_BINARY, '-r', $script, self::CLI, ...$arguments, '--cache-dir=../cache', '--format=json',
            ], $this->project);
            self::assertSame(3, $result['exitCode']);
            self::assertStringContainsString('Cannot resolve the project root.', $result['stdout']);
            self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
        }
    }

    #[Test]
    public function itProtectsAnExternalLinkWhenTheHistoryParentCannotBeTraversed(): void
    {
        $id = $this->json(0, 'snapshot:create', 'src', '--pin=keep', '--workers=0')['id'];
        $parent = $this->root . '/cache/snapshots';
        $files = glob($parent . '/*/*.qmx');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $alias = $this->root . '/alias';
        self::assertTrue(link($files[0], $alias));
        $original = file_get_contents($alias);
        self::assertTrue(chmod($parent, 0o600));
        try {
            if (is_executable($parent)) {
                self::markTestSkipped('Requires a user without directory privilege override.');
            }
            foreach ([[$id], ['--unknown']] as $arguments) {
                $result = ChildProcess::run([
                    '/bin/sh', '-c', 'exec "$@" >> ../alias 2>&1', 'sh', \PHP_BINARY, self::CLI,
                    'snapshot:show', ...$arguments, '--cache-dir=../cache', '--format=json',
                ], $this->project);
                self::assertSame(3, $result['exitCode']);
                self::assertSame($original, file_get_contents($alias));
            }
        } finally {
            chmod($parent, 0o700);
        }
    }

    #[Test]
    public function itProtectsRegularStreamsWhenHistoryCannotBeInspected(): void
    {
        $id = $this->json(0, 'snapshot:create', 'src', '--pin=original', '--workers=0')['id'];
        $files = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $original = file_get_contents($files[0]);
        self::assertTrue(link($files[0], $this->root . '/alias'));
        self::assertTrue(chmod(\dirname($files[0]), 0o755));
        foreach (['>> ../alias', '2>> ../alias', '>> ../alias 2>&1'] as $redirect) {
            foreach ([[$id], [$id, '--unknown']] as $arguments) {
                $result = ChildProcess::run([
                    '/bin/sh', '-c', 'exec "$@" ' . $redirect, 'sh', \PHP_BINARY, self::CLI,
                    'snapshot:show', ...$arguments, '--cache-dir=../cache', '--format=json',
                ], $this->project);
                self::assertSame(3, $result['exitCode']);
                self::assertSame($original, file_get_contents($files[0]));
                if ($redirect !== '>> ../alias 2>&1') {
                    self::assertNotSame('', $result['stdout'] . $result['stderr']);
                }
            }
        }
    }

    #[Test]
    public function itKeepsBindingErrorsOutOfPinsWithRawEmbeddedCacheOverrides(): void
    {
        $this->json(0, 'snapshot:create', 'src', '--pin=original', '--workers=0');
        $files = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $original = file_get_contents($files[0]);
        self::assertIsString($original);
        $app = Application::forProduct(
            static fn(ConsoleDiagnostics $diagnostics) => (new ContainerFactory())->create($diagnostics),
            OutOfMemoryHint::register(),
        );
        $app->setAutoExit(false);
        $cwd = getcwd();
        self::assertNotFalse($cwd);
        $stream = fopen($files[0], 'ab');
        self::assertIsResource($stream);
        try {
            chdir($this->project);
            foreach ([true, []] as $cache) {
                $list = new ArrayInput(['command' => 'snapshot:list', '--format' => 'json', '--cache-dir' => $cache]);
                self::assertSame(3, $app->run($list, new StreamOutput($stream)));
                self::assertSame($original, file_get_contents($files[0]));
            }
            foreach (['check', 'snapshot:export', 'snapshot:graph:deps'] as $command) {
                $missing = $command === 'snapshot:graph:deps';
                $options = ['command' => $command, '--format' => 'json'] + ($missing ? [] : ['--unknown' => true]);
                if ($missing) {
                    $embedded = new ArrayInput($options + [0 => '--', '--cache-dir' => '../cache']);
                    self::assertSame(3, $app->run($embedded, new StreamOutput($stream)));
                    self::assertSame('../cache', $embedded->getOption('cache-dir'));
                    self::assertSame($original, file_get_contents($files[0]));
                }
                foreach (['../cache', true, false, [], null, '', '  ', 42] as $cache) {
                    $parameters = $options + ['--cache-dir' => $cache];
                    self::assertSame(3, $app->run(new ArrayInput($parameters), new StreamOutput($stream)));
                    self::assertSame($original, file_get_contents($files[0]), $command);
                    // A streamless output inherits the identity of the test runner's redirected stdout.
                    $safe = fopen('php://memory', 'w+');
                    self::assertIsResource($safe);
                    try {
                        self::assertSame(3, $app->run(new ArrayInput($parameters), new StreamOutput($safe)));
                        rewind($safe);
                        $expected = $cache === null ? '--cache-dir' : 'class';
                        self::assertStringContainsString($missing ? $expected : '--unknown', (string) stream_get_contents($safe));
                    } finally {
                        fclose($safe);
                    }
                }
            }
        } finally {
            fclose($stream);
            chdir($cwd);
        }
    }

    #[Test]
    public function itProtectsPinnedHistoryEvenWhenArgumentBindingFails(): void
    {
        $id = $this->json(0, 'snapshot:create', 'src', '--pin=original', '--workers=0')['id'];
        $files = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $original = file_get_contents($files[0]);
        self::assertTrue(link($files[0], $this->root . '/pin'));
        foreach ([['--unknown'], [$id, '--unknown']] as $arguments) {
            $result = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$@" >> ../pin 2>&1', 'sh',
                \PHP_BINARY, self::CLI, 'snapshot:show', ...$arguments, '--cache-dir=../cache', '--format=json',
            ], $this->project);
            self::assertSame(3, $result['exitCode']);
            self::assertSame($original, file_get_contents($files[0]));
        }
    }

    #[Test]
    public function itRetainsTheCreatedIdAndIncompleteStatusWithJoinedTextDiagnostics(): void
    {
        file_put_contents($this->project . '/src/Bad.php', '<?php class {');
        $command = ['/bin/sh', '-c', 'exec "$@" 2>&1', 'sh', \PHP_BINARY, self::CLI];
        $created = ChildProcess::run([...$command, 'snapshot:create', '--workers=0', '--cache-dir=../cache'], $this->project);
        self::assertSame(0, $created['exitCode'], $created['stdout']);
        self::assertStringContainsString('Complete: no', $created['stdout']);
        $id = explode(' ', $created['stdout'])[0];
        self::assertNotSame('', $id);
        $shown = ChildProcess::run([...$command, 'snapshot:show', $id, '--cache-dir=../cache'], $this->project);
        self::assertSame(0, $shown['exitCode'], $shown['stdout']);
        self::assertStringStartsWith($id, $shown['stdout']);
        self::assertStringContainsString('Complete: no', $shown['stdout']);
    }

    #[Test]
    public function itRefusesAnAnswerRedirectedToAnImplicitSource(): void
    {
        $source = $this->project . '/src/Example.php';
        $original = file_get_contents($source);
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" >> src/Example.php', 'sh',
            \PHP_BINARY, self::CLI, 'snapshot:create', '--cache-dir=../cache', '--format=json', '--workers=0',
        ], $this->project);
        self::assertSame(3, $run['exitCode'], $run['stderr']);
        self::assertStringContainsString('standard output', $run['stderr']);
        self::assertSame($original, file_get_contents($source));
    }

    /** @return array<string, mixed> */
    private function json(int $expected, string ...$arguments): array
    {
        $result = $this->invoke(...[...$arguments, '--format=json']);
        self::assertSame($expected, $result['exitCode'], $result['stdout'] . $result['stderr']);
        $answer = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        if ($expected !== 0) {
            self::assertSame($expected, $answer['exit_code']);
        }

        return $answer;
    }

    /** @return array{stdout:string,stderr:string,exitCode:int} */
    private function invoke(string ...$arguments): array
    {
        return ChildProcess::run([\PHP_BINARY, self::CLI, ...array_values($arguments), '--cache-dir=../cache'], $this->project);
    }
}
