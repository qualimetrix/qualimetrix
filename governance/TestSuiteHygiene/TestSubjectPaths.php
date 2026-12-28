<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\TestSuiteHygiene;

use LogicException;

/**
 * What a test file's path claims about the subject that owns it.
 *
 * The claim is three parts, and the third is the one a path-only reading
 * cannot make:
 *
 * 1. **Owner** — the segments before the level segment name one of the
 *    default view’s owners. `Core.Neutral` is spelled `tests/Core`, the one owner
 *    whose name is not a namespace, written here rather than implied.
 * 2. **Level** — exactly one segment is `Unit`, `Integration` or `Functional`,
 *    and it is the segment immediately after the owner. A level that is not
 *    immediately below the owner needs no check of its own: it makes the
 *    segments before it a longer path that is not one of the owners.
 * 3. **Remainder is a prefix** — the path below the level is a segment-wise
 *    prefix of the covered class's namespace remainder, for at least one
 *    `#[CoversClass]` whose owner equals the path owner.
 *
 * **Part 3 is a prefix test and not an equality**, because filing a test flat
 * under `{owner}/{level}/` while its subject sits in a sub-namespace is this
 * tree's convention — measured at 132 files. The prefix form still refuses what
 * an equality form was introduced for: `Reporting/Unit/Formatter/Whatever/`
 * covering `Reporting\Formatter\Html\X` gives remainder `Formatter/Whatever`
 * against an actual `Formatter/Html`, which is not a prefix of it.
 *
 * **Part 3 asks "for at least one" deliberately, and it is what lets a mixed
 * file through.** Measured: 11 files cover their own owner *and* somebody
 * else's — a wiring test naming the container and the thing wired, a threshold
 * test naming the four metrics it thresholds — and every one of them is filed
 * where it belongs. Requiring all claims, or a majority, would refuse those 11
 * and overflow two ceilings on the first run. The consequence, named rather
 * than discovered: a file on the `covers_another_owner` list leaves it by
 * *gaining* a claim on its own owner, not only by being refiled, and deriving
 * then lowers that ceiling for good. That is the intended exit — a test that
 * starts covering what it is filed under has stopped being the exception — and
 * a claim written to silence this control rather than to state what the test
 * does is a lie in the test, which no path rule can see and review can.
 *
 * A file with claims needs at least one exact production declaration. Stale
 * names beside a resolved claim do not change its verdict. A declaration
 * without a default owner is a configuration error even in a mixed file.
 * Owners without tests are allowed.
 *
 * **Population is `tests/**\/*Test.php`, stated as a pattern and implemented as
 * one**: {@see TestTree::testFilesIn()} walks the directory and keeps the files
 * whose name ends `Test.php`. Support and fixture files are excluded because of
 * that name and not because they carry no level segment — four files under a
 * `Support/` segment *are* judged, and pass, because they are test classes and
 * `Support` there is a segment of the subject rather than a bucket. A control
 * that judged the rest would refuse
 * `tests/Reporting/Support/StubChannelPresentation.php` for being what it is.
 * What the pattern cannot see is a test class whose file is not named
 * `*Test.php`; that boundary is asserted elsewhere and over the other
 * population — {@see TestFilesAreExecutedTest} checks PHPUnit discovery.
 *
 * The three verdicts that are neither exact nor prefix are the ones
 * {@see SubjectPathExceptions} carries under a ceiling. They are not degrees of
 * the same failure: a file with no coverage attribute makes no claim to check,
 * a file covering another owner's classes makes a claim about a subject it is
 * not filed under, and a file whose remainder is not a prefix makes the claim
 * this part exists to refuse.
 */
final class TestSubjectPaths
{
    /** The population's root. Everything judged here lies under it. */
    public const ROOT = 'tests';

    /** @var list<string> */
    public const LEVELS = ['Unit', 'Integration', 'Functional'];

    /** The remainder is exactly the covered class's namespace remainder. */
    public const EXACT = 'exact';

    /** The remainder is a proper prefix of it — filed flatter than the subject sits. */
    public const PREFIX = 'prefix';

    /** Part 1: the segments before the level name no default view owner. */
    public const UNKNOWN_OWNER = 'unknown-owner';

    /** Part 2: the path does not carry exactly one level segment. */
    public const LEVEL = 'level';

    /** List A: the file declares no `#[CoversClass]` at all. */
    public const NO_COVERAGE = 'no-coverage';

    /** List B: every class the file covers is owned by someone else. */
    public const ANOTHER_OWNER = 'another-owner';

    /** List C: the path owner is among the covered owners, and the remainder is not a prefix. */
    public const NOT_A_PREFIX = 'not-a-prefix';

    private static ?TestSubjectOwners $owners = null;

    /** @return array<string, string> owner path => owner name */
    public static function ownerPaths(): array
    {
        return (self::$owners ??= new TestSubjectOwners())->ownerPaths();
    }

    /**
     * Every `tests/**\/*Test.php`, which is the whole population and nothing else.
     *
     * @return list<string> project-relative paths
     */
    public static function population(): array
    {
        return TestTree::testFilesIn(self::ROOT);
    }

    /**
     * The whole population judged, path => verdict and the detail that names why.
     *
     * @return array<string, array{verdict: string, detail: string}>
     */
    public static function measure(): array
    {
        $owners = self::$owners ??= new TestSubjectOwners();
        $ownerPaths = $owners->ownerPaths();
        $declarationOwners = [];

        $judged = [];
        foreach (self::population() as $path) {
            $covers = TestTree::declarationsIn($path)['covers'];
            foreach ($covers['classes'] as $class) {
                $declarationOwners[$class] ??= $owners->ownerOf($class);
            }
            $judged[$path] = self::judge($path, $covers['classes'], $covers['nothing'], $ownerPaths, $declarationOwners);
        }

        ksort($judged);

        return $judged;
    }

    /**
     * The paths carrying one verdict, with their details.
     *
     * @param array<string, array{verdict: string, detail: string}> $judged
     *
     * @return array<string, string> path => detail
     */
    public static function carrying(array $judged, string $verdict): array
    {
        $carrying = [];
        foreach ($judged as $path => $answer) {
            if ($answer['verdict'] === $verdict) {
                $carrying[$path] = $answer['detail'];
            }
        }

        return $carrying;
    }

    /**
     * One file's verdict, from handed-in facts alone.
     *
     * Handed in rather than read, so the rule can be refused on probes without
     * a probe ever reaching the corpus the real scan is judged against.
     *
     * @param list<string> $covered fully qualified names the file claims to cover
     * @param array<string, string> $ownerPaths owner path => default view owner name
     * @param array<string, string|null> $declarationOwners class => owner path
     *
     * @return array{verdict: string, detail: string}
     */
    public static function judge(
        string $path,
        array $covered,
        bool $coversNothing,
        array $ownerPaths,
        array $declarationOwners,
    ): array {
        if (!str_starts_with($path, self::ROOT . '/')) {
            throw new LogicException($path . ' lies outside ' . self::ROOT . '/');
        }

        $segments = explode('/', substr($path, \strlen(self::ROOT) + 1));
        $directories = \array_slice($segments, 0, -1);

        $levels = array_keys(array_filter(
            $directories,
            static fn(string $segment): bool => \in_array($segment, self::LEVELS, true),
        ));

        if (\count($levels) !== 1) {
            return ['verdict' => self::LEVEL, 'detail' => \sprintf(
                'names %d of %s, and a test file names exactly one',
                \count($levels),
                implode(', ', self::LEVELS),
            )];
        }

        $level = $levels[0];
        $owner = implode('/', \array_slice($directories, 0, $level));
        if (!isset($ownerPaths[$owner])) {
            return ['verdict' => self::UNKNOWN_OWNER, 'detail' => \sprintf(
                '%s is before its %s segment, and no default view owner is spelled that way',
                $owner === '' ? '(nothing)' : $owner,
                $directories[$level],
            )];
        }

        $remainder = \array_slice($directories, $level + 1);
        if ($covered === []) {
            return ['verdict' => self::NO_COVERAGE, 'detail' => $coversNothing
                ? 'declares #[CoversNothing]'
                : 'declares no coverage attribute'];
        }

        $owners = [];
        $undeclared = [];
        foreach ($covered as $class) {
            $coveredOwner = $declarationOwners[$class] ?? null;
            if ($coveredOwner === null) {
                $undeclared[] = $class;

                continue;
            }

            $owners[$class] = $coveredOwner;
        }

        if ($owners === []) {
            throw new LogicException(\sprintf(
                '%s covers %s, but none of these names resolves to an exact declaration under src/.',
                $path,
                implode(' + ', $undeclared),
            ));
        }

        $coveredOwners = [];
        $subjects = [];
        $prefix = false;
        foreach ($owners as $class => $coveredOwner) {
            $coveredOwners[$coveredOwner] = true;
            if ($coveredOwner !== $owner) {
                continue;
            }

            $subject = self::subjectRemainder($class, $owner);
            $subjects[] = self::spell($subject);
            if ($remainder === $subject) {
                return ['verdict' => self::EXACT, 'detail' => self::spell($remainder)];
            }

            $prefix = $prefix || $remainder === \array_slice($subject, 0, \count($remainder));
        }

        if ($prefix) {
            return ['verdict' => self::PREFIX, 'detail' => self::spell($remainder)];
        }

        // No emptiness check beside the lookup: the throw above leaves at least
        // one resolved claim, so there is always an owner to name back here.
        if (!isset($coveredOwners[$owner])) {
            $names = array_map(
                static fn(string $path): string => $ownerPaths[$path] ?? $path,
                array_keys($coveredOwners),
            );
            sort($names);

            return ['verdict' => self::ANOTHER_OWNER, 'detail' => \sprintf(
                'is filed under %s and covers only %s',
                $ownerPaths[$owner],
                implode(' + ', $names),
            )];
        }

        return ['verdict' => self::NOT_A_PREFIX, 'detail' => \sprintf(
            '%s against %s',
            self::spell($remainder),
            implode(' / ', array_unique($subjects)),
        )];
    }

    /**
     * The namespace a covered class sits in, below its owner.
     *
     * @return list<string>
     */
    public static function subjectRemainder(string $class, string $ownerPath): array
    {
        $segments = explode('\\', $class);
        if (($segments[0] ?? '') === 'Qualimetrix') {
            array_shift($segments);
        }

        array_pop($segments);
        $owner = explode('/', $ownerPath);
        if (\array_slice($segments, 0, \count($owner)) !== $owner) {
            throw new LogicException($class . ' is owned by ' . $ownerPath . ', which is not where its name puts it');
        }

        return \array_slice($segments, \count($owner));
    }

    /** @param list<string> $segments */
    private static function spell(array $segments): string
    {
        return $segments === [] ? '(the level itself)' : implode('/', $segments);
    }
}
