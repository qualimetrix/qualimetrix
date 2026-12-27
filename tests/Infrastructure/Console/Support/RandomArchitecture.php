<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Support;

use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\Yaml\Yaml;

/**
 * One small project with a policy, drawn from a seed.
 *
 * It exists twice: as files for `check`, and as an expectation that states every
 * class of the project. Whatever the policy, both have to be judged alike.
 */
final class RandomArchitecture
{
    private const string MARK = 'Lib\Core\Mark';
    private const string TAG = 'App\Sales\Domain\Tag';

    private readonly Randomizer $random;

    /** @var array<string, array{type: string, extends: list<string>, implements: list<string>, traits: list<string>, attributes: list<string>, member_attributes: list<string>, stringable: bool, aliases: bool}> */
    private array $types = [];

    /** @var non-empty-list<string> */
    public readonly array $route;
    public readonly string $kind;

    /** @var array<string, mixed> */
    public readonly array $configuration;

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $this->declareTypes();
        [$this->route, $this->kind] = $this->route();
        $views = [];
        foreach ($this->some(['one', 'two'], 1, 2) as $view) {
            $views[$view] = $this->view();
        }
        $this->configuration = [
            'paths' => ['src'],
            'fail_on' => 'warning',
            'rules' => ['architecture.layer-violation' => ['severity' => 'error']],
            'architecture' => ['views' => $views],
        ];
    }

    /** Writes the project below the current directory. */
    public function write(): void
    {
        file_put_contents('qmx.yaml', Yaml::dump($this->configuration, 12));
        foreach ($this->types as $name => $type) {
            $file = str_replace(['App\\', 'Lib\\', '\\'], ['src/', 'vendor/acme/lib/', '/'], $name) . '.php';
            if (!is_dir(\dirname($file))) {
                mkdir(\dirname($file), 0o700, true);
            }
            file_put_contents($file, $this->source($name, $type));
        }
    }

    /**
     * Disjoint probes share one collection. Each source makes just the link asked
     * about, so a refusal from check can serve as that entry's expectation.
     * Keep this stream independent of the historical projects and forgotten().
     *
     * @return list<array<string, mixed>>
     */
    public static function writeProbes(int $seed): array
    {
        $draw = new Randomizer(new Mt19937($seed));
        [$from, $to] = $draw->shuffleArray(['Sales', 'Stock', 'Orders', 'Billing']);
        [$first, $last] = $draw->shuffleArray(['Api', 'Domain', 'Store']);
        $source = "App\\{$from}\\{$first}";
        $target = "App\\{$to}\\{$last}";
        $kinds = ['extends', 'implements', 'attribute', 'docblock'];
        $allowed = \array_slice($draw->shuffleArray($kinds), 0, $draw->getInt(1, 4));
        $layers = [
            ['name' => 'text', 'patterns' => ['App\Text']],
            ['name' => 'printable', 'patterns' => ['App\Printer'], 'match' => 'all', 'implements' => ['\Stringable']],
            ['name' => 'plain', 'patterns' => ['App\Printer', 'App\Plain']],
            ['name' => '{ctx}-{role}', 'patterns' => ['App\{ctx}\{role}\**'], 'exposes' => ['App\{ctx}\{role}\Contract\**']],
            ['name' => 'package-{part}', 'patterns' => ['Lib\{part}\**']],
            ['name' => 'external', 'patterns' => ['Lib\**']],
        ];
        $view = [
            'layers' => $layers,
            'allow' => [
                "{$from}-{$first}" => [
                    ['target' => "{$to}-{$last}", 'relations' => $allowed],
                    $draw->getInt(0, 1) === 0 ? 'external' : 'package-*',
                ],
                'plain' => ['text'],
            ],
            'forbid_reach' => [['name' => 'ban', 'from' => "{$from}-{$first}", 'to' => "{$to}-{$last}", 'via' => 'unassigned']],
        ];
        file_put_contents('qmx.yaml', Yaml::dump([
            'paths' => ['src', 'vendor/acme/Inside'],
            'fail_on' => 'warning',
            'architecture' => $view,
        ], 12));
        $entries = [];
        $code = '';
        foreach ($kinds as $index => $kind) {
            $part = $draw->getInt(0, 1) === 0 ? 'Contract' : 'Internal';
            $end = "{$target}\\{$part}\\Target{$index}";
            $code .= "namespace {$target}\\{$part}; " . match ($kind) {
                'implements' => "interface Target{$index} {}",
                'attribute' => "#[\\Attribute] class Target{$index} {}",
                default => "class Target{$index} {}",
            };
            $code .= "\nnamespace {$source}; " . match ($kind) {
                'attribute' => "#[\\{$end}] class Probe{$index} {}",
                'docblock' => "class Probe{$index} { /** @var \\{$end} */ private \$value; }",
                default => "class Probe{$index} {$kind} \\{$end} {}",
            } . "\n";
            $entries[] = ['edge' => "{$source}\\Probe{$index} -> {$end}", 'kind' => $kind];
        }

        $code .= "namespace App; trait Text { public function __toString(): string { return ''; } } class Printer { use Text; } class Plain {}\n";
        $entries[] = ['edge' => 'App\Printer -> App\Text', 'kind' => 'trait_use', 'given' => ['App\Printer' => ['implements' => 'Stringable']]];
        $code .= "namespace {$source}; class Start { public \\App\\Bridge \$bridge; }\n"
            . "namespace App; class Bridge { public \\{$target}\\Contract\\Finish \$finish; }\n"
            . "namespace {$target}\\Contract; class Finish {}\n";
        $entries[] = ['edge' => "{$source}\\Start -> App\\Bridge -> {$target}\\Contract\\Finish", 'kind' => 'property_type'];
        foreach (['Missing', 'Linked', 'Inside'] as $package) {
            $code .= "namespace {$source}; class Use{$package} { public \\Lib\\{$package}\\Port \$port; }\n";
            $entries[] = ['edge' => "{$source}\\Use{$package} -> Lib\\{$package}\\Port", 'kind' => 'property_type'];
        }
        file_put_contents('src/Probes.php', "<?php\n" . $code);

        return $entries;
    }

    public static function installProbePackages(): void
    {
        mkdir('vendor/composer', 0o700, true);
        mkdir('vendor/acme/Inside', 0o700, true);
        mkdir('linked');
        symlink(getcwd() . '/linked', 'vendor/acme/Linked');
        file_put_contents('linked/Port.php', '<?php namespace Lib\Linked; class Port {}');
        file_put_contents('vendor/acme/Inside/Port.php', '<?php namespace Lib\Inside; class Port {}');
        $packages = [];
        foreach (['Missing', 'Linked', 'Inside'] as $package) {
            $packages[] = ['install-path' => '../acme/' . $package, 'autoload' => ['psr-4' => ["Lib\\{$package}\\" => '']]];
        }
        file_put_contents('vendor/composer/installed.json', json_encode(['packages' => $packages], \JSON_THROW_ON_ERROR));
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        mkdir('src');
    }

    /**
     * One or two classes of the project an author forgot to state. More of them leave every answer open.
     *
     * @return list<string>
     */
    public function forgotten(): array
    {
        return $this->some(array_values(array_filter(
            array_keys($this->types),
            static fn(string $name): bool => str_starts_with($name, 'App\\'),
        )), 1, 2);
    }

    /**
     * @param list<string> $forgotten
     *
     * @return array<string, mixed>
     */
    public function expectation(array $forgotten = []): array
    {
        $given = [];
        foreach ($this->types as $name => $type) {
            if (str_starts_with($name, 'App\\') && !\in_array($name, $forgotten, true)) {
                $given[$name] = array_filter([
                    'interface' => $type['type'] === 'interface',
                    'extends' => $type['extends'],
                    'implements' => [...$type['implements'], ...($type['stringable'] ? ['Stringable'] : [])],
                    'attributes' => $type['attributes'],
                    'member_attributes' => $type['member_attributes'],
                ], static fn(bool|array $fact): bool => $fact !== false && $fact !== []);
            }
        }

        return ['edge' => implode(' -> ', $this->route), 'kind' => $this->kind, 'expect' => 'allowed'] + ($given === [] ? [] : ['given' => $given]);
    }

    /** A type extends only types drawn before it, so ancestry crosses the border both ways and never loops. */
    private function declareTypes(): void
    {
        $this->types[self::MARK] = $this->types[self::TAG] = $this->type('class');
        $names = [];
        foreach (['App\Sales\Api', 'App\Sales\Domain', 'App\Stock\Api', 'App\Stock\Domain', 'Lib\Core', 'Lib\Http'] as $namespace) {
            foreach ($this->some(['One', 'Two', 'Port'], 1, 2) as $name) {
                $names[] = $namespace . '\\' . $name;
            }
        }
        // Only a package class can use it: `given` has no word for traits.
        $names[] = 'App\Stock\Domain\Text';
        foreach ($this->random->shuffleArray($names) as $name) {
            $isPackage = str_starts_with($name, 'Lib\\');
            $kind = str_ends_with($name, 'Text') ? 'trait' : $this->pick(['class', 'class', 'interface', ...($isPackage ? ['trait'] : [])]);
            $type = $this->type($kind);
            $type['stringable'] = $kind !== 'interface' && $this->chance(15);
            if ($kind === 'interface') {
                $type['extends'] = $this->some([...$this->namesOf('interface'), 'Countable'], 0, 2);
            }
            if ($kind === 'class') {
                $type['extends'] = $this->some([...$this->namesOf('class'), 'RuntimeException', 'ArrayObject'], 0, 1);
                $type['implements'] = $this->some([...$this->namesOf('interface'), 'JsonSerializable'], 0, 2);
            }
            if ($isPackage && $kind !== 'interface') {
                $type['traits'] = $this->some($this->namesOf('trait'), 0, 2);
                // Nobody follows an alias, `check` included.
                $type['aliases'] = !$type['stringable'] && $this->chance(20);
            }
            if ($kind !== 'trait') {
                $type['attributes'] = $this->some([self::MARK, self::TAG], 0, 1);
                $type['member_attributes'] = $this->some([self::MARK, self::TAG], 0, 1);
            }
            $this->types[$name] = $type;
        }
    }

    /** @return array{type: string, extends: list<string>, implements: list<string>, traits: list<string>, attributes: list<string>, member_attributes: list<string>, stringable: bool, aliases: bool} */
    private function type(string $kind): array
    {
        return ['type' => $kind, 'extends' => [], 'implements' => [], 'traits' => [], 'attributes' => [], 'member_attributes' => [], 'stringable' => false, 'aliases' => false];
    }

    /** @return array{non-empty-list<string>, string} */
    private function route(): array
    {
        $ends = array_values(array_diff(array_keys($this->types), $this->namesOf('trait'), [self::MARK, self::TAG]));
        $own = array_values(array_filter($ends, static fn(string $name): bool => str_starts_with($name, 'App\\')));
        $route = $this->some($own, 1, 3);
        $route[] = $this->pick(array_values(array_diff($ends, $route)));
        $hasInterface = array_any(\array_slice($route, 0, -1), fn(string $name): bool => $this->types[$name]['type'] === 'interface');

        return [$route, $hasInterface ? 'type_hint' : $this->pick(['type_hint', 'new', 'static_call', 'class_const_fetch', 'instanceof', 'catch', 'property_type'])];
    }

    /** @return array<string, mixed> */
    private function view(): array
    {
        $layers = [];
        foreach ($this->some(['alpha', 'beta', 'gamma', 'delta', 'omega'], 2, 5) as $name) {
            $layers[] = ['name' => $name, ...$this->criteria(), ...($this->chance(25) ? ['exclude' => $this->criteria(true)] : []), ...($this->chance(15) ? ['exposes' => [$this->pattern()]] : [])];
        }
        foreach ($this->some(['Api', 'Domain'], 0, 2) as $role) {
            $template = ['name' => '{ctx}-' . strtolower($role), 'patterns' => ['App\{ctx}\\' . $role . '\**']];
            if ($this->chance(30)) {
                $template = [...$template, 'match' => 'all', ...$this->criterion($this->pick(['attributes', 'implements']))];
            }
            array_splice($layers, $this->random->getInt(0, \count($layers)), 0, [$template]);
        }
        $names = array_column($layers, 'name');
        $allow = [];
        foreach ($this->some($names, 1, \count($names)) as $source) {
            if ($this->chance(40)) {
                $allow[$source] = ['*'];
                continue;
            }
            // A glob is no declared edge, so a cycle is left to the run instead of being refused at load.
            $allow[$source] = array_map(function (string $target): string|array {
                $glob = str_contains($target, '{') ? '*' . substr($target, 5) : substr($target, 0, -1) . '*';

                return match ($this->random->getInt(0, 4)) {
                    0 => ['target' => $glob, 'relations' => $this->some(['type_reference', 'new', 'static_call', 'extends', 'implements', 'attribute'], 1, 3)],
                    1 => str_contains($target, '{') ? $glob : $target,
                    default => $glob,
                };
            }, $this->some(array_values(array_diff($names, [$source])), 1, 4));
        }
        $view = ['layers' => $layers, 'allow' => $allow];
        $static = array_values(array_filter($names, static fn(string $name): bool => !str_contains($name, '{')));
        [$from, $to] = $this->some($static, 2, 2);
        if ($this->chance(35)) {
            $view['acyclic'] = false;
        } elseif ($static === $names && $this->chance(50)) {
            // The marked direction needs an unmarked way back.
            $view['allow'][$from] = [substr($to, 0, -1) . '*'];
            $view['allow'][$to] = [['target' => $from, 'allow_cycle' => true]];
        }
        if ($this->chance(85)) {
            $view['forbid_reach'] = [['name' => 'ban', 'from' => $from, 'to' => $to, 'via' => $this->pick(['any', 'any', 'unassigned'])]];
        }

        return $view;
    }

    /** @return array<string, mixed> */
    private function criteria(bool $isExclude = false): array
    {
        $kinds = $this->some(['patterns', 'patterns', 'suffix', 'implements', 'extends', 'attributes', 'member_attributes'], 1, 2);
        $criteria = array_merge(...array_map($this->criterion(...), $kinds));

        return !$isExclude && \count($criteria) > 1 && $this->chance(50) ? ['match' => 'all', ...$criteria] : $criteria;
    }

    /** @return array<string, list<string>> */
    private function criterion(string $kind): array
    {
        return [$kind => [match ($kind) {
            'patterns' => $this->pattern(),
            'suffix' => $this->pick(['One', 'Two', 'Port']),
            'implements' => $this->pick([...$this->namesOf('interface'), '\Stringable', '\Countable']),
            'extends' => $this->pick([...$this->namesOf('class'), '\RuntimeException']),
            default => $this->pick([self::MARK, self::TAG]),
        }]];
    }

    private function pattern(): string
    {
        return $this->pick(['App\Sales\**', 'App\Stock\**', 'App\*\Domain\**', 'App\*\Api\**', 'Lib\Core\**', 'Lib\**', '**']);
    }

    /** @param array{type: string, extends: list<string>, implements: list<string>, traits: list<string>, attributes: list<string>, member_attributes: list<string>, stringable: bool, aliases: bool} $type */
    private function source(string $name, array $type): string
    {
        $at = (int) strrpos($name, '\\');
        $names = static fn(string $word, array $types): string => $types === [] ? '' : " {$word} \\" . implode(', \\', $types);
        $marks = static fn(array $types): string => implode('', array_map(static fn(string $mark): string => "#[\\{$mark}] ", $types));
        $end = $type['type'] === 'interface' ? ';' : ' {}';
        $body = $names('use', $type['traits']) . ($type['traits'] === [] ? '' : ($type['aliases'] ? ' { marked as __toString; }' : ';'))
            . ($type['member_attributes'] === [] ? '' : ' ' . $marks($type['member_attributes']) . 'public function marked()' . $end)
            . ($type['stringable'] ? ' public function __toString(): string { return ""; }' : '');
        $step = array_search($name, $this->route, true);
        if (\is_int($step) && isset($this->route[$step + 1])) {
            $target = '\\' . $this->route[$step + 1];
            $body .= ' ' . match ($this->kind) {
                'type_hint' => "public function ask({$target} \$value)" . $end,
                'property_type' => "private {$target} \$value;",
                default => 'public function ask() { ' . match ($this->kind) {
                    'new' => "new {$target}();",
                    'static_call' => "{$target}::make();",
                    'class_const_fetch' => "return {$target}::VALUE;",
                    'instanceof' => "return \$this->value instanceof {$target};",
                    default => "try { act(); } catch ({$target} \$error) {}",
                } . ' }',
            };
        }

        return \sprintf(
            "<?php\nnamespace %s;\n%s%s %s%s%s {%s }\n",
            substr($name, 0, $at),
            $marks($type['attributes']),
            $type['type'],
            substr($name, $at + 1),
            $names('extends', $type['extends']),
            $names('implements', $type['implements']),
            $body,
        );
    }

    /** @return list<string> */
    private function namesOf(string $kind): array
    {
        return array_keys(array_filter($this->types, static fn(array $type): bool => $type['type'] === $kind));
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function some(array $values, int $least, int $most): array
    {
        $count = min(\count($values), $this->random->getInt($least, $most));
        if ($count < 1 || $values === []) {
            return [];
        }

        return array_map(static fn(int $key): string => $values[$key], array_values($this->random->shuffleArray($this->random->pickArrayKeys($values, $count))));
    }

    /** @param list<string> $values */
    private function pick(array $values): string
    {
        return $values[$this->random->getInt(0, \count($values) - 1)];
    }

    private function chance(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }
}
