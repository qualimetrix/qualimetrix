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
    private function check(string $paths, int $limit, string $allowed, int $exit, int $breaches = 0, bool $strict = true, string $criterion = 'Marked'): array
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
                - {name: trusted, implements: ['\\$criterion']}
                - {name: other, patterns: ['class(Invoice)', 'class(Other)', 'class(IntlDateFormatter)', 'class(Child)', 'class(SimpleXMLElement)', 'class(IntlCalendar)', 'class(SplFileInfo)']}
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
