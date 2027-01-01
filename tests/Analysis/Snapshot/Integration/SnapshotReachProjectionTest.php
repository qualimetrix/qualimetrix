<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Query\Diff\EntryDiff;
use Qualimetrix\Analysis\Snapshot\Query\Diff\ViewPolicy;
use Qualimetrix\Analysis\Snapshot\Query\Export\SnapshotExport;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotExport::class)]
#[CoversClass(ViewPolicy::class)]
#[CoversClass(EntryDiff::class)]
final class SnapshotReachProjectionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-projection-' . bin2hex(random_bytes(12));
        mkdir($this->root . '/project/src', 0o700, true);
        file_put_contents($this->root . '/project/composer.json', '{}');
        file_put_contents($this->root . '/project/src/A.php', '<?php class Reader {} class Controller {} class Other {}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itExportsOrderedProjectEvidenceWithoutViewsAndDiffsCompactRowsOffline(): void
    {
        $config = <<<'YAML'
            paths: [src]
            architecture:
              entry_points: [{suffix: [Controller]}, {suffix: [Reader]}]
              max_reach_work: 12345
              max_reach_output_bytes: 65432
            YAML;
        $file = $this->root . '/project/qmx.yaml';
        file_put_contents($file, $config);
        $before = $this->json('export', '--workers=0');
        self::assertSame([], $before['views']);
        self::assertSame(12345, $before['maxReachWork']);
        self::assertArrayNotHasKey('maxReachOutputBytes', $before);
        self::assertSame(['Controller'], $before['entryCriteria'][0]['membership']['suffix']);
        self::assertSame([
            ['name' => 'Controller', 'outcomes' => '10'],
            ['name' => 'Other', 'outcomes' => '00'],
            ['name' => 'Reader', 'outcomes' => '01'],
        ], $before['entryOutcomes']);
        file_put_contents($file, strtr($config, ['Controller' => 'Reader', 'Reader' => 'Controller', '12345' => '54321']));
        $after = $this->json('export', '--workers=0');
        (new Filesystem())->remove([$file, $this->root . '/project/src', $this->root . '/project/composer.json']);
        $fixed = $this->json('export', $before['id']);
        foreach (['entryCriteria', 'entryOutcomes', 'maxReachWork'] as $key) {
            self::assertSame($before[$key], $fixed[$key]);
        }
        $diff = $this->json('diff', $before['id'], $after['id'], '--limit=1');
        self::assertSame([['position' => 0, 'field' => 'membership.suffix[0]', 'value' => 'Reader']], $diff['entryCriteria']['added']);
        self::assertSame([['name' => 'Controller', 'outcomes' => '01']], $diff['entryOutcomes']['added']);
        self::assertSame([$before['entryOutcomes'][0]], $diff['entryOutcomes']['removed']);
        foreach (['entryCriteria', 'entryOutcomes'] as $key) {
            self::assertSame(['added' => 1, 'removed' => 1], $diff[$key]['omitted']);
        }
        self::assertSame([['value' => 12345]], $diff['maxReachWork']['removed']);
        self::assertSame([['value' => 54321]], $diff['maxReachWork']['added']);
    }

    #[Test]
    public function itExportsAndComparesRootPoliciesOfflineWithIdenticalAssignments(): void
    {
        $file = $this->root . '/project/qmx.yaml';
        $config = <<<'YAML'
            paths: [src]
            architecture:
              layers:
                - {name: api, suffix: [Controller]}
                - {name: data, suffix: [Reader]}
              required_roots: {src/: [api], ".": [data, api]}
              required_root_exceptions: {src/Old.php: generated}
            YAML;
        file_put_contents($file, $config);
        $before = $this->json('export', '--workers=0');
        $policy = $before['viewDetails'][0]['policy'];
        self::assertSame(['.' => ['api', 'data'], 'src' => ['api']], $policy['requiredRoots']);
        self::assertSame(['src/Old.php' => 'generated'], $policy['requiredRootExceptions']);
        file_put_contents($file, strtr($config, ['src/: [api]' => 'src: [data]', 'generated' => 'legacy']));
        $after = $this->json('export', '--workers=0');
        (new Filesystem())->remove([$file, $this->root . '/project/src']);
        self::assertSame($policy, $this->json('export', $before['id'])['viewDetails'][0]['policy']);
        self::assertTrue($this->json('validate', $before['id'])['valid']);
        $diff = $this->json('diff', $before['id'], $after['id']);
        self::assertSame(['requiredRootExceptions[0].reason' => 'legacy', 'requiredRoots[1].layers[0]' => 'data'], array_column($diff['policy']['added'], 'value', 'field'));
        self::assertSame(['generated', 'api'], array_column($diff['policy']['removed'], 'value'));
        foreach (['membership', 'exposes', 'expansion'] as $key) {
            self::assertSame([], $diff[$key]['added']);
            self::assertSame([], $diff[$key]['removed']);
        }
    }

    #[Test]
    public function itKeepsDirectionPolicyAndDiffsOnlyTheChangedReserveAfterSourceDeletion(): void
    {
        $file = $this->root . '/project/qmx.yaml';
        $config = <<<'YAML'
            paths: [src]
            architecture:
              views:
                roles:
                  layers:
                    - {name: api, suffix: [Controller]}
                    - {name: data, suffix: [Reader]}
                    - {name: other, suffix: [Other]}
                  required_roots: {src/: [api, data, other], ".": [api]}
                  allow: {api: [{target: data, relations: [runtime_check, docblock]}, other]}
                  require_use:
                    directions:
                      - {from: api, to: other, roots: [src]}
                      - {from: api, to: data, roots: [src/, "."]}
                    reserves:
                      - {category: directions, from: api, to: data, reason: scheduled}
            YAML;
        file_put_contents($file, $config);
        $before = $this->json('create', '--workers=0')['id'];
        $live = $this->json('export', '--workers=0');
        self::assertSame($before, $live['id']);
        file_put_contents($file, str_replace('scheduled', 'deferred', $config));
        $after = $this->json('create', '--workers=0')['id'];
        (new Filesystem())->remove([$file, $this->root . '/project/src', $this->root . '/project/composer.json']);
        $original = $this->json('export', $before);
        $updated = $this->json('export', $after);
        self::assertSame($live['viewDetails'], $original['viewDetails']);
        self::assertSame($original['assignments'], $updated['assignments']);
        $policy = $original['viewDetails'][0]['policy'];
        self::assertSame([
            ['from' => 'api', 'to' => 'other', 'roots' => ['src']],
            ['from' => 'api', 'to' => 'data', 'roots' => ['.', 'src'], 'reserve' => 'scheduled'],
        ], $policy['directionUses']);
        self::assertSame(['catch', 'instanceof', 'docblock'], $policy['allow'][0]['targets'][0]['relations']);
        self::assertSame('deferred', $updated['viewDetails'][0]['policy']['directionUses'][1]['reserve']);
        self::assertTrue($this->json('validate', $before)['valid']);
        self::assertTrue($this->json('validate', $after)['valid']);
        $diff = $this->json('diff', $before, $after);
        self::assertTrue($diff['configurationChanged']);
        foreach (['added' => 'deferred', 'removed' => 'scheduled'] as $side => $reason) {
            self::assertSame([['view' => 'roles', 'layer' => null, 'field' => 'directionUses[1].reserve', 'value' => $reason]], $diff['policy'][$side]);
            foreach (['membership', 'exposes', 'expansion', 'dependencies'] as $key) {
                self::assertSame([], $diff[$key][$side]);
            }
        }
    }

    #[Test]
    public function itKeepsBansInViewPolicyWithoutChangingMembershipOrExposure(): void
    {
        $file = $this->root . '/project/qmx.yaml';
        $config = <<<'YAML'
            paths: [src]
            architecture:
              layers:
                - {name: api, suffix: [Controller]}
                - {name: data, suffix: [Reader]}
            YAML;
        file_put_contents($file, $config);
        $before = $this->json('export', '--workers=0');
        self::assertArrayNotHasKey('forbidReach', $before['viewDetails'][0]['policy']);
        self::assertArrayNotHasKey('requiredRoots', $before['viewDetails'][0]['policy']);
        self::assertArrayNotHasKey('requiredRootExceptions', $before['viewDetails'][0]['policy']);
        self::assertArrayNotHasKey('directionUses', $before['viewDetails'][0]['policy']);
        foreach (['entryCriteria', 'entryOutcomes', 'maxReachWork'] as $key) {
            self::assertArrayNotHasKey($key, $before);
        }
        file_put_contents($file, $config . "\n  forbid_reach: [{name: route, from: api, to: data, via: any}]\n");
        $after = $this->json('export', '--workers=0');
        self::assertSame(100_000_000, $after['maxReachWork']);
        self::assertSame([['name' => 'route', 'from' => 'api', 'to' => 'data', 'via' => 'any']], $after['viewDetails'][0]['policy']['forbidReach']);
        $diff = $this->json('diff', $before['id'], $after['id'], '--limit=1');
        self::assertSame('forbidReach[0].from', $diff['policy']['added'][0]['field']);
        self::assertSame(['added' => 3, 'removed' => 0], $diff['policy']['omitted']);
        self::assertArrayNotHasKey('maxReachWork', $diff);
        foreach (['membership', 'exposes', 'expansion'] as $key) {
            self::assertSame([], $diff[$key]['added']);
            self::assertSame([], $diff[$key]['removed']);
        }
    }

    #[Test]
    public function itReportsAnOverrideEvenWithoutBansOrEntryPoints(): void
    {
        $file = $this->root . '/project/qmx.yaml';
        file_put_contents($file, "paths: [src]\n");
        $before = $this->json('export', '--workers=0');
        file_put_contents($file, "architecture: {max_reach_work: 42}\n", \FILE_APPEND);
        $after = $this->json('export', '--workers=0');
        self::assertSame(42, $after['maxReachWork']);
        $diff = $this->json('diff', $before['id'], $after['id']);
        self::assertSame([['value' => 42]], $diff['maxReachWork']['added']);
        self::assertArrayNotHasKey('entryCriteria', $diff);
        self::assertArrayNotHasKey('entryOutcomes', $diff);
    }

    /** @return array<string,mixed> */
    private function json(string $command, string ...$arguments): array
    {
        $result = ChildProcess::run([
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'snapshot:' . $command, ...array_values($arguments), '--cache-dir=../cache', '--format=json',
        ], $this->root . '/project');
        self::assertSame(0, $result['exitCode'], $result['stdout'] . $result['stderr']);

        return json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
    }
}
