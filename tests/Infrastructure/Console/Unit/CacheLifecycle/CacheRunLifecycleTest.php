<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\CacheLifecycle;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\CacheConfigurationStore;
use Qualimetrix\Infrastructure\Cache\CacheFactory;
use Qualimetrix\Infrastructure\Cache\Contract\CacheConfiguration;
use Qualimetrix\Infrastructure\Console\CacheLifecycle\CacheRunLifecycle;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CacheRunLifecycle::class)]
final class CacheRunLifecycleTest extends TestCase
{
    private string $base;
    private string $ast;
    private string $snapshots;
    private string $temporary;
    private CacheRunLifecycle $lifecycle;
    private string|false $previous;
    private ?string $previousEnv;
    private ?string $previousServer;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/qmx-clear-roots-' . bin2hex(random_bytes(12));
        $this->ast = $this->base . '/yaml-cache';
        $xdg = $this->base . '/xdg-cache';
        mkdir($xdg, 0700, true);
        $this->previous = getenv('XDG_CACHE_HOME');
        $this->previousEnv = $_ENV['XDG_CACHE_HOME'] ?? null;
        $this->previousServer = $_SERVER['XDG_CACHE_HOME'] ?? null;
        putenv('XDG_CACHE_HOME=' . $xdg);
        $_ENV['XDG_CACHE_HOME'] = $_SERVER['XDG_CACHE_HOME'] = $xdg;
        $this->snapshots = $xdg . '/qmx';
        $project = $this->snapshots . '/snapshots/' . hash('sha256', 'other');
        mkdir($project, 0700, true);
        $this->temporary = $project . '/.qmx-0123456789ab';
        touch($this->temporary, 1);
        $factory = new CacheFactory(new CacheConfigurationStore());
        $factory->replaceConfiguration(new CacheConfiguration(AbsolutePath::fromString($this->ast), false));
        $factory->create()->set(str_repeat('a', 64), []);
        $this->lifecycle = new CacheRunLifecycle($factory);
    }

    protected function tearDown(): void
    {
        putenv($this->previous === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $this->previous);
        unset($_ENV['XDG_CACHE_HOME'], $_SERVER['XDG_CACHE_HOME']);
        if ($this->previousEnv !== null) {
            $_ENV['XDG_CACHE_HOME'] = $this->previousEnv;
        }
        if ($this->previousServer !== null) {
            $_SERVER['XDG_CACHE_HOME'] = $this->previousServer;
        }
        (new Filesystem())->remove($this->base);
    }

    #[Test]
    public function itDoesNotInspectOtherProjectsUnlessClearingWasRequested(): void
    {
        chmod($this->snapshots, 0777);
        $input = $this->input();
        $input->setOption('clear-cache', false);
        self::assertFalse($this->lifecycle->clearForCheck($input, $this->ast, static function (): void {
            self::fail('Unexpected cache clear check');
        }));
        self::assertFileExists($this->temporary);
    }

    #[Test]
    #[TestWith(['ast'])]
    #[TestWith(['snapshots'])]
    public function itJudgesBothRootsBeforeAnyMutation(string $blocked): void
    {
        $reject = $blocked === 'ast' ? $this->ast : $this->snapshots;
        try {
            $this->lifecycle->clearForCheck($this->input(), $this->ast, static function (string $path) use ($reject): void {
                if ($path === $reject) {
                    throw EnvironmentRefusal::aboutDirectory($path, 'clear', 'claimed output');
                }
            });
            self::fail('Unsafe cache clear accepted');
        } catch (EnvironmentRefusal $failure) {
            self::assertStringContainsString('claimed output', $failure->getMessage());
        }
        self::assertDirectoryExists($this->ast . '/ast-v1');
        self::assertFileExists($this->temporary);
    }

    #[Test]
    public function itUsesTheEnvironmentForSnapshotsWhenYamlSelectsAnotherAstRoot(): void
    {
        $checked = [];
        self::assertTrue($this->lifecycle->clearForCheck($this->input(), $this->ast, static function (string $path) use (&$checked): void {
            $checked[] = $path;
        }));
        self::assertSame([$this->ast, $this->snapshots], $checked);
        self::assertDirectoryDoesNotExist($this->ast . '/ast-v1');
        self::assertFileDoesNotExist($this->temporary);
    }

    #[Test]
    public function itUsesOnlyTheCliOverrideWhenSupplied(): void
    {
        $checked = [];
        self::assertTrue($this->lifecycle->clearForCheck($this->input($this->ast), $this->ast, static function (string $path) use (&$checked): void {
            $checked[] = $path;
        }));
        self::assertSame([$this->ast], $checked);
        self::assertDirectoryDoesNotExist($this->ast . '/ast-v1');
        self::assertFileExists($this->temporary);
    }

    #[Test]
    public function itRefusesAnUnsafeDefaultBeforeClearingTheAstRoot(): void
    {
        chmod($this->snapshots, 0777);
        try {
            $this->lifecycle->clearForCheck($this->input(), $this->ast, static function (): void {});
            self::fail('Untrusted root accepted');
        } catch (EnvironmentRefusal $failure) {
            self::assertStringContainsString('untrusted', $failure->getMessage());
        }
        self::assertDirectoryExists($this->ast . '/ast-v1');
        self::assertFileExists($this->temporary);
    }

    private function input(?string $cache = null): ArrayInput
    {
        $options = ['--clear-cache' => true];
        if ($cache !== null) {
            $options['--cache-dir'] = $cache;
        }

        return new ArrayInput($options, new InputDefinition([
            new InputOption('clear-cache', null, InputOption::VALUE_NONE),
            new InputOption('cache-dir', null, InputOption::VALUE_REQUIRED),
        ]));
    }
}
