<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Reach\ForbiddenReachRule;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;
use Symfony\Component\Yaml\Yaml;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ForbiddenReachRule::class)]
final class ForbiddenReachTest extends TestCase
{
    private const string C1E = __DIR__ . '/../Fixtures/ControlCases/C1e/';
    private const string RULE = 'architecture.forbidden-reach';
    private const string BAN = 'no-orders-via-unassigned';
    private string $root;

    protected function setUp(): void
    {
        $this->root = \constant('QMX_TEST_PROCESS_ROOT') . '/reach-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->root . '/src', 0o700, true));
    }

    #[Test]
    #[TestWith(['default'])]
    #[TestWith(['contexts'])]
    public function itReportsTheEnteringSiteAndBothStepsOfC1e(string $view): void
    {
        self::assertTrue(copy(self::C1E . 'src/Edges.php', $this->root . '/src/Edges.php'));
        $this->configure($view);
        $result = (new ControlCaseRun(rules: [self::RULE], failOn: 'warning'))->run($this->root, 'qmx.yaml');
        self::assertSame(1, $result->exitCode, $result->stderr);
        self::assertSame([
            [self::RULE, $view, 'App\Bridge\Link', 'class:App\Orders\Cart', 'property_type', 18],
        ], $result->findings);
        $row = $result->diagnostics[0];
        self::assertSame('declaration:class:App\Bridge\Link@src/Edges.php', $row['subject']);
        self::assertSame('warning', $row['severity']);
        foreach ([self::BAN, 'App\Billing\Rate', 'src/Edges.php:11', 'App\Bridge\Link', 'src/Edges.php:18', 'App\Orders\Cart', 'reflection'] as $part) {
            self::assertStringContainsString($part, $row['message']);
        }
    }

    #[Test]
    public function itSeparatesAllowedDirectAccessFromAMixedInterior(): void
    {
        file_put_contents($this->root . '/src/Edges.php', <<<'PHP'
            <?php
            namespace App\Billing;
            class Rate { public \App\Orders\Cart $direct; public \App\Bridge\Link $via; }
            namespace App\Bridge;
            class Link { public \App\Shared\Relay $next; }
            namespace App\Shared;
            class Relay { public \App\Orders\Cart $cart; }
            namespace App\Orders;
            class Cart {}
            PHP);
        $this->configure(mixed: true);
        $run = new ControlCaseRun(rules: [self::RULE, 'architecture.layer-violation']);
        $result = $run->run($this->root, 'qmx.yaml');
        self::assertSame([
            [self::RULE, 'default', 'App\Shared\Relay', 'class:App\Orders\Cart', 'property_type', 7],
        ], $result->findings);
        self::assertStringContainsString('via-any', $result->diagnostics[0]['message']);
    }

    #[Test]
    public function itKeepsTheAcceptedPairAcrossInteriorChangesAndProjectsNewExitsByEntryFile(): void
    {
        $this->configure();
        $exit = $this->root . '/src/Exit.php';
        $bridge = $this->root . '/src/Bridge.php';
        $entry = $this->root . '/src/Entry.php';
        file_put_contents($exit, '<?php namespace App\Billing; class Rate { public \App\Link $one, $two; }');
        $original = '<?php namespace App; class Link { public Relay $next; }';
        file_put_contents($bridge, $original);
        file_put_contents($entry, '<?php namespace App; class Relay { public Orders\Cart $one, $two; }');
        file_put_contents($this->root . '/src/Cart.php', '<?php namespace App\Orders; class Cart {}');
        $this->git('init', '-q', '--template=');
        $this->git('add', 'src');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--no-gpg-sign', '-qm', 'Base');

        $full = new ControlCaseRun(path: '.', rules: [self::RULE]);
        $strict = new ControlCaseRun(report: 'git:HEAD', path: '.', rules: [self::RULE], strict: true);
        self::assertCount(1, $full->run($this->root, 'qmx.yaml')->findings);
        $baseline = $full->capture($this->root, 'qmx.yaml');
        file_put_contents($bridge, '<?php namespace App; class Link { public Detour $next; } class Detour { public Relay $relay; }');
        $hidden = $strict->run($this->root, 'qmx.yaml');
        self::assertSame(0, $hidden->exitCode, $hidden->stderr);
        self::assertSame([], $hidden->findings);
        self::assertStringContainsString('App\Detour', $full->run($this->root, 'qmx.yaml')->diagnostics[0]['message']);
        $accepted = $full->run($this->root, 'qmx.yaml', $baseline);
        self::assertSame([], $accepted->findings);
        self::assertSame([], $accepted->staleEntries);

        file_put_contents($bridge, $original);
        file_put_contents($exit, "\nclass Fee { public \\App\\Link \$link; }", \FILE_APPEND);
        self::assertCount(2, $full->run($this->root, 'qmx.yaml')->findings);
        $new = $full->run($this->root, 'qmx.yaml', $baseline);
        self::assertSame([], $new->staleEntries);
        self::assertCount(1, $new->diagnostics);
        self::assertStringContainsString('App\Billing\Fee', $new->diagnostics[0]['message']);
        $hidden = $strict->run($this->root, 'qmx.yaml', $baseline);
        self::assertSame(0, $hidden->exitCode, $hidden->stderr);
        self::assertSame([], $hidden->findings);
        self::assertSame([], $hidden->staleEntries);

        file_put_contents($entry, "<?php\nnamespace App;\nclass Relay { public Orders\\Cart \$cart; }");
        $visible = $strict->run($this->root, 'qmx.yaml', $baseline);
        self::assertSame([[self::RULE, 'default', 'App\Relay', 'class:App\Orders\Cart', 'property_type', 3]], $visible->findings);
        self::assertStringContainsString('App\Billing\Fee', $visible->diagnostics[0]['message']);
    }

    private function configure(string $view = 'default', bool $mixed = false): void
    {
        $config = Yaml::parseFile(self::C1E . 'qmx.yaml');
        $policy = $config['architecture'];
        $policy['forbid_reach'] = [['name' => self::BAN, 'from' => 'billing', 'to' => 'orders', 'via' => 'unassigned']];
        if ($mixed) {
            $policy['layers'][] = ['name' => 'shared', 'patterns' => ['App\Shared']];
            $policy['allow'] = ['billing' => ['orders'], 'shared' => ['orders']];
            $policy['forbid_reach'][] = ['name' => 'via-any', 'from' => 'billing', 'to' => 'orders', 'via' => 'any'];
        }
        $config['architecture'] = $view === 'default' ? $policy : ['views' => [$view => $policy]];
        $config['disabled_rules'] = ['architecture.layer-declaration', 'architecture.group-cycle', 'architecture.internal-access'];
        file_put_contents($this->root . '/qmx.yaml', Yaml::dump($config, 8));
    }

    private function git(string ...$arguments): void
    {
        $result = ChildProcess::run(['git', '-c', 'core.hooksPath=/dev/null', ...array_values($arguments)], $this->root);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
    }
}
