<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Duplication\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationOptions;
use Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationRule;
use Qualimetrix\Analysis\Evidence\Duplication\DuplicationDetector;
use Qualimetrix\Analysis\Evidence\Duplication\DuplicationResultProvider;
use Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateBlock;
use Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateBlockFinder;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\RuleConfiguration\RuleOptionsRegistry;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Tests\Analysis\Evidence\Duplication\Support\SplitSameContentFixture;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;
use SplFileInfo;

/**
 * What a copy's identity and value survive, read off the real detector: a
 * witness that builds the block by hand already assumes the detector returns
 * the same block after the edit, which is the very thing in question.
 */
#[CoversClass(CodeDuplicationRule::class)]
#[CoversClass(DuplicationDetector::class)]
#[CoversClass(DuplicateBlockFinder::class)]
final class DuplicateCopyIdentityTest extends TestCase
{
    private const array BODY = [
        '        $total = 0;',
        '        foreach ($items as $key => $item) {',
        "            if (\$item['active'] && \$item['price'] > 10) {",
        "                \$total += \$item['price'] * \$item['qty'];",
        "            } elseif (\$item['discount'] !== null) {",
        "                \$total -= \$item['discount'] + \$key;",
        '            }',
        "            \$this->log[] = sprintf('%s:%d', \$item['name'], \$total);",
        '        }',
        "        \$result = ['total' => \$total, 'count' => count(\$items)];",
        '        return $this->finish($result, $total, $items);',
    ];

    private string $tmpDir;

    protected function setUp(): void
    {
        $tmpDir = sys_get_temp_dir() . '/qmx_dup_identity_' . bin2hex(random_bytes(6));
        mkdir($tmpDir . '/src', 0o777, true);
        // The system temporary directory may be reached through a symlink,
        // and a copy's file is keyed relative to the resolved root
        $this->tmpDir = (string) realpath($tmpDir);
    }

    protected function tearDown(): void
    {
        foreach ($this->sourceFiles() as $file) {
            unlink($file);
        }
        rmdir($this->tmpDir . '/src');
        rmdir($this->tmpDir);
    }

    #[Test]
    public function itGivesEveryDetectorCopyAUniqueIdentityForSplitSameContentEvidence(): void
    {
        foreach (SplitSameContentFixture::sources() as $index => $source) {
            $this->write(['F04', 'F05', 'F10'][$index], $source);
        }

        $analysis = $this->analyze();
        $request = SplitSameContentFixture::request();
        $values = \array_slice($request->retokenized->streams[0]->values, SplitSameContentFixture::FIRST_OFFSET, SplitSameContentFixture::CONTENT_LENGTH);
        $hash = hash('sha256', json_encode(['tokenCount' => \count($values), 'tokens' => $values], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        self::assertSame(1, \count(array_filter($analysis['hashes'], static fn(string $candidate): bool => $candidate === $hash)));

        $keys = array_map(static fn(array $copy): string => $copy['file'] . ':' . $copy['occurrence'], $analysis['copies']);
        self::assertCount(\count($keys), array_unique($keys));
        self::assertCount(\count($keys), array_unique(array_column($analysis['copies'], 'key')));
        $locations = array_map(static fn(array $copy): string => $copy['file'] . ':' . $copy['line'], $analysis['copies']);
        foreach (['src/F04.php:20', 'src/F04.php:86', 'src/F05.php:72', 'src/F10.php:60'] as $location) {
            self::assertContains($location, $locations);
        }
        // The other two copies lie inside the longer block starting at F05:95 and F10:24
        self::assertSame([], array_intersect(['src/F05.php:98', 'src/F10.php:27'], $locations));
    }

    /** Comments widen physical spans without changing either copy's code value. */
    #[Test]
    public function itValuesEachCopyByItsCoveredCodeLines(): void
    {
        $this->write('A', self::classWith('A', self::withComment(self::BODY)));
        $this->write('B', self::classWith('B', self::BODY));

        $analysis = $this->analyze();
        $onA = self::onlyCopyIn($analysis, 'src/A.php');
        $onB = self::onlyCopyIn($analysis, 'src/B.php');

        self::assertSame(17, $onA['value']);
        self::assertSame(17, $onB['value']);
        self::assertStringContainsString('(17 code lines, 2 occurrences)', $onA['message']);
        self::assertStringContainsString('(17 code lines, 2 occurrences)', $onB['message']);
    }

    #[Test]
    public function itDoesNotAdmitABlockWhenOnlyACommentReachesMinLines(): void
    {
        $this->write('A', self::shortFunction('runA', '    // a note'));
        $this->write('B', self::shortFunction('runB', ''));

        self::assertSame([], $this->analyze()['copies']);
    }

    #[Test]
    public function itReportsEveryCopyOnceTheLongestCodeCoverageReachesMinLines(): void
    {
        $long = str_replace('11 * $a', "strlen(\"first\nsecond\") * \$a", self::shortFunction('runA', ''));
        $short = str_replace('11 * $a', 'strlen("first") * $a', self::shortFunction('runB', ''));
        $this->write('A', $long);
        $this->write('B', $short);

        $analysis = $this->analyze();
        $onA = self::onlyCopyIn($analysis, 'src/A.php');
        $onB = self::onlyCopyIn($analysis, 'src/B.php');
        self::assertSame(5, $onA['value']);
        self::assertSame(4, $onB['value']);
        self::assertStringContainsString('(4 code lines, 2 occurrences)', $onB['message']);
        self::assertStringEndsWith('also at src/A.php:2-6', $onB['message']);
    }

    /**
     * Without the comment neither copy reaches `min_lines`: there is no block.
     */
    #[Test]
    public function itReportsNoCopyWhileNoCopyReachesMinLines(): void
    {
        $this->write('A', self::shortFunction('runA', ''));
        $this->write('B', self::shortFunction('runB', ''));

        self::assertSame([], $this->analyze()['copies']);
    }

    #[Test]
    public function itKeepsTheBlockAndEveryCopysIdentityWhenAnExactCopyIsAdded(): void
    {
        $this->write('A', self::classWith('A', self::BODY));
        $this->write('B', self::classWith('B', self::BODY));
        $before = $this->analyze();

        $this->write('C', self::classWith('C', self::BODY));
        $after = $this->analyze();

        self::assertSame($before['hashes'], $after['hashes'], 'the detector must return the same block');
        self::assertSame(self::onlyCopyIn($before, 'src/A.php')['key'], self::onlyCopyIn($after, 'src/A.php')['key']);
        self::assertSame(self::onlyCopyIn($before, 'src/B.php')['key'], self::onlyCopyIn($after, 'src/B.php')['key']);
        self::assertSame(['src/C.php'], self::filesWithNewKeys($before, $after));
    }

    #[Test]
    public function itRekeysOnlyTheCopyMovedToAnotherFile(): void
    {
        $this->write('A', self::classWith('A', self::BODY));
        $this->write('B', self::classWith('B', self::BODY));
        $before = $this->analyze();

        rename($this->tmpDir . '/src/B.php', $this->tmpDir . '/src/C.php');
        $after = $this->analyze();

        self::assertSame($before['hashes'], $after['hashes']);
        self::assertSame(self::onlyCopyIn($before, 'src/A.php')['key'], self::onlyCopyIn($after, 'src/A.php')['key']);
        self::assertSame(self::onlyCopyIn($before, 'src/B.php')['occurrence'], self::onlyCopyIn($after, 'src/C.php')['occurrence']);
        self::assertNotSame(self::onlyCopyIn($before, 'src/B.php')['key'], self::onlyCopyIn($after, 'src/C.php')['key']);
        self::assertSame(['src/C.php'], self::filesWithNewKeys($before, $after));
    }

    #[Test]
    public function itKeepsTheBlockAndEveryCopysIdentityWhenCodeOutsideTheMatchIsAdded(): void
    {
        $this->write('A', self::classWith('A', self::BODY));
        $this->write('B', self::classWith('B', self::BODY));
        $before = $this->analyze();

        $this->write('B', str_replace(
            "namespace App;\n",
            "namespace App;\n\nuse Foo\\Bar;\nuse Foo\\Baz;\n// a comment\n\n",
            self::classWith('B', self::BODY),
        ));
        $after = $this->analyze();

        self::assertSame($before['hashes'], $after['hashes'], 'the detector must return the same block');
        self::assertSame([], self::filesWithNewKeys($before, $after));
    }

    /**
     * The block is the longest run all its copies agree on, so a copy that
     * agrees with only part of it adds a block over every copy. The untouched
     * copies hold that part inside the block they already report, so only
     * the partial copy is a new finding.
     */
    #[Test]
    public function itReportsOnlyThePartialCopyAsNewWhenItAddsABlock(): void
    {
        $this->write('A', self::classWith('A', self::BODY));
        $this->write('B', self::classWith('B', self::BODY));
        $before = $this->analyze();

        $this->write('C', self::classWith('C', [...\array_slice(self::BODY, 0, 9), '        return 1;']));
        $after = $this->analyze();

        self::assertNotSame($before['hashes'], $after['hashes']);
        self::assertSame([], array_diff(array_column($before['copies'], 'key'), array_column($after['copies'], 'key')));
        self::assertSame(['src/C.php'], self::filesWithNewKeys($before, $after));
    }

    /**
     * An edit inside one of three copies takes that copy out of the block;
     * the two untouched copies still agree on all of it and keep their
     * identities, while what all three still agree on is a new block that only
     * the edited copy reports.
     */
    #[Test]
    public function itStalesOnlyTheEditedCopyWhenTheOthersStillAgreeOnTheBlock(): void
    {
        foreach (['A', 'B', 'C'] as $class) {
            $this->write($class, self::classWith($class, self::BODY));
        }
        $before = $this->analyze();

        $this->write('C', str_replace(
            "\$total -= \$item['discount'] + \$key;",
            "\$total -= \$item['discount'] * 2;",
            self::classWith('C', self::BODY),
        ));
        $after = $this->analyze();

        $afterKeys = array_column($after['copies'], 'key');
        $stale = array_values(array_filter(
            $before['copies'],
            static fn(array $copy): bool => !\in_array($copy['key'], $afterKeys, true),
        ));
        self::assertSame(['src/C.php'], array_column($stale, 'file'));
        self::assertSame(['src/C.php'], self::filesWithNewKeys($before, $after));
    }

    /**
     * The match reaches past the copied method into the context all copies
     * share; code inserted between that context and one copy narrows the
     * match in every copy, and re-keys the copy in the untouched file too.
     */
    #[Test]
    public function itRekeysTheUntouchedCopyWhenCodeIsInsertedNextToAnotherCopy(): void
    {
        $this->write('A', self::classWith('A', self::BODY));
        $this->write('B', self::classWith('B', self::BODY));
        $before = $this->analyze();

        $this->write('B', str_replace(
            "    private array \$log = [];\n",
            "    private array \$log = [];\n    public function other(): int\n    {\n        return 42;\n    }\n",
            self::classWith('B', self::BODY),
        ));
        $after = $this->analyze();

        self::assertNotSame($before['hashes'], $after['hashes']);
        self::assertSame(['src/A.php', 'src/B.php'], self::filesWithNewKeys($before, $after));
    }

    /**
     * Four classes share twelve statements and three of them share twelve
     * more: the three report the long block once, name the fourth file for
     * the part it shares, and the fourth reports the short block whole.
     */
    #[Test]
    public function itReportsOneFindingPerCopyOfTheLongestBlock(): void
    {
        foreach (['C0', 'C1', 'C2'] as $class) {
            $this->write($class, self::classWith($class, [...self::statements('v'), ...self::statements('w')]));
        }
        $this->write('C3', self::classWith('C3', [...self::statements('v'), '        exit(17);']));

        $copies = $this->analyze()['copies'];

        self::assertSame(
            [['src/C0.php', 30], ['src/C1.php', 30], ['src/C2.php', 30], ['src/C3.php', 16]],
            self::filesAndValues($copies),
        );
        self::assertStringContainsString('(30 code lines, 3 occurrences)', $copies[0]['message']);
        self::assertStringEndsWith('also at src/C1.php:6-35, src/C2.php:6-35; part of it also at src/C3.php:6-21', $copies[0]['message']);
        self::assertStringContainsString('4 occurrences', $copies[3]['message']);
        self::assertStringEndsWith('also at src/C0.php:6-21, src/C1.php:6-21, src/C2.php:6-21', $copies[3]['message']);
    }

    /**
     * Two pairs extend one core in their own ways, so no copy of the core is
     * reported on its own; the note is all that links the pairs.
     */
    #[Test]
    public function itLinksTheFilesOfACoreThatEveryCopyExtends(): void
    {
        foreach (['A' => 'w', 'B' => 'w', 'C' => 'x', 'D' => 'x'] as $class => $extension) {
            $this->write($class, self::classWith($class, [...self::statements('v'), ...self::statements($extension)]));
        }

        $analysis = $this->analyze();
        $copies = array_column($analysis['copies'], null, 'file');
        ksort($copies);

        self::assertCount(3, $analysis['hashes'], 'the core is still a block');
        self::assertCount(4, $analysis['copies']);
        self::assertSame(
            [['src/A.php', 30], ['src/B.php', 30], ['src/C.php', 30], ['src/D.php', 30]],
            self::filesAndValues(array_values($copies)),
        );
        self::assertStringEndsWith('also at src/B.php:6-35; part of it also at src/C.php:6-22, src/D.php:6-22', $copies['src/A.php']['message']);
        self::assertStringEndsWith('also at src/C.php:6-35; part of it also at src/A.php:6-22, src/B.php:6-22', $copies['src/D.php']['message']);
    }

    /** Hiding a covered copy must not renumber the copies left in its file. */
    #[Test]
    public function itCountsACoveredCopyInTheOrdinalOfTheNextOne(): void
    {
        $core = self::statements('v');
        $this->write('A', self::twoMethods('A', [...$core, ...self::statements('w')], [...$core, '        exit(17);']));
        $this->write('B', self::twoMethods('B', [...$core, ...self::statements('w')], ['        echo 1;']));

        $analysis = $this->analyze();

        self::assertSame(
            [['src/A.php', 30], ['src/B.php', 30], ['src/A.php', 14]],
            self::filesAndValues($analysis['copies']),
        );
        $short = $analysis['copies'][2];
        $occurrences = array_map(
            static fn(string $hash): string => OccurrenceKey::semantic('duplication.code-duplication', ['contentHash' => $hash, 'copyInFile' => 1])->value,
            $analysis['hashes'],
        );
        self::assertContains($short['occurrence'], $occurrences, 'the second copy in its file stays the second');
    }

    /** A periodic run matches itself at every length; no place is named twice. */
    #[Test]
    public function itNamesEachPlaceOfAPeriodicRunOnce(): void
    {
        $this->write('A', self::classWith('A', array_map(static fn(int $i): string => "        echo {$i};", range(0, 99))));

        $findings = $this->findings();

        self::assertNotSame([], $findings);
        $reported = array_map(static fn(Finding $finding): string => $finding->location->line() . ' ' . $finding->metricValue, $findings);
        self::assertSame($reported, array_values(array_unique($reported)));
        foreach ($findings as $finding) {
            preg_match_all('/src\/A\.php:(\d+)-(\d+)/', $finding->message, $named, \PREG_SET_ORDER);
            $ranges = array_map(static fn(array $match): array => [(int) $match[1], (int) $match[2]], $named);
            self::assertSame(
                array_column($ranges, 0),
                array_map(static fn(Location $location): ?int => $location->line(), $finding->relatedLocations),
            );
            foreach ($ranges as $index => [$start, $end]) {
                foreach ($ranges as $other => [$otherStart, $otherEnd]) {
                    self::assertFalse($index !== $other && $otherStart <= $start && $end <= $otherEnd, $finding->message);
                }
            }
        }
    }

    /**
     * @param array{copies: list<array{file: string, key: string}>} $before
     * @param array{copies: list<array{file: string, key: string}>} $after
     *
     * @return list<string>
     */
    private static function filesWithNewKeys(array $before, array $after): array
    {
        $known = array_column($before['copies'], 'key');
        $files = [];

        foreach ($after['copies'] as $copy) {
            if (!\in_array($copy['key'], $known, true)) {
                $files[$copy['file']] = true;
            }
        }

        $files = array_keys($files);
        sort($files);

        return $files;
    }

    /**
     * @param array{copies: list<array{file: string, key: string, occurrence: string, value: int|float|null, message: string}>} $analysis
     *
     * @return array{file: string, key: string, occurrence: string, value: int|float|null, message: string}
     */
    private static function onlyCopyIn(array $analysis, string $file): array
    {
        $copies = array_values(array_filter($analysis['copies'], static fn(array $copy): bool => $copy['file'] === $file));
        self::assertCount(1, $copies, "one copy in {$file}");

        return $copies[0];
    }

    /**
     * @return array{hashes: list<string>, copies: list<array{file: string, line: ?int, key: string, occurrence: string, value: int|float|null, message: string}>}
     */
    private function analyze(): array
    {
        $provider = new DuplicationResultProvider();
        $findings = $this->findings($provider);

        $copies = [];
        foreach ($findings as $finding) {
            $copies[] = [
                'file' => $finding->location->pathString(),
                'line' => $finding->location->line(),
                'key' => $finding->getFingerprint(),
                'occurrence' => (string) $finding->occurrenceKey?->value,
                'value' => $finding->metricValue,
                'message' => $finding->message,
            ];
        }

        $hashes = array_map(static fn(DuplicateBlock $block): string => $block->contentHash, $provider->all());
        sort($hashes);

        return ['hashes' => $hashes, 'copies' => $copies];
    }

    /** @return list<Finding> */
    private function findings(DuplicationResultProvider $provider = new DuplicationResultProvider()): array
    {
        $files = array_map(static fn(string $path): SplFileInfo => new SplFileInfo($path), $this->sourceFiles());

        $configuration = new RuleOptionsRegistry();
        $metadata = [new \Qualimetrix\Analysis\Finding\Contract\RuleMetadata('duplication.clone', CodeDuplicationOptions::class, '', [], false)];
        $findingConfiguration = ResolvedOptionsFixture::authoredConfiguration(['rules' => ['duplication.clone' => []]], $metadata);
        $configuration->replace(ResolvedOptionsFixture::ready($findingConfiguration, $metadata));
        (new DuplicationDetector($configuration, $provider))->inspect($files, AbsolutePath::fromString($this->tmpDir));

        return (new CodeDuplicationRule(new CodeDuplicationOptions(), $provider))
            ->analyze(new AnalysisContext(self::createStub(MetricRepositoryInterface::class)));
    }

    /**
     * @return list<string>
     */
    private function sourceFiles(): array
    {
        $files = glob($this->tmpDir . '/src/*.php');

        return $files === false ? [] : $files;
    }

    private function write(string $class, string $source): void
    {
        file_put_contents($this->tmpDir . "/src/{$class}.php", $source);
    }

    /**
     * @param list<string> $body
     *
     * @return list<string>
     */
    private static function withComment(array $body): array
    {
        array_splice($body, 4, 0, ['        // a note']);

        return $body;
    }

    /**
     * @param list<array{file: string, value: int|float|null}> $copies
     *
     * @return list<array{string, int|float|null}>
     */
    private static function filesAndValues(array $copies): array
    {
        return array_map(static fn(array $copy): array => [$copy['file'], $copy['value']], $copies);
    }

    /** @return list<string> twelve statements no other operand shares */
    private static function statements(string $operand): array
    {
        $calls = ['v' => 'intdiv', 'w' => 'max', 'x' => 'min'];

        return array_map(
            static fn(int $i): string => "        \$total += \${$operand}[{$i}] * {$calls[$operand]}(\${$operand}[{$i}], {$i});",
            range(0, 11),
        );
    }

    /**
     * @param list<string> $first
     * @param list<string> $second
     */
    private static function twoMethods(string $class, array $first, array $second): string
    {
        return implode("\n", ['<?php', "final class {$class}", '{', '    public function one(array $v): mixed', '    {', ...$first, '    }', '    public function one(array $v): mixed', '    {', ...$second, '    }', '}', '']);
    }

    /** Four code lines and over 70 tokens; a comment widens only the physical span. */
    private static function shortFunction(string $name, string $extra): string
    {
        return implode("\n", [
            '<?php',
            "function {$name}(\$a, \$b, \$c) { " . '$x = $a + $b * 2 - $c / 3 + $a * $b - $c + $a % 7 + $b % 5 - $c * $a + $b / 2 - $c + 11 * $a;',
            ...($extra === '' ? [] : [$extra]),
            '    $y = $x - $a / 3 + $b * $c - $x % 4 + $a * $a - $b * $b + $c * $c - $x / 9 + $a - $b + $c;',
            '    $z = $x * $y - $a;',
            '    return $x * $y + $a - $b + $c * $x - $y / 2 + $a * $b * $c - $x + $y + 42 + $a + $b + $z; }',
            '',
        ]);
    }

    /**
     * @param list<string> $body
     */
    private static function classWith(string $class, array $body): string
    {
        return implode("\n", [
            '<?php',
            '',
            'namespace App;',
            '',
            "final class {$class}",
            '{',
            '    private array $log = [];',
            '    public function run(array $items): mixed',
            '    {',
            ...$body,
            '    }',
            '}',
            '',
        ]);
    }
}
