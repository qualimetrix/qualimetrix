<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\RepositoryEntrypoints;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 2) . '/scripts/subprocess/ChildProcess.php';

final class PreCommitPhpStanTest extends TestCase
{
    #[Test]
    public function itAddsOnlyReachableTraitsToPhpStanAndKeepsExplicitFixtures(): void
    {
        $root = \dirname(__DIR__, 2);
        $scratch = sys_get_temp_dir() . '/qmx-pre-commit-' . bin2hex(random_bytes(8));
        $fs = new Filesystem();
        $fixture = 'tests/Infrastructure/Ast/Fixtures/Example.php';
        try {
            $fs->dumpFile($scratch . '/scripts/check-private-leaks.sh', 'exit 0');
            $fs->dumpFile($scratch . '/vendor/autoload.php', '<?php
                $loader = require ' . var_export($root . '/vendor/autoload.php', true) . ';
                $loader->addPsr4("Sample\\\\", getcwd() . "/src");
                $loader->addClassMap([
                    "Example" => "' . $fixture . '",
                    "External" => "vendor/External.php",
                    "Outside" => "other/Outside.php",
                ]);
                return $loader;');
            foreach (['php-cs-fixer', 'phpstan'] as $tool) {
                $path = $scratch . '/vendor/bin/' . $tool;
                $fs->dumpFile($path, "#!/bin/bash\nprintf '%s\\n' \"\$@\" | grep '\\.php$' | grep -v '^--' > " . $tool);
                $fs->chmod($path, 0o755);
            }
            $fs->dumpFile($scratch . '/src/Consumer.php', <<<'PHP'
                <?php
                use Sample\{OuterLayer as AliasLayer};
                class Consumer { use AliasLayer, Example, External, Outside, Missing; }
                throw new LogicException();
                PHP);
            $fs->dumpFile($scratch . '/src/OuterLayer.php', '<?php namespace Sample; trait OuterLayer { use InnerLayer; }');
            $fs->dumpFile($scratch . '/src/InnerLayer.php', '<?php namespace Sample; trait InnerLayer { use OuterLayer; }');
            foreach ([$fixture, 'vendor/External.php', 'other/Outside.php', 'src/Unrelated.php'] as $file) {
                $fs->dumpFile($scratch . '/' . $file, '<?php trait ' . basename($file, '.php') . ' {}');
            }

            $this->runCommand($scratch, ['git', 'init', '-q']);
            $staged = [];
            foreach (['src/Consumer.php', $fixture] as $file) {
                $staged[] = $file;
                $this->runCommand($scratch, ['git', 'add', '--', $file]);
                $this->runCommand($scratch, ['bash', $root . '/.githooks/pre-commit']);
                self::assertSame($staged, file($scratch . '/php-cs-fixer', \FILE_IGNORE_NEW_LINES));
                self::assertSame([...$staged, 'src/OuterLayer.php', 'src/InnerLayer.php'], file($scratch . '/phpstan', \FILE_IGNORE_NEW_LINES));
            }
        } finally {
            $fs->remove($scratch);
        }
    }

    /** @param list<string> $command */
    private function runCommand(string $cwd, array $command): void
    {
        $result = ChildProcess::run($command, $cwd);
        self::assertSame(0, $result['exitCode'], $result['stdout'] . $result['stderr']);
    }
}
