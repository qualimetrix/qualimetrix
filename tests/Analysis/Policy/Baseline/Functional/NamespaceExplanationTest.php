<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Functional;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Baseline\Explanation\BaselineExplainCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\TempDirectory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

#[\PHPUnit\Framework\Attributes\CoversClass(BaselineExplainCommand::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\Qualimetrix\Analysis\Policy\Baseline\Explanation\BoundaryExplanationService::class)]
final class NamespaceExplanationTest extends TestCase
{
    private const string SUBJECT = 'ns:App\Billing';
    private const string POLICY = <<<'YAML'
        rules:
          coupling.ce:
            namespace:
              selection: all
              limits:
                'subtree:App': {warning: 1, error: 1}
                'exact:App\Billing': {warning: 2, error: 3}
          coupling.cbo:
            namespace: {enabled: true}
        YAML;
    private string $previous;
    private string $root;

    protected function setUp(): void
    {
        $previous = getcwd();
        self::assertNotFalse($previous);
        $this->previous = $previous;
        $this->root = TempDirectory::create('qmx-decision-');
        self::assertTrue(chdir($this->root));
        mkdir('src');
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents('qmx.yaml', "imports: [policy.yaml]\n");
        file_put_contents('policy.yaml', self::POLICY);
        file_put_contents('src/Price.php', '<?php namespace App; class Price {} class Tax {} class Rate {}');
        file_put_contents('src/Invoice.php', '<?php namespace App\Billing; class Invoice { public \App\Price $price; }');
    }

    protected function tearDown(): void
    {
        chdir($this->previous);
        TempDirectory::remove($this->root);
    }

    #[Test]
    public function itReportsTheImportedWinnerOnAQuietSubjectAndTheActualFirstGate(): void
    {
        $answer = $this->explain();
        self::assertSame(['coupling.cbo', 'coupling.ce', 'coupling.distance'], array_column($answer['decisions'], 'channel'));
        [$cbo, $ce, $distance] = $answer['decisions'];
        self::assertSame('own-classes', $cbo['gate']);
        self::assertFalse($cbo['applied']);
        self::assertSame('own-types', $distance['gate']);
        self::assertSame([1, 2, 3, 'below'], [$ce['value'], $ce['band']['warning'], $ce['band']['error'], $ce['evaluation']]);
        self::assertSame('exact:App\Billing', $ce['band']['selector']);
        self::assertSame('all', $ce['mode']);
        self::assertSame('default', $cbo['modeSource']['kind']);
        self::assertStringContainsString('policy.yaml', $ce['next']['source']['name']);
        self::assertSame('file', $ce['next']['source']['kind']);
        self::assertSame('qmx.yaml', $ce['next']['source']['imported_by']['name']);
        self::assertSame('qmx man', $answer['manual']);
        self::assertSame([], $this->violations());
        $text = $this->command(BaselineExplainCommand::class, ['subject' => self::SUBJECT, '--channel' => 'coupling.ce']);
        self::assertStringContainsString('below warning', $text);
        self::assertStringContainsString('policy.yaml', $text);
        self::assertStringNotContainsString('coupling.cbo', $text);
        $limited = $this->explain(['--channel' => 'coupling.ce']);
        self::assertSame([$ce], $limited['decisions']);
        self::assertSame(['coupling.ce'], array_column($limited['boundaries'], 'channel'));
        self::assertSame('decision', $limited['boundaries'][0]['configuredThreshold']['state']);
        self::assertSame([], $this->explain(['--channel' => 'complexity.ccn'])['decisions']);
        file_put_contents('qmx.yaml', "rules:\n  coupling.ce:\n    namespace: {threshold: 2}\n");
        $equal = $this->explain(['--channel' => 'coupling.ce'])['decisions'][0];
        self::assertSame('error', $equal['next']['axis']);
        self::assertSame(2, $equal['next']['value']);
    }

    #[Test]
    public function itExplainsOutsideBeforeAdmissionAndPreservesPublicationFilters(): void
    {
        file_put_contents('policy.yaml', <<<'YAML'
            rules:
              coupling.ce:
                namespace: &policy
                  selection: named
                  threshold: 1
                  limits:
                    'exact:App': {warning: 2, error: 3}
                    'exact:App\Billing': {warning: 4, error: 5}
              coupling.cbo:
                namespace: *policy
            YAML);
        file_put_contents('qmx.yaml', <<<'YAML'
            imports: [policy.yaml]
            rules:
              coupling.ce:
                namespace: &remove
                  limits:
                    'exact:App\Billing': false
              coupling.cbo:
                namespace: *remove
            YAML);
        [$cbo, $ce, $distance] = $this->explain()['decisions'];
        self::assertArrayNotHasKey('mode', $distance);
        foreach ([$ce, $cbo] as $row) {
            self::assertSame('outside', $row['selection']);
            self::assertSame('no-matching-limit', $row['cause']);
            self::assertSame('not-judged', $row['eligibility']);
            self::assertSame('named', $row['mode']);
            self::assertSame('qmx.yaml', $row['modeSource']['imported_by']['name']);
            self::assertSame('exact:App\Billing', $row['removed'][0]['selector']);
            self::assertSame('qmx.yaml', $row['removed'][0]['source']['name']);
            self::assertTrue($row['fallbackIgnored']);
            self::assertSame(1, $row['band']['warning']);
            self::assertFalse($row['applied']);
            foreach (['reason', 'gate', 'evaluation', 'next', 'disposition'] as $field) {
                self::assertNull($row[$field]);
            }
        }
        $args = ['subject' => self::SUBJECT, '--channel' => 'coupling.ce'];
        $text = $this->command(BaselineExplainCommand::class, $args);
        foreach (['outside — no-matching-limit', 'named (', 'policy.yaml', 'exact:App\Billing', 'ignored:       fallback warning=1'] as $fragment) {
            self::assertStringContainsString($fragment, $text);
        }
        $all = $this->explain([...$args, '--rule-opt' => ['coupling.ce:namespace.selection=all']])['decisions'][0];
        self::assertSame('all', $all['mode']);
        self::assertStringContainsString('--rule-opt', $all['modeSource']['name']);
        self::assertFalse($all['fallbackIgnored']);
        self::assertSame('error', $all['evaluation']);
        $filtered = $this->explain([...$args, '--only-rule' => ['coupling.cbo']])['decisions'][0];
        self::assertSame('filtered', $filtered['selection']);
        self::assertNotSame('no-matching-limit', $filtered['cause']);
        file_put_contents('qmx.yaml', "\n    enabled: false\n", \FILE_APPEND);
        self::assertSame('disabled', $this->explain(['--channel' => 'coupling.cbo'])['decisions'][0]['selection']);
    }

    #[Test]
    public function itKeepsImportedSourcesOnOneTextLineAndPreservesTheirJsonNames(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows forbids line feeds in file names.');
        }
        $name = "remove\nsecond.yaml";
        file_put_contents('policy.yaml', str_replace('selection: all', 'selection: named', self::POLICY));
        file_put_contents($name, "imports: [policy.yaml]\nrules:\n  coupling.ce:\n    namespace:\n      limits:\n        'exact:App\\Billing': false\n");
        file_put_contents('qmx.yaml', 'imports: ["remove\nsecond.yaml"]');
        $args = ['subject' => self::SUBJECT, '--channel' => 'coupling.ce'];
        $row = $this->explain($args)['decisions'][0];
        self::assertSame($name, $row['modeSource']['imported_by']['name']);
        self::assertSame($name, $row['removed'][0]['source']['name']);

        $text = $this->command(BaselineExplainCommand::class, $args);
        self::assertStringNotContainsString($name, $text);
        foreach (['mode:', 'removed:', 'applied:'] as $label) {
            self::assertMatchesRegularExpression('/' . $label . '.*' . preg_quote('remove\nsecond.yaml', '/') . '/', $text);
        }
        file_put_contents($name, "imports: [policy.yaml]\nrules:\n  coupling.ce:\n    namespace: {enabled: false}\n");
        $disabled = $this->command(BaselineExplainCommand::class, $args);
        self::assertStringNotContainsString($name, $disabled);
        self::assertMatchesRegularExpression('/selection:.*disabled.*' . preg_quote('remove\nsecond.yaml', '/') . '/', $disabled);
    }

    #[Test]
    public function itUsesTheSurvivingSubtreeThenTheRestoredNamedPairBeforeTheSizeGate(): void
    {
        file_put_contents('policy.yaml', strtr(self::POLICY, [
            'coupling.ce' => 'coupling.cbo',
            'coupling.cbo' => 'coupling.ce',
            'selection: all' => 'selection: named',
        ]));
        file_put_contents('remove.yaml', "imports: [policy.yaml]\nrules:\n  coupling.cbo:\n    namespace:\n      limits:\n        'exact:App\\Billing': false\n");
        file_put_contents('qmx.yaml', "imports: [remove.yaml]\n");
        $args = ['--channel' => 'coupling.cbo', 'paths' => ['src/Invoice.php']];
        $row = $this->explain($args)['decisions'][0];
        self::assertSame('selected', $row['selection']);
        self::assertSame('subtree:App', $row['band']['selector']);
        self::assertSame('own-classes', $row['gate']);
        self::assertSame('qmx.yaml', $row['removed'][0]['source']['imported_by']['name']);
        file_put_contents('qmx.yaml', "rules:\n  coupling.cbo:\n    namespace:\n      limits:\n        'exact:App\\Billing': {warning: 6, error: 7}\n", \FILE_APPEND);
        $restored = $this->explain($args)['decisions'][0];
        self::assertSame([], $restored['removed']);
        self::assertSame('exact:App\Billing', $restored['band']['selector']);
        self::assertSame(6, $restored['band']['warning']);
        self::assertSame('own-classes', $restored['gate']);
    }

    #[Test]
    public function itTracksReplacementAxesShorthandAndDisabledLevels(): void
    {
        file_put_contents('qmx.yaml', "imports: [policy.yaml]\nrules:\n  coupling.ce:\n    namespace:\n      selection: all\n      limits:\n        'exact:App\\Billing': {warning: 1, error: 4}\n");
        $ce = $this->explain(['--channel' => 'coupling.ce'])['decisions'][0];
        self::assertSame('warning', $ce['evaluation']);
        self::assertSame(4, $ce['next']['value']);
        self::assertStringNotContainsString('policy.yaml', $ce['band']['warningSource']['name']);
        self::assertStringContainsString('qmx.yaml', $ce['band']['errorSource']['name']);
        self::assertSame('warning', $this->violations()[0]['severity']);
        file_put_contents('qmx.yaml', "imports: [policy.yaml]\n");
        file_put_contents('policy.yaml', "rules:\n  coupling.cbo: {threshold: 5}\n  coupling.ce:\n    namespace: {warning: 4, enabled: false}\n");
        $answer = $this->explain(['--rule-opt' => ['coupling.cbo:namespace.error=7']]);
        [$cbo, $ce] = $answer['decisions'];
        self::assertSame('disabled', $ce['selection']);
        self::assertSame(1, $ce['value']);
        self::assertStringContainsString('policy.yaml', $ce['band']['warningSource']['name']);
        self::assertSame('default', $ce['band']['errorSource']['kind']);
        self::assertStringContainsString('policy.yaml', $cbo['band']['warningSource']['name']);
        self::assertStringContainsString('--rule-opt', $cbo['band']['errorSource']['name']);
        self::assertSame([5, 7], [$cbo['band']['warning'], $cbo['band']['error']]);
    }

    #[Test]
    public function itSeparatesSuppressedBreachesFromClassOnlySelection(): void
    {
        $rule = "rules:\n  coupling.ce:\n    class: {enabled: true}\n    namespace: {threshold: 1}\n";
        foreach ([
            $rule . "    suppress_namespaces: [{exact: 'App\\Billing'}]\n",
            $rule . "suppress_namespaces: [{exact: 'App\\Billing'}]\n",
        ] as $config) {
            file_put_contents('qmx.yaml', $config);
            $ce = $this->explain(['--channel' => 'coupling.ce'])['decisions'][0];
            self::assertSame('error', $ce['evaluation']);
            self::assertSame('suppressed', $ce['disposition']);
            self::assertNotEmpty($ce['exclusion']);
            self::assertSame([], $this->violations());
            $filtered = $this->explain(['--channel' => 'coupling.ce', '--only-rule' => ['coupling.ce:class']])['decisions'][0];
            self::assertSame('filtered', $filtered['selection']);
            self::assertNotEmpty($filtered['cause']);
            self::assertNull($filtered['evaluation']);
            self::assertNull($filtered['exclusion']);
        }
    }

    #[Test]
    public function itKeepsZeroAndDistinguishesTheParentAndTheDistanceSelector(): void
    {
        file_put_contents('qmx.yaml', "rules:\n  coupling.ce: {enabled: true}\n  coupling.distance:\n    min_type_count: 1\n    threshold: 0\n    include_namespaces: [{exact: 'App\\Billing'}]\n");
        $distance = $this->explain(['--channel' => 'coupling.distance'])['decisions'][0];
        self::assertSame(0.0, $distance['value']);
        self::assertSame('error', $distance['evaluation']);
        self::assertSame('live', $distance['disposition']);
        self::assertSame(0, $this->violations()[0]['metricValue']);
        $other = $this->explain(['subject' => 'ns:App']);
        self::assertSame(0, $other['decisions'][1]['value']);
        self::assertSame('namespace-selected', $other['decisions'][2]['gate']);
        file_put_contents('src/Sub.php', '<?php namespace App\Empty\Sub; class Sub {}');
        $empty = $this->explain(['subject' => 'ns:App\Empty', '--channel' => 'coupling.ce']);
        self::assertSame('own-types', $empty['decisions'][0]['gate']);
        self::assertFalse($empty['decisions'][0]['applied']);
    }

    #[Test]
    public function itComparesActualDebtAndWithholdsConclusionsWhenASiblingFails(): void
    {
        file_put_contents('qmx.yaml', "rules:\n  coupling.ce:\n    namespace: {threshold: 1}\n  coupling.cbo:\n    namespace: {min_class_count: 2}\n  coupling.distance: {threshold: 0, min_type_count: 1}\n");
        $this->command(BaselineGenerateCommand::class, ['baseline' => 'debt.json']);
        $before = file_get_contents('debt.json');
        $args = ['--baseline' => 'debt.json'];
        $answer = $this->explain($args);
        self::assertSame('accepted', $answer['decisions'][1]['disposition']);
        self::assertSame('accepted', $answer['decisions'][2]['disposition']);
        self::assertSame([], $this->violations($args));
        file_put_contents('src/Extra.php', '<?php namespace App\Billing; class Extra { public \App\Tax $tax; public \App\Rate $rate; }');
        $worse = $this->explain($args)['decisions'][1];
        self::assertSame([3, 'worsened', 'live'], [$worse['value'], $worse['baselineVerdict'], $worse['disposition']]);
        self::assertContains('worsened', array_column($this->violations($args), 'baselineVerdict'));
        file_put_contents('src/Extra.php', '<?php namespace App\Billing; class Extra {');
        $partial = $this->explain($args, 4);
        self::assertSame('incomplete', $partial['status']);
        self::assertSame('partial', $partial['decisions'][0]['eligibility']);
        self::assertSame('own-classes', $partial['decisions'][0]['gate']);
        $ce = $partial['decisions'][1];
        self::assertSame([1, null, null, null], [$ce['value'], $ce['evaluation'], $ce['next'], $ce['disposition']]);
        self::assertSame(['not-compared', 'analysis-incomplete'], [$ce['baselineVerdict'], $ce['baselineReason']]);
        self::assertStringNotContainsString($this->root, $partial['reasons'][0]['message']);
        self::assertStringNotContainsString($this->root, $this->command(BaselineExplainCommand::class, ['subject' => self::SUBJECT, ...$args], 4));
        self::assertSame('src/Extra.php', $partial['reasons'][0]['path']);
        $failed = $this->explain(['paths' => ['src/Extra.php'], ...$args], 4);
        self::assertSame(0, $failed['analyzedFiles']);
        self::assertNull($failed['decisions'][1]['value']);
        self::assertSame('not-compared', $failed['decisions'][1]['baselineVerdict']);
        self::assertSame('analysis-incomplete', $failed['decisions'][1]['baselineReason']);
        self::assertSame('not-measured', $failed['boundaries'][1]['current']['state']);
        self::assertSame($before, file_get_contents('debt.json'));
    }

    #[Test]
    public function itNamesAnIntentionallyEmptyOrNarrowedScope(): void
    {
        $narrow = $this->explain(['paths' => ['src/Invoice.php']]);
        self::assertSame(['src/Invoice.php'], $narrow['scope']);
        self::assertSame('narrowed', $narrow['projectScope']);
        self::assertTrue($narrow['complete']);
        file_put_contents('qmx.yaml', "paths: [src]\nexclude: [{subtree: src}]\n");
        $answer = $this->explain();
        self::assertSame('empty', $answer['status']);
        self::assertSame([], $answer['boundaries']);
        self::assertSame([], $answer['decisions']);
    }

    #[Test]
    public function itDoesNotRoundDistanceAtTheComparisonBoundary(): void
    {
        file_put_contents('qmx.yaml', "rules:\n  coupling.distance: {max_distance_warning: 0.33333333333333337, max_distance_error: 0.9}\n");
        file_put_contents('src/Types.php', '<?php namespace App\Billing; interface One {} class Two {}');
        $previous = ini_set('serialize_precision', '3');
        self::assertNotFalse($previous);
        try {
            $options = ['--channel' => 'coupling.distance'];
            $row = $this->explain($options)['decisions'][0];
            self::assertSame('below', $row['evaluation']);
            self::assertSame(0.33333333333333337, $row['next']['value']);
            $text = $this->command(BaselineExplainCommand::class, ['subject' => self::SUBJECT, ...$options]);
            self::assertStringContainsString('warning at 0.33333333333333337', $text);
            self::assertSame('3', \ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    #[Test]
    public function itPreservesInvalidSelectorBytesAndGenuineReplacementCharacters(): void
    {
        foreach (["\xFF" => '%FF', "\xFE" => '%FE', "\u{FFFD}" => "\u{FFFD}"] as $byte => $escaped) {
            file_put_contents('src/Bytes.php', '<?php namespace A' . $byte . '; class Sample { public \App\Price $price; }');
            $row = $this->explain([
                'subject' => 'ns:A' . $escaped,
                '--channel' => 'coupling.distance',
                '--rule-opt' => ['coupling.distance:min-type-count=1', 'coupling.distance:include-namespaces=exact:A' . $byte],
            ]);
            self::assertTrue($row['decisions'][0]['applied']);
            self::assertSame(['exact:A' . $escaped], $row['decisions'][0]['band']['includeNamespaces']);
            self::assertSame($escaped === $byte ? 0 : 1, $row['invalidUtf8Replaced'] ?? 0);
        }
    }

    #[Test]
    public function itNamesTheActualFirstMatchAndTheRuleChannelSelector(): void
    {
        $rule = "rules:\n  coupling.ce:\n    namespace: {threshold: 1}\n";
        file_put_contents('src/Other.php', '<?php namespace App\Other; class Other { public \App\Tax $tax; }');
        foreach ([
            "suppress_namespaces: [{exact: 'App\\Billing'}, {subtree: App}]" => 'namespace-exclusion: exact:App\Billing',
            "suppress_namespaces: [{subtree: App}, {exact: 'App\\Billing'}]" => 'namespace-exclusion: subtree:App',
            "    suppress_namespaces: [{exact: 'App\\Billing'}]" => 'rule: suppress_namespaces: exact:App\Billing',
            "    suppress_namespace_channels:\n      coupling.ce:namespace: [{exact: 'App\\Billing'}]" => 'rule: suppress_namespace_channels: coupling.ce:namespace exact:App\Billing',
        ] as $suffix => $expected) {
            file_put_contents('qmx.yaml', $rule . $suffix . "\n");
            $args = ['--channel' => 'coupling.ce'];
            self::assertSame($expected, $this->explain($args)['decisions'][0]['exclusion']);
            $other = $this->explain(['subject' => 'ns:App\Other', ...$args]);
            self::assertSame(str_contains($suffix, 'subtree') ? 'namespace-exclusion: subtree:App' : null, $other['decisions'][0]['exclusion']);
            self::assertSame([], $this->violations());
        }
        file_put_contents('qmx.yaml', $rule);
        self::assertNull($this->explain(['--channel' => 'coupling.ce'])['decisions'][0]['exclusion']);
    }

    #[Test]
    public function itSuggestsOnlyConfirmedLiteralSpellings(): void
    {
        $raw = 'declaration:class:App\A@src/A%20.php';
        $canonical = 'declaration:class:App\A@src/A%2520.php';
        file_put_contents('src/A%20.php', '<?php namespace App; class A {}');
        self::assertSame('current', $this->explain(['subject' => $canonical])['status']);
        self::assertStringContainsString('Canonical spelling: ' . $canonical, $this->explain(['subject' => $raw], 3)['error']);
        unlink('src/A%20.php');
        self::assertStringNotContainsString('Canonical spelling:', $this->explain(['subject' => $raw], 3)['error']);
    }

    #[Test]
    public function itFindsDeclarationsWithLiteralPathSeparatorsAndSyntheticMembers(): void
    {
        file_put_contents('src/A@b#1%:c.php', '<?php namespace App; class A { function f() { return fn() => 1; } }');
        foreach (['class:App\A', 'callable:App\A::f', 'func:App::A::f::{closure#1}'] as $logical) {
            $subject = 'declaration:' . $logical . '@src/A@b%231%25:c.php';
            self::assertSame('current', $this->explain(['subject' => $subject])['status']);
        }
    }

    #[Test]
    public function itRejectsImpossibleNamesAndPathsIndependentlyOfCoverage(): void
    {
        $invalid = ['ns:App::bad', 'file:/tmp/A.php', 'declaration:class:App\A@../A.php', 'file:src/../A.php',
            'class:App\\\\A', 'func:App::bad::name', 'callable:App\A::', 'declaration:class:A@a.php#01'];
        foreach ([4, 0] as $exit) {
            file_put_contents('src/Broken.php', '<?php class Broken {');
            if ($exit === 0) {
                file_put_contents('qmx.yaml', "paths: [src]\nexclude: [{subtree: src}]\n");
            }
            foreach ($invalid as $key) {
                $this->explain(['subject' => $key], 3);
                $this->explain(['subject' => $key, '--channel' => 'coupling.ce'], 3);
            }
            foreach (['class:A%FF', 'file:a@b#c%25:d', 'ns:', 'func::foo', 'func:App::foo::{closure#1}',
                'callable:App\A::x::get', 'declaration:callable:App\{anonymous#0}::run@a@b%23c%25:d.php#1',
                'declaration:func::foo@src/@%FF:%23.php', 'declaration:func:App::A::f::{closure#1}@src/A.php'] as $key) {
                $this->explain(['subject' => $key], $exit);
            }
        }
    }

    #[Test]
    public function itRetainsOnlyTheMatchingInertRowForImpossiblePathsAndNames(): void
    {
        $this->command(BaselineGenerateCommand::class, ['baseline' => 'debt.json']);
        $debt = json_decode((string) file_get_contents('debt.json'), true, flags: \JSON_THROW_ON_ERROR);
        $keys = ['file:/tmp/A.php', 'declaration:class:App\A@../A.php', 'ns:App::bad'];
        $debt['entries'] = array_fill_keys($keys, [['channel' => 'retired.rule', 'magnitudes' => [1]]]);
        file_put_contents('debt.json', json_encode($debt, \JSON_THROW_ON_ERROR));
        $selectors = [];
        foreach (['baseline-only' => 0, 'incomplete' => 4, 'empty' => 0] as $status => $exit) {
            if ($status === 'incomplete') {
                file_put_contents('src/Broken.php', '<?php class Broken {');
            } elseif ($status === 'empty') {
                file_put_contents('qmx.yaml', "paths: [src]\nexclude: [{subtree: src}]\n");
            }
            foreach ($keys as $key) {
                $args = ['subject' => $key, '--baseline' => 'debt.json'];
                foreach ([$args, $args + ['--channel' => 'retired.rule']] as $query) {
                    $answer = $this->explain($query, $exit);
                    self::assertSame([$status, [], []], [$answer['status'], $answer['boundaries'], $answer['decisions']]);
                    self::assertSame(['retired.rule'], array_column($answer['unidentifiedEntries'], 'channel'));
                    $selector = $answer['unidentifiedEntries'][0]['selector'];
                    $selectors[$key] ??= $selector;
                    self::assertSame($selectors[$key], $selector);
                }
                $this->explain($args + ['--channel' => 'coupling.ce'], 3);
            }
        }
    }

    #[Test]
    public function itKeepsRawAndIdentifiedInertSelectorsEvenOnEmptyOrPartialRuns(): void
    {
        $this->command(BaselineGenerateCommand::class, ['baseline' => 'debt.json']);
        $debt = json_decode((string) file_get_contents('debt.json'), true, flags: \JSON_THROW_ON_ERROR);
        $debt['entries'] = [
            'bogus' => [['channel' => 'retired.rule', 'occurrence' => '', 'magnitudes' => [1]]],
            'project:extra' => [['channel' => 'renamed.channel', 'magnitudes' => [1]]],
            self::SUBJECT => [['channel' => 'retired.rule', 'occurrence' => '', 'magnitudes' => [1]]],
        ];
        file_put_contents('debt.json', json_encode($debt, \JSON_THROW_ON_ERROR));
        $base = ['--baseline' => 'debt.json'];
        self::assertSame('retired.rule', $this->explain([...$base, '--channel' => 'retired.rule'])['unidentifiedEntries'][0]['channel']);
        file_put_contents('src/Broken.php', '<?php class Broken {');
        self::assertSame('incomplete', $this->explain(['subject' => 'ns:Unknown'], 4)['status']);
        foreach ([4 => 'incomplete', 0 => 'empty'] as $exit => $status) {
            if ($exit === 0) {
                file_put_contents('qmx.yaml', "paths: [src]\nexclude: [{subtree: src}]\n");
            }
            foreach (['ns:A%ZZ', 'file:', 'callable:App', 'declaration:class:App@File.php#0', 'declaration:ns:App@File.php'] as $bad) {
                $this->explain(['subject' => $bad], 3);
            }
            foreach (['ns:', 'project:', 'func::global', 'func:App::f', 'declaration:class:App@File%231.php#2'] as $valid) {
                self::assertSame($status, $this->explain(['subject' => $valid], $exit)['status']);
            }
            foreach (['bogus' => 'retired.rule', 'project:extra' => 'renamed.channel'] as $subject => $channel) {
                $args = ['subject' => $subject, ...$base];
                $answer = $this->explain($args, $exit);
                self::assertSame($status, $answer['status']);
                self::assertSame([], $answer['boundaries']);
                self::assertSame([], $answer['decisions']);
                $entries = $answer['unidentifiedEntries'];
                self::assertSame([$channel], array_column($entries, 'channel'));
                self::assertSame($entries, $this->explain([...$args, '--channel' => $channel], $exit)['unidentifiedEntries']);
                self::assertStringContainsString($entries[0]['selector'], $this->command(BaselineExplainCommand::class, $args, $exit));
                $this->explain([...$args, '--channel' => 'coupling.ce'], 3);
                $this->explain(['subject' => $subject], 3);
            }
        }
    }

    #[Test]
    public function itSeparatesRecordedSuppressModeFromActualAcceptance(): void
    {
        file_put_contents('qmx.yaml', "rules:\n  coupling.ce:\n    namespace: {threshold: 1}\n");
        $this->command(BaselineGenerateCommand::class, ['baseline' => 'debt.json']);
        $debt = json_decode((string) file_get_contents('debt.json'), true, flags: \JSON_THROW_ON_ERROR);
        $debt['entries'][self::SUBJECT][0]['mode'] = 'suppress';
        file_put_contents('debt.json', json_encode($debt, \JSON_THROW_ON_ERROR));
        $args = ['subject' => self::SUBJECT, '--channel' => 'coupling.ce', '--baseline' => 'debt.json'];
        self::assertStringContainsString('mode: suppress, accepted', $this->command(BaselineExplainCommand::class, $args));
        $narrow = $this->command(BaselineExplainCommand::class, [...$args, 'paths' => ['src/Invoice.php']]);
        self::assertStringContainsString('recorded 1 (mode: suppress) (not compared)', $narrow);
        file_put_contents('src/Broken.php', '<?php class Broken {');
        $partial = $this->command(BaselineExplainCommand::class, $args, 4);
        self::assertStringContainsString('recorded 1 (mode: suppress) (not compared: analysis incomplete)', $partial);
        unlink('src/Broken.php');
        unlink('src/Invoice.php');
        $absent = $this->explain($args);
        self::assertSame('baseline-only', $absent['status']);
        self::assertSame('subject-absent', $absent['decisions'][0]['reason']);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function explain(array $options = [], int $exit = 0): array
    {
        $output = $this->command(BaselineExplainCommand::class, ['subject' => self::SUBJECT, '--format' => 'json', ...$options], $exit);

        return json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<array<string, mixed>>
     */
    private function violations(array $options = []): array
    {
        $output = $this->command(CheckCommand::class, ['--format' => 'json', '--fail-on' => 'none', ...$options]);

        return array_values(array_filter(json_decode($output, true, flags: \JSON_THROW_ON_ERROR)['violations'], static fn(array $row): bool => $row['subject'] === self::SUBJECT));
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $options
     */
    private function command(string $class, array $options, int $exit = 0): string
    {
        $command = (new ContainerFactory())->create()->get($class);
        self::assertInstanceOf(Command::class, $command);
        $tester = new CommandTester($command);
        $tester->execute(['--workers' => '0', '--no-cache' => true, ...$options], [
            'verbosity' => OutputInterface::VERBOSITY_QUIET,
            'capture_stderr_separately' => true,
        ]);
        self::assertSame($exit, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());

        return $tester->getDisplay();
    }
}
