<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(CheckCommand::class)]
final class ConflictingHeadersTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-headers-' . bin2hex(random_bytes(6));
        foreach (['lib', 'src', 'plain', 'vendor/composer', 'vendor/vend/orm/src'] as $directory) {
            mkdir("$this->root/$directory", 0o700, true);
        }
        file_put_contents("$this->root/composer.json", '{"autoload":{"psr-4":{"Sample\\\\":"src/"}}}');
        file_put_contents("$this->root/vendor/composer/installed.json", <<<'JSON'
            {"packages":[{"name":"vend/orm","install-path":"../vend/orm","autoload":{"psr-4":{"Vend\\Orm\\":"src/"}}}]}
            JSON);
        file_put_contents("$this->root/vendor/vend/orm/src/Bridge.php", '<?php namespace Vend\Orm; class Bridge extends \IntlDateFormatter {}');
        file_put_contents("$this->root/lib/Facts.php", '<?php interface Marked {} interface Trusted {} class Always implements Marked {} class Other {}');
        file_put_contents("$this->root/lib/B.php", '<?php namespace Billing; class B {}');
        file_put_contents("$this->root/lib/O.php", '<?php namespace Orders; class O implements \Trusted {}');
        file_put_contents("$this->root/src/O.php", '<?php namespace Orders; class O {}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    #[TestWith(['parent'])]
    #[TestWith(['trait'])]
    public function itSettlesAnEarlierBridgeThroughObservedInstalledChains(string $shape): void
    {
        unlink("$this->root/lib/O.php");
        file_put_contents("$this->root/plain/A.php", '<?php namespace App; class A extends \Vend\Orm\Bridge {public function __toString():string{return "";}}');
        file_put_contents("$this->root/lib/B.php", '<?php namespace App; class B {public \Vend\Orm\Bridge $p; public function __toString():string{return "";}}');
        file_put_contents("$this->root/lib/Facts.php", '<?php namespace App; trait Marked {public function __toString():string{return "";}}');
        $package = "$this->root/vendor/vend/orm/src";
        $type = $shape === 'parent' ? 'class' : 'trait';
        foreach (['Bridge' => 'OuterLink', 'OuterLink' => 'InnerLink', 'InnerLink' => 'Base'] as $name => $target) {
            $kind = $name === 'Bridge' ? 'class' : $type;
            $body = $shape === 'parent' ? "extends $target {}" : "{use $target;}";
            file_put_contents("$package/$name.php", "<?php namespace Vend\\Orm; $kind $name $body");
        }
        foreach (['Marked', 'mArked'] as $spelling) {
            file_put_contents("$package/Base.php", "<?php namespace Vend\\Orm; $type Base {use \\App\\$spelling;}");
            foreach (['lib, plain', 'plain, lib'] as $paths) {
                foreach (['first', 'other'] as $allowed) {
                    $template = $allowed === 'other' ? "    - {name: 'region-{m}', patterns: ['Missing\\{m}\\**']}" : '';
                    file_put_contents("$this->root/qmx.yaml", <<<YAML
                        paths: [$paths]
                        architecture:
                          layers:
                            - {name: first, extends: ['\\Stringable'], pending: true}
                        $template
                            - {name: other, patterns: ['**']}
                          required_roots: {plain: [$allowed]}
                        YAML);
                    $answer = $this->runCheck($allowed === 'first' ? 2 : 0);
                    self::assertCount($allowed === 'first' ? 1 : 0, $answer['breaches']);
                }
            }
        }
    }

    #[Test]
    #[TestWith(['class', 'extends'])]
    #[TestWith(['trait', 'implements'])]
    public function itSettlesOnlyTheRelationSupportedByANormalizedMethod(string $type, string $kind): void
    {
        unlink("$this->root/lib/O.php");
        file_put_contents("$this->root/plain/P.php", $type === 'class'
            ? '<?php class Invoice extends \Vend\Orm\Bridge {}'
            : '<?php trait Invoice {use \Vend\Orm\Bridge;}');
        file_put_contents("$this->root/lib/Facts.php", '<?php trait Marked {public function __toString():string{return "";}} interface Always extends Stringable {} class Other {} interface Trusted {}');
        foreach (['Marked', 'mArked'] as $name) {
            file_put_contents("$this->root/vendor/vend/orm/src/Bridge.php", "<?php namespace Vend\\Orm; $type Bridge {use \\$name; use \\Absent;}");
            $this->check('plain, lib, src', 0, 'other', 0, criterion: 'Stringable', kind: $kind);
            $this->check('plain, lib, src', 0, 'trusted', 2, 1, criterion: 'Stringable', kind: $kind);
            file_put_contents("$this->root/lib/O.php", '<?php namespace Orders; class O implements \Trusted {}');
            $this->check('lib, src, plain', 1, 'trusted', 2, 1, criterion: 'Stringable', kind: $kind);
            $this->check('lib, src, plain', 2, 'other', 0, criterion: 'Stringable', kind: $kind);
            unlink("$this->root/lib/O.php");
        }
    }

    #[Test]
    #[TestWith(['trait', 'Stringable'])]
    #[TestWith(['trait', 'Flag'])]
    #[TestWith(['interface', 'Stringable'])]
    #[TestWith(['interface', 'Flag'])]
    public function itProvesAbsenceAfterNormalizingAnInstalledMethodSource(string $kind, string $criterion): void
    {
        unlink("$this->root/lib/O.php");
        file_put_contents("$this->root/plain/P.php", '<?php class Invoice extends \Vend\Orm\Bridge {}');
        $interfaces = $criterion === 'Flag' ? 'interface Stringable extends Flag {} interface Flag {}' : '';
        file_put_contents("$this->root/lib/Facts.php", "<?php $kind Marked {} $interfaces class Other {} interface Trusted {} class Always implements Stringable {public function __toString():string{return '';}}");
        foreach (['Marked', 'mArked'] as $name) {
            $body = $kind === 'trait' ? "{use \\$name;}" : "implements \\$name {}";
            file_put_contents("$this->root/vendor/vend/orm/src/Bridge.php", "<?php namespace Vend\\Orm; class Bridge $body");
            $this->check('plain, lib, src', 0, 'other', 0, criterion: $criterion);
            $this->check('plain, lib, src', 0, 'trusted', 2, 1, criterion: $criterion);
            file_put_contents("$this->root/lib/O.php", '<?php namespace Orders; class O implements \Trusted {}');
            $this->check('lib, src, plain', 1, 'other', 0, criterion: $criterion);
            $this->check('lib, src, plain', 2, 'trusted', 2, 1, criterion: $criterion);
            unlink("$this->root/lib/O.php");
        }
    }

    #[Test]
    #[TestWith(["match: all, implements: ['\\Marked']"])]
    #[TestWith(["exclude: {implements: ['\\Marked']}"])]
    public function itUsesTheSameConditionalNamesForTemplateMembershipAndExclusion(string $condition): void
    {
        unlink("$this->root/lib/O.php");
        file_put_contents("$this->root/plain/P.php", '<?php namespace App; class Invoice {use \T {render as __toString;}}');
        file_put_contents("$this->root/lib/T.php", '<?php trait T {public function render():string {return "";}} interface Stringable extends Marked {}');
        file_put_contents("$this->root/qmx.yaml", <<<YAML
            paths: [plain, lib]
            architecture:
              layers:
                - {name: 'region-{m}', patterns: ['{m}\\**'], $condition}
                - {name: other, patterns: ['**']}
              required_roots: {plain: [other]}
            YAML);
        $answer = $this->runCheck(4);
        self::assertSame([], $answer['breaches']);
        self::assertStringContainsString('region-App, other', implode(' ', $answer['reasons']));
    }

    #[Test]
    public function itDoesNotSwitchTheSourceOfTraversableWhenAProjectedMethodAppearsOrDisappears(): void
    {
        unlink("$this->root/lib/O.php");
        file_put_contents("$this->root/plain/P.php", <<<'PHP'
            <?php
            class Invoice extends DOMNodeList {use T;}
            class DOMNodeList {use T; public function __toString():string{return "";}}
            class SimpleXMLElement {use T;}
            PHP);
        $yes = '<?php if (defined("YES")) {trait T {public function __toString():string{return "";}}}';
        $no = '<?php if (!defined("YES")) {trait T {}}';
        foreach ([[$yes, '<?php'], ['<?php', $no], [$yes, $no]] as [$left, $right]) {
            file_put_contents("$this->root/src/T.php", $left);
            file_put_contents("$this->root/lib/T.php", $right);
            foreach (['lib, src, plain', 'plain, src, lib'] as $paths) {
                $positive = $this->check($paths, 0, 'other', 2, 2, criterion: 'Traversable');
                $messages = implode(' ', array_column($positive['breaches'], 'message'));
                self::assertStringContainsString('DOMNodeList', $messages);
                self::assertStringContainsString('Invoice', $messages);
                $negative = $this->check($paths, 2, 'trusted', 2, 1, criterion: 'Traversable');
                self::assertStringContainsString('SimpleXMLElement', $negative['breaches'][0]['message']);
            }
        }
    }

    #[Test]
    #[TestWith(['Countable', 'Marked'])]
    #[TestWith(['cOUNTABLE', 'Marked'])]
    #[TestWith(['Countable', 'mArked'])]
    #[TestWith(['cOUNTABLE', 'mArked'])]
    public function itNormalizesEitherInstalledTargetBeforeReusingAnAnswer(string $builtin, string $project): void
    {
        unlink("$this->root/lib/O.php");
        file_put_contents("$this->root/plain/P.php", '<?php class Invoice extends \Vend\Orm\Bridge {}');
        file_put_contents("$this->root/vendor/vend/orm/src/Bridge.php", "<?php namespace Vend\\Orm; class Bridge implements \\$builtin, \\$project {public function count():int{return 0;}}");
        foreach (['lib, src, plain', 'plain, src, lib'] as $paths) {
            $this->check($paths, 0, 'trusted', 0);
            $this->check($paths, 0, 'other', 2, 1);
            file_put_contents("$this->root/lib/O.php", '<?php namespace Orders; class O implements \Trusted {}');
            $this->check($paths, 1, 'trusted', 0);
            $this->check($paths, 2, 'other', 2, 1);
            unlink("$this->root/lib/O.php");
        }
    }

    #[Test]
    public function itKeepsTheInstalledPhpParentWhenTheHeaderAboveItIsCut(): void
    {
        file_put_contents("$this->root/plain/P.php", '<?php class Invoice extends \Vend\Orm\Bridge {}');
        file_put_contents("$this->root/vendor/vend/orm/src/Bridge.php", '<?php namespace Vend\Orm; class Bridge extends \dOMElement {}');
        file_put_contents("$this->root/lib/Stable.php", '<?php class Stable extends DOMElement {}');
        file_put_contents("$this->root/lib/N.php", '<?php if (defined("X")) {class DOMNode implements Marked {}} else {class DOMNode {}}');
        foreach ([0, 1, 2] as $limit) {
            $this->check('plain, lib, src', $limit, 'other', 2, 1, criterion: 'DOMElement', kind: 'extends');
            $this->check('src, lib, plain', $limit, 'trusted', 0, criterion: 'DOMElement', kind: 'extends');
            $this->check('plain, lib, src', $limit, 'other', 4);
        }
    }

    #[Test]
    public function itKeepsConditionalAncestorsSeparateFromCertainAndUnrelatedNames(): void
    {
        unlink("$this->root/lib/O.php");
        file_put_contents("$this->root/lib/T.php", '<?php trait T {public function render():string {return "";}} interface Stringable extends Marked {}');
        file_put_contents("$this->root/plain/P.php", '<?php class Invoice {use T {render as __toString;}}');
        $this->check('lib, src, plain', 0, 'other', 4);
        $this->check('plain, src, lib', 0, 'trusted', 4);
        file_put_contents("$this->root/lib/O.php", '<?php namespace Orders; class O implements \Trusted {}');
        file_put_contents("$this->root/plain/P.php", '<?php class Invoice {use T;} class SimpleXMLElement {use T;} class DOMElement {public function __toString():string{return "";}}');
        file_put_contents("$this->root/src/T.php", '<?php if (defined("YES")) {trait T {public function __toString():string{return "";}}}');
        foreach (['interface Stringable extends Marked {}', 'if (defined("YES")) {interface Stringable extends Marked {}} else {interface Stringable {}}'] as $stringable) {
            file_put_contents("$this->root/lib/T.php", '<?php if (!defined("YES")) {trait T {}} ' . $stringable);
            $stable = str_starts_with($stringable, 'interface');
            foreach ([0, 1, 2] as $limit) {
                foreach (['lib, src, plain', 'plain, src, lib'] as $paths) {
                    $answer = $this->check($paths, $limit, 'other', 4, (int) $stable);
                    self::assertCount($stable ? 2 : 3, $answer['reasons']);
                    $this->check($paths, $limit, 'trusted', 4);
                }
            }
        }
    }

    #[Test]
    #[TestWith(['IntlDateFormatter', 'extends \Vend\Orm\Bridge'])]
    #[TestWith(['DOMNode', 'extends DOMElement'])]
    #[TestWith(['DOMChildNode', 'extends DOMElement', true])]
    #[TestWith(['Stringable', '', true])]
    public function itWithholdsOnlyTheDisputedHeader(string $name, string $parent, bool $interface = false): void
    {
        $type = $interface ? 'interface' : 'class';
        $relation = $interface ? 'extends' : 'implements';
        $guard = "!{$type}_exists('$name', false)";
        $yes = "<?php if ($guard && defined('USE_MARKER')) { $type $name $relation Marked {} }";
        $no = "<?php if ($guard && !defined('USE_MARKER')) { $type $name {} }";
        $bridge = $name === 'IntlDateFormatter';
        $method = $name === 'Stringable' ? 'public function __toString(): string {return "";}' : '';
        file_put_contents("$this->root/plain/P.php", "<?php class Invoice $parent { $method }");
        file_put_contents("$this->root/" . ($bridge ? 'plain' : 'src') . '/Y.php', $yes);
        if ($bridge) {
            file_put_contents("$this->root/plain/Child.php", '<?php class Child extends iNTLDateFormatter {}');
        }
        file_put_contents("$this->root/lib/N.php", $no);
        foreach ([0, 1, 2] as $limit) {
            foreach (['lib, src, plain', 'plain, src, lib'] as $paths) {
                foreach (['trusted', 'other'] as $allowed) {
                    $answer = $this->check($paths, $limit, $allowed, 4);
                    self::assertCount($bridge ? 3 : 1, $answer['reasons']);
                    foreach ($answer['reasons'] as $reason) {
                        self::assertStringContainsString('uncertain ownership [trusted, other]', $reason);
                        self::assertSame($limit === 1, str_contains($reason, 'max_expanded_layers'));
                    }
                }
            }
        }
        if ($bridge) {
            $this->check('lib, src, plain', 0, 'trusted, other', 0);
            $this->check('lib, src, plain', 0, 'rest', 2, 3);
            $this->check('lib, src, plain', 0, 'other', 0, strict: false);
            unlink("$this->root/lib/N.php");
            $this->check('lib, src, plain', 0, 'trusted', 0);
            $this->check('lib, src, plain', 0, 'other', 2, 3);
            file_put_contents("$this->root/plain/Y.php", $no);
            $this->check('lib, src, plain', 0, 'other', 0);
        }
    }

    #[Test]
    public function itJudgesBothBuiltinPolaritiesAndOwnMethodsAcrossNestedTraits(): void
    {
        file_put_contents("$this->root/lib/T.php", '<?php if (defined("METHOD")) {trait InnerTrait {public function __toString(): string {return "";}}}');
        file_put_contents("$this->root/src/T.php", '<?php if (!defined("METHOD")) {trait InnerTrait {}} trait OuterTrait {use InnerTrait;}');
        file_put_contents("$this->root/plain/P.php", <<<'PHP'
            <?php
            class IntlDateFormatter {use OuterTrait;}
            class SimpleXMLElement {use OuterTrait;}
            class IntlCalendar {use OuterTrait; public function __toString(): string {return "";}}
            class SplFileInfo {use OuterTrait; public function __toString(): string {return "";}}
            PHP);
        foreach ([0, 1, 2] as $limit) {
            foreach (['lib, src, plain', 'plain, src, lib'] as $paths) {
                $answer = $this->check($paths, $limit, 'other', 4, 2, criterion: 'Stringable');
                self::assertCount(2, $answer['reasons']);
                $breaches = implode(' ', array_column($answer['breaches'], 'message'));
                self::assertStringContainsString('IntlCalendar', $breaches);
                self::assertStringContainsString('SplFileInfo', $breaches);
            }
        }
    }

    #[Test]
    public function itPreservesEachObservationOrderWithAnUnrelatedConflict(): void
    {
        file_put_contents("$this->root/vendor/vend/orm/src/P.php", '<?php namespace Vend\Orm; class P {use T {render as __toString;}}');
        file_put_contents("$this->root/vendor/vend/orm/src/T.php", '<?php namespace Vend\Orm; trait T {public function render():string {return "";}}');
        file_put_contents("$this->root/lib/B.php", '<?php namespace App; class B {public \Vend\Orm\P $p; public function __toString():string{return "";}}');
        file_put_contents("$this->root/plain/A.php", '<?php namespace App; class A extends \Vend\Orm\P {public function __toString():string{return "";}}');
        unlink("$this->root/lib/O.php");
        foreach (['lib, plain', 'plain, lib'] as $paths) {
            foreach (['', "    - {name: 'region-{m}', patterns: ['Missing\\{m}\\**']}"] as $template) {
                foreach (['other', 'first'] as $allowed) {
                    file_put_contents("$this->root/qmx.yaml", <<<YAML
                        paths: [$paths]
                        architecture:
                          layers:
                            - {name: first, extends: ['\\Stringable'], pending: true}
                        $template
                            - {name: other, patterns: ['**']}
                          required_roots: {plain: [$allowed]}
                        YAML);
                    $exit = $template === '' && $paths === 'lib, plain' ? 4 : ($allowed === 'other' ? 0 : 2);
                    $original = $this->runCheck($exit);
                    file_put_contents("$this->root/lib/D.php", '<?php if (defined("X")) {class Dup {}} else {class Dup {}}');
                    self::assertSame($original, $this->runCheck($exit));
                    unlink("$this->root/lib/D.php");
                }
            }
        }
    }

    /** @return array<string, mixed> */
    private function check(string $paths, int $limit, string $allowed, int $exit, int $breaches = 0, bool $strict = true, string $criterion = 'Marked', string $kind = 'implements'): array
    {
        $template = $limit === 0 ? '' : <<<'YAML'
                - {name: 'region-{m}', patterns: ['{m}\**'], exclude: {implements: ['\Trusted']}}
            YAML;
        $ceiling = max(1, $limit);
        file_put_contents("$this->root/qmx.yaml", <<<YAML
            paths: [$paths]
            architecture:
              max_expanded_layers: $ceiling
              layers:
                - {name: trusted, $kind: ['\\$criterion']}
                - {name: other, patterns: ['class(Invoice)', 'class(Other)', 'class(IntlDateFormatter)', 'class(Child)', 'class(SimpleXMLElement)', 'class(IntlCalendar)', 'class(SplFileInfo)', 'class(DOMElement)', 'class(DOMNodeList)']}
            $template
                - {name: rest, patterns: ['**']}
              required_roots: {plain: [$allowed]}
            YAML);
        $answer = $this->runCheck($exit, $strict);
        self::assertCount($breaches, $answer['breaches']);
        return $answer;
    }

    /** @return array<string, mixed> */
    private function runCheck(int $exit, bool $strict = true): array
    {
        $process = new Process([
            \PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', '--format=json', '--fail-on=none',
            '--no-cache', '--no-progress', '--workers=0', ...($strict ? ['--strict-policy'] : []),
        ], $this->root);
        $process->run();
        self::assertSame($exit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $answer = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR)['policy']['obligations'][0];
        self::assertSame($exit === 4 || !$strict ? 'unjudged' : 'evaluated', $answer['state']);
        return $answer;
    }
}
