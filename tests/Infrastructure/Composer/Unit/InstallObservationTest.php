<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Composer\Unit;

use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallSessionInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;
use Qualimetrix\Infrastructure\Composer\Observation\InstallFile;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use Qualimetrix\Infrastructure\Composer\Observation\InstallObservation;
use Qualimetrix\Infrastructure\Composer\Observation\InstallProof;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

#[CoversClass(InstallObservation::class)]
final class InstallObservationTest extends TestCase
{
    private string $root;
    private ComposerManifestReader $manifests;
    private ComposerAutoloadMap $map;
    private DeclaredSupertypeReader $reader;
    private InstallLimits $limits;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/qmx_install_' . bin2hex(random_bytes(8));
        mkdir($root . '/lib', 0o700, true);
        $this->root = (string) realpath($root);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"Lib\\\\":"lib/"}},"config":{"vendor-dir":"deps"}}');
        file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class Base extends ParentType {}');
        $this->manifests = new ComposerManifestReader();
        $this->map = new ComposerAutoloadMap($this->manifests);
        $this->reader = new DeclaredSupertypeReader($this->map);
        $this->limits = new InstallLimits(100000, 10000000, 10000);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itCapturesBothCustomVendorFilesWithoutDemandOrLiveMapWarmup(): void
    {
        $custom = $this->root . '/deps/composer';
        mkdir($custom, 0o700, true);
        mkdir($this->root . '/vendor/composer', 0o700, true);
        $files = ['installed.json' => '{"packages":[]}', 'autoload_classmap.php' => '<?php return [];'];
        foreach ($files as $name => $bytes) {
            file_put_contents($custom . '/' . $name, $bytes);
            file_put_contents($this->root . '/vendor/composer/' . $name, 'wrong');
        }

        $proof = $this->start()->seal([], 0);
        self::assertNotNull($proof);
        self::assertTrue($proof->reusable);
        self::assertSame([], $proof->answers);
        self::assertSame([], $proof->demands);
        self::assertArrayNotHasKey('placements', $proof->metadata);
        foreach ($files as $name => $bytes) {
            self::assertContains([$custom . '/' . $name, \strlen($bytes), hash('sha256', $bytes)], $proof->metadata['files']);
        }
        self::assertNotContains(hash('sha256', 'wrong'), array_column($proof->metadata['files'], 2));
        file_put_contents($custom . '/autoload_classmap.php', '<?php return ["NewType" => $baseDir . "/new.php"];');
        file_put_contents($this->root . '/new.php', '<?php class NewType {}');
        self::assertTrue($this->reader->supertypesOf('NewType')->placed);
    }

    #[Test]
    public function itRecordsMissingVendorFilesAndUsesEachLocatedRootsManifestInIsolation(): void
    {
        $nested = $this->root . '/nested';
        mkdir($this->root . '/vendor/composer', 0o700, true);
        file_put_contents($this->root . '/vendor/composer/installed.json', 'ignored');
        mkdir($nested . '/packages/composer', 0o700, true);
        file_put_contents($nested . '/composer.json', '{"name":false,"config":{"vendor-dir":"packages"}}');
        $installed = $nested . '/packages/composer/installed.json';
        file_put_contents($installed, '{');
        $proof = $this->start([$nested])->seal([], 0);
        self::assertNotNull($proof);
        self::assertTrue($proof->reusable);
        self::assertSame([], $this->manifests->observedIssues());
        self::assertNotContains(hash('sha256', 'ignored'), array_column($proof->metadata['files'], 2));
        self::assertContains([$installed, 1, hash('sha256', '{')], $proof->metadata['files']);
        self::assertContains([$nested . '/packages/composer/autoload_classmap.php'], $proof->metadata['missing']);
        self::assertContains([$this->root . '/deps/composer/installed.json'], $proof->metadata['missing']);
        self::assertContains([$this->root . '/deps/composer/autoload_classmap.php'], $proof->metadata['missing']);
    }

    #[Test]
    public function itUsesThePreflightAbsoluteVendorDirectoryAfterTheManifestChanges(): void
    {
        $vendor = $this->root . '/absolute';
        mkdir($vendor . '/composer', 0o700, true);
        file_put_contents($vendor . '/composer/installed.json', '{}');
        file_put_contents($this->root . '/composer.json', json_encode(['config' => ['vendor-dir' => $vendor]], \JSON_THROW_ON_ERROR));
        $session = $this->start();
        file_put_contents($this->root . '/composer.json', '{}');
        $proof = $session->seal([], 0);
        self::assertNotNull($proof);
        self::assertFalse($proof->reusable);
        self::assertContains([$vendor . '/composer/installed.json', 2, hash('sha256', '{}')], $proof->metadata['files']);
        self::assertContains([$vendor . '/composer/autoload_classmap.php'], $proof->metadata['missing']);
    }

    #[Test]
    public function itNeverProvesAnAbsentVendorFileFromANonregularEntry(): void
    {
        mkdir($this->root . '/deps/composer/installed.json', 0o700, true);
        $session = $this->start();
        self::assertNull($session->seal([], 0));
        self::assertFalse($session->limitExceeded());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itChargesTheSameMetadataBytesWithAndWithoutGraphDemand(bool $demand): void
    {
        mkdir($this->root . '/deps/composer', 0o700, true);
        $files = [
            '/deps/composer/installed.json' => '{"packages":[]}' . str_repeat(' ', 131072),
            '/deps/composer/autoload_classmap.php' => '<?php return [];' . str_repeat(' ', 65536),
            // Leave room in the independent placement ledger for a busy temporary directory.
            '/composer.lock' => str_repeat('l', 4 * 1024 * 1024),
        ];
        $total = (int) filesize($this->root . '/composer.json');
        foreach ($files as $name => $contents) {
            self::assertSame(\strlen($contents), file_put_contents($this->root . $name, $contents));
            $total += \strlen($contents);
        }
        foreach ([$total, $total - 1] as $limit) {
            $this->limits = new InstallLimits(100000, $limit, 64);
            $session = $this->start();
            $questions = [];
            if ($demand) {
                $spelling = new InstalledExternalClassSpelling($this->reader);
                self::assertSame('Lib\Base', $spelling->declaredSpelling('Lib\Base'));
                $questions[] = ['Lib\Base', 'Lib\Base'];
            }
            $proof = $session->seal($questions, 0);
            self::assertNull($this->manifests->inputs);
            $session->abort();
            self::assertSame($limit < $total, $session->limitExceeded());
            if ($limit < $total) {
                self::assertNull($proof);
                continue;
            }
            self::assertNotNull($proof);
            self::assertTrue($proof->reusable);
            foreach ($files as $name => $contents) {
                self::assertContains([$this->root . $name, \strlen($contents), hash('sha256', $contents)], $proof->metadata['files']);
            }
        }
    }

    #[Test]
    public function itStillUsesAnOrdinaryClassmapWhenItsBytesExhaustTheMetadataAllowance(): void
    {
        mkdir($this->root . '/deps/composer', 0o700, true);
        $source = '<?php return ["Lib\\\\Base" => $baseDir . "/winner.php"];' . str_repeat(' ', 131072);
        file_put_contents($this->root . '/deps/composer/autoload_classmap.php', $source);
        file_put_contents($this->root . '/winner.php', '<?php namespace Lib; class Base extends Winner {}');
        $this->limits = new InstallLimits(100000, 131072, 64);
        $session = $this->start();
        self::assertSame('Lib\Winner', $this->reader->supertypesOf('Lib\Base')->parent);
        self::assertTrue($session->limitExceeded());
        self::assertNull($session->seal([], 0));
        self::assertTrue($session->limitExceeded());
        self::assertSame('Lib\Winner', $this->reader->supertypesOf('Lib\Base')->parent);
    }

    #[Test]
    public function itChargesARepeatedMetadataPathOnceButCountsAnotherFileWithTheSameBytes(): void
    {
        $bytes = str_repeat('x', 8192);
        $first = $this->root . '/first.json';
        $second = $this->root . '/second.json';
        file_put_contents($first, $bytes);
        file_put_contents($second, $bytes);
        $budget = new InstallBudget(new InstallLimits(100, \strlen($bytes), 64));
        $inputs = new InstallInputs(new InstallProof($budget));
        self::assertSame($bytes, $inputs->metadata($first));
        self::assertSame($bytes, $inputs->metadata($first));
        self::assertFalse($budget->limitExceeded);
        self::assertSame($bytes, $inputs->metadata($second));
        self::assertTrue($budget->limitExceeded);
    }

    #[Test]
    public function itRejectsAReplacedHashOnlyInputEvenWhenItsLengthIsUnchanged(): void
    {
        $path = $this->root . '/composer.lock';
        file_put_contents($path, 'old');
        $before = InstallFile::inspect($path);
        self::assertIsArray($before);
        file_put_contents($path . '.new', 'new');
        rename($path . '.new', $path);
        $this->expectException(DeclarationObservationUnavailable::class);
        InstallFile::digestExactly($path, $before);
    }

    #[Test]
    public function itStillLimitsColdMetadataThatMustActuallyBeParsed(): void
    {
        mkdir($this->root . '/deps/composer', 0o700, true);
        file_put_contents($this->root . '/deps/composer/installed.json', '{}' . str_repeat(' ', 64));
        $this->limits = new InstallLimits(100000, 10000000, 64);
        $session = $this->start();
        $this->expectException(ExternalAnswerUnavailable::class);
        try {
            $session->reference()->supertypesOf('Lib\Base');
        } finally {
            $session->abort();
            self::assertTrue($session->limitExceeded());
            self::assertSame('Lib\ParentType', $this->reader->supertypesOf('Lib\Base')->parent);
        }
    }

    #[Test]
    public function itLatchesLateJournalOverflowAcrossAbort(): void
    {
        $this->limits = new InstallLimits(100, 1000000, 10000);
        $session = $this->start();
        for ($i = 0; $i < 101; ++$i) {
            self::assertTrue($this->reader->isConfigured());
        }
        self::assertFalse($session->matches(new InstalledExternalClassSpelling($this->reader), $this->policy($this->reader)));
        $session->abort();
        self::assertTrue($session->limitExceeded());
    }

    #[Test]
    public function itCapturesConsumedBytesPrecedenceAndOnlyRequiredAnswers(): void
    {
        mkdir($this->root . '/deps/composer', 0o700, true);
        $classmap = '<?php return ["Lib\\\\Base" => $baseDir . "/winner.php"];';
        file_put_contents($this->root . '/deps/composer/autoload_classmap.php', $classmap);
        file_put_contents($this->root . '/deps/composer/installed.json', '{"packages":[]}');
        file_put_contents($this->root . '/composer.lock', 'locked');
        $source = '<?php namespace Lib; class Base extends Winner {}';
        file_put_contents($this->root . '/winner.php', $source);
        $manifest = (string) file_get_contents($this->root . '/composer.json');
        $session = $this->start();
        file_put_contents($this->root . '/composer.json', '{}');
        $spelling = new InstalledExternalClassSpelling($this->reader);
        self::assertSame('Lib\Base', $spelling->declaredSpelling('Lib\Base'));
        self::assertNull($spelling->declaredSpelling('Lib\Missing'));
        $this->reader->supertypesOf('Unrelated');
        $reference = $session->reference();
        self::assertTrue($reference->isConfigured());
        self::assertSame('Lib\Winner', $reference->supertypesOf('Lib\Base')->parent);
        self::assertFalse($reference->supertypesOf('Lib\Winner')->placed);
        $proof = $session->seal([['Lib\Base', 'Lib\Base'], ['Lib\Missing', null]], 0);
        self::assertNotNull($proof);
        self::assertFalse($proof->reusable);
        self::assertSame([true, 'Lib\Base', 'Lib\Winner'], $proof->demands);
        self::assertSame(['Lib\Base', 'Lib\Missing', 'Lib\Winner'], array_keys($proof->answers));
        self::assertSame(hash('sha256', $source), $proof->answers['Lib\Base']->digest);
        self::assertSame(\strlen($source), $proof->answers['Lib\Base']->length);
        self::assertSame($this->root . '/winner.php', $proof->answers['Lib\Base']->path);
        self::assertNull($proof->answers['Lib\Missing']->path);
        $metadata = json_encode($proof->metadata, \JSON_THROW_ON_ERROR);
        foreach ([$manifest, $classmap, '{"packages":[]}', 'locked'] as $bytes) {
            self::assertStringContainsString(hash('sha256', $bytes), $metadata);
        }
        self::assertStringNotContainsString('<?php', $metadata);
        self::assertNull($session->seal([], 0));
        $this->expectException(ExternalAnswerUnavailable::class);
        $reference->isConfigured();
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itLeavesNestedDiagnosticsAndLivePlacementsUntouched(bool $refuse): void
    {
        mkdir($this->root . '/nested');
        file_put_contents($this->root . '/nested/composer.json', '{');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $this->map = new ComposerAutoloadMap($this->manifests, logger: $logger);
        $this->reader = new DeclaredSupertypeReader($this->map);
        $session = $this->start([$this->root . '/nested']);
        self::assertFalse($session->reference()->supertypesOf('Lib\Later')->placed);
        self::assertSame(!$refuse, $session->seal([], $refuse ? 1 : 0) !== null);
        self::assertSame([], $this->manifests->observedIssues());
        file_put_contents($this->root . '/nested/composer.json', '{}');
        file_put_contents($this->root . '/lib/Later.php', '<?php namespace Lib; class Later {}');
        self::assertTrue($this->reader->supertypesOf('Lib\Later')->placed);
        self::assertTrue($this->start()->seal([], 0)?->reusable);
    }

    #[Test]
    #[TestWith(['vendor'])]
    #[TestWith(['production'])]
    #[TestWith(['development'])]
    public function itRefusesWideNestedManifestsWithoutPublishingIssuesOrWarmingTheReader(string $section): void
    {
        $nested = $this->root . '/nested';
        mkdir($nested . '/custom/composer', 0o700, true);
        $document = ['config' => ['vendor-dir' => 'custom']];
        if ($section === 'vendor') {
            $document['autoload']['files'] = array_fill(0, 5000, false);
        } else {
            $paths = array_map(static fn(int $index): string => 'p' . $index, range(1, 5000));
            $document[$section === 'production' ? 'autoload' : 'autoload-dev']['psr-4'] = ['Nested\\' => $paths];
        }
        file_put_contents($nested . '/composer.json', json_encode($document, \JSON_THROW_ON_ERROR));
        $this->limits = new InstallLimits(100000, 1000000000, 1000000);
        $session = $this->start([$nested]);
        if ($section !== 'vendor') {
            try {
                $session->reference()->supertypesOf('Nested\Example');
                self::fail('Cold placement must refuse the nested projection.');
            } catch (ExternalAnswerUnavailable) {
                self::assertTrue($session->limitExceeded());
            }
        }
        self::assertNull($session->seal([], 0));
        self::assertTrue($session->limitExceeded());
        self::assertSame([], $this->manifests->observedIssues());
        file_put_contents($nested . '/composer.json', '{"config":{"vendor-dir":"fresh"}}');
        self::assertSame('fresh', $this->manifests->read(AbsolutePath::fromString($nested))->vendorDirectory);
        self::assertSame('Lib\ParentType', $this->reader->supertypesOf('Lib\Base')->parent);
        self::assertTrue($this->start([$nested])->seal([], 0)?->reusable);
    }

    #[Test]
    public function itChargesAPreviouslyDecodedMapBeforeItsFirstExtraMerge(): void
    {
        $paths = array_map(static fn(int $index): string => 'p' . $index, range(1, 100));
        file_put_contents($this->root . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['Lib\\' => ['lib']]],
            'autoload-dev' => ['psr-4' => ['Lib\\' => $paths]],
        ], \JSON_THROW_ON_ERROR));
        $this->limits = new InstallLimits(256, 10000000, 1);
        $session = $this->start();
        $this->expectException(ExternalAnswerUnavailable::class);
        try {
            $session->reference()->supertypesOf('Lib\Base');
        } finally {
            self::assertTrue($session->limitExceeded());
            self::assertNull($session->seal([], 0));
            self::assertSame('Lib\ParentType', $this->reader->supertypesOf('Lib\Base')->parent);
        }
    }

    #[Test]
    public function itRefusesOversizeColdSourcesBeforeCallingTheParser(): void
    {
        $parser = $this->createMock(Parser::class);
        $parser->expects(self::once())->method('parse')->willReturnCallback((new ParserFactory())->createForHostVersion()->parse(...));
        $created = 0;
        $this->reader = new DeclaredSupertypeReader($this->map, additionalParserFactory: static function () use (&$created, $parser): Parser {
            ++$created;

            return $parser;
        });
        $this->limits = new InstallLimits(100000, 10000000, 64);
        file_put_contents($this->root . '/lib/ParentType.php', str_repeat(' ', 65));
        $session = $this->start();
        $reference = $session->reference();
        $base = $reference->supertypesOf('Lib\Base');
        self::assertSame($base, $reference->supertypesOf('Lib\Base'));
        self::assertSame('Lib\ParentType', $base->parent);
        $this->expectException(ExternalAnswerUnavailable::class);
        try {
            $reference->supertypesOf($base->parent);
        } finally {
            self::assertSame(1, $created);
            self::assertNull($session->seal([], 0));
            self::assertTrue($session->limitExceeded());
        }
    }

    #[Test]
    public function itDoesNotCreateAnAdditionalParserForAnOversizedFirstQuestion(): void
    {
        $this->reader = new DeclaredSupertypeReader(
            $this->map,
            additionalParserFactory: static fn(): never => self::fail('Oversized bytes reached the parser factory.'),
        );
        $this->limits = new InstallLimits(100000, 10000000, 1);
        $session = $this->start();
        $this->expectException(ExternalAnswerUnavailable::class);
        try {
            $session->reference()->supertypesOf('Lib\Base');
        } finally {
            $session->abort();
            self::assertTrue($session->limitExceeded());
        }
    }

    #[Test]
    #[TestWith(['seal'])]
    #[TestWith(['abort'])]
    #[TestWith(['malformed'])]
    public function itKeepsTheSharedParserTokensAcrossAdditionalReads(string $finish): void
    {
        $live = (new ParserFactory())->createForHostVersion();
        $this->reader = new DeclaredSupertypeReader($this->map, $live);
        $body = '<?php /*' . str_repeat('onlyCold', 1024) . '*/ namespace Lib; class Extra {';
        file_put_contents($this->root . '/lib/Extra.php', $body . ($finish === 'malformed' ? '' : '}'));
        $session = $this->start();
        self::assertSame('Lib\Base', $this->reader->supertypesOf('Lib\Base')->declaredSpelling);
        $tokens = $live->getTokens();
        self::assertNotEmpty($tokens);
        $answer = $session->reference()->supertypesOf('Lib\Extra');
        self::assertSame($finish === 'malformed', $answer->unreadable !== null);
        self::assertSame($tokens, $live->getTokens());
        if ($finish === 'abort') {
            $session->abort();
        } else {
            self::assertNotNull($session->seal([], 0));
        }
        unset($session, $answer);
        self::assertSame($tokens, $live->getTokens());
    }

    #[Test]
    public function itReleasesTheAdditionalParserAfterEachReadBeforeSealing(): void
    {
        $parsers = [];
        $this->reader = new DeclaredSupertypeReader($this->map, additionalParserFactory: static function () use (&$parsers): Parser {
            $parser = (new ParserFactory())->createForHostVersion();
            $parsers[] = WeakReference::create($parser);

            return $parser;
        });
        file_put_contents($this->root . '/lib/ParentType.php', '<?php namespace Lib; class ParentType {}');
        $session = $this->start();
        $source = $session->reference();
        foreach (['Lib\Base', 'Lib\ParentType'] as $index => $name) {
            self::assertSame($name, $source->supertypesOf($name)->declaredSpelling);
            gc_collect_cycles();
            self::assertCount($index + 1, $parsers);
            foreach ($parsers as $weak) {
                self::assertNull($weak->get());
            }
        }
        self::assertNotNull($session->seal([], 0));
    }

    #[Test]
    #[TestWith(['throw'])]
    #[TestWith(['abort'])]
    #[TestWith(['reenter'])]
    public function itRevokesFailedAdditionalReadsWithoutReplacingTheLiveParser(string $action): void
    {
        $live = (new ParserFactory())->createForHostVersion();
        $additional = self::createStub(Parser::class);
        $this->reader = new DeclaredSupertypeReader($this->map, $live, additionalParserFactory: static fn(): Parser => $additional);
        file_put_contents($this->root . '/lib/Extra.php', '<?php namespace Lib; class Extra {}');
        $session = $this->start();
        $this->reader->supertypesOf('Lib\Base');
        $tokens = $live->getTokens();
        $source = $session->reference();
        $additional->method('parse')->willReturnCallback(static function () use ($action, $session, $source): array {
            if ($action === 'throw') {
                throw new RuntimeException('Unexpected additional parse failure');
            }
            if ($action === 'abort') {
                $session->abort();
            } else {
                $source->isConfigured();
            }

            return [];
        });
        try {
            $source->supertypesOf('Lib\Extra');
            self::fail('The failed read must not return an answer.');
        } catch (ExternalAnswerUnavailable) {
            self::assertNotSame('throw', $action);
        } catch (RuntimeException $error) {
            self::assertSame('throw', $action);
            self::assertSame('Unexpected additional parse failure', $error->getMessage());
        }
        self::assertNull($session->seal([], 0));
        self::assertFalse($session->limitExceeded());
        self::assertSame($tokens, $live->getTokens());
        self::assertSame('Lib\Extra', $this->reader->supertypesOf('Lib\Extra')->declaredSpelling);
    }

    #[Test]
    public function itDoesNotReloadAnAlreadyConsumedMapOrTheManifestDuringColdPlacement(): void
    {
        mkdir($this->root . '/deps/composer', 0o700, true);
        $file = $this->root . '/deps/composer/autoload_classmap.php';
        file_put_contents($file, '<?php return ["Lib\\\\ParentType" => $baseDir . "/parent.php"];');
        file_put_contents($this->root . '/parent.php', '<?php namespace Lib; class ParentType {}');
        $session = $this->start();
        $spelling = new InstalledExternalClassSpelling($this->reader);
        self::assertSame('Lib\Base', $spelling->declaredSpelling('Lib\Base'));
        unlink($file);
        $reference = $session->reference();
        self::assertSame('Lib\ParentType', $reference->supertypesOf('Lib\ParentType')->declaredSpelling);
        $proof = $session->seal([['Lib\Base', 'Lib\Base']], 0);
        self::assertNotNull($proof);
        self::assertFalse($proof->reusable);
        self::assertSame(['Lib\ParentType'], $proof->demands);
        self::assertNotContains([$file], $proof->metadata['missing']);
    }

    #[Test]
    public function itDeclinesAnAnchorWithoutAProjectReadOnTheSharedInvocation(): void
    {
        $this->manifests->beginInvocation();
        $session = (new InstallObservation($this->manifests, $this->map, $this->reader))->open($this->limits);
        self::assertNotNull($session);
        (new ComposerManifestReader())->read(AbsolutePath::fromString($this->root));
        $this->map->pointAt($this->root, []);
        self::assertFalse($session->attempts()->begin());
        $session->abort();
        self::assertFalse($session->limitExceeded());
    }

    #[Test]
    public function itRefusesAColdFileRemovedAfterInspectionWithoutLeakingWarnings(): void
    {
        $path = $this->root . '/lib/Base.php';
        $before = InstallFile::inspect($path);
        self::assertIsArray($before);
        unlink($path);
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            self::assertFalse(InstallFile::inspect($path));
            InstallFile::readExactly($path, $before, $before['size']);
            self::fail('Opening a removed file must refuse the cold read.');
        } catch (DeclarationObservationUnavailable) {
            self::assertSame([], $warnings);
        } finally {
            restore_error_handler();
        }
    }

    #[Test]
    public function itRetainsTheDigestOfACompletelyReadEmptyFile(): void
    {
        file_put_contents($this->root . '/lib/Base.php', '');
        $session = $this->start();
        $answer = $session->reference()->supertypesOf('Lib\Base');
        self::assertTrue($answer->placed);
        self::assertNotNull($answer->unreadable);
        $evidence = $session->seal([], 0);
        self::assertNotNull($evidence);
        self::assertTrue($evidence->reusable);
        self::assertSame(0, $evidence->answers['Lib\Base']->length);
        self::assertSame(hash('sha256', ''), $evidence->answers['Lib\Base']->digest);
    }

    #[Test]
    public function itRefusesUnboundedExtraGlobsBeforeExpandingThem(): void
    {
        mkdir($this->root . '/nested');
        file_put_contents($this->root . '/nested/composer.json', '{"autoload":{"classmap":["*/"]}}');
        $session = $this->start([$this->root . '/nested']);
        $this->expectException(ExternalAnswerUnavailable::class);
        try {
            $session->reference()->supertypesOf('Lib\Base');
        } finally {
            self::assertNull($session->seal([], 0));
        }
    }

    #[Test]
    public function itRequiresAnUnconsumedInvocationAndIdenticalReadersEvenWithoutQuestions(): void
    {
        $observation = new InstallObservation($this->manifests, $this->map, $this->reader);
        self::assertNull($observation->open($this->limits));
        $this->manifests->beginInvocation();
        $this->manifests->read(AbsolutePath::fromString($this->root));
        self::assertNull($observation->open($this->limits));
        $session = $this->start();
        $foreign = new DeclaredSupertypeReader($this->map);
        self::assertFalse($session->matches(new InstalledExternalClassSpelling($foreign), $this->policy($this->reader)));
        self::assertFalse($session->matches(new InstalledExternalClassSpelling($this->reader), $this->policy($foreign)));
        self::assertNull($session->seal([], 0));
        self::assertFalse($session->limitExceeded());
        $this->manifests->beginInvocation();
        $wrong = new InstallObservation($this->manifests, new ComposerAutoloadMap($this->manifests), $this->reader);
        self::assertNull($wrong->open($this->limits));
        $early = $observation->open($this->limits);
        self::assertNotNull($early);
        self::assertNull($observation->open($this->limits));
        $early->abort();
        $early->abort();
        self::assertFalse($early->limitExceeded());
        self::assertNull($this->manifests->inputs);
    }

    #[Test]
    public function itRevokesReplacedAnchorsAndRequiresEveryGraphQuestionInOrder(): void
    {
        $session = $this->start();
        $reference = $session->reference();
        $this->map->pointAt($this->root, []);
        self::assertNull($session->seal([], 0));
        self::assertFalse($session->limitExceeded());
        $session = $this->start();
        (new InstalledExternalClassSpelling($this->reader))->declaredSpelling('Lib\Base');
        self::assertNull($session->seal([], 0));
        self::assertNull($this->start()->seal([['Absent', null]], 0));
        $this->expectException(ExternalAnswerUnavailable::class);
        $reference->supertypesOf('Lib\Base');
    }

    #[Test]
    public function itDoesNotReportBudgetExhaustionForARevokedReference(): void
    {
        $session = $this->start();
        $reference = $session->reference();
        $session->abort();
        $this->expectException(ExternalAnswerUnavailable::class);
        try {
            $reference->isConfigured();
        } finally {
            self::assertFalse($session->limitExceeded());
        }
    }

    #[Test]
    public function itRotatesDemandsButRetainsTheOriginalMapAndRejectsReuse(): void
    {
        $session = $this->anchor([]);
        $controller = $session->attempts();
        self::assertTrue($controller->begin());
        $spelling = new InstalledExternalClassSpelling($this->reader);
        $spelling->declaredSpelling('Lib\Base');
        $controller->retryAfterTraitFailure();
        file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class Base extends NewParent {}');
        self::assertTrue($session->matches($spelling, $this->policy($this->reader)));
        self::assertSame('Lib\NewParent', $session->reference()->supertypesOf('Lib\Base')->parent);
        $proof = $session->seal([], 1);
        self::assertNotNull($proof);
        self::assertFalse($proof->reusable);
        self::assertArrayHasKey('psr4', $proof->metadata);
    }

    #[Test]
    #[TestWith([1, 1000000])]
    #[TestWith([1000000, 1])]
    public function itDoesNotLimitTheOrdinaryReadOnPassiveOverflow(int $entries, int $bytes): void
    {
        $this->limits = new InstallLimits($entries, $bytes, 1);
        $session = $this->anchor([]);
        self::assertFalse($session->attempts()->begin());
        self::assertTrue($session->limitExceeded());
        self::assertSame('Lib\ParentType', $this->reader->supertypesOf('Lib\Base')->parent);
        self::assertFalse($session->matches(new InstalledExternalClassSpelling($this->reader), $this->policy($this->reader)));
        self::assertNull($session->seal([], 0));
        self::assertTrue($session->limitExceeded());
    }

    /** @param list<string> $paths */
    private function anchor(array $paths): InstallSessionInterface
    {
        $this->manifests->beginInvocation();
        $session = (new InstallObservation($this->manifests, $this->map, $this->reader))->open($this->limits);
        self::assertNotNull($session);
        $this->manifests->read(AbsolutePath::fromString($this->root));
        $this->map->pointAt($this->root, $paths);

        return $session;
    }

    /** @param list<string> $paths */
    private function start(array $paths = []): InstallSessionInterface
    {
        $session = $this->anchor($paths);
        self::assertTrue($session->attempts()->begin());
        self::assertTrue($session->matches(new InstalledExternalClassSpelling($this->reader), $this->policy($this->reader)));

        return $session;
    }

    private function policy(DeclaredSupertypeReader $reader): LayerPolicyPreparationInterface
    {
        $policy = self::createStubForIntersectionOfInterfaces([LayerPolicyPreparationInterface::class, AssignmentCaptureInterface::class]);
        $policy->method('usesInstall')->willReturnCallback(static fn(ExternalSupertypeSourceInterface $source): bool => $source === $reader);

        return $policy;
    }
}
