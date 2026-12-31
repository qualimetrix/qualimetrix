<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentRule;
use Qualimetrix\Infrastructure\Console\Baseline\Explanation\BaselineExplainCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineUpdateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * A class that many others use is accepted; a class that starts to use many
 * others is not. `App\Access\Guard` is the popular one, `App\Lib` holds what
 * it may come to depend on.
 */
#[CoversClass(EfferentRule::class)]
final class EfferentLimitIntegrationTest extends TestCase
{
    private const string CONFIG_OUTGOING_ONLY = <<<'YAML'
        rules:
          coupling.cbo: { class: { enabled: false }, namespace: { threshold: 100 } }
          coupling.ce: { class: { warning: 4, error: 6 } }
        only_rules: [coupling.cbo, coupling.ce]
        YAML;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = TempDirectory::create('qmx-efferent-');
        $this->write('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        for ($i = 1; $i <= 8; $i++) {
            $this->write("src/Lib/L{$i}.php", "<?php\n\nnamespace App\\Lib;\n\nclass L{$i} {}\n");
        }
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->root);
    }

    #[Test]
    #[TestWith(['coupling.ce'])]
    #[TestWith(['coupling.cbo'])]
    public function itRequiresTheProjectModeBeforeFiltersAndLocalOverrides(string $rule): void
    {
        $this->write('base.yaml', "rules:\n  $rule:\n    namespace:\n      limits:\n        'exact:App\\Lib': {warning: 1, error: 2}\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\n");
        foreach ([[], ['--only-rule' => ['complexity.ccn']], ['--rule-opt' => ["$rule:namespace.selection=all"]]] as $options) {
            $result = $this->qmx(CheckCommand::class, $options + ['--format' => 'json'], 3);
            self::assertStringContainsString("rules.$rule.namespace.selection: all", $result['error']);
            self::assertStringContainsString('base.yaml', json_encode($result, \JSON_THROW_ON_ERROR));
        }
    }

    #[Test]
    #[TestWith(['autoload', 0])]
    #[TestWith(['autoload-dev', 0])]
    #[TestWith(['autoload', 2])]
    #[TestWith(['autoload-dev', 2])]
    #[TestWith(['autoload', 3])]
    public function itUsesComposerSeparatorsForIncomingDependenciesAndSelectorWitnesses(string $section, int $leading): void
    {
        $manifest = ['autoload' => ['psr-4' => ['App\\' => 'src/']]];
        $manifest[$section]['psr-4']['App\\Y\\'] = $leading === 0
            ? 'blocked\\dev'
            : str_repeat('\\', $leading - 1) . str_replace('/', '\\', $this->root . '/blocked/dev');
        $this->write('composer.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
        $this->write('src/A.php', '<?php namespace App; class A {}');
        $this->write('blocked/dev/Y.php', '<?php namespace App\Y; class Y { public \App\A $a; }');
        $strict = ['--format' => 'json', '--strict-policy' => true];
        $config = <<<'YAML'
            paths: [src]
            rules:
              coupling.cbo:
                namespace:
                  min_class_count: 1
                  selection: named
                  limits:
                    'exact:App': {warning: 1, error: 1}
            YAML;
        if ($section === 'autoload') {
            $this->write('qmx.yaml', $config);
            $this->qmx(CheckCommand::class, $strict, 4);
            $this->write('qmx.yaml', str_replace('[src]', '[src, blocked/dev]', $config));
            $full = $this->qmx(CheckCommand::class, $strict, 2);
            self::assertSame(['coupling.cbo'], array_column($full['violations'], 'channel'));
            self::assertSame([1], array_column($full['violations'], 'metricValue'));
        }
        foreach (['ce', 'cbo'] as $metric) {
            $this->write('qmx.yaml', str_replace(['coupling.cbo', 'exact:App', 'min_class_count: 1'], ["coupling.$metric", 'exact:App\Y', ''], $config));
            $report = $this->qmx(CheckCommand::class, $strict, 4);
            self::assertSame([], $report['violations']);
        }
    }

    #[Test]
    public function itCannotProveAProjectMissOrIncomingCboWhenOnlyComposerPathsWereSelected(): void
    {
        $this->write('src/Price.php', '<?php namespace App; class Price {}');
        $this->write('src/Billing/Invoice.php', '<?php namespace App\Billing; class Invoice { public \App\Price $price; }');
        $this->write('extra/Client.php', '<?php namespace Other; class Client { public \App\Billing\Invoice $invoice; }');
        $config = <<<'YAML'
            paths: [src, extra]
            rules:
              coupling.ce:
                class: {enabled: true}
                namespace:
                  selection: named
                  limits:
                    'exact:Other': {warning: 2, error: 3}
              coupling.cbo:
                namespace:
                  min_class_count: 1
                  selection: named
                  limits:
                    'exact:App\Billing': {warning: 1, error: 1}
            YAML;
        $this->write('qmx.yaml', $config);
        $input = ['--format' => 'json', '--fail-on' => 'none'];
        foreach ([[], ['paths' => ['src', 'extra']], ['--strict-policy' => true]] as $options) {
            $report = $this->qmx(CheckCommand::class, $input + $options, 0);
            self::assertSame(4, $report['policy']['evaluated']);
            self::assertSame([2], array_column($report['violations'], 'metricValue'));
        }
        $narrow = $this->qmx(CheckCommand::class, $input + ['paths' => ['src']], 0);
        self::assertSame(['coupling.cbo'], array_column($narrow['violations'], 'channel'));
        self::assertSame([1], array_column($narrow['violations'], 'metricValue'));
        self::assertSame(1, $narrow['policy']['evaluated']);
        self::assertSame(2, $narrow['policy']['skipped']);
        self::assertSame(1, $narrow['policy']['unjudged']);
        $filtered = $this->qmx(CheckCommand::class, $input + ['--exclude' => ['exact:extra/Client.php']], 0);
        $rows = array_column($filtered['policy']['obligations'], null, 'key');
        self::assertSame('unjudged', $rows['selector:exact:Other']['state']);
        self::assertStringContainsString('exclusions', $rows['selector:exact:Other']['reasons'][0]);
        $measurements = array_filter($narrow['policy']['obligations'], static fn(array $item): bool => $item['key'] === 'measurement');
        self::assertSame(['coupling.cbo' => 2, 'coupling.ce' => 3], array_column($measurements, 'outside', 'owner'));
        $text = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'text', '--fail-on' => 'none'], 0);
        self::assertStringContainsString('outside selection: 3', $text['display'] . $text['stderr']);
        foreach (['coupling.unmatched-ce-limit' => 1, 'coupling.ce:namespace' => 1, 'coupling.ce:class' => 0] as $only => $expected) {
            $policy = $this->qmx(CheckCommand::class, $input + ['--only-rule' => [$only]], 0)['policy'];
            self::assertSame($expected, $policy['evaluated']);
            self::assertSame(4 - $expected, $policy['skipped']);
        }
        $this->write('qmx.yaml', str_replace('exact:Other', 'exact:Typo', $config));
        $this->qmx(CheckCommand::class, $input + ['--strict-policy' => true], 2);
        $this->qmx(CheckCommand::class, $input + ['paths' => ['src']], 0);
        $this->write('qmx.yaml', $config . "\nonly_rules: [coupling.ce:class, coupling.cbo]\n");
        $this->qmx(CheckCommand::class, $input + ['--strict-policy' => true], 3);
    }

    #[Test]
    #[TestWith(['ce', 'named'])]
    #[TestWith(['ce', 'all'])]
    #[TestWith(['cbo', 'named'])]
    #[TestWith(['cbo', 'all'])]
    public function itJudgesWitnessesAndMeasurementsIndependently(string $metric, string $mode): void
    {
        $this->write('src/Small.php', '<?php namespace App\Small; interface I {} trait T {} enum E {}');
        $config = "rules:\n  coupling.$metric:\n    namespace:\n      selection: $mode\n      limits:\n        'exact:App\\Small': {warning: 3, error: 5}\n";
        $this->write('qmx.yaml', $config);
        $input = ['--format' => 'json', '--strict-policy' => true, '--fail-on' => 'none'];
        $policy = $this->qmx(CheckCommand::class, $input, 0)['policy'];
        self::assertSame(2, $policy['required']);
        self::assertSame(2, $policy['evaluated']);
        $rows = array_column($policy['obligations'], null, 'key');
        self::assertSame($mode === 'named' ? 1 : 0, $rows['measurement']['outside']);
        $this->write('qmx.yaml', str_replace('Small', 'Missing', $config));
        $report = $this->qmx(CheckCommand::class, $input, 2);
        self::assertSame(2, $report['policy']['evaluated']);
        self::assertContains("coupling.unmatched-$metric-limit", array_column($report['violations'], 'channel'));
        $this->write('src/Broken.php', '<?php class');
        $report = $this->qmx(CheckCommand::class, $input, 4);
        self::assertSame(2, $report['policy']['unjudged']);
        $this->write('qmx.yaml', $config);
        $report = $this->qmx(CheckCommand::class, $input, 4);
        self::assertSame(1, $report['policy']['evaluated']);
        self::assertSame(1, $report['policy']['unjudged']);
    }

    #[Test]
    #[TestWith(['excluded', 'exclude'])]
    #[TestWith(['generated', 'include_generated: true'])]
    #[TestWith(['classmap', 'PSR-4'])]
    #[TestWith(['outside', 'paths'])]
    #[TestWith(['broken', 'parse'])]
    public function itExplainsHowToRecoverNamespaceMeasurementEvidence(string $scenario, string $hint): void
    {
        $config = "paths: [src]\nrules:\n";
        foreach (['ce', 'cbo'] as $metric) {
            $config .= "  coupling.$metric:\n    namespace:\n      selection: named\n      limits:\n        'exact:App\\Lib': {warning: 7, error: 9}\n";
        }
        $php = '<?php namespace Fix; class Fixture {}';
        switch ($scenario) {
            case 'excluded':
                $this->write('src/Fix.php', $php);
                $config .= "exclude: [{exact: src/Fix.php}]\n";
                break;
            case 'generated':
                $this->write('src/Fix.php', "<?php\n// @generated\nnamespace Fix; class Fixture {}");
                break;
            case 'classmap':
                $this->write('composer.json', '{"autoload":{"classmap":["src/"]}}');
                break;
            case 'outside':
                $this->write('extra/Fix.php', $php);
                $this->write('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"},"files":["extra/Fix.php"]}}');
                break;
            case 'broken':
                $this->write('src/Fix.php', '<?php class');
                break;
        }
        $this->write('qmx.yaml', $config);
        $options = ['--strict-policy' => true, '--fail-on' => 'none'];
        $report = $this->qmx(CheckCommand::class, ['--format' => 'json'] + $options, 4);
        $measurements = array_filter($report['policy']['obligations'], static fn(array $item): bool => $item['key'] === 'measurement');
        self::assertCount(2, $measurements);
        foreach ($measurements as $item) {
            self::assertSame('unjudged', $item['state']);
            self::assertStringContainsString($hint, implode(' ', $item['reasons']));
        }
        self::assertStringContainsString($hint, $this->qmx(CheckCommand::class, ['--format' => 'text'] + $options, 4)['display']);
    }

    #[Test]
    #[TestWith(['coupling.ce'])]
    #[TestWith(['coupling.cbo'])]
    public function itSeparatesProjectObligationsFromLocalMeasurements(string $rule): void
    {
        $this->write('qmx.yaml', "rules:\n  $rule:\n    class: {enabled: true}\n    namespace:\n      selection: all\n      limits:\n        'exact:App\\Lib': {warning: 2, error: 4}\n        'subtree:App': {warning: 3, error: 6}\n");
        $input = ['--format' => 'json', '--only-rule' => [$rule]];
        foreach (['namespace.selection=all', 'class.warning=1', 'namespace.selection=named'] as $override) {
            $policy = $this->qmx(CheckCommand::class, $input + ['--rule-opt' => ["$rule:$override"]], 0)['policy'];
            self::assertSame(3, $policy['required']);
            $changed = $override === 'namespace.selection=named';
            self::assertSame((int) $changed, $policy['skipped']);
            $rows = array_column($policy['obligations'], null, 'key');
            self::assertArrayHasKey('selector:exact:App\Lib', $rows);
            self::assertArrayHasKey('selector:subtree:App', $rows);
            self::assertSame($changed, $rows['local:measurement']['local'] ?? false);
        }
        $policy = $this->qmx(CheckCommand::class, ['--format' => 'json', '--only-rule' => ["$rule:class"]], 0)['policy'];
        self::assertSame(3, $policy['skipped']);
    }

    #[Test]
    #[TestWith(['coupling.ce'])]
    #[TestWith(['coupling.cbo'])]
    public function itAttributesAnInvalidProjectBandToItsOwnWriters(string $rule): void
    {
        $this->write('base.yaml', "rules:\n  $rule:\n    namespace: {warning: 80}\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\n");
        $input = ['--rule-opt' => ["$rule:namespace.warning=2"]];
        $json = $this->qmx(CheckCommand::class, $input + ['--format' => 'json'], 3);
        self::assertStringContainsString('base.yaml', $json['error']);
        self::assertStringNotContainsString('--rule-opt', $json['error']);
        self::assertStringContainsString('base.yaml', $this->qmx(CheckCommand::class, $input, 3)['stderr']);
        $this->write('base.yaml', "rules:\n  $rule:\n    namespace: {warning: 2}\n");
        $json = $this->qmx(CheckCommand::class, ['--rule-opt' => ["$rule:namespace.warning=80"], '--format' => 'json'], 3);
        self::assertStringContainsString('--rule-opt', $json['error']);
    }

    #[Test]
    #[TestWith(['coupling.ce'])]
    #[TestWith(['coupling.cbo'])]
    public function itNamesTheLastRemovalWhenAnotherThresholdKeepsNamedActive(string $rule): void
    {
        $this->write('base.yaml', "rules:\n  $rule:\n    namespace:\n      selection: named\n      threshold: 4\n      limits:\n        'exact:App\\Lib': {warning: 1, error: 2}\n");
        $this->write('drop.yaml', "imports: [base.yaml]\nrules:\n  $rule:\n    namespace:\n      limits:\n        'exact:App\\Lib': false\n");
        $this->write('qmx.yaml', "imports: [drop.yaml]\nrules:\n  $rule:\n    namespace:\n      limits:\n        'exact:App\\Lib': false\n");
        $result = $this->qmx(CheckCommand::class, ['--format' => 'json'], 3);
        self::assertStringContainsString('drop.yaml', $result['error']);
        self::assertStringContainsString('base.yaml', json_encode($result, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith(['coupling.ce'])]
    #[TestWith(['coupling.cbo'])]
    public function itIgnoresTheFallbackOnlyOutsideNamedSelection(string $rule): void
    {
        $this->write('src/Other.php', '<?php namespace App\Other; class A {} class B {} class C {}');
        $this->write('qmx.yaml', "only_rules: [$rule]\nrules:\n  $rule:\n    namespace:\n      selection: named\n      threshold: 0\n      limits:\n        'exact:App\\Lib': {warning: 0, error: 0}\n");
        self::assertSame(["$rule App\\Lib"], array_keys($this->findings(2)));
        self::assertEqualsCanonicalizing(["$rule App\\Lib", "$rule App\\Other"], array_keys($this->findings(2, ['--rule-opt' => ["$rule:namespace.selection=all"]])));
    }

    #[Test]
    #[TestWith(['coupling.cbo', false])]
    #[TestWith(['coupling.cbo', true])]
    #[TestWith(['coupling.ce', false])]
    #[TestWith(['coupling.ce', true])]
    public function itSelectsOneCompleteNamespaceBandAcrossLayers(string $rule, bool $generalFirst): void
    {
        $general = ['subtree:App' => ['warning' => 4, 'error' => 8]];
        $specific = [
            'exact:App\Billing' => ['warning' => 7, 'error' => 10],
            'subtree:App\Deep' => ['warning' => 7, 'error' => 9],
        ];
        $base = ['selection' => 'all', 'warning' => 6, 'error' => 9, 'limits' => $generalFirst ? $general + $specific : $specific];
        $override = ['exact:App\Billing' => ['warning' => 3, 'error' => 5]];
        $this->write('base.yaml', Yaml::dump(['rules' => [$rule => ['namespace' => $base]]], 6));
        $this->write('qmx.yaml', Yaml::dump([
            'imports' => ['base.yaml'],
            'only_rules' => [$rule],
            'rules' => [$rule => ['namespace' => ['selection' => 'all', 'limits' => $generalFirst ? $override : $override + $general]]],
        ], 6));
        foreach (['App\Billing', 'App\Deep\Leaf', 'App\Other', 'AppExtra'] as $name) {
            $this->write(str_replace('\\', '/', "src/$name.php"), "<?php namespace $name; class A { function f(\\One\\X \$a, \\Two\\X \$b, \\Three\\X \$c, \\Four\\X \$d, \\Five\\X \$e): void {} } class B {} class C {}");
        }
        $findings = $this->findings(2);
        self::assertCount(2, $findings);
        foreach (['Billing' => ['error', 5, 'exact:App\Billing'], 'Other' => ['warning', 4, 'subtree:App']] as $name => [$severity, $limit, $selector]) {
            $row = $findings["$rule App\\$name"];
            self::assertSame([$severity, 5, $limit], [$row['severity'], $row['metricValue'], $row['threshold']]);
            self::assertStringContainsString($selector, (string) $row['message']);
        }
    }

    #[Test]
    #[TestWith(["'regex:App'", '{warning: 1, error: 2}'])]
    #[TestWith(["'regex:App'", 'false'])]
    #[TestWith(["'exact:App'", 'true'])]
    #[TestWith(["'exact:App'", '{warning: 1}'])]
    #[TestWith(["'exact:App'", '{error: 1}'])]
    #[TestWith(["'exact:App'", '{error: 1, warning: 2}'])]
    #[TestWith(["'exact:App'", '{error: 1, warning: -1}'])]
    #[TestWith(["'exact:App'", '{threshold: 1}'])]
    #[TestWith(['"exact:App\events"', '{}'])]
    #[TestWith(['"exact:App\Notify"', 'null'])]
    #[TestWith(['"exact:App\Payment"', '{}'])]
    #[TestWith(["'exact: App'", '{}'])]
    public function itJudgesEachWrittenLimitEvenWhenDisabledOrOverridden(string $key, string $body): void
    {
        $this->write('base.yaml', "rules:\n  coupling.ce:\n    namespace:\n      selection: all\n      limits:\n        $key: $body\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\nrules:\n  coupling.ce:\n    enabled: false\n    namespace:\n      selection: all\n      limits:\n        'exact:App': {warning: 1, error: 2}\n");
        $result = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json'], 3);
        self::assertStringContainsString('base.yaml', json_encode($result, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function itNamesTheIncompletePairInTheTextRefusal(): void
    {
        $this->write('qmx.yaml', <<<'YAML'
            rules:
              coupling.ce:
                namespace:
                  selection: all
                  limits:
                    'exact:App\Billing': {warning: 2, error: 5}
                    'exact:App\Payment': {warning: 3}
            YAML);
        $result = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'text'], 3);
        self::assertStringContainsString('exact:App\Payment', $result['stderr']);
    }

    #[Test]
    #[TestWith(['coupling.cbo'])]
    #[TestWith(['coupling.ce'])]
    public function itLocatesAnOversizedNameWithoutRepeatingItInFull(string $rule): void
    {
        $name = str_repeat('N', 4097);
        $this->write('base.yaml', "rules:\n  $rule:\n    namespace:\n      selection: all\n      limits:\n        'exact:$name': {warning: 2, error: 3}\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\n");
        $result = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'text'], 3);
        self::assertStringContainsString('base.yaml', $result['stderr']);
        self::assertStringContainsString("rules.$rule.namespace.limits", $result['stderr']);
        self::assertStringContainsString('4096 bytes', $result['stderr']);
        self::assertStringNotContainsString($name, $result['stderr']);
    }

    #[Test]
    #[TestWith(['coupling.cbo', 'null'])]
    #[TestWith(['coupling.ce', 'null'])]
    #[TestWith(['coupling.cbo', '{warning: 1, error: 3}'])]
    #[TestWith(['coupling.ce', '{warning: 1, error: 3}'])]
    public function itRefusesUnicodeFormatControlsInImportedLimitKeys(string $rule, string $body): void
    {
        $key = "exact:App\u{202E}Name";
        $this->write('base.yaml', "rules:\n  $rule:\n    namespace:\n      selection: all\n      limits:\n        '$key': $body\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\n");
        $result = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json'], 3);
        self::assertContains($key, $result['position']['path']);
        self::assertStringContainsString('base.yaml', $result['source'][0]['name']);
        self::assertStringContainsString('App%E2%80%AEName', $result['error']);
        self::assertStringNotContainsString($key, $result['error']);
    }

    #[Test]
    #[TestWith(['coupling.cbo', '{threshold: 3}', '.threshold'])]
    #[TestWith(['coupling.ce', '42', ''])]
    #[TestWith(['coupling.ce', '{warning: bad, error: 3}', '.warning'])]
    public function itBoundsTheDisplayedPathBeforeJudgingTheLimit(string $rule, string $body, string $suffix): void
    {
        $key = 'exact:' . str_repeat('Я', 2049);
        $this->write('base.yaml', "rules:\n  $rule:\n    namespace:\n      selection: all\n      limits:\n        '$key': $body\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\n");
        $result = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json'], 3);
        self::assertContains($key, $result['position']['path']);
        self::assertStringContainsString("rules.$rule.namespace.limits.exact:", $result['error']);
        self::assertStringContainsString('…', $result['error']);
        self::assertStringContainsString("Я$suffix\"", $result['error']);
        self::assertLessThan(512, \strlen($result['error']));
    }

    #[Test]
    #[TestWith(['warning: 1, error: 3'])]
    #[TestWith(['threshold: 3'])]
    public function itDisplaysInvalidLimitPathsOnOneLine(string $body): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.ce:\n    namespace:\n      selection: all\n      limits:\n        \"exact:App\\n<info>\": { $body }\n");
        $result = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'text'], 3);
        self::assertStringContainsString('namespace.limits.exact:App%0A%3Cinfo%3E', $result['stderr']);
    }

    #[Test]
    #[TestWith(['{}'])]
    #[TestWith(['null'])]
    #[TestWith(["{'exact:App': {}}"])]
    #[TestWith(["{'exact:App': {warning: null, error: null}}"])]
    public function itLeavesBareOnlyLimitsInactive(string $limits): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.ce:\n    namespace:\n      limits: $limits\n");
        $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json', '--only-rule' => ['coupling.ce']], 3);
        $audit = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json', '--only-rule' => ['coupling.unmatched-ce-limit']], 3);
        self::assertStringContainsString('no namespace limits', $audit['error']);
    }

    #[Test]
    #[TestWith(['coupling.cbo', false])]
    #[TestWith(['coupling.cbo', true])]
    #[TestWith(['coupling.ce', false])]
    #[TestWith(['coupling.ce', true])]
    public function itPrefersExactToTheSameSubtreeInImportedJson(string $rule, bool $exactFirst): void
    {
        $exact = ['exact:App\Bill' => ['warning' => 3, 'error' => 4]];
        $subtree = ['subtree:App\Bill' => ['warning' => 2, 'error' => 6]];
        $limits = $exactFirst ? $exact + $subtree : $subtree + $exact;
        $this->write('base.yaml', json_encode(['rules' => [$rule => ['namespace' => ['selection' => 'all', 'limits' => $limits]]]], \JSON_THROW_ON_ERROR));
        $this->write('qmx.yaml', "imports: [base.yaml]\nonly_rules: [$rule]\n");
        foreach (['Bill', 'Bill\Child'] as $name) {
            $this->write(str_replace('\\', '/', "src/$name.php"), "<?php namespace App\\$name; class A { function f(\\One\\X \$a, \\Two\\X \$b, \\Three\\X \$c, \\Four\\X \$d): void {} } class B {} class C {}");
        }

        $findings = $this->findings(2);
        self::assertCount(2, $findings);
        $parent = $findings["$rule App\\Bill"];
        $child = $findings["$rule App\\Bill\\Child"];
        self::assertSame(['error', 4, 4], [$parent['severity'], $parent['metricValue'], $parent['threshold']]);
        self::assertStringContainsString('exact:App\Bill', (string) $parent['message']);
        self::assertSame(['warning', 4, 2], [$child['severity'], $child['metricValue'], $child['threshold']]);
        self::assertStringContainsString('subtree:App\Bill', (string) $child['message']);
    }

    #[Test]
    public function itBindsOnlyTheSubtreeWhenOnlyAChildDeclaresTypes(): void
    {
        $this->write('src/P/C.php', '<?php namespace App\P\C; class Child {}');
        $this->limits(['exact:App\P', 'subtree:App\P']);
        $report = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json', '--fail-on' => 'warning'], 2);
        self::assertSame(['coupling.unmatched-ce-limit'], array_column($report['violations'], 'channel'));
        self::assertStringContainsString('"exact:App\P"', $report['violations'][0]['message']);
        self::assertSame([], $report['projectScope']['unjudgedValues']);
    }

    #[Test]
    public function itAuditsOnlyTheCanonicalSpellingAndBindsShadowedSmallNamespaces(): void
    {
        $this->write('src/A.php', '<?php namespace App\Billing; class A {}');
        $this->write('src/B.php', '<?php namespace App\billing; class B {}');
        $this->write('qmx.yaml', <<<'YAML'
            rules:
              coupling.cbo:
                namespace:
                  selection: all
                  limits:
                    'exact:App\billing': {warning: 0, error: 0}
                    "exact:App\\Billing": {warning: 0, error: 0}
                    subtree:App\Billing: {warning: 0, error: 0}
            YAML);
        $options = ['--only-rule' => ['coupling.unmatched-cbo-limit']];
        $rows = $this->findings(2, $options + ['--fail-on' => 'warning']);
        self::assertCount(1, $rows);
        self::assertStringContainsString('exact:App\billing', (string) array_values($rows)[0]['message']);
        self::assertStringContainsString('canonical spelling "App\Billing"', (string) array_values($rows)[0]['message']);
        self::assertSame($rows, $this->findings(2, $options + ['--fail-on' => 'none']));
        self::assertSame([], $this->findings(0, ['--only-rule' => ['coupling.cbo:namespace']]));
        $this->qmx(CheckCommand::class, $options + ['paths' => ['src'], '--format' => 'json', '--rule-opt' => ['coupling.cbo:namespace.enabled=false']], 3);
    }

    #[Test]
    public function itNamesTheCanonicalChildForAMixedCaseSubtreeWithoutChangingATrueMiss(): void
    {
        $this->write('src/A.php', '<?php namespace App\Billing\Leaf; class A {}');
        $this->write('src/B.php', '<?php namespace APP\billing\Leaf; class B {}');
        $this->limits(['subtree:App\Billing', 'exact:App\Missing']);
        $report = $this->qmx(CheckCommand::class, ['--format' => 'json', '--fail-on' => 'none'], 2);
        $messages = array_column($report['violations'], 'message');
        self::assertCount(2, $messages);
        $case = array_find($messages, static fn(string $message): bool => str_contains($message, 'subtree:App\Billing'));
        self::assertNotNull($case);
        self::assertStringContainsString('canonical spelling "APP\billing\Leaf"', $case);
        self::assertStringContainsString('qmx.yaml', $case);
        $missing = array_find($messages, static fn(string $message): bool => str_contains($message, 'exact:App\Missing'));
        self::assertNotNull($missing);
        self::assertStringContainsString('matched no namespace declaring a type of its own', $missing);
        self::assertStringNotContainsString('canonical spelling', $missing);
    }

    #[Test]
    #[TestWith(['true', 3])]
    #[TestWith(['false', 0])]
    public function itDistinguishesALaterDisableFromAnEnableWithoutLimits(string $switch, int $exit): void
    {
        $this->write('base.yaml', "only_rules: [coupling.cbo, coupling.unmatched-ce-limit]\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\nrules:\n  coupling.ce: {namespace: {enabled: $switch}}\n");
        $input = ['paths' => ['src'], '--format' => 'json', '--workers' => '0'];
        $report = $this->qmx(CheckCommand::class, $input, $exit);
        if ($exit === 3) {
            self::assertStringContainsString('no namespace limits', $report['error']);
            self::assertStringNotContainsString('enabled: true', $report['error']);
        }
        $only = $this->qmx(CheckCommand::class, $input + ['--only-rule' => ['coupling.unmatched-ce-limit']], 3);
        self::assertStringContainsString($switch === 'true' ? 'no namespace limits' : 'namespace.enabled: false', $only['error']);
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith([', namespace: {enabled: false}'])]
    #[TestWith([', namespace: {enabled: false, limits: {}}'])]
    public function itPreservesThePrimaryClassSwitchInNotRun(string $namespace): void
    {
        $this->write('qmx.yaml', <<<YAML
            rules:
              coupling.cbo: {class: {enabled: false}$namespace}
              coupling.ce: {class: {enabled: false}$namespace}
            YAML);
        $input = ['paths' => ['src'], '--format' => 'suppressed', '--workers' => '0', '--fail-on' => 'none'];
        $records = array_column($this->qmx(CheckCommand::class, $input, 0)['notRun'], null, 'producer');
        foreach (['coupling.cbo', 'coupling.ce'] as $producer) {
            self::assertSame("rules.$producer.class.enabled: false", $records[$producer]['statement']);
            self::assertSame('configuration file "qmx.yaml"', $records[$producer]['layer']);
        }
        $this->write('qmx.yaml', "disabled_rules: ['coupling.cbo:class']\n");
        $disabled = array_column($this->qmx(CheckCommand::class, $input, 0)['notRun'], null, 'producer');
        self::assertSame('disabled_rules[0]: coupling.cbo:class', $disabled['coupling.cbo']['statement']);
    }

    #[Test]
    public function itDistinguishesAnOmittedRootFromAnUnverifiedClassmap(): void
    {
        $this->write('extra/E.php', '<?php namespace Ext; class E {}');
        $this->write('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/","Ext\\\\":"extra/"}}}');
        $this->limits(['exact:Ext\Gone'], imports: "paths: [src, extra]\n");
        $input = ['--format' => 'json'];
        $this->qmx(CheckCommand::class, $input, 2);
        $narrow = $this->qmx(CheckCommand::class, $input + ['paths' => ['src']], 0);
        $reasons = array_column($narrow['policy']['obligations'], 'reasons', 'key');
        self::assertStringContainsString('paths', $reasons['selector:exact:Ext\Gone'][0]);

        $this->write('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"},"classmap":["extra/[ab]*/lib"]}}');
        $this->write('extra/alpha/lib/C.php', '<?php namespace Ext; class C {}');
        $report = $this->qmx(CheckCommand::class, $input + ['--strict-policy' => true], 4);
        self::assertSame([], $report['violations']);
        self::assertSame(2, $report['policy']['unjudged']);
        foreach ($report['policy']['obligations'] as $row) {
            self::assertStringContainsString('classmap', implode(' ', $row['reasons']));
        }
    }

    #[Test]
    public function itAuditsADevNamespaceOnlyWhenTheRunIncludesItsRoot(): void
    {
        $this->write('composer.json', json_encode(['autoload' => ['classmap' => ['src/']], 'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']]], \JSON_THROW_ON_ERROR));
        $this->write('tests/T.php', '<?php namespace App\Tests; class T {}');
        $this->limits(['exact:App\Tests\Gone']);
        $options = ['--format' => 'json', '--fail-on' => 'warning'];
        $report = $this->qmx(CheckCommand::class, $options, 0);
        self::assertSame(['exact:App\Tests\Gone'], array_column($report['projectScope']['unjudgedValues'], 'pattern'));
        $reasons = array_column($report['policy']['obligations'], 'reasons', 'key');
        self::assertStringContainsString('PSR-4', $reasons['selector:exact:App\Tests\Gone'][0]);
        $full = $this->qmx(CheckCommand::class, ['--include-autoload-dev' => true] + $options, 2);
        self::assertSame(['coupling.unmatched-ce-limit'], array_column($full['violations'], 'channel'));
    }

    #[Test]
    public function itKeepsALowerExactPairBesideABareKeyAndALaterSubtree(): void
    {
        $this->guard(3);
        $this->write('base.yaml', <<<'YAML'
            rules:
              coupling.ce:
                namespace:
                  selection: all
                  limits:
                    'exact:App\Access': {warning: 3, error: 3}
            YAML);
        $this->write('qmx.yaml', <<<'YAML'
            imports: [base.yaml]
            only_rules: [coupling.ce]
            rules:
              coupling.ce:
                namespace:
                  selection: all
                  limits:
                    'subtree:App': {warning: 8, error: 9}
                    'exact:App\Access': {}
            YAML);
        $findings = $this->findings(2, ['--rule-opt' => ['coupling.ce:namespace.threshold=10']]);
        self::assertSame(3, $findings['coupling.ce App\Access']['threshold']);
    }

    #[Test]
    #[TestWith(['cbo'])]
    #[TestWith(['ce'])]
    public function itJudgesOnlyAbsencesProvedBesideAnAuthoredExclude(string $metric): void
    {
        $channel = "coupling.unmatched-$metric-limit";
        $this->write('qmx.yaml', <<<YAML
            only_rules: [coupling.$metric]
            exclude: [{subtree: src/Legacy}]
            rules:
              coupling.$metric:
                namespace:
                  selection: all
                  limits:
                    'exact:App\Hidden': {warning: 7, error: 9}
                    'subtree:App\Gone': {warning: 7, error: 9}
            YAML);
        $input = ['paths' => ['src'], '--format' => 'json', '--workers' => '0'];
        $this->write('src/Legacy/H.php', '<?php namespace App\Hidden; class H {}');
        $mixed = $this->qmx(CheckCommand::class, $input, 2);
        self::assertSame([$channel], array_column($mixed['violations'], 'channel'));
        self::assertStringContainsString('subtree:App\Gone', $mixed['violations'][0]['message']);
        self::assertSame(['exact:App\Hidden'], array_column($mixed['projectScope']['unjudgedValues'], 'pattern'));
        $reasons = array_column($mixed['policy']['obligations'], 'reasons', 'key');
        self::assertStringContainsString('exclude', $reasons['selector:exact:App\Hidden'][0]);
        self::assertNotContains($channel, $mixed['projectScope']['unjudgedChannels']);
        $baseline = ['paths' => ['src'], 'baseline' => 'baseline.json'];
        $this->qmx(BaselineGenerateCommand::class, $baseline, 0);
        $entries = $this->entries();
        self::assertSame([], $entries);

        $file = $this->root . '/src/Legacy/H.php';
        chmod($file, 0o000);
        try {
            // Privileged runners can read mode 000. An invalid declaration also closes the survey.
            if (is_readable($file)) {
                chmod($file, 0o600);
                $this->write('src/Legacy/H.php', '<?php namespace ???;');
            }
            $unknown = $this->qmx(CheckCommand::class, $input, 0);
            $this->qmx(BaselineUpdateCommand::class, $baseline + ['--remove-stale' => true], 0);
        } finally {
            chmod($file, 0o600);
        }
        self::assertSame([], $unknown['violations']);
        self::assertEqualsCanonicalizing(['exact:App\Hidden', 'subtree:App\Gone'], array_column($unknown['projectScope']['unjudgedValues'], 'pattern'));
        self::assertContains($channel, $unknown['projectScope']['unjudgedChannels']);
        self::assertSame($entries, $this->entries());

        $off = $this->qmx(CheckCommand::class, $input + ['--only-rule' => ["coupling.$metric:namespace"]], 0);
        self::assertSame([], $off['violations']);
        self::assertSame([], $off['projectScope']['unjudgedValues']);
        self::assertNotContains($channel, $off['projectScope']['unjudgedChannels']);
    }

    #[Test]
    public function itWithholdsAMissWithoutAnAcceptedNamespaceMap(): void
    {
        $this->write('composer.json', '{"autoload":{"classmap":["src/"]}}');
        $this->limits(['exact:App\Absent', 'exact:App\Lib']);
        $report = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json'], 0);
        self::assertSame([], $report['violations']);
        self::assertSame(['exact:App\Absent'], array_column($report['projectScope']['unjudgedValues'], 'pattern'));
        self::assertNotContains('coupling.unmatched-ce-limit', $report['projectScope']['unjudgedChannels']);
        $this->limits(['exact:App\Absent']);
        $report = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json'], 0);
        self::assertContains('coupling.unmatched-ce-limit', $report['projectScope']['unjudgedChannels']);
    }

    #[Test]
    public function itSharesTheCompleteMainScopeWithBothDirectiveSweeps(): void
    {
        $this->write('composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']], 'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']]], \JSON_THROW_ON_ERROR));
        $this->write('tests/T.php', '<?php namespace App\Tests; class T {}');
        $this->write('src/G.php', "<?php\n// @generated\nnamespace App\\Lib\\Generated; class G {}");
        $keys = ['exact:App\Lib', 'exact:App\Absent', 'subtree:App\Lib\Generated'];
        for ($i = 1; $i <= 7; ++$i) {
            $keys[] = 'exact:App\Tests\T' . $i;
        }
        $this->guard(5, "/** @qmx-threshold coupling.ce 6 -- keep a tighter class boundary */\n");
        $this->limits($keys, 'limits.yaml');
        $this->write('qmx.yaml', "imports: [limits.yaml]\nrules:\n  coupling.ce: {class: {threshold: 20}}\n");
        $input = ['paths' => ['src'], '--format' => 'json'];
        $report = $this->qmx(CheckCommand::class, $input, 2);
        self::assertCount(1, $report['violations']);
        self::assertStringContainsString('exact:App\Absent', $report['violations'][0]['message']);
        $scope = $report['projectScope'];
        self::assertSame(\array_slice($keys, 2), array_column($scope['unjudgedValues'], 'pattern'));
        self::assertNotContains('coupling.unmatched-ce-limit', $scope['unjudgedChannels']);
        foreach (['narrow', 'full'] as $sweep) {
            $audit = $this->qmx(DirectivesCommand::class, $input + ['--sweep' => $sweep], 0);
            self::assertSame(['guard'], array_column($audit['directives'], 'effect'));
            self::assertSame($scope['unjudgedValues'], $audit['scope']['project_scope']['unjudgedValues']);
            self::assertStringNotContainsString('App\Tests\T7', $audit['scope']['note']);
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itPreservesTheClassBoundaryAndExplainsTheWinningNamespaceLimit(bool $different): void
    {
        $warning = $different ? 7 : 40;
        $this->write('qmx.yaml', "rules:\n  coupling.ce:\n    enabled: true\n    namespace:\n      selection: all\n      limits:\n        'exact:App\\Lib': {warning: $warning, error: 60}\n");
        $this->guard(1);
        $options = ['paths' => ['src'], '--channel' => 'coupling.ce'];
        $display = $this->qmx(BaselineExplainCommand::class, $options + ['subject' => 'ns:App\Lib'], 0)['display'];
        self::assertStringContainsString('applied:       exact:App\Lib warning=' . $warning, $display);
        $class = $this->qmx(BaselineExplainCommand::class, $options + ['subject' => 'declaration:class:App\Access\Guard@src/Access/Guard.php'], 0);
        self::assertStringContainsString('qmx.yaml:      14', $class['display']);
    }

    #[Test]
    public function itNeverExplainsARemovedNamespaceWithTheClassThreshold(): void
    {
        $this->write('qmx.yaml', <<<'YAML'
            only_rules: [coupling.ce]
            rules:
              coupling.ce:
                class: {warning: 14, error: 20}
                namespace:
                  selection: all
                  limits:
                    'exact:App\Access': {warning: 2, error: 5}
            YAML);
        $this->guard(3);
        $this->qmx(BaselineGenerateCommand::class, ['baseline' => 'baseline.json', 'paths' => ['src']], 0);
        self::assertSame(['coupling.ce'], array_column($this->entries(), 'channel'));
        unlink($this->root . '/src/Access/Guard.php');

        $result = $this->qmx(BaselineExplainCommand::class, [
            '--baseline' => 'baseline.json', 'paths' => ['src'], 'subject' => 'ns:App\Access', '--channel' => 'coupling.ce',
        ], 0);
        self::assertStringContainsString('configured:    exact:App\Access warning=2', $result['display']);
        self::assertStringContainsString('own:           missing', $result['display']);
        self::assertStringNotContainsString('applied:', $result['display']);
        self::assertStringNotContainsString('qmx.yaml:      14', $result['display']);
    }

    #[Test]
    public function itCountsDistinctKeysAfterMergingAndChecksTheNameByteLimit(): void
    {
        $keys = array_map(static fn(int $i): string => 'exact:App\Lib\N' . $i, range(1, 255));
        $keys[] = 'exact:' . str_repeat('N', 4096);
        $this->limits($keys, 'base.yaml');
        $this->limits([$keys[0]], imports: "imports: [base.yaml]\n");
        $input = ['paths' => ['src'], '--format' => 'json', '--fail-on' => 'none'];
        self::assertCount(256, $this->qmx(CheckCommand::class, $input, 2)['violations']);
        $this->limits(['exact:OneMore'], imports: "imports: [base.yaml]\n");
        $this->qmx(CheckCommand::class, $input, 3);
        $result = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'text'], 3);
        self::assertStringContainsString('rules.coupling.ce.namespace.limits', $result['stderr']);
        self::assertStringContainsString('256', $result['stderr']);
        $this->limits(['exact:' . str_repeat('N', 4097)]);
        $this->qmx(CheckCommand::class, $input, 3);
    }

    #[Test]
    #[TestWith(['coupling.ce'])]
    #[TestWith(['coupling.cbo'])]
    public function itRetainsExcludedDebtEvenAfterTheNamespaceDisappears(string $rule): void
    {
        foreach (['Old', 'One', 'Two', 'Three', 'Four', 'Five', 'Six'] as $name) {
            $this->write("src/$name.php", "<?php namespace App\\$name; class A {} class B {} class C {}");
        }
        $this->write('qmx.yaml', "only_rules: [$rule]\nrules:\n  $rule:\n    namespace: {threshold: 0}\n");
        $input = ['baseline' => 'baseline.json', 'paths' => ['src']];
        $this->qmx(BaselineGenerateCommand::class, $input, 0);
        self::assertCount(8, $this->entries());
        unlink($this->root . '/src/Old.php');
        $config = "only_rules: [$rule]\nrules:\n  $rule:\n    namespace:\n      selection: named\n      threshold: 1\n      limits:\n        'exact:App\\Lib': {warning: 1, error: 2}\n";
        $this->write('qmx.yaml', $config);
        $check = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json', '--baseline' => 'baseline.json'], null);
        self::assertSame(7, $check['baseline']['reasons']['outside-selection']);
        $this->qmx(BaselineUpdateCommand::class, $input + ['--remove-stale' => true], 0);
        self::assertCount(7, $this->entries());
        $cleanup = $this->qmx(BaselineCleanupCommand::class, $input, 0);
        self::assertStringContainsString('No entry is a removal candidate.', $cleanup['display']);
        $this->write('qmx.yaml', str_replace('selection: named', 'selection: all', $config));
        $this->qmx(BaselineUpdateCommand::class, $input + ['--remove-stale' => true], 0);
        self::assertSame([], $this->entries());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itWithholdsOnlyTheMissThatAnAddedRootCanCauseByChangingCase(bool $functionSpelling): void
    {
        $this->write('src/B.php', $functionSpelling ? '<?php namespace other; class B {}' : '<?php namespace Other; class B {}');
        if ($functionSpelling) {
            $this->write('src/F.php', '<?php namespace Other; function hello() {}');
        }
        $this->write('extra/C.php', '<?php namespace OTHER; class C {}');
        $this->limits(['exact:Other', 'subtree:Other', 'exact:Typo']);
        $this->write('qmx.yaml', "paths: [src]\n" . file_get_contents($this->root . '/qmx.yaml'));
        $options = ['--format' => 'json', '--workers' => '0'];
        foreach ([['src'], ['src', 'extra'], ['extra', 'src']] as $paths) {
            $result = $this->qmx(CheckCommand::class, ['paths' => $paths] + $options, 2);
            self::assertSame(['coupling.unmatched-ce-limit'], array_column($result['violations'], 'channel'));
            self::assertStringContainsString('exact:Typo', $result['violations'][0]['message']);
            self::assertSame(\count($paths) === 1 ? 0 : 2, $result['policy']['unjudged']);
        }
    }

    #[Test]
    public function itKeepsTheDeclaredSpellingWhenATreeParentHasDifferentCase(): void
    {
        $this->write('src/B.php', '<?php namespace Other; class B {}');
        $this->write('src/C.php', '<?php namespace other\Sub; class Child {}');
        $this->limits(['exact:Other', 'subtree:Other']);
        $report = $this->qmx(CheckCommand::class, ['--format' => 'json', '--strict-policy' => true], 0);
        self::assertSame(3, $report['policy']['evaluated']);
    }

    #[Test]
    public function itWithholdsAMissWhenTheCollectionIsIncompleteOrNarrowed(): void
    {
        $this->limits(['exact:App\Gone']);
        $input = ['paths' => ['src/Lib'], '--format' => 'json'];
        $this->guard(1);
        $partial = $this->qmx(CheckCommand::class, $input, 0);
        self::assertContains('coupling.unmatched-ce-limit', $partial['projectScope']['unjudgedChannels']);
        $this->write('src/Invalid.php', '<?php class');
        $incomplete = $this->qmx(CheckCommand::class, ['paths' => ['src']] + $input, 4);
        self::assertContains('coupling.unmatched-ce-limit', $incomplete['projectScope']['unjudgedChannels']);
    }

    #[Test]
    #[TestWith(['ce', 'cea1951507c077c9'])]
    #[TestWith(['cbo', '96fa50fe1a7cc535'])]
    public function itKeepsLegacyMissesInertEvenWhenTheSelectorCannotBeJudged(string $metric, string $occurrence): void
    {
        $channel = "coupling.unmatched-$metric-limit";
        $this->write('qmx.yaml', "only_rules: [coupling.$metric]\nrules:\n  coupling.$metric:\n    namespace:\n      selection: all\n      limits:\n        'exact:App\\Gone': {warning: 7, error: 9}\n");
        $baseline = ['baseline' => 'baseline.json', 'paths' => ['src']];
        $this->qmx(BaselineGenerateCommand::class, $baseline, 0);
        self::assertSame([], $this->entries());

        // The v15 warning and occurrence are from a pre-validator capture.
        $this->write('baseline.json', <<<JSON
            {
              "version": 15,
              "generated": "2026-01-01T00:00:00+00:00",
              "scope": ["src"],
              "exclusions": {"patterns":[],"generated":"excluded"},
              "entries": {"project:": [{"channel":"$channel","occurrence":"$occurrence","magnitudes":[1]}]}
            }
            JSON);
        $input = ['paths' => ['src'], '--format' => 'json', '--baseline' => 'baseline.json', '--fail-on' => 'none'];
        $report = $this->qmx(CheckCommand::class, $input, 2);
        self::assertSame(['configuration-error-channel' => 1], $report['baseline']['reasons']);
        self::assertSame(1, $report['baseline']['inert']);
        $miss = array_column($report['violations'], null, 'channel')[$channel];
        self::assertSame([$occurrence, 'error', 1, null], [$miss['occurrence'], $miss['severity'], $miss['metricValue'], $miss['acceptedLevel']]);
        $this->write('composer.json', '{"autoload":{"classmap":["src/"]}}');
        $unknown = $this->qmx(CheckCommand::class, $input, 0);
        self::assertSame(1, $unknown['baseline']['inert']);
        self::assertSame(['exact:App\Gone'], array_column($unknown['projectScope']['unjudgedValues'], 'pattern'));
        self::assertNotContains($channel, array_column($unknown['violations'], 'channel'));
        $cleanup = $this->qmx(BaselineCleanupCommand::class, $baseline, 0);
        self::assertStringContainsString('inert: channel reports a configuration error', $cleanup['display']);
        self::assertStringContainsString($occurrence, $cleanup['display']);
        self::assertCount(1, $this->entries());
        $explain = $this->qmx(BaselineExplainCommand::class, ['subject' => 'project:', 'paths' => ['src'], '--format' => 'json', '--baseline' => 'baseline.json'], 0);
        $inert = $explain['boundaries'][0]['baseline']['inert'];
        self::assertSame('configuration-error-channel', $inert['reason']);
        $this->qmx(BaselineCleanupCommand::class, $baseline + ['--remove' => [$inert['selector']]], 0);
        self::assertSame([], $this->entries());
    }

    #[Test]
    #[TestWith(['ce'])]
    #[TestWith(['cbo'])]
    public function itStopsAuditingAfterTheLastInstalledPairIsRemoved(string $metric): void
    {
        $rule = "coupling.$metric";
        $this->write('vendor/team/base.yaml', "rules:\n  $rule:\n    namespace:\n      selection: all\n      threshold: 100\n      limits:\n        'exact:App\\Gone': {warning: 7, error: 9}\n");
        $this->write('qmx.yaml', "imports: [vendor/team/base.yaml]\nrules:\n  $rule:\n    namespace:\n      limits:\n        'exact:App\\Gone': false\n");
        self::assertSame([], $this->findings(0, ['--only-rule' => [$rule]]));
        $this->qmx(CheckCommand::class, ['--format' => 'json', '--only-rule' => ["coupling.unmatched-$metric-limit"]], 3);
    }

    #[Test]
    #[TestWith(['ce', 'named'])]
    #[TestWith(['ce', 'all'])]
    #[TestWith(['cbo', 'named'])]
    #[TestWith(['cbo', 'all'])]
    public function itBlocksInstalledMissesInTheProducerAndDirectValidatorSelections(string $metric, string $selection): void
    {
        $rule = "coupling.$metric";
        $channel = "coupling.unmatched-$metric-limit";
        $this->write('vendor/team/base.yaml', "rules:\n  $rule:\n    namespace:\n      selection: $selection\n      limits:\n        'exact:App\\Gone': {warning: 7, error: 9}\n");
        $this->write('qmx.yaml', "imports: [vendor/team/base.yaml]\n");
        $options = ['--fail-on' => 'none', '--suppress-path' => ['subtree:src'], '--suppress-namespace' => ['subtree:App']];
        foreach ([$rule, $channel] as $selected) {
            $rows = $this->findings(2, ['--only-rule' => [$selected]] + $options);
            self::assertSame([$channel], array_column($rows, 'channel'));
            $row = array_values($rows)[0];
            self::assertSame('error', $row['severity']);
            self::assertStringContainsString('vendor/team/base.yaml', $row['message']);
        }
        self::assertSame([], $this->findings(0, ['--only-rule' => ["$rule:namespace"]]));
        self::assertSame([], $this->findings(0, ['--disable-rule' => [$channel]]));
        $this->write('src/Gone.php', '<?php namespace App\Gone; interface Found {}');
        self::assertSame([], $this->findings(0, ['--only-rule' => [$channel]]));
    }

    #[Test]
    public function itPreservesMixedWritersAndJudgesEveryInstalledSelector(): void
    {
        $this->limits(['exact:App\Shared', 'exact:App\First', 'exact:App\Second'], 'vendor/team/base.yaml');
        $this->limits(['exact:App\Shared'], imports: "imports: [vendor/team/base.yaml]\n");
        $report = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json'], 2);
        self::assertCount(3, $report['violations']);
        $messages = array_column($report['violations'], 'message');
        $shared = array_find($messages, static fn(string $message): bool => str_contains($message, 'exact:App\Shared'));
        self::assertNotNull($shared);
        self::assertStringContainsString('base.yaml', $shared);
        self::assertStringContainsString('and configuration file "qmx.yaml"', $shared);
        self::assertSame([], $report['projectScope']['unjudgedValues']);
        self::assertNotContains('installed-configuration', array_column($report['projectScope']['reasons'], 'kind'));
    }

    /** @return array<mixed> */
    private function entries(): array
    {
        $entries = json_decode((string) file_get_contents($this->root . '/baseline.json'), true, flags: \JSON_THROW_ON_ERROR)['entries'];
        return array_merge(...array_values($entries));
    }

    /** @param list<string> $keys */
    private function limits(array $keys, string $file = 'qmx.yaml', string $imports = ''): void
    {
        $rows = array_map(static fn(string $key): string => "        '$key': {warning: 7, error: 9}", $keys);
        $this->write($file, $imports . "only_rules: [coupling.ce]\nrules:\n  coupling.ce:\n    namespace:\n      selection: all\n      limits:\n" . implode("\n", $rows) . "\n");
    }

    #[Test]
    public function itAcceptsPopularityAndRefusesGrowingOutgoingDependencies(): void
    {
        $this->write('qmx.yaml', self::CONFIG_OUTGOING_ONLY);
        $this->guard(3);
        $this->readers(30);
        self::assertSame([], $this->findings(Command::SUCCESS));

        $this->guard(6);
        $finding = $this->findings(2)['coupling.ce App\Access\Guard'];
        self::assertSame(['error', 6, 6], [$finding['severity'], $finding['metricValue'], $finding['threshold']]);
        self::assertSame('Class depends on 6 classes (Ce: 6, threshold: 6)', $finding['message']);
        self::assertSame('The graph groups declarations by class name. Top dependencies: L1, L2, L3, L4, L5.', $finding['recommendation']);
    }

    #[Test]
    public function itReportsTheSameGraphForTwoDeclarationsWithDifferentOutgoingTargets(): void
    {
        $this->write('qmx.yaml', <<<'YAML'
            coupling:
              framework-namespaces: [{subtree: Vendor}]
            rules:
              coupling.cbo: { scope: application, class: { warning: 1, error: 5 } }
              coupling.ce: { class: { warning: 2, error: 5 } }
            only_rules: [coupling.cbo, coupling.ce]
            YAML);
        $this->guard(1);
        $this->write('src/Other.php', '<?php namespace App\Access; class Guard { public \Vendor\Base $base; }');
        $payload = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json', '--workers' => '0', '--no-cache' => true], Command::SUCCESS);
        self::assertIsList($payload['violations']);
        $rows = array_filter($payload['violations'], static fn(array $row): bool => $row['symbol'] === 'App\Access\Guard');
        self::assertEqualsCanonicalizing(['coupling.ce', 'coupling.ce', 'coupling.cbo', 'coupling.cbo'], array_column($rows, 'channel'));
        foreach ($rows as $row) {
            if ($row['channel'] === 'coupling.ce') {
                self::assertSame('Class depends on 2 classes (Ce: 2, threshold: 2)', $row['message']);
                self::assertStringStartsWith('The graph groups declarations by class name.', $row['recommendation']);
            } else {
                self::assertSame('CBO_APP: 1 distinct class (threshold: 1), framework excluded; unfiltered graph for this class name: 0 incoming (Ca), 2 outgoing (Ce), 1 outgoing framework target', $row['message']);
                self::assertStringStartsWith('Unfiltered graph. Top dependencies:', $row['recommendation']);
            }
            self::assertStringContainsString('Base', $row['recommendation']);
            self::assertStringContainsString('L1', $row['recommendation']);
        }
    }

    #[Test]
    public function itCapsOnePopularClassMoreStrictlyThanTheRest(): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.cbo: { class: { warning: 10, error: 10 } }\n  coupling.ce: { class: { threshold: 20 } }\nonly_rules: [coupling.cbo, coupling.ce]\n");
        $this->readers(30);
        $docblock = "/**\n * @qmx-ignore coupling.cbo -- every controller asks it\n * @qmx-threshold coupling.ce 6 -- it must stay a leaf\n */\n";

        $this->guard(5, $docblock);
        self::assertSame([], $this->findings(Command::SUCCESS));

        $this->guard(6, $docblock);
        self::assertSame(['coupling.ce App\Access\Guard'], array_keys($this->findings(2)));
    }

    #[Test]
    public function itKeepsTheCeilingOfEachDirectionApartInTheBaseline(): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.cbo: { class: { warning: 5, error: 90 } }\n  coupling.ce: { class: { warning: 5, error: 90 } }\nonly_rules: [coupling.cbo, coupling.ce]\n");
        $this->guard(5);
        $this->readers(3);
        $this->qmx(BaselineGenerateCommand::class, ['baseline' => 'baseline.json', 'paths' => ['src']], Command::SUCCESS);

        // One reader fewer, one dependency more: the sum stays, the outgoing part grows.
        $this->guard(6);
        unlink($this->root . '/src/Reader/R3.php');
        $findings = $this->findings(2, ['--baseline' => 'baseline.json']);

        self::assertSame(['coupling.ce App\Access\Guard'], array_keys(array_filter(
            $findings,
            static fn(array $finding): bool => $finding['severity'] === 'error',
        )));
    }

    #[Test]
    public function itJudgesANamespaceOnClassesSoThatSplittingANeighbourChangesNothing(): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.ce: { namespace: { warning: 4, error: 6 } }\nonly_rules: [coupling.ce]\n");
        $this->guard(4);
        $before = $this->findings(Command::SUCCESS);
        self::assertSame('Namespace depends on 4 classes outside it (Ce: 4, threshold: 4)', $before['coupling.ce App\Access']['message']);
        self::assertSame('Only declarations in this namespace contribute. Subnamespaces count as outside.', $before['coupling.ce App\Access']['recommendation']);

        for ($i = 1; $i <= 4; $i++) {
            unlink($this->root . "/src/Lib/L{$i}.php");
            $this->write("src/Lib/P{$i}/L{$i}.php", "<?php\n\nnamespace App\\Lib\\P{$i};\n\nclass L{$i} {}\n");
        }
        $this->write('src/Access/Guard.php', "<?php\n\nnamespace App\\Access;\n\nclass Guard { public function f(\\App\\Lib\\P1\\L1 \$a, \\App\\Lib\\P2\\L2 \$b, \\App\\Lib\\P3\\L3 \$c, \\App\\Lib\\P4\\L4 \$d): void {} }\n");
        self::assertSame($before, $this->findings(Command::SUCCESS));
    }

    #[Test]
    public function itKeepsTheOtherLevelOnWhenAnUpperLayerWritesOneLimit(): void
    {
        $this->write('base.yaml', "rules:\n  coupling.ce: { enabled: true }\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\nrules:\n  coupling.ce: { class: { threshold: 100 } }\nonly_rules: [coupling.ce]\n");
        $parameters = implode(', ', array_map(static fn(int $i): string => "\\Vendor\\V{$i} \$v{$i}", range(1, 40)));
        $this->write('src/Access/Guard.php', "<?php\n\nnamespace App\\Access;\n\nclass Guard { public function f({$parameters}): void {} }\n");

        self::assertSame(['coupling.ce App\Access'], array_keys($this->findings(Command::SUCCESS)));
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $expected
     */
    #[Test]
    #[TestWith(['disabled_rules: [coupling.ce]', [], []])]
    #[TestWith(['', ['--disable-rule' => ['coupling.ce']], []])]
    #[TestWith(['', ['--disable-rule' => ['coupling.ce:namespace']], ['coupling.ce App\\Access\\Guard']])]
    #[TestWith(['', ['--rule-opt' => ['coupling.ce:enabled=false']], []])]
    #[TestWith(['', [], ['coupling.ce App\\Access\\Guard', 'coupling.ce App\\Access']])]
    public function itLetsAnUpperLayerSwitchOffWhatALowerOneSwitchedOn(string $upper, array $options, array $expected): void
    {
        $this->write('base.yaml', "rules:\n  coupling.ce: { enabled: true, class: { threshold: 3 }, namespace: { threshold: 3 } }\n");
        $this->write('qmx.yaml', "imports: [base.yaml]\n{$upper}\n");
        $this->guard(3);

        self::assertSame($expected, self::efferent($this->findings(null, $options)));
    }

    /**
     * @param list<string> $ruleOptions
     * @param list<string> $expected
     */
    #[Test]
    #[TestWith([['coupling.ce:enabled=true'], 'coupling.ce', ['coupling.ce App\\Access\\Guard', 'coupling.ce App\\Access']])]
    #[TestWith([['coupling.ce:enabled=true'], 'coupling.ce:namespace', ['coupling.ce App\\Access']])]
    #[TestWith([['coupling.ce:namespace.threshold=40'], 'coupling.ce:namespace', ['coupling.ce App\\Access']])]
    #[TestWith([['coupling.ce:class.warning=15'], 'coupling.ce', ['coupling.ce App\\Access\\Guard']])]
    public function itIsSwitchedOnAndSelectedByLevelFromTheCommandLine(array $ruleOptions, string $only, array $expected): void
    {
        $parameters = implode(', ', array_map(static fn(int $i): string => "\\Vendor\\V{$i} \$v{$i}", range(1, 40)));
        $this->write('src/Access/Guard.php', "<?php\n\nnamespace App\\Access;\n\nclass Guard { public function f({$parameters}): void {} }\n");

        self::assertSame($expected, array_keys($this->findings(null, ['--rule-opt' => $ruleOptions, '--only-rule' => [$only]])));
    }

    #[Test]
    public function itRefusesToSelectALevelNothingSwitchedOn(): void
    {
        $input = ['paths' => ['src'], '--format' => 'json', '--only-rule' => ['coupling.ce:namespace'], '--rule-opt' => ['coupling.ce:class.threshold=3']];
        $error = $this->qmx(CheckCommand::class, $input, 3)['error'];

        self::assertIsString($error);
        self::assertStringContainsString('level namespace of "coupling.ce" is inactive by default', $error);
    }

    /** A cap below the configured limit guards the class, and the audit says so. */
    #[Test]
    public function itCallsAStricterInlineCapAGuardUnlessTheRuleIsLeftOut(): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.ce: { class: { threshold: 20 } }\n");
        $this->guard(5, "/**\n * @qmx-threshold coupling.ce 6 -- it must stay a leaf\n */\n");
        $audit = fn(array $options, int $exit): array => array_column(
            (array) $this->qmx(DirectivesCommand::class, $options + ['paths' => ['src'], '--format' => 'json'], $exit)['directives'],
            'effect',
        );

        self::assertSame(['guard'], $audit([], 0));
        self::assertSame(['unmeasured'], $audit(['--disable-rule' => ['coupling.ce']], 0));
    }

    #[Test]
    #[TestWith(['warning'])]
    #[TestWith(['error'])]
    #[TestWith(['threshold'])]
    public function itRefusesALimitWithoutALevelAndNamesTheLevels(string $key): void
    {
        $this->write('qmx.yaml', "rules:\n  coupling.ce: { {$key}: 20 }\n");
        $error = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json'], 3)['error'];
        self::assertIsString($error);
        self::assertStringContainsString("\"rules.coupling.ce.{$key}\"", $error);
        self::assertStringContainsString('Accepted keys: class, namespace, enabled', $error);

        unlink($this->root . '/qmx.yaml');
        $error = $this->qmx(CheckCommand::class, ['paths' => ['src'], '--format' => 'json', '--rule-opt' => ["coupling.ce:{$key}=20"]], 3)['error'];
        self::assertIsString($error);
        self::assertStringContainsString('Options here: class, enabled, namespace', $error);
    }

    #[Test]
    public function itStaysSilentUntilItIsAskedFor(): void
    {
        $this->guard(8);
        $this->write('qmx.yaml', "disabled_rules: [coupling.instability]\n");

        self::assertSame([], self::efferent($this->findings(null)));
    }

    /**
     * @param array<string, array<string, mixed>> $findings
     *
     * @return list<string>
     */
    private static function efferent(array $findings): array
    {
        return array_values(array_filter(array_keys($findings), static fn(string $key): bool => str_starts_with($key, 'coupling.ce ')));
    }

    private function guard(int $dependencies, string $docblock = ''): void
    {
        $parameters = implode(', ', array_map(static fn(int $i): string => "\\App\\Lib\\L{$i} \$l{$i}", range(1, $dependencies)));
        $this->write('src/Access/Guard.php', "<?php\n\nnamespace App\\Access;\n\n{$docblock}class Guard { public function f({$parameters}): void {} }\n");
    }

    private function readers(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->write("src/Reader/R{$i}.php", "<?php\n\nnamespace App\\Reader;\n\nclass R{$i} { public function f(\\App\\Access\\Guard \$guard): void {} }\n");
        }
    }

    private function write(string $path, string $content): void
    {
        $file = $this->root . '/' . $path;
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0o755, true);
        }
        file_put_contents($file, $content);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, array<string, mixed>> findings by channel and symbol
     */
    private function findings(?int $exit, array $options = []): array
    {
        $payload = $this->qmx(CheckCommand::class, $options + ['paths' => ['src'], '--format' => 'json', '--workers' => '0', '--no-cache' => true], $exit);
        self::assertIsList($payload['violations'] ?? null);
        $findings = [];
        foreach ($payload['violations'] as $violation) {
            self::assertIsArray($violation);
            $findings[$violation['channel'] . ' ' . $violation['symbol']] = $violation;
        }

        return $findings;
    }

    /**
     * @param class-string<Command> $command
     * @param array<string, mixed> $input
     *
     * @return array<mixed>
     */
    private function qmx(string $command, array $input, ?int $exit): array
    {
        $service = (new ContainerFactory())->create()->get($command);
        self::assertInstanceOf(Command::class, $service);
        $tester = new CommandTester($service);
        $previous = (string) getcwd();
        chdir($this->root);
        try {
            $tester->execute($input, ['capture_stderr_separately' => true]);
        } finally {
            chdir($previous);
        }
        if ($exit !== null) {
            self::assertSame($exit, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        }

        return \in_array($input['--format'] ?? null, ['json', 'suppressed'], true) ? (array) json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR) : ['display' => $tester->getDisplay(), 'stderr' => $tester->getErrorOutput()];
    }
}
