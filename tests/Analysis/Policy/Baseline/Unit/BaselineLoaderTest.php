<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Unit;

use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertEntryReason;
use Qualimetrix\Analysis\Policy\Baseline\Document\BaselineEntryParser;
use Qualimetrix\Analysis\Policy\Baseline\Document\BaselineLoader;
use Qualimetrix\Analysis\Policy\Baseline\Document\CanonicalBaselineReader;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;
use RuntimeException;
use stdClass;

#[CoversClass(BaselineLoader::class)]
#[CoversClass(CanonicalBaselineReader::class)]
final class BaselineLoaderTest extends TestCase
{
    private const string CLOSURE_METHOD_OWNER = 'declaration:callable:App\\A::rows@src/A.php';

    private const string CLOSURE_FILE_LITERAL = 'file:src/{closure#1}.php';

    /** Sorted: a file-level spelling, a composite spelling with an ordinal, and one already inert for another reason. */
    private const array CLOSURE_KEYS = [
        'declaration:func:App::A::rows::{closure#1}@src/A.php#2',
        'declaration:func:App::{closure#1}@src/A.php',
        'declaration:func:App::{closure#3}@src/A.php',
    ];

    private BaselineLoader $loader;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->loader = new BaselineLoader(
            new BaselineEntryParser(StubChannelDeclarationRegistry::withDefaults()),
        );
        $this->tempDir = sys_get_temp_dir() . '/qmx_baseline_test_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir . '/*');
            if ($files !== false) {
                foreach ($files as $file) {
                    unlink($file);
                }
            }
            rmdir($this->tempDir);
        }
    }

    #[Test]
    public function itLoadsTheContractOfTheCurrentVersion(): void
    {
        $declarations = StubChannelDeclarationRegistry::withDefaults();
        $declarations->declare('code-smell.goto', ChannelDeclaration::occurrence(SymbolLevel::File));
        $this->loader = new BaselineLoader(new BaselineEntryParser($declarations));

        $baseline = $this->loadJson(<<<'JSON'
            {
                "version": 15,
                "generated": "2026-08-05T12:00:00+03:00",
                "scope": ["src", "tests"],
                "exclusions": {"patterns": [], "generated": "excluded"},
                "entries": {
                    "callable:App\\OrderService::calculate": [
                        {
                            "channel": "complexity.ccn",
                            "magnitudes": [25]
                        }
                    ],
                    "file:src/Legacy/bootstrap.php": [
                        { "channel": "code-smell.goto", "count": 3 }
                    ]
                }
            }
            JSON);

        self::assertSame(2, $baseline->count());
        self::assertSame(['src', 'tests'], $baseline->scope);
        self::assertSame('2026-08-05T12:00:00+03:00', $baseline->generated->format('c'));
        self::assertSame([], $baseline->inertEntries);
    }

    #[Test]
    public function itRecordsTheContentHashOfTheFileItRead(): void
    {
        $json = <<<'JSON'
            {"version": 14, "generated": "2026-08-05T12:00:00+03:00", "scope": [], "exclusions": {"patterns": [], "generated": "excluded"}, "entries": {}}
            JSON;

        $baseline = $this->loadJson($json);

        self::assertSame(hash('sha256', $json), $baseline->sourceContentHash);
    }

    #[Test]
    public function itRejectsVersionTenBeforeReadingEntriesAndGivesManualV14Guidance(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Baseline version 10 cannot be converted automatically because declaration identity cannot be inferred '
            . 'from a logical symbol key. Run a fresh analysis, deliberately map or split accepted entries, then '
            . 'write a new version 15 baseline (or regenerate and review the accepted state).',
        );

        $this->loadJson('{"version": 10, "entries": "never parsed"}');
    }

    /**
     * Version 11 already has exact declaration subjects. It is still refused rather than
     * converted because there is no converter for the redundant "count" field
     * or the occurrence-key change. Baseline compatibility is not maintained.
     */
    #[Test]
    public function itRejectsVersionElevenAndRequiresARegeneratedV14Baseline(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Baseline version 11 cannot be converted automatically: version 12 drops the redundant "count" field '
            . 'and shortens the occurrence key, and there is no converter for either change. Run a fresh analysis '
            . 'and write a new version 15 baseline (or regenerate and review the accepted state).',
        );

        $this->loadJson('{"version": 11, "entries": "never parsed"}');
    }

    #[Test]
    public function itNamesVersionThirteenAsTheOrdinalIdentityBreakForVersionTwelve(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Baseline version 12 cannot be converted automatically: version 13 replaces the file position in a '
            . 'declaration key with an assigned ordinal, and no converter can recover which declaration a stored '
            . 'position meant. Run a fresh analysis and write a new version 15 baseline (or regenerate and review '
            . 'the accepted state).',
        );

        $this->loadJson('{"version": 12, "entries": "never parsed"}');
    }

    #[Test]
    public function itRejectsVersionFiveAsHistoricalAndRequiresManualV14Review(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'This baseline is version 5, a historical format that cannot be loaded or converted to version 15 '
            . 'because declaration identity cannot be inferred from a logical symbol key. Run a fresh analysis, '
            . 'deliberately map or split accepted entries, review every mapping, then write a new version 15 '
            . 'baseline (or regenerate and review the accepted state).',
        );

        $this->loadJson(<<<'JSON'
            {"version": 5, "generated": "2026-01-01T00:00:00+00:00", "violations": {}}
            JSON);
    }

    #[Test]
    public function itRejectsAnyOtherVersion(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Unsupported baseline version: 9/');

        $this->loadJson(<<<'JSON'
            {"version": 9, "generated": "2026-01-01T00:00:00+00:00", "scope": [], "exclusions": {"patterns": [], "generated": "excluded"}, "entries": {}}
            JSON);
    }

    #[Test]
    public function itRejectsAMissingScope(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/scope/');

        $this->loadJson(<<<'JSON'
            {"version": 14, "generated": "2026-01-01T00:00:00+00:00", "exclusions": {"patterns": [], "generated": "excluded"}, "entries": {}}
            JSON);
    }

    #[Test]
    public function itRejectsAnInvalidGeneratedTimestamp(): void
    {
        $this->expectException(RuntimeException::class);

        $this->loadJson(<<<'JSON'
            {"version": 14, "generated": "not-a-date", "scope": [], "exclusions": {"patterns": [], "generated": "excluded"}, "entries": {}}
            JSON);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRefusesANullByteInGeneratedBeforeParsingTheDate(bool $compact): void
    {
        $json = str_replace('"version": 14', '"version": 15', self::canonicalDocument());
        if ($compact) {
            $json = json_encode(json_decode($json, false, 512, \JSON_THROW_ON_ERROR), \JSON_THROW_ON_ERROR);
        }
        $timestamp = '2026-08-05T12:00:00+03:00';
        self::assertSame($timestamp, $this->loadJson($json)->generated->format('c'));

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('generated');
        $this->loadJson(str_replace($timestamp, $timestamp . '\u0000', $json), 'invalid.json');
    }

    /**
     * `generated` is ISO 8601, and `new DateTimeImmutable($s)` accepts far more than
     * that: a relative expression parses into a perfectly valid timestamp
     * that has nothing to do with when the file was written.
     *
     * @param string $generated a spelling the loader must refuse
     */
    #[Test]
    #[TestWith(['tomorrow'])]
    #[TestWith(['now'])]
    #[TestWith(['+1 week'])]
    #[TestWith(['2026-08-05 12:00:00+03:00'])]
    #[TestWith(['2026-08-05T12:00:00'])]
    #[TestWith(['2026-13-45T12:00:00+03:00'])]
    public function itRejectsAGeneratedTimestampThatIsNotIso8601(string $generated): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/ISO 8601/');

        $this->loadJson(\sprintf(
            '{"version": 14, "generated": %s, "scope": [], "exclusions": {"patterns": [], "generated": "excluded"}, "entries": {}}',
            json_encode($generated, \JSON_THROW_ON_ERROR),
        ));
    }

    /**
     * @param string $generated a spelling the loader must accept
     * @param string $expectedUtc the instant it names, in UTC
     */
    #[Test]
    #[TestWith(['2026-08-05T12:00:00+03:00', '2026-08-05T09:00:00+00:00'])]
    #[TestWith(['2026-08-05T12:00:00Z', '2026-08-05T12:00:00+00:00'])]
    #[TestWith(['2026-08-05T12:00:00.123456+03:00', '2026-08-05T09:00:00+00:00'])]
    public function itAcceptsEveryIso8601SpellingTheContractNames(string $generated, string $expectedUtc): void
    {
        $baseline = $this->loadJson(\sprintf(
            '{"version": 14, "generated": %s, "scope": [], "exclusions": {"patterns": [], "generated": "excluded"}, "entries": {}}',
            json_encode($generated, \JSON_THROW_ON_ERROR),
        ));

        self::assertSame(
            $expectedUtc,
            $baseline->generated->setTimezone(new DateTimeZone('UTC'))->format('c'),
        );
    }

    /**
     * The recorded scope is normalised, so a hand-written one becomes normalised
     * on the way in rather than being carried into a comparison as spelled.
     */
    #[Test]
    public function itNormalizesAScopeTheFileSpelledLoosely(): void
    {
        $baseline = $this->loadJson(<<<'JSON'
            {
                "version": 14,
                "generated": "2026-08-05T12:00:00+03:00",
                "scope": ["tests/", "src", "src/", "src"],
                "exclusions": {"patterns": [], "generated": "excluded"},
                "entries": {}
            }
            JSON);

        self::assertSame(['src', 'tests'], $baseline->scope);
    }

    /**
     * The key separator cannot occur in a finding a rule emitted, but a
     * baseline file is arbitrary JSON and may spell any code point. A
     * component carrying it could shift the boundaries of the identity key,
     * so the entry is refused rather than trusted.
     */
    #[Test]
    public function itTurnsAnEntryWhoseComponentsCarryTheKeySeparatorInert(): void
    {
        $baseline = $this->loadJson((string) json_encode([
            'version' => 14,
            'generated' => '2026-08-05T12:00:00+03:00',
            'scope' => [],
            'exclusions' => ['patterns' => [], 'generated' => 'excluded'],
            'entries' => [
                // The separator inside the symbol key itself.
                "class:App\u{1F}Foo" => [
                    ['channel' => 'code-smell.goto', 'count' => 1],
                ],
                'class:App\\Bar' => [
                    // Inside the channel.
                    ['channel' => "code-smell\u{1F}.goto", 'count' => 1],
                    // Inside the edge target.
                    [
                        'channel' => 'architecture.layer-violation',
                        'edge' => ['target' => "class:App\u{1F}Db"],
                        'count' => 1,
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR));

        self::assertSame(0, $baseline->count(), 'None of the three may become an applicable entry.');
        self::assertCount(3, $baseline->inertEntries);

        foreach ($baseline->inertEntries as $inert) {
            self::assertSame(InertEntryReason::Malformed, $inert->reason);
            self::assertStringContainsString('separator', $inert->detail);
        }
    }

    /**
     * The other end of the same invariant: a channel, symbol and edge from a
     * real finding are always accepted, so the check cannot cost a user a
     * suppression they legitimately recorded.
     */
    #[Test]
    public function itAcceptsTheComponentsARuleActuallyEmits(): void
    {
        $baseline = $this->loadJson(<<<'JSON'
            {
                "version": 14,
                "generated": "2026-08-05T12:00:00+03:00",
                "scope": [],
                "exclusions": {"patterns": [], "generated": "excluded"},
                "entries": {
                    "class:App\\Web\\Controller": [
                        {
                            "channel": "architecture.layer-violation",
                            "edge": { "target": "class:App\\Db\\Connection", "type": "new" },
                            "count": 1
                        }
                    ]
                }
            }
            JSON);

        self::assertSame(1, $baseline->count());
        self::assertSame([], $baseline->inertEntries);
    }

    #[Test]
    public function itRejectsInvalidJson(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Invalid JSON/');

        $this->loadJson('{ not json');
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideInvalidPreflightDocuments(): iterable
    {
        yield 'invalid JSON' => ['{ not json', 'Invalid JSON'];
        yield 'old version' => [str_replace('"version": 14', '"version": 13', self::canonicalDocument()), 'version 13'];
        yield 'numeric entry object key' => [str_replace(
            '{"channel":"complexity.ccn"',
            '{"0":"unknown","channel":"complexity.ccn"',
            self::canonicalDocument(),
        ), 'Unknown baseline key "0"'];
    }

    #[Test]
    #[DataProvider('provideInvalidPreflightDocuments')]
    public function itPreflightsGrammarBeforeSemanticLoad(string $contents, string $reason): void
    {
        $path = $this->put($contents, 'preflight.json');

        try {
            (new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($path);
            self::fail('Invalid document grammar was accepted before the run.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString($reason, $refusal->getMessage());
        }
    }

    #[Test]
    public function itLoadsOnlyThePreflightBytesAfterSourceReplacement(): void
    {
        $original = self::canonicalDocument();
        $path = $this->put($original, 'held.json');
        $document = (new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($path);
        file_put_contents($path, str_replace('["src","tests"]', '["changed"]', $original));

        $loaded = $this->loader->load($document);

        self::assertSame(['src', 'tests'], $loaded->scope);
        self::assertSame(hash('sha256', $original), $loaded->sourceContentHash);
    }

    #[Test]
    public function itRejectsAMissingFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/not found/');

        $this->loader->load((new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($this->tempDir . '/absent.json'));
    }

    /**
     * Every envelope failure is a whole-document refusal, never a keyed
     * position: nothing about "version", "generated" or "scope" being wrong
     * points at one key among several, the whole file is untrusted.
     */
    #[Test]
    public function itRefusesAnUnreadableEnvelopeAsAWholeDocumentCarrier(): void
    {
        $path = $this->tempDir . '/absent.json';

        try {
            $this->loader->load((new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($path));
            self::fail('Expected a ConfigurationRefusal.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertCount(1, $refusal->sources());
            self::assertSame(ConfigurationSource::BaselineFile, $refusal->sources()[0]->source());
            self::assertSame($path, $refusal->sources()[0]->locator());
            self::assertNull($refusal->position());
            self::assertStringContainsString('not found', $refusal->summary());
        }
    }

    /**
     * One bad line must not cost a user the other thousand.
     */
    #[Test]
    public function itKeepsLoadingWhenOneEntryIsUnusable(): void
    {
        $baseline = $this->loadJson(<<<'JSON'
            {
                "version": 14,
                "generated": "2026-08-05T12:00:00+03:00",
                "scope": ["src"],
                "exclusions": {"patterns": [], "generated": "excluded"},
                "entries": {
                    "callable:App\\Good::method": [
                        {
                            "channel": "complexity.ccn",
                            "magnitudes": [25]
                        }
                    ],
                    "callable:App\\Bad::method": [
                        { "channel": "this.channel", "count": 1 },
                        { "channel": "code-smell.goto", "count": 1, "mode": "whatever" }
                    ]
                }
            }
            JSON);

        self::assertSame(1, $baseline->count());
        self::assertCount(2, $baseline->inertEntries);
        self::assertEqualsCanonicalizing(
            [InertEntryReason::UndeclaredChannel, InertEntryReason::UnrecognizedMode],
            array_map(static fn($entry) => $entry->reason, $baseline->inertEntries),
        );
    }

    #[Test]
    public function itTurnsAMalformedSymbolBucketInert(): void
    {
        foreach ([
            '{"0":{"channel":"complexity.ccn","magnitudes":[25],"unknown_key":"retain me"}}',
            '{"0":{"channel":"complexity.ccn","magnitudes":[25]}}',
            '{"channel":"code-smell.goto"}',
            '{}',
        ] as $bucket) {
            $baseline = $this->loadJson(str_replace('BUCKET', $bucket, <<<'JSON'
                {
                    "version": 14,
                    "generated": "2026-08-05T12:00:00+03:00",
                    "scope": ["src"],
                    "exclusions": {"patterns": [], "generated": "excluded"},
                    "entries": { "callable:App\\Foo::bar": BUCKET }
                }
                JSON));

            self::assertSame(0, $baseline->count());
            self::assertCount(1, $baseline->inertEntries);
            self::assertSame(InertEntryReason::Malformed, $baseline->inertEntries[0]->reason);
            self::assertInstanceOf(stdClass::class, $baseline->inertEntries[0]->raw);
            self::assertSame($bucket, json_encode($baseline->inertEntries[0]->raw, \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * With nothing in the file to say which of two entries for one identity
     * was meant, applying either would be a guess — and the guess suppresses.
     */
    #[Test]
    public function itDemotesEveryEntryOfARepeatedIdentityNotOnlyTheRepeats(): void
    {
        $baseline = $this->loadJson(<<<'JSON'
            {
                "version": 14,
                "generated": "2026-08-05T12:00:00+03:00",
                "scope": ["src"],
                "exclusions": {"patterns": [], "generated": "excluded"},
                "entries": {
                    "callable:App\\Foo::bar": [
                        { "channel": "code-smell.goto", "count": 1 },
                        { "channel": "code-smell.goto", "count": 5 }
                    ]
                }
            }
            JSON);

        self::assertSame(0, $baseline->count());
        self::assertCount(2, $baseline->inertEntries);
        self::assertSame(InertEntryReason::DuplicateIdentity, $baseline->inertEntries[0]->reason);
    }

    /**
     * A line the parser rejected still claims its identity, so the line beside
     * it stops applying — otherwise which of the two survives is decided by
     * which one happened to parse.
     */
    #[Test]
    public function itDemotesAnApplicableEntryWhoseIdentityAnInertLineAlsoClaims(): void
    {
        $baseline = $this->loadJson(<<<'JSON'
            {
                "version": 14,
                "generated": "2026-08-05T12:00:00+03:00",
                "scope": ["src"],
                "exclusions": {"patterns": [], "generated": "excluded"},
                "entries": {
                    "callable:App\\Foo::bar": [
                        { "channel": "code-smell.goto", "count": 1 },
                        { "channel": "code-smell.goto", "magnitudes": [5] }
                    ]
                }
            }
            JSON);

        self::assertSame(0, $baseline->count());
        self::assertCount(2, $baseline->inertEntries);
        self::assertSame(
            [InertEntryReason::ShapeMismatch, InertEntryReason::DuplicateIdentity],
            array_map(
                static fn($entry): InertEntryReason => $entry->reason,
                $baseline->inertEntries,
            ),
        );
    }

    #[Test]
    public function itKeepsTwoEntriesUnderOneSymbolThatDifferOnlyByEdge(): void
    {
        $baseline = $this->loadJson(<<<'JSON'
            {
                "version": 14,
                "generated": "2026-08-05T12:00:00+03:00",
                "scope": ["src"],
                "exclusions": {"patterns": [], "generated": "excluded"},
                "entries": {
                    "class:App\\Web\\Controller": [
                        {
                            "channel": "architecture.layer-violation",
                            "edge": { "target": "class:App\\Db\\Connection", "type": "new" },
                            "count": 1
                        },
                        {
                            "channel": "architecture.layer-violation",
                            "edge": { "target": "class:App\\Db\\Statement", "type": "new" },
                            "count": 1
                        }
                    ]
                }
            }
            JSON);

        self::assertSame(2, $baseline->count());
        self::assertSame([], $baseline->inertEntries);
    }

    /**
     * Pins which route each file takes. Without this, both fast-path
     * assertions would still pass with the fast path deleted, because the
     * fallback answers everything.
     */
    #[Test]
    public function itRecognisesTheCanonicalLayoutAndDeclinesAnyOther(): void
    {
        $reader = new CanonicalBaselineReader(
            new BaselineEntryParser(StubChannelDeclarationRegistry::withDefaults()),
        );

        $canonical = self::canonicalDocument();
        $reflowed = (string) json_encode(
            json_decode($canonical, true, 512, \JSON_THROW_ON_ERROR),
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES,
        );

        self::assertNotNull($reader->read((new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($this->put($canonical, 'canonical.json'))));
        self::assertNull($reader->read((new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($this->put($reflowed, 'reflowed.json'))));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itRetiresEveryClosureEntryOfAVersionFourteenDocumentUnderTheSelectorItHadBefore(bool $canonical): void
    {
        $this->loader = new BaselineLoader(new BaselineEntryParser(self::closureDeclarations()));
        $legacy = $this->loadJson(self::closureDocument(14, $canonical), 'legacy.json');
        $current = $this->loadJson(self::closureDocument(15, $canonical), 'current.json');

        self::assertSame(
            [self::CLOSURE_METHOD_OWNER, self::CLOSURE_FILE_LITERAL],
            array_map(static fn($entry): string => $entry->identity->subjectKey, $legacy->entries),
        );
        $retired = [];
        foreach ($legacy->inertEntries as $entry) {
            self::assertSame(InertEntryReason::RetiredClosureIdentity, $entry->reason, $entry->subjectKey);
            self::assertStringContainsString('version 14', $entry->detail);
            $retired[$entry->subjectKey] = $entry->selector->value;
        }
        ksort($retired);

        $applicable = [];
        foreach ($current->entries as $entry) {
            $applicable[$entry->identity->subjectKey] = $entry->selector()->value;
        }
        self::assertCount(1, $current->inertEntries);
        self::assertSame(InertEntryReason::UndeclaredChannel, $current->inertEntries[0]->reason);
        $applicable[$current->inertEntries[0]->subjectKey] = $current->inertEntries[0]->selector->value;
        $closures = array_intersect_key($applicable, array_flip(self::CLOSURE_KEYS));
        ksort($closures);

        self::assertSame(self::CLOSURE_KEYS, array_keys($retired));
        self::assertSame($closures, $retired);
    }

    #[Test]
    public function itLoadsAVersionFourteenDocumentWithoutClosureEntriesAsItsCurrentVersionTwin(): void
    {
        $legacy = $this->loadJson(self::canonicalDocument(), 'legacy.json');
        $current = $this->loadJson(str_replace('"version": 14', '"version": 15', self::canonicalDocument()), 'current.json');

        self::assertNotSame([], $legacy->entries);
        self::assertNotSame([], $legacy->inertEntries);
        self::assertSame(self::describe($current), self::describe($legacy));
    }

    private static function closureDeclarations(): StubChannelDeclarationRegistry
    {
        $declarations = StubChannelDeclarationRegistry::withDefaults();
        $declarations->declare('code-smell.goto', ChannelDeclaration::occurrence(SymbolLevel::File));

        return $declarations;
    }

    private static function closureDocument(int $version, bool $canonical): string
    {
        $entries = [
            self::CLOSURE_METHOD_OWNER => [['channel' => 'complexity.ccn', 'magnitudes' => [30]]],
            self::CLOSURE_KEYS[0] => [['channel' => 'complexity.ccn', 'magnitudes' => [9]]],
            self::CLOSURE_KEYS[1] => [['channel' => 'complexity.ccn', 'magnitudes' => [12]]],
            self::CLOSURE_KEYS[2] => [['channel' => 'nonsense.not-a-channel', 'count' => 1]],
            self::CLOSURE_FILE_LITERAL => [['channel' => 'code-smell.goto', 'count' => 1]],
        ];
        if (!$canonical) {
            return json_encode([
                'version' => $version,
                'generated' => '2026-08-05T12:00:00+03:00',
                'scope' => ['src'],
                'exclusions' => ['patterns' => [], 'generated' => 'excluded'],
                'entries' => $entries,
            ], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR);
        }
        ksort($entries, \SORT_STRING);
        $blocks = [];
        foreach ($entries as $subject => $payloads) {
            $blocks[] = '    ' . json_encode($subject, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . ": [\n      "
                . json_encode($payloads[0], \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n    ]";
        }

        return "{\n  \"version\": {$version},\n  \"generated\": \"2026-08-05T12:00:00+03:00\",\n  \"scope\": [\"src\"],\n"
            . "  \"exclusions\": {\"patterns\":[],\"generated\":\"excluded\"},\n  \"entries\": {\n"
            . implode(",\n", $blocks) . "\n  }\n}\n";
    }

    private function put(string $json, string $name): string
    {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, $json);

        return $path;
    }

    /**
     * The canonical layout and the same document reformatted are read by two
     * different routes; a user who reflows the file by hand must still get the
     * baseline the writer meant.
     */
    #[Test]
    public function itReadsACanonicalFileAndAReflowedCopyOfItIdentically(): void
    {
        $canonical = self::canonicalDocument();

        $fast = $this->loadJson($canonical, 'canonical.json');
        $reflowed = $this->loadJson(
            (string) json_encode(
                json_decode($canonical, true, 512, \JSON_THROW_ON_ERROR),
                \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES,
            ),
            'reflowed.json',
        );

        self::assertSame(
            self::describe($fast),
            self::describe($reflowed),
            'the reflowed copy took the fallback route and must still mean the same baseline',
        );
    }

    #[Test]
    public function itHashesTheFileTheSameWayOnEitherRoute(): void
    {
        $canonical = self::canonicalDocument();

        $loaded = $this->loadJson($canonical, 'canonical.json');

        self::assertSame(hash('sha256', $canonical), $loaded->sourceContentHash);
    }

    #[Test]
    public function itReadsACanonicalFileWithNoEntries(): void
    {
        $baseline = $this->loadJson(
            "{\n  \"version\": 14,\n  \"generated\": \"2026-08-05T12:00:00+03:00\",\n"
            . "  \"scope\": [\"src\"],\n  \"exclusions\": {\"patterns\": [], \"generated\": \"excluded\"},\n  \"entries\": {}\n}\n",
            'empty.json',
        );

        self::assertSame([], $baseline->entries);
        self::assertSame([], $baseline->inertEntries);
        self::assertSame(['src'], $baseline->scope);
    }

    /**
     * A canonical envelope is still checked: recognising the layout must not
     * become a way past the version gate.
     */
    #[Test]
    public function itRejectsAnUnsupportedVersionWrittenInTheCanonicalLayout(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported baseline version: 4');

        $this->loadJson(
            "{\n  \"version\": 4,\n  \"generated\": \"2026-08-05T12:00:00+03:00\",\n"
            . "  \"scope\": [\"src\"],\n  \"entries\": {}\n}\n",
            'v4.json',
        );
    }

    /**
     * A comma between two subject blocks is mandatory, and `json_decode`
     * rejects the document without it. Reading it anyway would apply ceilings
     * out of a file the loader is supposed to refuse outright.
     */
    #[Test]
    public function itDeclinesASubjectBlockClosedWithoutACommaBeforeTheNext(): void
    {
        $broken = str_replace("    ],\n", "    ]\n", self::canonicalDocument());

        self::assertNull(json_decode($broken, true), 'the fixture must be invalid JSON, or it proves nothing');
        self::assertNull(CanonicalBaselineReader::grammarEnvelope($broken, $this->put($broken, 'no-comma.json')));
    }

    /**
     * The mirror case, and the everyday one: deleting the last subject block
     * by hand leaves the block before it closed with a comma and nothing after
     * it to separate.
     */
    #[Test]
    public function itDeclinesATrailingCommaAfterTheLastSubjectBlock(): void
    {
        $broken = self::replaceLast("    ]\n", "    ],\n", self::canonicalDocument());

        self::assertNull(json_decode($broken, true), 'the fixture must be invalid JSON, or it proves nothing');
        self::assertNull(CanonicalBaselineReader::grammarEnvelope($broken, $this->put($broken, 'extra-comma.json')));
    }

    /**
     * A subject block has to end on its own closing line. Accepting whatever
     * line happens to follow the entries would swallow a truncated block.
     */
    #[Test]
    public function itDeclinesASubjectBlockClosedByAnythingElse(): void
    {
        $broken = str_replace("    ],\n", "    } ,\n", self::canonicalDocument());

        self::assertNull(CanonicalBaselineReader::grammarEnvelope($broken, $this->put($broken, 'bad-closer.json')));
    }

    /**
     * Bytes after the closing brace belong to a different document. Accepting
     * them would mean answering about a file only half of which was read.
     */
    #[Test]
    public function itDeclinesBytesAfterTheClosingBrace(): void
    {
        foreach (['trailing-line.json' => "{}\n", 'trailing-fragment.json' => 'junk'] as $name => $suffix) {
            $broken = self::canonicalDocument() . $suffix;

            self::assertNull(json_decode($broken, true), 'the fixture must be invalid JSON, or it proves nothing');
            self::assertNull(CanonicalBaselineReader::grammarEnvelope($broken, $this->put($broken, $name)), $name);
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function canonicalDuplicateKeys(): iterable
    {
        $document = self::canonicalDocument();
        yield 'envelope' => [
            str_replace("  \"scope\": [\"src\",\"tests\"],\n", "  \"scope\": [\"src\"],\n  \"scope\": [\"src\",\"tests\"],\n", $document),
            ['scope'],
        ];
        yield 'subject bucket' => [
            str_replace('"class:App\\\\Legacy\\\\Report"', '"callable:App\\\\OrderService::calculate"', $document),
            ['entries', 'callable:App\OrderService::calculate'],
        ];
    }

    /** @param list<string> $position */
    #[Test]
    #[DataProvider('canonicalDuplicateKeys')]
    public function itRefusesCanonicalDuplicateJsonMembersAtTheirKeyPosition(string $document, array $position): void
    {
        self::assertNotNull(json_decode($document, true, 512, \JSON_THROW_ON_ERROR));
        $path = $this->put($document, 'duplicate-canonical.json');
        try {
            $this->loader->load((new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($path));
            self::fail('A repeated canonical JSON member must be refused.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertStringContainsString('duplicate', strtolower($refusal->summary()));
            self::assertSame($position, $refusal->position()?->segments);
        }
    }

    #[Test]
    public function itDeclinesARepeatedSubjectKeyTheWholeDocumentPathWouldCollapse(): void
    {
        $entry = '{"channel":"complexity.ccn","magnitudes":[%d]}';

        $repeated = "{\n"
            . "  \"version\": 14,\n"
            . "  \"generated\": \"2026-08-05T12:00:00+03:00\",\n"
            . "  \"scope\": [\"src\"],\n"
            . "  \"exclusions\": {\"patterns\": [], \"generated\": \"excluded\"},\n"
            . "  \"entries\": {\n"
            . "    \"callable:App\\\\OrderService::calculate\": [\n"
            . '      ' . \sprintf($entry, 70) . "\n"
            . "    ],\n"
            . "    \"callable:App\\\\OrderService::calculate\": [\n"
            . '      ' . \sprintf($entry, 90) . "\n"
            . "    ]\n"
            . "  }\n"
            . "}\n";

        $repeated = str_replace("  \"version\":", " \"version\":", $repeated);
        $path = $this->put($repeated, 'repeated-subject.json');

        self::assertNull(CanonicalBaselineReader::grammarEnvelope($repeated, $path));

        $loaded = $this->loader->load((new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($path));

        self::assertCount(1, $loaded->entries, 'the whole-document path keeps one of the two');
        self::assertSame(
            [90.0],
            $loaded->entries[0]->toArray()['magnitudes'] ?? null,
            'and it keeps the last',
        );
    }

    #[Test]
    public function itDeclinesARepeatedEnvelopeField(): void
    {
        $repeated = str_replace(
            "  \"scope\": [\"src\",\"tests\"],\n",
            "  \"scope\": [\"src\"],\n  \"scope\": [\"src\",\"tests\"],\n",
            self::canonicalDocument(),
        );

        $repeated = str_replace("  \"version\":", " \"version\":", $repeated);
        $path = $this->put($repeated, 'repeated-envelope.json');

        self::assertNull(CanonicalBaselineReader::grammarEnvelope($repeated, $path));
        self::assertSame(['src', 'tests'], $this->loader->load((new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($path))->scope);
    }

    #[Test]
    public function itRetainsTheDocumentedRepeatedKeyLimitForNoncanonicalFallback(): void
    {
        $document = '{"version":14,"generated":"2026-08-05T12:00:00+03:00","scope":["src"],"scope":["src","tests"],"exclusions":{"patterns":[],"generated":"excluded"},"entries":{}}';

        $loaded = $this->loadJson($document, 'noncanonical-repeated-scope.json');

        self::assertSame(['src', 'tests'], $loaded->scope);

        $laterDecline = str_replace(
            "  }\n}",
            " }\n}",
            str_replace("  \"scope\": [\"src\",\"tests\"],\n", "  \"scope\": [\"src\"],\n  \"scope\": [\"src\",\"tests\"],\n", self::canonicalDocument()),
        );
        self::assertSame(['src', 'tests'], $this->loadJson($laterDecline, 'late-noncanonical-repeat.json')->scope);
    }

    #[Test]
    public function itRetainsNativeLastKeyBehaviorForCanonicalEntryObjects(): void
    {
        $document = str_replace(
            '{"channel":"complexity.ccn","magnitudes":[25]}',
            '{"channel":"invalid.first","channel":"complexity.ccn","magnitudes":[25]}',
            self::canonicalDocument(),
        );

        $loaded = $this->loadJson($document, 'canonical-repeated-entry-member.json');

        self::assertContains(
            'complexity.ccn',
            array_map(static fn($entry): string => $entry->identity->channel->code, $loaded->entries),
        );
    }

    #[Test]
    public function itSpendsTheSameNestingBudgetOnAnEntryAsTheWholeDocumentPath(): void
    {
        foreach ([509 => 'accepted', 510 => 'declined'] as $nesting => $expected) {
            $document = self::deepEntryDocument($nesting);
            $path = $this->put($document, 'deep-' . $nesting . '.json');

            $wholeDocument = json_decode($document, true) !== null;
            $fastPath = CanonicalBaselineReader::grammarEnvelope($document, $path) !== null;

            self::assertSame($expected === 'accepted', $wholeDocument, "whole document, nesting {$nesting}");
            self::assertSame($wholeDocument, $fastPath, "the two paths must agree at nesting {$nesting}");
        }
    }

    /**
     * Every remaining shape the recogniser must decline. Each case breaks one
     * distinct expectation, so a guard that stops holding takes its case down
     * with it.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideUnrecognisedShapes(): iterable
    {
        $canonical = self::canonicalDocument();

        yield 'document not opened on its own line' => ['{"version": 14}'];
        yield 'document opened with a bracket' => ["[\n" . substr($canonical, 2)];
        yield 'envelope field indented four spaces' => [str_replace("  \"version\"", "    \"version\"", $canonical)];
        yield 'envelope field without its comma' => [str_replace("  \"version\": 14,\n", "  \"version\": 12\n", $canonical)];
        yield 'envelope value that is not JSON' => [str_replace('"scope": ["src","tests"]', '"scope": [src]', $canonical)];
        yield 'subject key indented two spaces' => [str_replace("    \"class:", "  \"class:", $canonical)];
        yield 'subject key that is not a JSON string' => [str_replace("    \"class:App\\\\Legacy\\\\Report\":", '    class:App\Legacy\Report:', $canonical)];
        yield 'entry indented four spaces' => [str_replace("      {\"channel\":\"complexity.wmc", "    {\"channel\":\"complexity.wmc", $canonical)];
        // Tabs are legal JSON whitespace, so this one stays a valid document
        // and is declined purely for not being the layout.
        yield 'entry indented with tabs' => [str_replace("      {\"channel\":\"complexity.wmc", "\t\t\t\t\t\t{\"channel\":\"complexity.wmc", $canonical)];
        yield 'entry line that is not JSON' => [str_replace('{"channel":"complexity.wmc","magnitudes":[70]}', '{"channel": unquoted}', $canonical)];
        yield 'entries object never closed' => [str_replace("  }\n}\n", "}\n", $canonical)];
        yield 'last line without its newline' => [rtrim($canonical, "\n")];
    }

    #[Test]
    #[DataProvider('provideUnrecognisedShapes')]
    public function itDeclinesEveryShapeItDoesNotRecognise(string $document): void
    {
        self::assertNull(CanonicalBaselineReader::grammarEnvelope($document, $this->put($document, 'shape.json')));
    }

    /**
     * An entry whose own nesting is exactly $nesting containers deep, alone in
     * an otherwise minimal canonical document.
     */
    private static function deepEntryDocument(int $nesting): string
    {
        $magnitudes = '1';
        for ($level = 0; $level < $nesting - 2; $level++) {
            $magnitudes = '[' . $magnitudes . ']';
        }

        return "{\n"
            . "  \"version\": 14,\n"
            . "  \"generated\": \"2026-08-05T12:00:00+03:00\",\n"
            . "  \"scope\": [\"src\"],\n"
            . "  \"exclusions\": {\"patterns\": [], \"generated\": \"excluded\"},\n"
            . "  \"entries\": {\n"
            . "    \"class:App\\\\Deep\": [\n"
            . "      {\"channel\":\"complexity.wmc\",\"magnitudes\":" . $magnitudes . "}\n"
            . "    ]\n"
            . "  }\n"
            . "}\n";
    }

    private static function replaceLast(string $search, string $replace, string $subject): string
    {
        $at = strrpos($subject, $search);

        return $at === false ? $subject : substr_replace($subject, $replace, $at, \strlen($search));
    }

    /**
     * Two subjects, several entries under one of them, and a line the parser
     * cannot make an entry of — the shapes a subject block can take.
     */
    private static function canonicalDocument(): string
    {
        return "{\n"
            . "  \"version\": 14,\n"
            . "  \"generated\": \"2026-08-05T12:00:00+03:00\",\n"
            . "  \"scope\": [\"src\",\"tests\"],\n"
            . "  \"exclusions\": {\"patterns\": [], \"generated\": \"excluded\"},\n"
            . "  \"entries\": {\n"
            . "    \"callable:App\\\\OrderService::calculate\": [\n"
            . "      {\"channel\":\"complexity.cognitive\",\"magnitudes\":[18]},\n"
            . "      {\"channel\":\"complexity.ccn\",\"magnitudes\":[25]},\n"
            . "      {\"channel\":\"nonsense.not-a-channel\",\"count\":1}\n"
            . "    ],\n"
            . "    \"class:App\\\\Legacy\\\\Report\": [\n"
            . "      {\"channel\":\"complexity.wmc\",\"magnitudes\":[70]}\n"
            . "    ]\n"
            . "  }\n"
            . "}\n";
    }

    /**
     * Observable state rather than counts: two paths agreeing on how many
     * entries there are says nothing about them being the same entries.
     *
     * @return list<string>
     */
    private static function describe(\Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline $baseline): array
    {
        $described = [
            'generated=' . $baseline->generated->format('c'),
            'scope=' . implode(',', $baseline->scope),
        ];

        foreach ($baseline->entries as $entry) {
            $described[] = 'entry ' . $entry->identity->key()
                . ' ' . (string) json_encode($entry->toArray(), \JSON_THROW_ON_ERROR);
        }

        foreach ($baseline->inertEntries as $entry) {
            $described[] = 'inert ' . $entry->subjectKey . ' ' . $entry->reason->name
                . ' ' . $entry->detail
                . ' ' . (string) json_encode($entry->raw, \JSON_THROW_ON_ERROR);
        }

        return $described;
    }

    private function loadJson(
        string $json,
        string $name = 'baseline.json',
    ): \Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, $json);

        return $this->loader->load((new \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentReader())->preflight($path));
    }
}
