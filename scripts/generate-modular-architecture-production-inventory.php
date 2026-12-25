<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Qualimetrix\Subprocess\ChildProcess;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/subprocess/ChildProcess.php';

/** @return never */
function fail(string $message): void
{
    fwrite(STDERR, "Production inventory generation failed: {$message}\n");
    exit(1);
}

/**
 * The PSR-4 roots `autoload-dev` declares, which production may not import.
 *
 * Read from `autoload-dev` instead of being listed here. The list kept by hand
 * drifted from the predicate that feeds it: four of its thirteen entries named
 * a root the name collection never produced, so they refused nothing while
 * still reading as covered.
 *
 * **This is narrower than "every development namespace".** A namespace declared
 * outside `src/` but absent from `autoload-dev.psr-4` -- `QmxFindingGate`
 * and the `tools/phpstan` fixtures among them -- is
 * not returned here and production importing it is not refused. Closing that
 * needs a different source of truth than this section, because the tree also
 * declares generic fixture roots (`App`, `Foo`, `Vendor`) that a rule derived
 * from "declared outside src/" would start refusing.
 *
 * @return list<string>
 */
function developmentNamespacePrefixes(string $root): array
{
    static $cache = [];
    if (isset($cache[$root])) {
        return $cache[$root];
    }

    $path = $root . '/composer.json';
    if (!is_file($path)) {
        fail('cannot read composer.json to derive the development namespaces');
    }

    $raw = file_get_contents($path);
    if ($raw === false) {
        fail('cannot read composer.json to derive the development namespaces');
    }

    $manifest = json_decode($raw, true);
    if (!is_array($manifest)) {
        fail('composer.json is not a JSON object');
    }

    $declared = $manifest['autoload-dev']['psr-4'] ?? [];
    if (!is_array($declared) || $declared === []) {
        fail('composer.json declares no autoload-dev PSR-4 root; the import ban would pass vacuously');
    }

    $prefixes = [];
    foreach (array_keys($declared) as $prefix) {
        if (!is_string($prefix)) {
            fail('autoload-dev declares a PSR-4 prefix that is not a string');
        }

        $prefixes[] = $prefix;
    }

    sort($prefixes, SORT_STRING);

    return $cache[$root] = $prefixes;
}

/**
 * @param list<string> $prefixes
 */
function isDevelopmentNamespace(string $dependency, array $prefixes): bool
{
    foreach ($prefixes as $prefix) {
        if (str_starts_with($dependency, $prefix)) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, string> $sourceOverrides repository-relative source path to replacement source path
 *
 * @return list<array{
 *     path: string,
 *     fqcn: string,
 *     namespace: string,
 *     kind: string,
 *     abstract: bool,
 *     readonly: bool,
 *     extends: ?string,
 *     implements: list<string>,
 *     properties: list<array{name: string, static: bool, readonly: bool}>,
 *     methods: list<string>,
 *     contract_property_containments: list<string>,
 *     contract_surface_containments: list<string>,
 *     class_string_targets: list<array{source_fqcn: string, member_kind: string, member_name: string, target_fqcn: string}>,
 *     class_string_metadata_targets: list<string>,
 *     native_method_returns: array<string, list<string>>,
 *     dependencies: list<string>,
 * }>
 */
function declarations(string $root, array $sourceOverrides = []): array
{
    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $finder = new NodeFinder();
    $developmentPrefixes = developmentNamespacePrefixes($root);
    $rows = [];
    $seen = [];
    $traitUsesByFqcn = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));

    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $path = $file->getPathname();
        $relativePath = relativePath($root, $path);
        $sourcePath = $sourceOverrides[$relativePath] ?? $path;
        $code = file_get_contents($sourcePath);
        if ($code === false) {
            fail('cannot read ' . $sourcePath);
        }

        $ast = $parser->parse($code);
        if ($ast === null) {
            fail('parser returned no AST for ' . $path);
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        $ast = $traverser->traverse($ast);
        $imports = importAliases($ast);

        foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $declaration) {
            if ($declaration instanceof Node\Stmt\Class_ && $declaration->isAnonymous()) {
                continue;
            }

            $fqcn = $declaration->namespacedName?->toString() ?? '';
            if ($fqcn === '') {
                fail('unnamed declaration in ' . relativePath($root, $path));
            }
            if (isset($seen[$fqcn])) {
                fail("duplicate declaration {$fqcn} in {$seen[$fqcn]} and " . relativePath($root, $path));
            }
            $seen[$fqcn] = relativePath($root, $path);

            $kind = match (true) {
                $declaration instanceof Node\Stmt\Interface_ => 'interface',
                $declaration instanceof Node\Stmt\Trait_ => 'trait',
                $declaration instanceof Node\Stmt\Enum_ => 'enum',
                default => 'class',
            };

            $implements = [];
            if ($declaration instanceof Node\Stmt\Class_) {
                foreach ($declaration->implements as $name) {
                    $implements[] = $name->toString();
                }
            } elseif ($declaration instanceof Node\Stmt\Interface_) {
                foreach ($declaration->extends as $name) {
                    $implements[] = $name->toString();
                }
            }
            sort($implements, SORT_STRING);

            $properties = [];
            $contractPropertyContainments = [];
            foreach ($declaration->getProperties() as $property) {
                foreach (resolvedTypeNames($property->type) as $type) {
                    $contractPropertyContainments[$type] = true;
                }
                foreach ($property->props as $item) {
                    $properties[$item->name->toString()] = [
                        'name' => $item->name->toString(),
                        'static' => $property->isStatic(),
                        'readonly' => $property->isReadonly()
                            || ($declaration instanceof Node\Stmt\Class_ && $declaration->isReadonly()),
                    ];
                }
            }

            $methods = [];
            $nativeMethodReturns = [];
            foreach ($declaration->getMethods() as $method) {
                $methods[] = $method->name->toString();
                $nativeMethodReturns[$method->name->toString()] = resolvedTypeNames($method->returnType);
                foreach ($method->params as $parameter) {
                    if (
                        !$parameter->isPromoted()
                        || !$parameter->var instanceof Node\Expr\Variable
                        || !is_string($parameter->var->name)
                    ) {
                        continue;
                    }
                    foreach (resolvedTypeNames($parameter->type) as $type) {
                        $contractPropertyContainments[$type] = true;
                    }
                    $name = $parameter->var->name;
                    $properties[$name] = [
                        'name' => $name,
                        'static' => false,
                        'readonly' => ($parameter->flags & Node\Stmt\Class_::MODIFIER_READONLY) !== 0
                            || ($declaration instanceof Node\Stmt\Class_ && $declaration->isReadonly()),
                    ];
                }
            }
            sort($methods, SORT_STRING);
            ksort($properties, SORT_STRING);
            $contractPropertyContainments = array_keys($contractPropertyContainments);
            sort($contractPropertyContainments, SORT_STRING);
            $contractSurfaceContainments = array_values(array_unique([
                ...$contractPropertyContainments,
                ...array_merge(...array_values($nativeMethodReturns)),
                ...documentedSurfaceContainments($declaration, $imports, substr($fqcn, 0, (int) strrpos($fqcn, '\\'))),
            ]));
            sort($contractSurfaceContainments, SORT_STRING);
            ksort($nativeMethodReturns, SORT_STRING);
            $classStringTargets = documentedClassStringTargets(
                $declaration,
                $imports,
                substr($fqcn, 0, (int) strrpos($fqcn, '\\')),
                $fqcn,
            );
            $classStringMetadataTargets = documentedClassStringMetadataTargets($declaration, $imports, substr($fqcn, 0, (int) strrpos($fqcn, '\\')));

            $dependencies = [];
            foreach ($finder->findInstanceOf($declaration, Node\Name::class) as $name) {
                $resolved = $name->getAttribute('resolvedName');
                $dependency = $resolved instanceof Node\Name ? $resolved->toString() : $name->toString();
                // Development names are collected although they can never be a
                // legitimate production dependency, because only the refusal
                // below needs them. Widening the set still moves no artifact,
                // for two separate reasons -- both are load-bearing, for
                // different files. `$observedPairs` and `$crossOwnerImports`
                // keep only names present in `$byName`, which holds what was
                // found in `src/`, so a development name never reaches them.
                // The rows the refusal collects are themselves published, as
                // `production-to-test-imports.tsv`; that file stays empty
                // because a non-empty set exits before anything is written.
                if ($dependency !== $fqcn && (str_starts_with($dependency, 'Qualimetrix\\')
                    || isDevelopmentNamespace($dependency, $developmentPrefixes))) {
                    $dependencies[$dependency] = true;
                }
            }
            $dependencies = array_keys($dependencies);
            sort($dependencies, SORT_STRING);

            $traitUsesByFqcn[$fqcn] = [];
            foreach ($declaration->getTraitUses() as $use) {
                foreach ($use->traits as $trait) {
                    $traitUsesByFqcn[$fqcn][] = $trait->toString();
                }
            }

            $rows[] = [
                'path' => relativePath($root, $path),
                'fqcn' => $fqcn,
                'namespace' => substr($fqcn, 0, (int) strrpos($fqcn, '\\')),
                'kind' => $kind,
                'abstract' => $declaration instanceof Node\Stmt\Class_ && $declaration->isAbstract(),
                'readonly' => $declaration instanceof Node\Stmt\Class_ && $declaration->isReadonly(),
                'extends' => $declaration instanceof Node\Stmt\Class_ && $declaration->extends !== null
                    ? $declaration->extends->toString()
                    : null,
                'implements' => $implements,
                'properties' => array_values($properties),
                'methods' => $methods,
                'contract_property_containments' => $contractPropertyContainments,
                'contract_surface_containments' => $contractSurfaceContainments,
                'class_string_targets' => $classStringTargets,
                'class_string_metadata_targets' => $classStringMetadataTargets,
                'native_method_returns' => $nativeMethodReturns,
                'dependencies' => $dependencies,
            ];
        }
    }

    $indices = array_combine(array_column($rows, 'fqcn'), array_keys($rows));
    do {
        $changed = false;
        foreach ($rows as &$row) {
            $surface = $row['contract_surface_containments'];
            foreach ($traitUsesByFqcn[$row['fqcn']] as $trait) {
                if (isset($indices[$trait]) && $rows[$indices[$trait]]['kind'] === 'trait') {
                    $surface = [...$surface, ...$rows[$indices[$trait]]['contract_surface_containments']];
                }
            }
            $surface = array_values(array_unique($surface));
            sort($surface, SORT_STRING);
            if ($surface !== $row['contract_surface_containments']) {
                $row['contract_surface_containments'] = $surface;
                $changed = true;
            }
        }
        unset($row);
    } while ($changed);

    usort($rows, static fn(array $left, array $right): int => $left['fqcn'] <=> $right['fqcn']);

    return $rows;
}

/**
 * @param array<Node> $ast
 *
 * @return array<string, string>
 */
function importAliases(array $ast): array
{
    $imports = [];
    foreach ((new NodeFinder())->findInstanceOf($ast, Node\Stmt\UseUse::class) as $use) {
        $resolved = $use->name->getAttribute('resolvedName');
        $fqcn = $resolved instanceof Node\Name ? $resolved->toString() : $use->name->toString();
        $alias = $use->alias?->toString() ?? shortName($fqcn);
        $imports[$alias] = $fqcn;
    }

    return $imports;
}

/**
 * PHPDoc proves a surface containment only for a promoted property or a public
 * method signature whose generic/array-shape type resolves to a project class.
 * Free text is deliberately ignored.
 *
 * @param array<string, string> $imports
 *
 * @return list<string>
 */
function documentedSurfaceContainments(Node\Stmt\ClassLike $declaration, array $imports, string $namespace): array
{
    $constructor = $declaration->getMethod('__construct');
    $promoted = [];
    if ($constructor !== null) {
        foreach ($constructor->params as $parameter) {
            if ($parameter->isPromoted()
                && $parameter->var instanceof Node\Expr\Variable
                && is_string($parameter->var->name)
            ) {
                $promoted[$parameter->var->name] = true;
            }
        }
    }

    $containments = [];
    $constructorDoc = $constructor?->getDocComment()?->getText();
    if ($constructorDoc !== null) {
        preg_match_all('/@param\s+([^\r\n]*?)\s+\$([A-Za-z_][A-Za-z0-9_]*)/', $constructorDoc, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (isset($promoted[$match[2]])) {
                collectDocumentedTypes($match[1], $imports, $namespace, $containments);
            }
        }
    }
    foreach ($declaration->getMethods() as $method) {
        $doc = $method->getDocComment()?->getText();
        if ($doc === null) {
            continue;
        }
        preg_match_all('/@param\s+([^\r\n]*?)\s+\$[A-Za-z_][A-Za-z0-9_]*/', $doc, $parameterMatches);
        foreach ($parameterMatches[1] as $typeExpression) {
            collectDocumentedTypes($typeExpression, $imports, $namespace, $containments);
        }
        if (preg_match('/@return\s+([^\s]+)/', $doc, $match) === 1) {
            collectDocumentedTypes($match[1], $imports, $namespace, $containments);
        }
    }

    $containments = array_keys($containments);
    sort($containments, SORT_STRING);

    return $containments;
}

/**
 * @param array<string, string> $imports
 *
 * @return list<array{source_fqcn: string, member_kind: string, member_name: string, target_fqcn: string}>
 */
function documentedClassStringTargets(Node\Stmt\ClassLike $declaration, array $imports, string $namespace, string $sourceFqcn): array
{
    $targets = [];
    foreach ($declaration->getProperties() as $property) {
        $doc = $property->getDocComment()?->getText();
        if ($doc === null || preg_match('/@var\s+([^\r\n*]+)/', $doc, $match) !== 1) {
            continue;
        }
        foreach ($property->props as $item) {
            addClassStringTargets($targets, $match[1], $imports, $namespace, $sourceFqcn, 'property', $item->name->toString());
        }
    }

    $constructor = $declaration->getMethod('__construct');
    if ($constructor !== null) {
        addClassStringParameterTargets($targets, $constructor, $imports, $namespace, $sourceFqcn, 'constructor');
    }
    foreach ($declaration->getMethods() as $method) {
        if ($method->name->toString() !== '__construct') {
            addClassStringParameterTargets($targets, $method, $imports, $namespace, $sourceFqcn, 'method');
        }
        $doc = $method->getDocComment()?->getText();
        if ($doc !== null && preg_match('/@return\s+([^\r\n*]+)/', $doc, $match) === 1) {
            addClassStringTargets($targets, $match[1], $imports, $namespace, $sourceFqcn, 'method', $method->name->toString());
        }
    }

    usort($targets, static fn(array $left, array $right): int => [
        $left['source_fqcn'],
        $left['member_kind'],
        $left['member_name'],
        $left['target_fqcn'],
    ] <=> [
        $right['source_fqcn'],
        $right['member_kind'],
        $right['member_name'],
        $right['target_fqcn'],
    ]);

    return $targets;
}

/**
 * Covers local PHPDoc metadata proofs (such as compiler-pass assertions) that
 * do not belong to a property, constructor, or method surface row.
 *
 * @param array<string, string> $imports
 *
 * @return list<string>
 */
function documentedClassStringMetadataTargets(Node\Stmt\ClassLike $declaration, array $imports, string $namespace): array
{
    $targets = [];
    foreach ((new NodeFinder())->find($declaration, static fn(Node $node): bool => $node->getDocComment() !== null) as $node) {
        $doc = $node->getDocComment()?->getText();
        if ($doc === null) {
            continue;
        }
        preg_match_all('/@(?:var|param|return)\s+([^\r\n*]+)/', $doc, $matches);
        foreach ($matches[1] as $typeExpression) {
            $resolved = [];
            addClassStringTargets($resolved, $typeExpression, $imports, $namespace, '__metadata__', 'metadata', 'metadata');
            foreach ($resolved as $target) {
                $targets[$target['target_fqcn']] = true;
            }
        }
    }

    $targets = array_keys($targets);
    sort($targets, SORT_STRING);

    return $targets;
}

/**
 * @param list<array{source_fqcn: string, member_kind: string, member_name: string, target_fqcn: string}> $targets
 * @param array<string, string> $imports
 */
function addClassStringParameterTargets(array &$targets, Node\Stmt\ClassMethod $method, array $imports, string $namespace, string $sourceFqcn, string $memberKind): void
{
    $doc = $method->getDocComment()?->getText();
    if ($doc === null) {
        return;
    }
    preg_match_all('/@param\s+([^\r\n*]*?)\s+\$([A-Za-z_][A-Za-z0-9_]*)/', $doc, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        addClassStringTargets($targets, $match[1], $imports, $namespace, $sourceFqcn, $memberKind, $match[2]);
    }
}

/**
 * @param list<array{source_fqcn: string, member_kind: string, member_name: string, target_fqcn: string}> $targets
 * @param array<string, string> $imports
 */
function addClassStringTargets(array &$targets, string $typeExpression, array $imports, string $namespace, string $sourceFqcn, string $memberKind, string $memberName): void
{
    $unquoted = preg_replace('/(?:\'[^\']*\'|"[^"]*")/', '', $typeExpression);
    if ($unquoted === null) {
        fail('cannot normalize PHPDoc type expression');
    }
    if (preg_match_all('/(?<![A-Za-z0-9_-])class-string\s*</i', $unquoted, $matches, PREG_OFFSET_CAPTURE) !== 1 && $matches[0] === []) {
        return;
    }
    foreach ($matches[0] as [$token, $offset]) {
        $start = $offset + strlen($token) - 1;
        $depth = 0;
        $end = null;
        for ($index = $start; $index < strlen($unquoted); $index++) {
            if ($unquoted[$index] === '<') {
                $depth++;
            } elseif ($unquoted[$index] === '>' && --$depth === 0) {
                $end = $index;
                break;
            }
        }
        if ($end === null) {
            continue;
        }
        $candidate = trim(substr($unquoted, $start + 1, $end - $start - 1));
        if (preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*)$/', $candidate, $name) !== 1) {
            continue;
        }
        if (preg_match('/^[A-Z]$/', ltrim($candidate, '\\')) === 1) {
            continue;
        }
        $target = resolveDocumentedType($candidate, $imports, $namespace);
        if (!str_starts_with($target, 'Qualimetrix\\')) {
            continue;
        }
        $targets[] = [
            'source_fqcn' => $sourceFqcn,
            'member_kind' => $memberKind,
            'member_name' => $memberName,
            'target_fqcn' => $target,
        ];
    }
}

/** @param array<string, string> $imports */
function resolveDocumentedType(string $type, array $imports, string $namespace): string
{
    if (str_starts_with($type, '\\')) {
        return substr($type, 1);
    }

    $firstSeparator = strpos($type, '\\');
    $alias = $firstSeparator === false ? $type : substr($type, 0, $firstSeparator);

    return isset($imports[$alias])
        ? $imports[$alias] . ($firstSeparator === false ? '' : substr($type, $firstSeparator))
        : $namespace . '\\' . $type;
}

/**
 * @param array<string, string> $imports
 * @param array<string, true> $containments
 */
function collectDocumentedTypes(string $typeExpression, array $imports, string $namespace, array &$containments): void
{
    preg_match_all('/(?<![A-Za-z0-9_\\\\])([A-Z][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*)/', $typeExpression, $types);
    foreach ($types[1] as $type) {
        $firstSeparator = strpos($type, '\\');
        $alias = $firstSeparator === false ? $type : substr($type, 0, $firstSeparator);
        $fqcn = isset($imports[$alias])
            ? $imports[$alias] . ($firstSeparator === false ? '' : substr($type, $firstSeparator))
            : $namespace . '\\' . $type;
        if (str_starts_with($fqcn, 'Qualimetrix\\')) {
            $containments[$fqcn] = true;
        }
    }
}

/** @return list<string> */
function resolvedTypeNames(Node\Identifier|Node\Name|Node\ComplexType|null $type): array
{
    if ($type === null || $type instanceof Node\Identifier) {
        return [];
    }
    if ($type instanceof Node\NullableType) {
        return resolvedTypeNames($type->type);
    }
    if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
        $names = [];
        foreach ($type->types as $nested) {
            array_push($names, ...resolvedTypeNames($nested));
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);

        return $names;
    }

    $resolved = $type->getAttribute('resolvedName');

    if ($resolved instanceof Node\Name) {
        return [$resolved->toString()];
    }
    if ($type instanceof Node\Name) {
        return [$type->toString()];
    }

    fail('unsupported native complex type ' . $type::class);
}

function relativePath(string $root, string $path): string
{
    return substr($path, strlen($root) + 1);
}

function shortName(string $fqcn): string
{
    return substr($fqcn, (int) strrpos($fqcn, '\\') + 1);
}

/**
 * @param array<string, array{fqcn: string, extends: ?string, implements: list<string>}> $byName
 * @param array<string, true> $seen
 */
function isA(string $class, string $target, array $byName, array $seen = []): bool
{
    if ($class === $target) {
        return true;
    }
    if (isset($seen[$class]) || !isset($byName[$class])) {
        return false;
    }
    $seen[$class] = true;
    $row = $byName[$class];

    foreach (array_filter(
        array_merge([$row['extends']], $row['implements']),
        static fn(?string $parent): bool => $parent !== null && $parent !== '',
    ) as $parent) {
        if (isA($parent, $target, $byName, $seen)) {
            return true;
        }
    }

    return false;
}

/** @return array{classification: string, target_owner: string} */
function reportingDisposition(string $fqcn): array
{
    $name = shortName($fqcn);

    if (in_array($name, ['RemediationTimeRegistry', 'ImpactCalculator', 'RankedIssue'], true)) {
        return ['classification' => 'policy application', 'target_owner' => 'Analysis.Evidence.Prioritization'];
    }
    if ($name === 'SummaryEnricher') {
        return ['classification' => 'run orchestration', 'target_owner' => 'Reporting'];
    }
    if (in_array($name, [
        'DebtCalculator',
        'DebtSummary',
        'ClassRankIndex',
        'ClassRankResolver',
        'ContributorRanker',
        'DecompositionItem',
        'HealthContributor',
        'HealthScore',
        'NamespaceDrillDown',
        'WorstOffender',
    ], true)) {
        return [
            'classification' => 'evidence computation',
            'target_owner' => str_contains($fqcn, '\\Health\\')
                ? 'Analysis.Evidence.ComputedMetrics.Health'
                : 'Analysis.Evidence.Prioritization',
        ];
    }

    return ['classification' => 'output projection', 'target_owner' => 'Reporting'];
}

/** @param list<string> $methods */
function lifecycleMethods(array $methods): string
{
    $selected = array_values(array_filter(
        $methods,
        static fn(string $method): bool => $method === 'beginInvocation' || preg_match('/^(reset|clear|set|bind|prepare|execute|detect|collect|configure|build|add|register)/i', $method) === 1,
    ));
    sort($selected, SORT_STRING);

    return implode(',', $selected);
}

/** @param array{fqcn: string, path: string, proposed_owner: string, properties: list<array{name: string, static: bool, readonly: bool}>} $row */
function stateScope(array $row): string
{
    foreach ($row['properties'] as $property) {
        if ($property['static'] && !$property['readonly']) {
            return str_ends_with($row['fqcn'], '\\WorkerBootstrap') ? 'worker-process static' : 'process-wide static';
        }
    }
    if (str_contains($row['fqcn'], 'Holder')) {
        return 'runtime holder';
    }
    if (str_contains($row['fqcn'], 'Collector') || str_contains($row['fqcn'], 'Visitor')) {
        return 'per-file or derivation state';
    }
    if (str_contains($row['fqcn'], 'Registry') || str_contains($row['fqcn'], 'Pipeline')) {
        return 'runtime or composition registry';
    }
    if ($row['fqcn'] === 'Qualimetrix\\Analysis\\Evidence\\Coupling\\CouplingAnalysis') {
        return 'analysis-run configuration';
    }
    if (str_starts_with($row['path'], 'src/Analysis/Evidence/Measurement/Repository/')) {
        return 'analysis-run repository';
    }
    if ($row['fqcn'] === 'Qualimetrix\\Infrastructure\\Composer\\ComposerManifestReader') {
        return 'invocation snapshot cache';
    }
    if (str_starts_with($row['path'], 'src/Infrastructure/')) {
        return 'adapter session or cache';
    }
    if (str_starts_with($row['path'], 'src/Reporting/')) {
        return 'report projection or builder state';
    }

    return 'request scratch or mutable internal value';
}

/**
 * @return list<array{phase: string, participant: string, inputs: string, outputs: string, state_owner: string, dependency: string, source: string}>
 */
function phaseParticipants(): array
{
    return [
        ['phase' => 'invocation metadata', 'participant' => 'ComposerManifestReaderInterface and ManifestSnapshotControlInterface', 'inputs' => 'AbsolutePath', 'outputs' => 'ComposerManifestFacts and observed issues', 'state_owner' => 'Infrastructure.Composer', 'dependency' => 'Application begins the invocation before the first canonical-root read; consumers share cached facts', 'source' => 'src/Infrastructure/Composer/ComposerManifestReader.php'],
        ['phase' => 'namespace source binding', 'participant' => 'ProjectNamespaceSourceControlInterface', 'inputs' => 'ComposerManifestFacts', 'outputs' => 'accepted namespace prefixes', 'state_owner' => 'Analysis.Evidence.Measurement', 'dependency' => 'Console binds before collection; worker bootstrap receives captured prefixes', 'source' => 'src/Analysis/Evidence/Measurement/Contract/ProjectNamespaceSourceControlInterface.php'],
        ['phase' => 'configuration', 'participant' => '5 ConfigurationStageInterface implementations', 'inputs' => 'ConfigurationContext', 'outputs' => '?ConfigurationLayer', 'state_owner' => 'Analysis.Configuration', 'dependency' => 'priority 0,10,15,20,30; sequential merge', 'source' => 'src/Analysis/Configuration/Pipeline/Stage'],
        ['phase' => 'runtime setup', 'participant' => 'ArchitecturePolicyConfiguratorInterface', 'inputs' => 'ConfigurationDocument', 'outputs' => 'configured policy state and warnings', 'state_owner' => 'Analysis.Policy.Architecture', 'dependency' => 'Console configures after its logger is available', 'source' => 'src/Analysis/Policy/Architecture/Contract/ArchitecturePolicyConfiguratorInterface.php'],
        ['phase' => 'discovery', 'participant' => 'ProjectFilesInterface implementation', 'inputs' => 'RunConfiguration', 'outputs' => 'DiscoveredProjectFiles', 'state_owner' => 'Analysis.Run', 'dependency' => 'one project walk captures selection and scope facts; generated policy follows before collection', 'source' => 'src/Analysis/Run/Contract/Discovery/ProjectFilesInterface.php'],
        ['phase' => 'collection', 'participant' => 'CollectionOrchestratorInterface', 'inputs' => 'list<SplFileInfo>, MetricRepositoryInterface, AbsolutePath', 'outputs' => 'CollectionPhaseOutput', 'state_owner' => 'Analysis.Run', 'dependency' => 'after discovery', 'source' => 'src/Analysis/Run/Contract/Collection/CollectionOrchestratorInterface.php'],
        ['phase' => 'per-file measurement', 'participant' => '21 MetricCollectorInterface implementations plus DependencyTraversalParticipantInterface', 'inputs' => 'SplFileInfo, Node[] and source bytes for SourceMeasuringCollectorInterface', 'outputs' => 'MetricBag, typed projections and list<Dependency>', 'state_owner' => 'Measurement and DependencyModel', 'dependency' => 'Run reads before parsing; reset then hand off the same source snapshot before one AST traversal', 'source' => 'src/Analysis/Evidence/Measurement/Contract/MetricCollectorInterface.php'],
        ['phase' => 'per-file derivation', 'participant' => 'TypeCoveragePercentCollector', 'inputs' => 'MetricBag', 'outputs' => 'MetricBag(typeCoveragePct)', 'state_owner' => 'Analysis.Evidence.Design', 'dependency' => 'requires collector id type-coverage', 'source' => 'src/Analysis/Evidence/Design/TypeCoverage/TypeCoveragePercentCollector.php'],
        ['phase' => 'per-file derivation', 'participant' => 'MaintainabilityIndexCollector', 'inputs' => 'MetricBag', 'outputs' => 'MetricBag(maintainabilityIndex)', 'state_owner' => 'Analysis.Evidence.Maintainability', 'dependency' => 'requires halstead, cyclomatic-complexity, method-statement-count', 'source' => 'src/Analysis/Evidence/Maintainability/MaintainabilityIndexCollector.php'],
        ['phase' => 'dependency graph', 'participant' => 'DependencyGraphBuilder', 'inputs' => 'list<Dependency>, list<LogicalClassPath>', 'outputs' => 'DependencyGraphInterface', 'state_owner' => 'Analysis.Evidence.DependencyModel', 'dependency' => 'consumes raw collection dependencies', 'source' => 'src/Analysis/Evidence/DependencyModel/DependencyGraphBuilder.php'],
        ['phase' => 'architecture preparation', 'participant' => 'LayerPolicyPreparationInterface', 'inputs' => 'DependencyGraphInterface, iterable<SymbolPath>', 'outputs' => 'leaf-owned prepared ViewSet', 'state_owner' => 'Analysis.Policy.Architecture', 'dependency' => 'Run selects it by rule state; disabled preparation clears state without expansion work', 'source' => 'src/Analysis/Policy/Architecture/Contract/LayerPolicyPreparationInterface.php'],
        ['phase' => 'aggregation', 'participant' => '4 AggregationPhaseInterface implementations', 'inputs' => 'MetricRepositoryInterface, list<MetricDefinition>', 'outputs' => 'repository enrichment and NamespaceTree', 'state_owner' => 'Analysis.Evidence.Measurement', 'dependency' => 'callable -> class -> namespace tree -> project', 'source' => 'src/Analysis/Evidence/Measurement/Aggregation'],
        ['phase' => 'global derivation', 'participant' => 'CohesionCompositionCollector', 'inputs' => 'DependencyGraphInterface, MetricRepositoryInterface', 'outputs' => 'LCOM, TCC, LCC, pure method count', 'state_owner' => 'Analysis.Evidence.Cohesion', 'dependency' => 'requires per-file LCOM and TCC declaration facts', 'source' => 'src/Analysis/Evidence/Cohesion/CohesionCompositionCollector.php'],
        ['phase' => 'global derivation', 'participant' => 'CouplingCollector', 'inputs' => 'DependencyGraphInterface, MetricRepositoryInterface', 'outputs' => 'CA, CE, CBO, instability', 'state_owner' => 'Analysis.Evidence.Coupling', 'dependency' => 'no global predecessor', 'source' => 'src/Analysis/Evidence/Coupling/CouplingCollector.php'],
        ['phase' => 'global derivation', 'participant' => 'AbstractnessCollector', 'inputs' => 'DependencyGraphInterface, MetricRepositoryInterface', 'outputs' => 'coupling.abstractness', 'state_owner' => 'Analysis.Evidence.Coupling', 'dependency' => 'requires aggregated size type counts', 'source' => 'src/Analysis/Evidence/Coupling/AbstractnessCollector.php'],
        ['phase' => 'global derivation', 'participant' => 'ClassRankCollector', 'inputs' => 'DependencyGraphInterface, MetricRepositoryInterface', 'outputs' => 'coupling.class-rank', 'state_owner' => 'Analysis.Evidence.Coupling', 'dependency' => 'requires CA and CE', 'source' => 'src/Analysis/Evidence/Coupling/ClassRank/ClassRankCollector.php'],
        ['phase' => 'global derivation', 'participant' => 'DistanceCollector', 'inputs' => 'DependencyGraphInterface, MetricRepositoryInterface', 'outputs' => 'coupling.distance', 'state_owner' => 'Analysis.Evidence.Coupling', 'dependency' => 'requires instability and abstractness', 'source' => 'src/Analysis/Evidence/Coupling/Distance/DistanceCollector.php'],
        ['phase' => 'global derivation', 'participant' => 'DitGlobalCollector', 'inputs' => 'DependencyGraphInterface, MetricRepositoryInterface', 'outputs' => 'DIT', 'state_owner' => 'Analysis.Evidence.Design', 'dependency' => 'no global predecessor; overwrites per-file DIT', 'source' => 'src/Analysis/Evidence/Design/Inheritance/DitGlobalCollector.php'],
        ['phase' => 'global derivation', 'participant' => 'NocCollector', 'inputs' => 'DependencyGraphInterface, MetricRepositoryInterface', 'outputs' => 'NOC', 'state_owner' => 'Analysis.Evidence.Design', 'dependency' => 'no global predecessor', 'source' => 'src/Analysis/Evidence/Design/Inheritance/NocCollector.php'],
        ['phase' => 'global reaggregation', 'participant' => 'MeasurementAggregationService', 'inputs' => 'MetricRepositoryInterface, NamespaceTree', 'outputs' => 'namespace/project aggregates', 'state_owner' => 'Analysis.Evidence.Measurement', 'dependency' => 'after all global collectors', 'source' => 'src/Analysis/Evidence/Measurement/Aggregation/MeasurementAggregationService.php'],
        ['phase' => 'computed derivation', 'participant' => 'Evaluation\\ComputedMetricEvaluator', 'inputs' => 'MetricRepositoryInterface, files analyzed; one catalog snapshot', 'outputs' => 'configured computed metrics', 'state_owner' => 'Analysis.Evidence.ComputedMetrics', 'dependency' => 'definition DAG; instance-owned catalog; skipped without files/definitions', 'source' => 'src/Analysis/Evidence/ComputedMetrics/Evaluation/ComputedMetricEvaluator.php'],
        ['phase' => 'graph inspection', 'participant' => 'CircularDependencyPreparationInterface', 'inputs' => 'DependencyGraphInterface, enabled', 'outputs' => 'leaf-owned list<Cycle>', 'state_owner' => 'Analysis.Evidence.CircularDependency', 'dependency' => 'Run invokes it after graph construction; disabled preparation clears state without SCC work', 'source' => 'src/Analysis/Evidence/CircularDependency/Contract/CircularDependencyPreparationInterface.php'],
        ['phase' => 'file-set inspection', 'participant' => 'FileSetInspectionParticipantInterface implementations', 'inputs' => 'list<SplFileInfo>', 'outputs' => 'capability-owned run state', 'state_owner' => 'owning evidence capabilities', 'dependency' => 'producer-rule selection gated; lexical participant order', 'source' => 'src/Analysis/Run/Contract/FileSetInspectionParticipantInterface.php'],
        ['phase' => 'rule execution', 'participant' => 'Analysis\\Finding\\RuleExecution + 41 RuleInterface implementations', 'inputs' => 'AnalysisContext', 'outputs' => 'list<Finding> and last RuleExclusionStats', 'state_owner' => 'Analysis.Finding and feature rules', 'dependency' => 'producer selection then per-rule exclusions and channel selection', 'source' => 'src/Analysis/Finding/RuleExecution.php'],
        ['phase' => 'finding projection', 'participant' => 'FindingProjector', 'inputs' => 'list<Finding>, suppressions, FindingProjectionOptions', 'outputs' => 'FindingProjectionResult', 'state_owner' => 'Reporting', 'dependency' => 'annotation suppression -> path -> namespace -> baseline -> unused-entry audit -> annotation rejoin -> git', 'source' => 'src/Reporting/FindingProjection/FindingProjector.php'],
        ['phase' => 'report enrichment', 'participant' => 'SummaryEnricher', 'inputs' => 'Report', 'outputs' => 'health/debt/impact summary', 'state_owner' => 'mixed ComputedMetrics/Prioritization/Reporting seam', 'dependency' => 'cross-capability orchestration before formatters', 'source' => 'src/Reporting/Health/SummaryEnricher.php'],
        ['phase' => 'report projection', 'participant' => '11 FormatterInterface implementations', 'inputs' => 'Report, FormatterContext', 'outputs' => 'string', 'state_owner' => 'Reporting', 'dependency' => 'selected after filtering/enrichment', 'source' => 'src/Reporting/Contract/Formatting/FormatterInterface.php'],
    ];
}

/**
 * @param list<string> $header
 * @param list<list<string>> $rows
 */
function tsv(array $header, array $rows): string
{
    $stream = fopen('php://temp', 'w+');
    if ($stream === false) {
        fail('cannot allocate temporary TSV stream');
    }
    fputcsv($stream, $header, "\t", '"', '');
    foreach ($rows as $row) {
        $normalized = array_map(
            static fn(string $field): string => $field === '' ? '-' : $field,
            $row,
        );
        fputcsv($stream, $normalized, "\t", '"', '');
    }
    rewind($stream);
    $contents = stream_get_contents($stream);
    fclose($stream);
    if ($contents === false) {
        fail('cannot read temporary TSV stream');
    }

    return $contents;
}

function writeGenerated(string $path, string $contents): void
{
    $temporary = $path . '.tmp.' . getmypid();
    if (file_put_contents($temporary, $contents) === false || !rename($temporary, $path)) {
        fail('cannot write ' . $path);
    }
}

$root = dirname(__DIR__);
$arguments = $_SERVER['argv'] ?? [];
$check = in_array('--check', $arguments, true);
$manifestArguments = array_values(array_filter(
    array_slice($arguments, 1),
    static fn(string $argument): bool => str_starts_with($argument, '--manifest='),
));
$outputDirectoryArguments = array_values(array_filter(
    array_slice($arguments, 1),
    static fn(string $argument): bool => str_starts_with($argument, '--output-directory='),
));
$architectureOutputArguments = array_values(array_filter(
    array_slice($arguments, 1),
    static fn(string $argument): bool => str_starts_with($argument, '--architecture-output='),
));
$documentationProbeArguments = array_values(array_filter(
    array_slice($arguments, 1),
    static fn(string $argument): bool => str_starts_with($argument, '--documentation-probe='),
));
$compositionProbeArguments = array_values(array_filter(
    array_slice($arguments, 1),
    static fn(string $argument): bool => str_starts_with($argument, '--composition-probe='),
));
$sourceOverridesArguments = array_values(array_filter(
    array_slice($arguments, 1),
    static fn(string $argument): bool => str_starts_with($argument, '--source-overrides='),
));
if (count($manifestArguments) > 1) {
    fail('only one --manifest path may be provided');
}
if (count($outputDirectoryArguments) > 1 || count($architectureOutputArguments) > 1 || count($documentationProbeArguments) > 1 || count($compositionProbeArguments) > 1 || count($sourceOverridesArguments) > 1) {
    fail('only one output directory, architecture output, documentation probe, composition probe, and source overrides path may be provided');
}
$unknownArguments = array_values(array_filter(
    array_slice($arguments, 1),
    static fn(string $argument): bool => $argument !== '--check'
        && !str_starts_with($argument, '--manifest=')
        && !str_starts_with($argument, '--output-directory=')
        && !str_starts_with($argument, '--architecture-output=')
        && !str_starts_with($argument, '--documentation-probe=')
        && !str_starts_with($argument, '--composition-probe=')
        && !str_starts_with($argument, '--source-overrides='),
));
if ($unknownArguments !== []) {
    fail('unknown argument: ' . implode(', ', $unknownArguments));
}
$manifestPath = $manifestArguments === []
    ? $root . '/docs/internal/modular-architecture-manifest.json'
    : substr($manifestArguments[0], strlen('--manifest='));
$schemaPath = $root . '/docs/internal/modular-architecture-manifest.schema.json';
$outputDirectory = $outputDirectoryArguments === []
    ? $root . '/docs/internal/generated/modular-architecture'
    : substr($outputDirectoryArguments[0], strlen('--output-directory='));
$architectureOutputPath = $architectureOutputArguments === []
    ? $root . '/qmx.architecture.yaml'
    : substr($architectureOutputArguments[0], strlen('--architecture-output='));
$documentationProbe = $documentationProbeArguments === []
    ? null
    : substr($documentationProbeArguments[0], strlen('--documentation-probe='));
$compositionProbe = $compositionProbeArguments === []
    ? null
    : substr($compositionProbeArguments[0], strlen('--composition-probe='));
$sourceOverridesPath = $sourceOverridesArguments === []
    ? null
    : substr($sourceOverridesArguments[0], strlen('--source-overrides='));

$compositionProbeData = null;
if ($compositionProbe !== null) {
    $contents = file_get_contents($compositionProbe);
    if ($contents === false) {
        fail('cannot read composition probe ' . $compositionProbe);
    }
    $compositionProbeData = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($compositionProbeData)) {
        fail('composition probe must be an object');
    }
}
$sourceOverrides = [];
if ($sourceOverridesPath !== null) {
    $contents = file_get_contents($sourceOverridesPath);
    if ($contents === false) {
        fail('cannot read source overrides ' . $sourceOverridesPath);
    }
    $sourceOverridesData = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($sourceOverridesData)) {
        fail('source overrides must be an object');
    }
    $sourceOverrides = $sourceOverridesData;
}
foreach ($compositionProbeData['source_overrides'] ?? [] as $relativePath => $replacementPath) {
    if (!is_string($relativePath) || !is_string($replacementPath)) {
        fail('composition probe source_overrides must map repository-relative paths to source paths');
    }
    if (!is_file($root . '/' . $relativePath)) {
        fail('composition probe source override names an unknown production path ' . $relativePath);
    }
    if (!is_file($replacementPath)) {
        fail('composition probe source override replacement does not exist for ' . $relativePath);
    }
    $sourceOverrides[$relativePath] = $replacementPath;
}
foreach ($sourceOverrides as $relativePath => $replacementPath) {
    if (!is_string($relativePath) || !is_string($replacementPath)) {
        fail('source overrides must map repository-relative paths to source paths');
    }
    if (!is_file($root . '/' . $relativePath)) {
        fail('source override names an unknown production path ' . $relativePath);
    }
    if (!is_file($replacementPath)) {
        fail('source override replacement does not exist for ' . $relativePath);
    }
}

$manifest = loadAndValidateManifest($manifestPath, $schemaPath);
validateMaterializedP5Boundary($manifest);
if ($documentationProbe !== null) {
    fwrite(STDOUT, implode("\t", documentationDisposition($documentationProbe)) . "\n");
    exit(0);
}
$actualBindingOperations = [];
if ($compositionProbe === null) {
    $actualBindingOperations = classifyCompositionBindingOperations($root, $manifest, $sourceOverrides);
    validateCompositionBindingOperations($manifest, $actualBindingOperations);
}
$rows = declarations($root, $sourceOverrides);
if ($rows === []) {
    fail('no production declarations found');
}

$declarations = $manifest['declarations'];
$actualNames = array_map(static fn(array $row): string => $row['fqcn'], $rows);
$manifestNames = array_map(static fn(int|string $name): string => (string) $name, array_keys($declarations));
sort($actualNames, SORT_STRING);
sort($manifestNames, SORT_STRING);
if ($actualNames !== $manifestNames) {
    failSetDifference('manifest declarations do not match the production AST', $manifestNames, $actualNames);
}

$usedOwners = [];
foreach ($rows as &$row) {
    $entry = $declarations[$row['fqcn']];
    foreach (['path', 'kind'] as $field) {
        if ($entry[$field] !== $row[$field]) {
            fail(sprintf('%s mismatch for %s: manifest=%s AST=%s', $field, $row['fqcn'], $entry[$field], $row[$field]));
        }
    }
    validateDeclarationEntry($row['fqcn'], $entry, $declarations, $manifest['owners']);
    $row['proposed_owner'] = $entry['owner'];
    $row['proposed_status'] = $entry['visibility'];
    $usedOwners[$entry['owner']] = true;
}
unset($row);

$owners = $manifest['owners'];
sort($owners, SORT_STRING);
$actualOwners = array_keys($usedOwners);
sort($actualOwners, SORT_STRING);
if ($owners !== $actualOwners) {
    failSetDifference('manifest owners do not match declaration owners', $owners, $actualOwners);
}
validateGeneratedLayerNames($owners, $manifest['enforcement_seams']);

$byName = [];
foreach ($rows as $row) {
    $byName[$row['fqcn']] = $row;
}

$observedPairs = [];
$crossOwnerImports = [];
foreach ($rows as $row) {
    foreach ($row['dependencies'] as $dependency) {
        if (!isset($byName[$dependency])) {
            continue;
        }
        $observedPairs[$row['fqcn'] . "\0" . $dependency] = true;
        if ($row['proposed_owner'] === $byName[$dependency]['proposed_owner']) {
            continue;
        }
        $crossOwnerImports[] = [
            $row['fqcn'],
            $row['proposed_owner'],
            $dependency,
            $byName[$dependency]['proposed_owner'],
            $byName[$dependency]['proposed_status'],
        ];
    }
}
usort($crossOwnerImports, static fn(array $left, array $right): int => $left <=> $right);

foreach ($rows as $row) {
    $classStringTargets = array_merge(
        array_column($row['class_string_targets'], 'target_fqcn'),
        $row['class_string_metadata_targets'],
    );
    foreach ($classStringTargets as $target) {
        if (!isset($byName[$target])) {
            continue;
        }
        if ($row['proposed_owner'] !== $byName[$target]['proposed_owner']
            && $byName[$target]['proposed_status'] === 'internal'
        ) {
            fail("cross-owner class-string target {$row['fqcn']} -> {$target} is internal");
        }
    }
}

if ($compositionProbe !== null) {
    $probe = $compositionProbeData;
    foreach ($probe['rows'] ?? [] as $fqcn => $changes) {
        if (!isset($byName[$fqcn]) || !is_array($changes)) {
            fail('composition probe names an unknown row ' . $fqcn);
        }
        $byName[$fqcn] = array_replace($byName[$fqcn], $changes);
    }
    foreach ($probe['remove_pairs'] ?? [] as $pair) {
        unset($observedPairs[$pair[0] . "\0" . $pair[1]]);
    }
    foreach ($probe['add_pairs'] ?? [] as $pair) {
        $observedPairs[$pair[0] . "\0" . $pair[1]] = true;
    }
    $consumerUse = [];
    foreach ($manifest['declarations'] as $target => $entry) {
        foreach ($entry['consumers'] as $index => $consumer) {
            if (($consumer['relation'] ?? 'import') === 'import') {
                $consumerUse[$target . "\0" . $index] = true;
            }
        }
    }
    validateContractCompositions($manifest, $byName, $observedPairs, $consumerUse);
    fwrite(STDOUT, "contract_composition probe passed\n");
    exit(0);
}

$authorization = validateAuthorizations($manifest, $byName, $observedPairs, $rows, $actualBindingOperations);
$enforcement = buildEnforcementProjection($manifest, $byName, $observedPairs);
assertDag($enforcement['allow'], 'generated qmx allow graph');
validateSeamNecessity($manifest, $byName, $observedPairs);
$consumerCount = 0;
foreach ($declarations as $entry) {
    $consumerCount += count($entry['consumers']);
}

$ownershipRows = [];
$classStringTargetRows = [];
foreach ($rows as $row) {
    $ownershipRows[] = [
        $row['path'],
        $row['fqcn'],
        $row['kind'],
        $row['proposed_owner'],
        $row['proposed_status'],
        json_encode($declarations[$row['fqcn']]['consumers'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ];
    foreach ($row['class_string_targets'] as $target) {
        $classStringTargetRows[] = [
            $target['source_fqcn'],
            $target['member_kind'],
            $target['member_name'],
            $target['target_fqcn'],
        ];
    }
}
usort($classStringTargetRows, static fn(array $left, array $right): int => $left <=> $right);

$compositionBindingRows = [];
foreach ($authorization['bindings'] as $pair => $binding) {
    [$source, $target] = explode("\0", $pair, 2);
    $sourceRow = $byName[$source];
    $targetRow = $byName[$target];
    $declaredOperations = implode(',', $binding['consumer']['operations']);
    $observedOperations = implode(',', $binding['actual_operations']);
    $compositionBindingRows[] = [
        $sourceRow['path'],
        $source,
        $sourceRow['proposed_owner'],
        $targetRow['path'],
        $target,
        $targetRow['proposed_owner'],
        $declaredOperations,
        $observedOperations,
        'used',
        semanticLayerName($sourceRow) . ' -> ' . semanticLayerName($targetRow),
    ];
}
usort($compositionBindingRows, static fn(array $left, array $right): int => $left <=> $right);

$publicImportRows = [];
foreach ($crossOwnerImports as [$source, $sourceOwner, $target, $targetOwner, $visibility]) {
    if ($visibility !== 'contract') {
        continue;
    }
    $publicImportRows[] = [$target, $targetOwner, $source, $sourceOwner, $byName[$source]['path'], 'ast-name'];
}
usort($publicImportRows, static fn(array $left, array $right): int => $left <=> $right);
$fanIn = [];
foreach ($publicImportRows as [$target, $targetOwner, $source, $sourceOwner]) {
    $fanIn[$target]['owner'] = $targetOwner;
    $fanIn[$target]['sources'][$source] = true;
    $fanIn[$target]['owners'][$sourceOwner] = true;
}
$fanInRows = [];
foreach ($fanIn as $target => $data) {
    $fanInRows[] = [$target, $data['owner'], (string) count($data['sources']), (string) count($data['owners'])];
}
usort($fanInRows, static fn(array $left, array $right): int => $left <=> $right);

$productionToTestRows = [];
$developmentPrefixes = developmentNamespacePrefixes($root);
foreach ($rows as $row) {
    foreach ($row['dependencies'] as $dependency) {
        if (isDevelopmentNamespace($dependency, $developmentPrefixes)) {
            $productionToTestRows[] = [$row['path'], $row['fqcn'], $dependency, 'ast-name'];
        }
    }
}
if ($productionToTestRows !== []) {
    $offences = array_map(
        static fn(array $offence): string => sprintf('%s imports %s (%s)', $offence[1], $offence[2], $offence[0]),
        $productionToTestRows,
    );
    fail("production source imports a development-only namespace:\n  " . implode("\n  ", $offences));
}

$extensionDefinitions = [
    'rule' => ['Qualimetrix\\Analysis\\Finding\\Rule\\RuleInterface', 'qmx.rule', 'capability configurator -> rule compiler passes'],
    'regular_collector' => ['Qualimetrix\\Analysis\\Evidence\\Measurement\\Contract\\MetricCollectorInterface', 'qmx.collector', 'capability configurator -> CollectorCompilerPass -> CompositeCollector'],
    'derived_collector' => ['Qualimetrix\\Analysis\\Evidence\\Measurement\\Contract\\DerivedCollectorInterface', 'qmx.derived_collector', 'capability configurator -> CollectorCompilerPass -> CompositeCollector'],
    'global_collector' => ['Qualimetrix\\Analysis\\Evidence\\Measurement\\Contract\\GlobalContextCollectorInterface', 'qmx.global_collector', 'capability configurator -> GlobalCollectorCompilerPass -> GlobalCollectorRunner'],
    'formatter' => ['Qualimetrix\\Reporting\\Contract\\Formatting\\FormatterInterface', 'qmx.formatter', 'OutputConfigurator -> FormatterCompilerPass -> FormatterRegistry'],
    'configuration_stage' => ['Qualimetrix\\Analysis\\Configuration\\Pipeline\\ConfigurationStageInterface', 'qmx.configuration_stage', 'ConfigurationConfigurator -> ConfigurationStageCompilerPass -> ConfigurationPipeline'],
];
$extensionRows = [];
$capabilityConfigurators = [
    'Analysis.Evidence.CodeSmell' => 'CodeSmellConfigurator',
    'Analysis.Evidence.Cohesion' => 'CohesionConfigurator',
    'Analysis.Evidence.Complexity' => 'ComplexityConfigurator',
    'Analysis.Evidence.Coupling' => 'CouplingConfigurator',
    'Analysis.Evidence.Design' => 'DesignConfigurator',
    'Analysis.Evidence.Maintainability' => 'MaintainabilityConfigurator',
    'Analysis.Evidence.Security' => 'SecurityConfigurator',
    'Analysis.Evidence.Size' => 'SizeConfigurator',
];
$otherRuleConfigurators = [
    'Analysis.Policy.Architecture' => 'ArchitectureConfigurator',
    'Analysis.Evidence.CircularDependency' => 'CircularDependencyConfigurator',
    'Analysis.Evidence.ComputedMetrics' => 'ComputedMetricsConfigurator',
    'Analysis.Evidence.Duplication' => 'DuplicationConfigurator',
];
foreach ($extensionDefinitions as $family => [$target, $tag, $registration]) {
    $extensionCount = 0;
    foreach ($rows as $row) {
        if ($row['kind'] !== 'class' || $row['abstract'] || !isA($row['fqcn'], $target, $byName)) {
            continue;
        }
        $extensionCount++;
        if ($family === 'regular_collector' && $row['fqcn'] === 'Qualimetrix\\Analysis\\Evidence\\Measurement\\FileMeasurement\\DeclarationBindings') {
            // Its callable filter belongs to the current file processor, outside the tagged collector list.
            $extensionRows[] = [$family, $row['fqcn'], $row['path'], '', 'CompositeCollector -> declaration projection'];
            continue;
        }
        $configurator = $capabilityConfigurators[$row['proposed_owner']]
            ?? ($family === 'rule' ? ($otherRuleConfigurators[$row['proposed_owner']] ?? null) : null);
        $registrationPath = $configurator === null
            ? $registration
            : $configurator . substr($registration, strlen('capability configurator'));
        $extensionRows[] = [$family, $row['fqcn'], $row['path'], $tag, $registrationPath];
    }
}
usort($extensionRows, static fn(array $left, array $right): int => $left <=> $right);

$reportingRows = [];
$reportingCounts = [];
foreach ($rows as $row) {
    if (!str_starts_with($row['path'], 'src/Reporting/')) {
        continue;
    }
    $disposition = reportingDisposition($row['fqcn']);
    $reportingCounts[$disposition['classification']] = ($reportingCounts[$disposition['classification']] ?? 0) + 1;
    $reportingRows[] = [$row['path'], $row['fqcn'], $disposition['classification'], $disposition['target_owner']];
}
ksort($reportingCounts, SORT_STRING);

$stateRows = [];
foreach ($rows as $row) {
    $mutable = array_values(array_filter($row['properties'], static fn(array $property): bool => !$property['readonly']));
    if ($mutable === []) {
        continue;
    }
    $static = array_column(array_values(array_filter($mutable, static fn(array $property): bool => $property['static'])), 'name');
    $instance = array_column(array_values(array_filter($mutable, static fn(array $property): bool => !$property['static'])), 'name');
    sort($static, SORT_STRING);
    sort($instance, SORT_STRING);
    $stateRows[] = [$row['path'], $row['fqcn'], $row['proposed_owner'], stateScope($row), implode(',', $static), implode(',', $instance), lifecycleMethods($row['methods'])];
}

$phaseRows = phaseParticipants();
foreach ($phaseRows as $phase) {
    if (!is_file($root . '/' . $phase['source']) && !is_dir($root . '/' . $phase['source'])) {
        fail('phase participant source does not exist: ' . $phase['source']);
    }
}

$outputs = [
    'production-ownership.tsv' => tsv(['path', 'fqcn', 'kind', 'proposed_owner', 'proposed_status', 'consumers'], $ownershipRows),
    'production-class-string-targets.tsv' => tsv(['source_fqcn', 'member_kind', 'member_name', 'target_fqcn'], $classStringTargetRows),
    'production-composition-bindings.tsv' => tsv(['source_path', 'source_fqcn', 'source_owner', 'target_path', 'target_fqcn', 'target_owner', 'declared_operations', 'observed_operations', 'behavioral_verdict', 'qmx_projection'], $compositionBindingRows),
    'production-cross-owner-imports.tsv' => tsv(['consumer', 'consumer_owner', 'dependency', 'dependency_owner', 'dependency_visibility'], $crossOwnerImports),
    'production-public-imports.tsv' => tsv(['target_contract_fqcn', 'target_owner', 'consumer_fqcn', 'consumer_owner', 'source_path', 'import_kind'], $publicImportRows),
    'production-module-fan-in.tsv' => tsv(['target_contract_fqcn', 'target_owner', 'distinct_consumer_fqcns', 'distinct_consumer_owners'], $fanInRows),
    'production-to-test-imports.tsv' => tsv(['source_path', 'source_fqcn', 'imported_test_fqcn', 'import_kind'], $productionToTestRows),
    'production-extension-families.tsv' => tsv(['family', 'implementation', 'path', 'di_tag', 'registration_path'], $extensionRows),
    'production-state-services.tsv' => tsv(['path', 'fqcn', 'proposed_owner', 'state_scope', 'mutable_static_properties', 'mutable_instance_properties', 'lifecycle_methods'], $stateRows),
    'production-phase-participants.tsv' => tsv(['phase', 'participant', 'typed_inputs', 'typed_outputs_or_state', 'state_owner', 'actual_dependency', 'source'], array_values(array_map(static fn(array $phase): array => array_values($phase), $phaseRows))),
    'production-reporting-classification.tsv' => tsv(['path', 'fqcn', 'classification', 'target_owner'], $reportingRows),
    'documentation-ownership.tsv' => documentationInventory($root),
    'manifest-enforcement-summary.tsv' => tsv(
        ['metric', 'count'],
        [
            ['declarations', (string) count($rows)],
            ['files', (string) count(array_unique(array_column($rows, 'path')))],
            ['semantic_owners', (string) count($owners)],
            ['contract_consumer_entries', (string) $consumerCount],
            ['exact_dependency_edges', (string) count($observedPairs)],
            ['cross_owner_imports', (string) count($crossOwnerImports)],
            ['semantic_owner_layers', (string) $enforcement['semantic_owner_layer_count']],
            ['singleton_seams', (string) count($manifest['enforcement_seams'])],
            ['exact_composition_bindings', (string) $authorization['internal_grant_count']],
            ['coarse_composition_binding_edges', (string) $authorization['coarse_internal_grant_edge_count']],
            ['internal_enforcement_layers', (string) count($enforcement['layers'])],
            ['declared_allow_edges', (string) array_sum(array_map('count', $enforcement['allow']))],
        ],
    ),
];

if (!is_dir($outputDirectory) && !$check && !mkdir($outputDirectory, 0777, true) && !is_dir($outputDirectory)) {
    fail('cannot create generated output directory');
}
foreach ($outputs as $name => $contents) {
    emitGenerated($outputDirectory . '/' . $name, $contents, $check);
}
emitGenerated($architectureOutputPath, renderArchitectureConfiguration($enforcement), $check);

fwrite(STDOUT, sprintf(
    "%s modular-architecture governance: %d declarations, %d semantic-owner layers, %d seams, %d exact internal grants -> %d coarse edges.\n",
    $check ? 'Checked' : 'Generated',
    count($rows),
    $enforcement['semantic_owner_layer_count'],
    count($manifest['enforcement_seams']),
    $authorization['internal_grant_count'],
    $authorization['coarse_internal_grant_edge_count'],
));

/** @return array<string, mixed> */
function loadAndValidateManifest(string $manifestPath, string $schemaPath): array
{
    foreach ([$manifestPath, $schemaPath] as $path) {
        if (!is_file($path)) {
            fail('missing governance file ' . $path);
        }
    }
    $manifestJson = file_get_contents($manifestPath);
    $schemaJson = file_get_contents($schemaPath);
    if ($manifestJson === false || $schemaJson === false) {
        fail('cannot read manifest or schema');
    }
    $manifestObject = json_decode($manifestJson);
    $schemaObject = json_decode($schemaJson);
    $manifest = json_decode($manifestJson, true);
    if (!is_object($manifestObject) || !is_object($schemaObject) || !is_array($manifest)) {
        fail('manifest or schema is not valid JSON');
    }
    $validator = new JsonSchema\Validator();
    $validator->validate($manifestObject, $schemaObject);
    if (!$validator->isValid()) {
        $errors = array_map(static fn(array $error): string => sprintf('%s: %s', $error['property'], $error['message']), $validator->getErrors());
        fail("manifest schema validation failed:\n- " . implode("\n- ", $errors));
    }

    return $manifest;
}

/**
 * @param array<string, mixed> $entry
 * @param array<string, array<string, mixed>> $declarations
 * @param list<string> $owners
 */
function validateDeclarationEntry(string $fqcn, array $entry, array $declarations, array $owners): void
{
    if (!in_array($entry['owner'], $owners, true)) {
        fail("declaration {$fqcn} names unknown owner {$entry['owner']}");
    }
    $consumers = $entry['consumers'];
    $compositionConsumers = array_values(array_filter(
        $consumers,
        static fn(array $consumer): bool => ($consumer['relation'] ?? 'import') === 'composition_binding',
    ));
    if ($entry['visibility'] === 'internal' && count($compositionConsumers) !== count($consumers)) {
        fail("internal declaration {$fqcn} can publish only composition bindings");
    }
    if ($entry['visibility'] === 'contract' && $consumers === []) {
        fail("contract declaration {$fqcn} must publish at least one used consumer");
    }
    $seen = [];
    foreach ($consumers as $index => $consumer) {
        if (!in_array($consumer['owner'], $owners, true)) {
            fail("consumer {$fqcn}#{$index} names unknown owner {$consumer['owner']}");
        }
        if (($consumer['relation'] ?? 'import') === 'contract_composition') {
            $key = $consumer['owner'] . "\0contract_composition\0" . $consumer['carrier_fqcn'] . "\0" . $consumer['boundary_fqcn'];
            if (isset($seen[$key])) {
                fail("duplicate contract_composition relation on {$fqcn} for {$consumer['owner']}");
            }
            $seen[$key] = true;
            continue;
        }
        if (($consumer['relation'] ?? 'import') === 'composition_binding') {
            if ($entry['visibility'] !== 'internal'
                || $consumer['owner'] !== 'Infrastructure.DependencyInjection'
                || !is_string($consumer['source_fqcn'])
                || $consumer['operations'] === []
            ) {
                fail("composition_binding {$fqcn}#{$index} must authorize an exact DI source to an internal target");
            }
            $source = $consumer['source_fqcn'];
            if (!isset($declarations[$source]) || $declarations[$source]['owner'] !== 'Infrastructure.DependencyInjection') {
                fail("composition_binding {$fqcn}#{$index} names an invalid DI source");
            }
            $key = 'composition_binding' . "\0" . $source;
            if (isset($seen[$key])) {
                fail("duplicate composition_binding {$source} -> {$fqcn}");
            }
            $seen[$key] = true;
            continue;
        }
        if (($consumer['relation'] ?? 'import') === 'contract_surface') {
            // The contract_surface oneOf variant already pins source_fqcn to a non-empty string, so
            // this cannot fire against schema-valid data; it guards against the schema loosening that
            // constraint.
            if (!is_string($consumer['source_fqcn'])) {
                fail("contract_surface {$fqcn}#{$index} must name an exact source");
            }
            $source = $consumer['source_fqcn'];
            if (!isset($declarations[$source])) {
                fail("contract_surface {$fqcn}#{$index} names unknown source {$source}");
            }
            if ($declarations[$source]['owner'] !== $consumer['owner']) {
                fail("contract_surface {$fqcn}#{$index} source owner does not match {$consumer['owner']}");
            }
            $key = $consumer['owner'] . "\0contract_surface\0" . $source . "\0" . $consumer['carrier_fqcn'];
            if (isset($seen[$key])) {
                fail("duplicate contract_surface relation on {$fqcn} for {$consumer['owner']}");
            }
            $seen[$key] = true;
            continue;
        }
        $ownerWide = $consumer['source_fqcn'] === null;
        $exact = is_string($consumer['source_fqcn']);
        // Every oneOf variant already pins source_fqcn to null-or-string, so this cannot fire
        // against schema-valid data; it guards against the schema loosening that constraint.
        if (!$ownerWide && !$exact) {
            fail("consumer {$fqcn}#{$index} must be owner-wide or exact-source");
        }
        if ($exact) {
            $source = $consumer['source_fqcn'];
            if (!isset($declarations[$source])) {
                fail("exact consumer {$fqcn}#{$index} names unknown source {$source}");
            }
            if ($declarations[$source]['owner'] !== $consumer['owner']) {
                fail("exact consumer {$fqcn}#{$index} source owner does not match {$consumer['owner']}");
            }
        }
        $key = $consumer['owner'] . "\0" . ($consumer['source_fqcn'] ?? '*');
        if (isset($seen[$key])) {
            fail("duplicate consumer authorization on {$fqcn} for {$consumer['owner']}");
        }
        $seen[$key] = true;
    }
}

/**
 * Validates the materialized reporting-projection boundary directly from the
 * current manifest authority.
 *
 * @param array<string, mixed> $manifest
 */
function validateMaterializedP5Boundary(array $manifest): void
{
    $declarations = $manifest['declarations'];
    $requiredReporting = [
        'Qualimetrix\\Reporting\\Health\\HealthHintProjector',
        'Qualimetrix\\Reporting\\Health\\HealthScoreResolver',
        'Qualimetrix\\Reporting\\Health\\SummaryEnricher',
    ];
    foreach ($requiredReporting as $fqcn) {
        if (!isset($declarations[$fqcn])) {
            fail("Materialized P5 Reporting declaration is missing: {$fqcn}");
        }
    }

    foreach ([
        'Qualimetrix\\Core\\ComputedMetric\\ComputedMetricDefinitionHolder',
        'Qualimetrix\\Analysis\\Run\\Enrichment\\TransitionalMetricEnricher',
        'Qualimetrix\\Analysis\\Run\\Enrichment\\TransitionalEnrichmentResult',
        'Qualimetrix\\Reporting\\Health\\MetricHintProvider',
        'Qualimetrix\\Reporting\\Health\\HealthReasonBuilder',
    ] as $obsoleteFqcn) {
        if (isset($declarations[$obsoleteFqcn])) {
            fail("Obsolete P5 declaration remains materialized: {$obsoleteFqcn}");
        }
    }
}

/**
 * @param list<string> $expected
 * @param list<string> $actual
 */
function failSetDifference(string $label, array $expected, array $actual): never
{
    $missing = array_values(array_diff($expected, $actual));
    $extra = array_values(array_diff($actual, $expected));
    fail(sprintf('%s; missing=[%s] extra=[%s]', $label, implode(', ', $missing), implode(', ', $extra)));
}

/**
 * Classifies the closed Symfony composition vocabulary from executable AST
 * nodes. Imports, strings outside a binding expression, guards and comments
 * deliberately do not contribute evidence.
 *
 * @param array<string, mixed> $manifest
 * @param array<string, string> $sourceOverrides
 *
 * @return array<string, list<string>> exact source\0target => sorted operations
 */
function classifyCompositionBindingOperations(string $root, array $manifest, array $sourceOverrides): array
{
    $targetsBySource = [];
    foreach ($manifest['declarations'] as $target => $entry) {
        foreach ($entry['consumers'] as $consumer) {
            if (($consumer['relation'] ?? 'import') !== 'composition_binding') {
                continue;
            }
            $targetsBySource[$consumer['source_fqcn']][$target] = true;
        }
    }

    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $finder = new NodeFinder();
    $operations = [];
    foreach ($targetsBySource as $source => $targets) {
        $path = $manifest['declarations'][$source]['path'] ?? null;
        if (!is_string($path)) {
            fail("composition binding source {$source} has no production path");
        }
        $sourcePath = $sourceOverrides[$path] ?? $root . '/' . $path;
        $code = file_get_contents($sourcePath);
        if ($code === false) {
            fail("cannot read composition binding source {$sourcePath}");
        }
        $ast = $parser->parse($code);
        if ($ast === null) {
            fail("composition binding parser returned no AST for {$path}");
        }
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        $ast = $traverser->traverse($ast);

        $containerVariables = containerBuilderVariables($ast);
        $definitionVariables = [];
        $serviceVariables = [];
        foreach ($finder->findInstanceOf($ast, Node\Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Node\Expr\Variable && is_string($assign->var->name)) {
                $serviceTarget = expressionFqcn($assign->expr);
                if ($serviceTarget !== null && isset($targets[$serviceTarget])) {
                    $serviceVariables[$assign->var->name] = $serviceTarget;
                }
            }
            if (!$assign->var instanceof Node\Expr\Variable || !is_string($assign->var->name)
                || !$assign->expr instanceof Node\Expr\MethodCall
                || methodName($assign->expr) !== 'getdefinition'
                || !isContainerBuilderCall($assign->expr, $containerVariables)
            ) {
                continue;
            }
            $target = expressionFqcn($assign->expr->args[0]->value ?? null);
            if ($target !== null && isset($targets[$target])) {
                $definitionVariables[$assign->var->name] = $target;
            } elseif ($assign->expr->args !== []) {
                // A compiler pass may select its Definition from a dynamic tagged
                // service id. It is still a container definition receiver, but it
                // is not evidence of a definition mutation for an exact target.
                $definitionVariables[$assign->var->name] = '';
            }
        }

        $conditionalTargets = [];
        foreach ($finder->findInstanceOf($ast, Node\Stmt\If_::class) as $if) {
            foreach ($targets as $target => $_true) {
                if (ifContainsConditionalReference($if, $target, $serviceVariables)) {
                    $conditionalTargets[$target] = true;
                }
            }
        }
        foreach (conditionalServiceVariables($ast, $targets) as $variable => $target) {
            $serviceVariables[$variable] = $target;
            $conditionalTargets[$target] = true;
        }

        foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
            $method = methodName($call);
            if ($method === null) {
                continue;
            }
            if ($method === 'register' && isContainerBuilderCall($call, $containerVariables)) {
                $argument = $call->args[count($call->args) > 1 ? 1 : 0] ?? null;
                $target = $argument instanceof Node\Arg ? expressionFqcn($argument->value) : null;
                if ($target !== null && isset($targets[$target])) {
                    $operations[$source . "\0" . $target]['service_registration'] = true;
                }
            }
            if ($method === 'setalias' && isContainerBuilderCall($call, $containerVariables)) {
                foreach ($call->args as $argument) {
                    if (!$argument instanceof Node\Arg) {
                        continue;
                    }
                    $target = expressionFqcn($argument->value);
                    if ($target !== null && isset($targets[$target])) {
                        $operations[$source . "\0" . $target]['service_alias'] = true;
                    }
                }
            }
            if (in_array($method, ['setargument', 'addargument', 'replaceargument', 'setarguments'], true)) {
                if ($call->var instanceof Node\Expr\Variable && is_string($call->var->name)
                    && isset($definitionVariables[$call->var->name])
                ) {
                    $target = $definitionVariables[$call->var->name];
                    if ($target !== '') {
                        $operations[$source . "\0" . $target]['definition_argument_mutation'] = true;
                    }
                }
                $chainedTarget = definitionTargetForCall($call, $containerVariables);
                if ($chainedTarget !== null && isset($targets[$chainedTarget])) {
                    $operations[$source . "\0" . $chainedTarget]['definition_argument_mutation'] = true;
                }
            }
            if (isContainerBindingCall($call, $containerVariables, $definitionVariables)) {
                foreach (referenceTargetsInBinding($call, $serviceVariables) as $target) {
                    if (!isset($targets[$target])) {
                        continue;
                    }
                    $operation = isset($conditionalTargets[$target])
                        ? 'conditional_service_reference'
                        : 'service_reference';
                    $operations[$source . "\0" . $target][$operation] = true;
                }
            }
        }
        foreach ($targets as $target => $_true) {
            if (hasConditionalHelperReference($ast, $target)) {
                $operations[$source . "\0" . $target]['conditional_service_reference'] = true;
            }
        }
    }

    $result = [];
    foreach ($operations as $pair => $set) {
        $result[$pair] = array_keys($set);
        sort($result[$pair], SORT_STRING);
    }

    return $result;
}

/**
 * @param array<string, mixed> $manifest
 * @param array<string, list<string>> $actualBindingOperations
 */
function validateCompositionBindingOperations(array $manifest, array $actualBindingOperations): void
{
    foreach ($manifest['declarations'] as $target => $entry) {
        foreach ($entry['consumers'] as $consumer) {
            if (($consumer['relation'] ?? 'import') !== 'composition_binding') {
                continue;
            }
            $source = $consumer['source_fqcn'];
            $declared = $consumer['operations'];
            sort($declared, SORT_STRING);
            $actual = $actualBindingOperations[$source . "\0" . $target] ?? [];
            sort($actual, SORT_STRING);
            if ($actual === []) {
                fail("unclassified composition_binding {$source} -> {$target}: no Symfony container binding operation");
            }
            if ($declared !== $actual) {
                fail(sprintf(
                    'composition_binding operation mismatch %s -> %s: declared=[%s] actual=[%s]',
                    $source,
                    $target,
                    implode(',', $declared),
                    implode(',', $actual),
                ));
            }
        }
    }
}

function methodName(Node\Expr\MethodCall $call): ?string
{
    return $call->name instanceof Node\Identifier ? strtolower($call->name->toString()) : null;
}

/** @param array<string, true> $containerVariables */
function isContainerBuilderCall(Node\Expr\MethodCall $call, array $containerVariables): bool
{
    return $call->var instanceof Node\Expr\Variable
        && is_string($call->var->name)
        && isset($containerVariables[$call->var->name]);
}

/**
 * @param array<Node> $ast
 *
 * @return array<string, true>
 */
function containerBuilderVariables(array $ast): array
{
    $finder = new NodeFinder();
    $variables = [];
    foreach ($finder->findInstanceOf($ast, Node\Param::class) as $parameter) {
        if (!$parameter->var instanceof Node\Expr\Variable || !is_string($parameter->var->name)
            || !$parameter->type instanceof Node\Name
        ) {
            continue;
        }
        $type = ($parameter->type->getAttribute('resolvedName') ?? $parameter->type)->toString();
        if ($type === 'Symfony\\Component\\DependencyInjection\\ContainerBuilder') {
            $variables[$parameter->var->name] = true;
        }
    }

    return $variables;
}

/**
 * @param array<string, true> $containerVariables
 * @param array<string, string> $definitionVariables
 */
function isContainerBindingCall(Node\Expr\MethodCall $call, array $containerVariables, array $definitionVariables): bool
{
    $receiver = $call->var;
    while ($receiver instanceof Node\Expr\MethodCall) {
        $receiver = $receiver->var;
    }
    if ($receiver instanceof Node\Expr\Variable && is_string($receiver->name)) {
        return isset($containerVariables[$receiver->name]) || isset($definitionVariables[$receiver->name]);
    }

    return false;
}

/** @param array<string, true> $containerVariables */
function definitionTargetForCall(Node\Expr\MethodCall $call, array $containerVariables): ?string
{
    if (!$call->var instanceof Node\Expr\MethodCall
        || methodName($call->var) !== 'getdefinition'
        || !isContainerBuilderCall($call->var, $containerVariables)
    ) {
        return null;
    }

    return expressionFqcn($call->var->args[0]->value ?? null);
}

/**
 * Resolves only a closed DI idiom: a local service-id variable receives a
 * private helper result that returns one exact class behind has()/hasDefinition().
 *
 * @param array<Node> $ast
 * @param array<string, true> $targets
 *
 * @return array<string, string>
 */
function conditionalServiceVariables(array $ast, array $targets): array
{
    $finder = new NodeFinder();
    $methods = [];
    foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $method) {
        $methods[strtolower($method->name->toString())] = $method;
    }
    $resolved = [];
    foreach ($finder->findInstanceOf($ast, Node\Expr\Assign::class) as $assign) {
        if (!$assign->var instanceof Node\Expr\Variable || !is_string($assign->var->name)
            || !$assign->expr instanceof Node\Expr\MethodCall
            || !$assign->expr->var instanceof Node\Expr\Variable || $assign->expr->var->name !== 'this'
        ) {
            continue;
        }
        $helper = methodName($assign->expr);
        if ($helper === null || !isset($methods[$helper])) {
            continue;
        }
        foreach ($targets as $target => $_true) {
            $hasGuard = false;
            foreach ($finder->findInstanceOf($methods[$helper], Node\Expr\MethodCall::class) as $guard) {
                if (in_array(methodName($guard), ['has', 'hasdefinition'], true)
                    && expressionFqcn($guard->args[0]->value ?? null) === $target
                ) {
                    $hasGuard = true;
                    break;
                }
            }
            $hasReturn = false;
            foreach ($finder->findInstanceOf($methods[$helper], Node\Stmt\Return_::class) as $return) {
                if (expressionFqcn($return->expr) === $target) {
                    $hasReturn = true;
                    break;
                }
            }
            if ($hasGuard && $hasReturn) {
                $resolved[$assign->var->name] = $target;
            }
        }
    }

    return $resolved;
}

/** @param array<Node> $ast */
function hasConditionalHelperReference(array $ast, string $target): bool
{
    $finder = new NodeFinder();
    $helpers = [];
    foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $method) {
        $hasGuard = false;
        foreach ($finder->findInstanceOf($method, Node\Expr\MethodCall::class) as $call) {
            if (in_array(methodName($call), ['has', 'hasdefinition'], true)
                && expressionFqcn($call->args[0]->value ?? null) === $target
            ) {
                $hasGuard = true;
                break;
            }
        }
        if (!$hasGuard) {
            continue;
        }
        foreach ($finder->findInstanceOf($method, Node\Stmt\Return_::class) as $return) {
            if (expressionFqcn($return->expr) === $target) {
                $helpers[strtolower($method->name->toString())] = true;
            }
        }
    }
    if ($helpers === []) {
        return false;
    }
    $serviceVariables = [];
    foreach ($finder->findInstanceOf($ast, Node\Expr\Assign::class) as $assign) {
        if ($assign->var instanceof Node\Expr\Variable && is_string($assign->var->name)
            && $assign->expr instanceof Node\Expr\MethodCall
            && $assign->expr->var instanceof Node\Expr\Variable && $assign->expr->var->name === 'this'
            && isset($helpers[methodName($assign->expr) ?? ''])
        ) {
            $serviceVariables[$assign->var->name] = true;
        }
    }
    foreach ($finder->findInstanceOf($ast, Node\Expr\New_::class) as $new) {
        if (!$new->class instanceof Node\Name
            || (($new->class->getAttribute('resolvedName') ?? $new->class)->toString() !== 'Symfony\Component\DependencyInjection\Reference')
        ) {
            continue;
        }
        $argument = $new->args[0]->value ?? null;
        if ($argument instanceof Node\Expr\Variable && is_string($argument->name) && isset($serviceVariables[$argument->name])) {
            return true;
        }
    }

    return false;
}

function expressionFqcn(?Node\Expr $expression): ?string
{
    if ($expression instanceof Node\Expr\ClassConstFetch
        && $expression->name instanceof Node\Identifier
        && strtolower($expression->name->toString()) === 'class'
        && $expression->class instanceof Node\Name
    ) {
        return ($expression->class->getAttribute('resolvedName') ?? $expression->class)->toString();
    }
    if ($expression instanceof Node\Scalar\String_) {
        return str_starts_with($expression->value, 'Qualimetrix\\') ? $expression->value : null;
    }

    return null;
}

/**
 * @param array<string, string> $serviceVariables
 *
 * @return list<string>
 */
function referenceTargetsInBinding(Node\Expr\MethodCall $call, array $serviceVariables): array
{
    $finder = new NodeFinder();
    $targets = [];
    foreach ($finder->findInstanceOf($call->args, Node\Expr\New_::class) as $new) {
        if (!$new->class instanceof Node\Name
            || (($new->class->getAttribute('resolvedName') ?? $new->class)->toString() !== 'Symfony\\Component\\DependencyInjection\\Reference')
        ) {
            continue;
        }
        $argument = $new->args[0]->value ?? null;
        $target = expressionFqcn($argument);
        if ($target === null && $argument instanceof Node\Expr\Variable && is_string($argument->name)) {
            $target = $serviceVariables[$argument->name] ?? null;
        }
        if ($target !== null) {
            $targets[$target] = true;
        }
    }

    return array_keys($targets);
}

/** @param array<string, string> $serviceVariables */
function ifContainsConditionalReference(Node\Stmt\If_ $if, string $target, array $serviceVariables): bool
{
    $finder = new NodeFinder();
    $guarded = false;
    foreach ($finder->findInstanceOf($if->cond, Node\Expr\MethodCall::class) as $call) {
        if (in_array(methodName($call), ['has', 'hasdefinition'], true)
            && expressionFqcn($call->args[0]->value ?? null) === $target
        ) {
            $guarded = true;
            break;
        }
    }
    if (!$guarded) {
        return false;
    }
    foreach ($finder->findInstanceOf($if->stmts, Node\Expr\New_::class) as $new) {
        if (!$new->class instanceof Node\Name
            || (($new->class->getAttribute('resolvedName') ?? $new->class)->toString() !== 'Symfony\\Component\\DependencyInjection\\Reference')
        ) {
            continue;
        }
        $argument = $new->args[0]->value ?? null;
        if ($argument instanceof Node\Expr\Variable && is_string($argument->name)
            && ($serviceVariables[$argument->name] ?? null) === $target
        ) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $manifest
 * @param array<string, array<string, mixed>> $byName
 * @param array<string, true> $observedPairs
 * @param list<array{fqcn: string, proposed_owner: string, class_string_targets: list<array{source_fqcn: string, member_kind: string, member_name: string, target_fqcn: string}>, class_string_metadata_targets: list<string>}> $rows
 * @param array<string, list<string>> $actualBindingOperations
 *
 * @return array{internal_grant_count: int, coarse_internal_grant_edge_count: int, bindings: array<string, array{target: string, index: int, consumer: array<string, mixed>, used: bool, actual_operations: list<string>}>}
 */
function validateAuthorizations(array $manifest, array $byName, array $observedPairs, array $rows, array $actualBindingOperations): array
{
    $consumerUse = [];
    $bindings = [];
    foreach ($manifest['declarations'] as $target => $entry) {
        foreach ($entry['consumers'] as $index => $consumer) {
            $relation = $consumer['relation'] ?? 'import';
            if ($relation === 'import') {
                $consumerUse[$target . "\0" . $index] = false;
                continue;
            }
            if ($relation === 'composition_binding') {
                $key = $consumer['source_fqcn'] . "\0" . $target;
                if (isset($bindings[$key])) {
                    fail("duplicate composition_binding {$consumer['source_fqcn']} -> {$target}");
                }
                $bindings[$key] = ['target' => $target, 'index' => $index, 'consumer' => $consumer, 'used' => false, 'actual_operations' => $actualBindingOperations[$key] ?? []];
            }
        }
    }
    foreach ($rows as $row) {
        $classStringTargets = array_merge(
            array_column($row['class_string_targets'], 'target_fqcn'),
            $row['class_string_metadata_targets'],
        );
        foreach ($classStringTargets as $target) {
            if (!isset($byName[$target])
                || $byName[$target]['proposed_owner'] === $row['proposed_owner']
                || $byName[$target]['proposed_status'] !== 'contract'
            ) {
                continue;
            }
            $matches = [];
            foreach ($manifest['declarations'][$target]['consumers'] as $index => $consumer) {
                if (($consumer['relation'] ?? 'import') === 'import'
                    && $consumer['owner'] === $row['proposed_owner']
                    && ($consumer['source_fqcn'] === null || $consumer['source_fqcn'] === $row['fqcn'])
                ) {
                    $matches[] = $index;
                }
            }
            if (count($matches) === 1) {
                $consumerUse[$target . "\0" . $matches[0]] = true;
            }
        }
    }
    foreach ($observedPairs as $pair => $_true) {
        [$source, $target] = explode("\0", $pair, 2);
        $sourceRow = $byName[$source];
        $targetRow = $byName[$target];
        if ($sourceRow['proposed_owner'] === $targetRow['proposed_owner']) {
            continue;
        }
        if ($targetRow['proposed_status'] === 'internal') {
            if (!isset($bindings[$pair])) {
                fail("unapproved exact internal import {$source} -> {$target}");
            }
            continue;
        }
        $matches = [];
        foreach ($manifest['declarations'][$target]['consumers'] as $index => $consumer) {
            if (($consumer['relation'] ?? 'import') !== 'import') {
                continue;
            }
            if ($consumer['owner'] !== $sourceRow['proposed_owner']) {
                continue;
            }
            if ($consumer['source_fqcn'] !== null && $consumer['source_fqcn'] !== $source) {
                continue;
            }
            $matches[] = $index;
        }
        if (count($matches) !== 1) {
            fail(sprintf('contract import %s -> %s has %d matching consumer entries', $source, $target, count($matches)));
        }
        $consumerUse[$target . "\0" . $matches[0]] = true;
    }

    foreach ($consumerUse as $key => $used) {
        if (!$used) {
            [$target, $index] = explode("\0", $key, 2);
            fail("unused contract consumer entry {$target}#{$index}");
        }
    }
    validateContractCompositions($manifest, $byName, $observedPairs, $consumerUse);
    validateContractSurfaces($manifest, $byName, $observedPairs, $consumerUse);
    foreach ($bindings as &$binding) {
        $binding['used'] = true;
    }
    unset($binding);

    $coarse = [];
    foreach ($bindings as $pair => $_binding) {
        [$sourceFqcn, $targetFqcn] = explode("\0", $pair, 2);
        $source = $byName[$sourceFqcn];
        $target = $byName[$targetFqcn];
        $coarse[semanticLayerName($source) . "\0" . semanticLayerName($target)] = true;
    }

    return ['internal_grant_count' => count($bindings), 'coarse_internal_grant_edge_count' => count($coarse), 'bindings' => $bindings];
}

/**
 * @param array<string, mixed> $manifest
 * @param array<string, array<string, mixed>> $byName
 * @param array<string, true> $observedPairs
 * @param array<string, bool> $consumerUse
 */
function validateContractCompositions(array $manifest, array $byName, array $observedPairs, array $consumerUse): void
{
    foreach ($manifest['declarations'] as $target => $entry) {
        foreach ($entry['consumers'] as $index => $consumer) {
            if (($consumer['relation'] ?? 'import') !== 'contract_composition') {
                continue;
            }
            $carrier = $consumer['carrier_fqcn'];
            $boundary = $consumer['boundary_fqcn'];
            if ($carrier === $target) {
                fail("contract_composition {$target}#{$index} must name a distinct carrier");
            }
            if (!isset($byName[$carrier], $byName[$boundary])) {
                fail("contract_composition {$target}#{$index} references an unknown carrier or boundary");
            }
            if ($entry['visibility'] !== 'contract'
                || $byName[$carrier]['proposed_status'] !== 'contract'
                || $byName[$carrier]['proposed_owner'] !== $byName[$target]['proposed_owner']
            ) {
                fail("contract_composition {$target}#{$index} requires same-owner contract target and carrier");
            }
            if (!in_array($target, $byName[$carrier]['contract_property_containments'], true)) {
                fail("contract_composition {$target}#{$index} carrier lacks exact native stored target containment");
            }
            if ($byName[$boundary]['proposed_owner'] !== $consumer['owner']) {
                fail("contract_composition {$target}#{$index} boundary owner does not match {$consumer['owner']}");
            }
            if (!in_array('Amp\\Parallel\\Worker\\Task', $byName[$boundary]['implements'], true)) {
                fail("contract_composition {$target}#{$index} boundary must implement Amp\\Parallel\\Worker\\Task");
            }
            if (($byName[$boundary]['native_method_returns']['run'] ?? []) !== [$carrier]) {
                fail("contract_composition {$target}#{$index} boundary run() must have the exact native carrier return");
            }
            if (!isset($observedPairs[$boundary . "\0" . $carrier])) {
                fail("contract_composition {$target}#{$index} boundary lacks the exact carrier dependency");
            }
            if (isset($observedPairs[$boundary . "\0" . $target])) {
                fail("contract_composition {$target}#{$index} cannot replace a direct boundary import");
            }
            $carrierConsumerUsed = false;
            foreach ($manifest['declarations'][$carrier]['consumers'] as $carrierIndex => $carrierConsumer) {
                if (($carrierConsumer['relation'] ?? 'import') === 'import'
                    && $carrierConsumer['owner'] === $consumer['owner']
                    && ($consumerUse[$carrier . "\0" . $carrierIndex] ?? false)
                ) {
                    $carrierConsumerUsed = true;
                    break;
                }
            }
            if (!$carrierConsumerUsed) {
                fail("contract_composition {$target}#{$index} carrier lacks a separately used import consumer");
            }
            foreach ($observedPairs as $pair => $_true) {
                [$source, $dependency] = explode("\0", $pair, 2);
                if ($dependency === $target && $byName[$source]['proposed_owner'] !== $byName[$target]['proposed_owner']) {
                    fail("contract_composition {$target}#{$index} cannot authorize direct cross-owner import {$source}");
                }
            }
        }
    }
}

/**
 * A contract value may be exposed through another contract without a direct
 * cross-owner import. This is deliberately narrower than a general visibility
 * escape hatch: the carrier must be a same-owner public contract, it must
 * refer to the value in its declared source, and that carrier must itself be
 * used by the named external owner (possibly through another surface value).
 *
 * @param array<string, mixed> $manifest
 * @param array<string, array<string, mixed>> $byName
 * @param array<string, true> $observedPairs
 * @param array<string, bool> $consumerUse
 */
function validateContractSurfaces(array $manifest, array $byName, array $observedPairs, array $consumerUse): void
{
    foreach ($manifest['declarations'] as $target => $entry) {
        foreach ($entry['consumers'] as $index => $consumer) {
            if (($consumer['relation'] ?? 'import') !== 'contract_surface') {
                continue;
            }
            $carrier = $consumer['carrier_fqcn'];
            if ($carrier === $target || !isset($byName[$carrier])) {
                fail("contract_surface {$target}#{$index} names an invalid carrier");
            }
            if ($entry['visibility'] !== 'contract'
                || $byName[$carrier]['proposed_status'] !== 'contract'
                || $byName[$carrier]['proposed_owner'] !== $byName[$target]['proposed_owner']
            ) {
                fail("contract_surface {$target}#{$index} requires a same-owner contract carrier");
            }
            if (!in_array($target, $byName[$carrier]['contract_surface_containments'], true)) {
                fail("contract_surface {$target}#{$index} carrier lacks exact declared target containment");
            }

            $carrierIsUsed = false;
            foreach ($manifest['declarations'][$carrier]['consumers'] as $carrierIndex => $carrierConsumer) {
                if (($carrierConsumer['relation'] ?? 'import') === 'import'
                    && $carrierConsumer['owner'] === $consumer['owner']
                    && ($carrierConsumer['source_fqcn'] === null || $carrierConsumer['source_fqcn'] === $consumer['source_fqcn'])
                    && ($consumerUse[$carrier . "\0" . $carrierIndex] ?? false)
                ) {
                    $carrierIsUsed = true;
                    break;
                }
                if (($carrierConsumer['relation'] ?? 'import') === 'contract_surface'
                    && $carrierConsumer['owner'] === $consumer['owner']
                    && $carrierConsumer['source_fqcn'] === $consumer['source_fqcn']
                ) {
                    $carrierIsUsed = true;
                    break;
                }
            }
            if (!$carrierIsUsed) {
                fail("contract_surface {$target}#{$index} carrier lacks an exposed consumer for {$consumer['owner']}");
            }
            foreach ($observedPairs as $pair => $_true) {
                [$sourceFqcn, $dependency] = explode("\0", $pair, 2);
                if ($dependency === $target && $byName[$sourceFqcn]['proposed_owner'] !== $byName[$target]['proposed_owner']) {
                    $hasDirectConsumer = false;
                    foreach ($entry['consumers'] as $directIndex => $directConsumer) {
                        if (($directConsumer['relation'] ?? 'import') === 'import'
                            && $directConsumer['owner'] === $byName[$sourceFqcn]['proposed_owner']
                            && ($directConsumer['source_fqcn'] === null || $directConsumer['source_fqcn'] === $sourceFqcn)
                            && ($consumerUse[$target . "\0" . $directIndex] ?? false)
                        ) {
                            $hasDirectConsumer = true;
                            break;
                        }
                    }
                    if (!$hasDirectConsumer) {
                        fail("contract_surface {$target}#{$index} cannot authorize direct cross-owner import {$sourceFqcn}");
                    }
                }
            }
        }
    }
}

/**
 * @param array<string, mixed> $manifest
 * @param array<string, array<string, mixed>> $byName
 * @param array<string, true> $observedPairs
 *
 * @return array{layers: array<string, list<string>>, allow: array<string, list<string>>, semantic_owner_layer_count: int}
 */
function buildEnforcementProjection(array $manifest, array $byName, array $observedPairs, ?string $disabledSeam = null): array
{
    $layers = [];
    $semantic = [];
    foreach ($byName as $fqcn => $row) {
        $semanticName = semanticLayerName($row);
        $semantic[$semanticName] = true;
        $layer = enforcementLayerName($fqcn, $row, $manifest['enforcement_seams'], $disabledSeam);
        $layers[$layer][] = $fqcn;
    }
    ksort($layers, SORT_STRING);
    foreach ($layers as &$classes) {
        sort($classes, SORT_STRING);
    }
    unset($classes);
    $allowSets = array_fill_keys(array_keys($layers), []);
    foreach ($observedPairs as $pair => $_true) {
        [$source, $target] = explode("\0", $pair, 2);
        $sourceLayer = enforcementLayerName($source, $byName[$source], $manifest['enforcement_seams'], $disabledSeam);
        $targetLayer = enforcementLayerName($target, $byName[$target], $manifest['enforcement_seams'], $disabledSeam);
        if ($sourceLayer !== $targetLayer) {
            $allowSets[$sourceLayer][$targetLayer] = true;
        }
    }
    $allow = [];
    foreach ($allowSets as $source => $targetSet) {
        $targets = array_keys($targetSet);
        sort($targets, SORT_STRING);
        $targets[] = 'external';
        $allow[$source] = $targets;
    }
    $allow['external'] = [];

    return ['layers' => $layers, 'allow' => $allow, 'semantic_owner_layer_count' => count($semantic)];
}

/** @param array<string, mixed> $row */
function semanticLayerName(array $row): string
{
    return strtolower(str_replace('.', '-', $row['proposed_owner']));
}

/**
 * @param list<string> $owners
 * @param array<string, array<string, mixed>> $seams
 */
function validateGeneratedLayerNames(array $owners, array $seams): void
{
    $sources = ['external' => 'reserved external layer'];
    foreach ($owners as $owner) {
        $layer = strtolower(str_replace('.', '-', $owner));
        if (preg_match('/^[a-z][a-z0-9]*(?:-[a-z][a-z0-9]*)*$/', $layer) !== 1) {
            fail("owner {$owner} produces invalid qmx layer name {$layer}");
        }
        if (isset($sources[$layer])) {
            fail("generated qmx layer name collision on {$layer}: {$sources[$layer]} and owner {$owner}");
        }
        $sources[$layer] = "owner {$owner}";
    }
    foreach ($seams as $fqcn => $seam) {
        $layer = $seam['layer'];
        if (preg_match('/^seam-[a-z0-9]+(?:-[a-z0-9]+)*$/', $layer) !== 1) {
            fail("seam {$fqcn} has invalid canonical qmx layer name {$layer}");
        }
        if (isset($sources[$layer])) {
            fail("generated qmx layer name collision on {$layer}: {$sources[$layer]} and seam {$fqcn}");
        }
        $sources[$layer] = "seam {$fqcn}";
    }
}

/**
 * @param array<string, mixed> $row
 * @param array<string, array<string, mixed>> $seams
 */
function enforcementLayerName(string $fqcn, array $row, array $seams, ?string $disabledSeam): string
{
    if ($fqcn !== $disabledSeam && isset($seams[$fqcn])) {
        return $seams[$fqcn]['layer'];
    }

    return semanticLayerName($row);
}

/** @param array<string, list<string>> $graph */
function assertDag(array $graph, string $label): void
{
    $cycle = findGraphCycle($graph);
    if ($cycle !== null) {
        fail($label . ' contains a cycle: ' . implode(' -> ', $cycle));
    }
}

/** @param array<string, list<string>> $graph */
function graphIsDag(array $graph): bool
{
    return findGraphCycle($graph) === null;
}

/**
 * @param array<string, list<string>> $graph
 *
 * @return ?list<string>
 */
function findGraphCycle(array $graph): ?array
{
    $state = [];
    $path = [];
    $cycle = null;
    foreach (array_keys($graph) as $node) {
        visitGraphNode($node, $graph, $state, $path, $cycle);
    }

    return $cycle;
}

/**
 * @param array<string, list<string>> $graph
 * @param array<string, 1|2> $state
 * @param list<string> $path
 * @param ?list<string> $cycle
 */
function visitGraphNode(string $node, array $graph, array &$state, array &$path, ?array &$cycle): void
{
    if ($cycle !== null || ($state[$node] ?? 0) === 2) {
        return;
    }
    if (($state[$node] ?? 0) === 1) {
        $start = array_search($node, $path, true);
        $cycle = array_slice($path, $start === false ? 0 : $start);
        $cycle[] = $node;
        return;
    }
    $state[$node] = 1;
    $path[] = $node;
    foreach ($graph[$node] ?? [] as $target) {
        if ($target !== 'external') {
            visitGraphNode($target, $graph, $state, $path, $cycle);
        }
    }
    array_pop($path);
    $state[$node] = 2;
}

/**
 * @param array<string, mixed> $manifest
 * @param array<string, array<string, mixed>> $byName
 * @param array<string, true> $observedPairs
 */
function validateSeamNecessity(array $manifest, array $byName, array $observedPairs): void
{
    $layers = [];
    foreach ($manifest['enforcement_seams'] as $fqcn => $seam) {
        if (!isset($byName[$fqcn])) {
            fail("enforcement seam references unknown declaration {$fqcn}");
        }
        if ($byName[$fqcn]['proposed_owner'] !== $seam['semantic_owner']) {
            fail("enforcement seam {$fqcn} changes semantic owner");
        }
        if (isset($layers[$seam['layer']])) {
            fail("enforcement seam layer {$seam['layer']} is not singleton");
        }
        $layers[$seam['layer']] = true;
        $candidate = buildEnforcementProjection($manifest, $byName, $observedPairs, $fqcn);
        if (graphIsDag($candidate['allow'])) {
            fail("enforcement seam {$fqcn} is not necessary to break the current graph");
        }
    }
}

/** @param array{layers: array<string, list<string>>, allow: array<string, list<string>>} $projection */
function renderArchitectureConfiguration(array $projection): string
{
    $lines = [
        '# Generated by `composer architecture:generate` from',
        '# docs/internal/modular-architecture-manifest.json and the production AST.',
        '# Do not edit: `composer architecture:check` refuses any difference.',
        '# qmx.yaml imports this file.',
        '#',
        '# A coarse enforcement projection: one semantic-owner layer per owner and',
        '# no singleton seams. Exact internal visibility, contract consumers and',
        '# exact source-to-target grants are validated by `composer architecture:check`',
        '# before self-analysis; a coarse allow never authorises an unlisted exact import.',
        '#',
        '# Declaration order matters (ADR 0006: first match wins). Patterns are exact',
        '# FQCNs and the final external catch-all excludes Qualimetrix\\**, so a new',
        '# project declaration fails coverage until the manifest is reviewed. Counts',
        '# live in docs/internal/generated/modular-architecture/, never here.',
        'architecture:',
        '  layers:',
    ];
    foreach ($projection['layers'] as $name => $classes) {
        $lines[] = "    - name: {$name}";
        $lines[] = '      patterns:';
        foreach ($classes as $class) {
            $lines[] = "        - '" . str_replace("'", "''", $class) . "'";
        }
    }
    $lines[] = '    - name: external';
    $lines[] = "      patterns: ['**']";
    $lines[] = '      exclude:';
    $lines[] = "        patterns: ['Qualimetrix\\**']";
    $lines[] = '';
    $lines[] = '  allow:';
    foreach ($projection['allow'] as $source => $targets) {
        if ($targets === []) {
            $lines[] = "    {$source}: []";
            continue;
        }
        $lines[] = "    {$source}:";
        foreach ($targets as $target) {
            $lines[] = "      - {$target}";
        }
    }
    $lines[] = '';
    $lines[] = '  coverage: error';

    return implode("\n", $lines) . "\n";
}

function emitGenerated(string $path, string $contents, bool $check): void
{
    if ($check) {
        $current = is_file($path) ? file_get_contents($path) : false;
        if ($current !== $contents) {
            fail('generated artifact is stale: ' . $path);
        }
        return;
    }
    writeGenerated($path, $contents);
}

function documentationInventory(string $root): string
{
    $paths = commandOutputLines([
        'git',
        'ls-files',
        '--cached',
        '--others',
        '--exclude-standard',
        '--',
        'AGENTS.md',
        'CLAUDE.md',
        'CHANGELOG.md',
        'README.md',
        ':(glob)docs/**/*.md',
        ':(glob)website/docs/**/*.md',
        ':(glob)src/**/*.md',
    ], $root);
    $paths = array_values(array_filter(
        $paths,
        static fn(string $path): bool => !str_ends_with($path, '.local.md')
            && !str_starts_with($path, 'docs/internal/generated/')
            && (is_file($root . '/' . $path) || is_link($root . '/' . $path)),
    ));
    $paths = array_values(array_unique($paths));
    sort($paths, SORT_STRING);
    $rows = [];
    foreach ($paths as $path) {
        [$owner, $disposition] = documentationDisposition($path);
        $rows[] = [$path, $owner, $disposition];
    }

    return tsv(['current_path', 'subject_owner', 'disposition'], $rows);
}

/** @param list<string> $command
 *
 * @return list<string>
 */
function commandOutputLines(array $command, string $workingDirectory): array
{
    try {
        $result = ChildProcess::run($command, $workingDirectory);
    } catch (\RuntimeException $error) {
        fail('documentation discovery failed: ' . $error->getMessage());
    }

    if ($result['exitCode'] !== 0) {
        fail('documentation discovery failed: ' . trim($result['stderr']));
    }

    return array_values(array_filter(explode("\n", trim($result['stdout'])), static fn(string $line): bool => $line !== ''));
}

/** @return array{string, string} */
function documentationDisposition(string $path): array
{
    $governance = [
        'CLAUDE.md',
        'docs/adr/README.md',
        'docs/DECISIONS.md',
        'docs/internal/MODULE_DOCS.md',
        'website/docs/reference/default-thresholds.md',
        'website/docs/reference/default-thresholds.ru.md',
    ];
    if (in_array($path, $governance, true)) {
        return ['Architecture.Governance', 'Repository-wide governance documentation; review with the manifest and generated topology.'];
    }

    $exact = [
        'AGENTS.md' => 'Architecture.Governance',
        'CHANGELOG.md' => 'Architecture.Governance',
        'docs/ARCHITECTURE.md' => 'Architecture.Governance',
        'docs/adr/0001-computed-metrics.md' => 'Analysis.Evidence.ComputedMetrics',
        'docs/adr/0017-baseline-ceiling.md' => 'Analysis.Policy.Baseline',
        'docs/adr/0021-declaration-scoped-callable-identity-and-dependency-projections.md' => 'Analysis.Evidence.DependencyModel',
        'docs/adr/0022-capability-oriented-modular-monolith.md' => 'Architecture.Governance',
        'docs/adr/0027-weight-of-class-measures-accessors-not-visibility.md' => 'Analysis.Evidence.Design',
        'docs/adr/0023-p8-context-locality-and-composition-bindings.md' => 'Architecture.Governance',
        'docs/adr/0029-channel-presentation-join.md' => 'Analysis.Finding',
        'docs/adr/0030-one-rule-per-type-coverage-dimension.md' => 'Analysis.Evidence.Design',
        'docs/adr/0031-channel-shape-is-a-producer-property.md' => 'Analysis.Finding',
        'docs/adr/0046-a-channel-declares-the-metric-it-judges.md' => 'Analysis.Finding',
        'docs/adr/0032-computed-metric-producer-split.md' => 'Analysis.Evidence.ComputedMetrics',
        'docs/adr/0033-display-family-is-derived-from-the-producer-name.md' => 'Analysis.Finding',
        'docs/adr/0034-the-level-is-a-coordinate-of-a-symbol.md' => 'Core.Symbol',
        'docs/adr/0035-a-metric-key-names-its-family-in-kebab.md' => 'Analysis.Evidence.Measurement',
        'docs/adr/0036-a-formula-addresses-a-metric-by-its-key.md' => 'Analysis.Evidence.ComputedMetrics',
        'docs/adr/0037-suppressed-format-and-produced-findings.md' => 'Reporting',
        'docs/adr/0047-suppression-is-not-exclusion.md' => 'Reporting',
        'docs/adr/0049-rule-option-key-recognition.md' => 'Analysis.Finding',
        'docs/adr/0055-a-rule-option-declares-the-shape-of-its-value.md' => 'Analysis.Finding',
        'docs/adr/0063-one-declaration-answers-about-a-rules-options.md' => 'Analysis.Finding',
        'docs/adr/0050-configuration-refusal-carrier.md' => 'Analysis.Configuration',
        'docs/adr/0059-declared-layer-policy-and-architecture-governance.md' => 'Architecture.Governance',
        'docs/adr/0065-the-manifest-records-ownership-not-a-migration-schedule.md' => 'Architecture.Governance',
        'docs/adr/0067-every-test-shaped-directory-is-scanned.md' => 'Architecture.Governance',
        'docs/adr/0068-the-pre-commit-hook-is-generated-not-shipped.md' => 'Infrastructure.Console',
        'docs/adr/0069-a-metric-is-declared-by-the-collector-that-writes-it.md' => 'Analysis.Evidence.Measurement',
        'docs/adr/0070-subprocess-read-discipline.md' => 'Architecture.Governance',
        'docs/adr/0071-an-anonymous-classs-declaration-edge-is-flagged-not-retyped.md' => 'Analysis.Evidence.DependencyModel',
        'docs/adr/0072-commit-subject-authority.md' => 'Architecture.Governance',
        'docs/adr/0073-a-depth-belongs-to-a-declaration-a-child-count-to-a-name.md' => 'Analysis.Evidence.Design',
        'docs/adr/0074-dit-reads-the-ancestors-it-measures.md' => 'Analysis.Evidence.Design',
        'docs/adr/0076-a-floor-is-reported-and-said-to-be-one.md' => 'Analysis.Evidence.Design',
        'docs/adr/0075-the-builtin-class-list-is-compared-never-generated.md' => 'Core.Symbol',
        'docs/adr/0077-open-universe-selectors-are-explicit.md' => 'Architecture.Governance',
        'docs/adr/0078-an-entry-the-run-did-not-read-makes-it-incomplete.md' => 'Analysis.Run',
        'docs/adr/0079-a-criterion-the-run-cannot-answer-is-undecidable.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0080-a-project-fold-reads-a-partition-not-the-leaves.md' => 'Analysis.Evidence.Measurement',
        'docs/adr/0081-a-channel-not-named-after-its-producer-describes-itself.md' => 'Analysis.Finding',
        'docs/adr/0082-the-project-aggregate-is-typed-not-spelled.md' => 'Core.Symbol',
        'docs/adr/0083-a-number-option-declares-its-range-in-its-form.md' => 'Analysis.Finding',
        'docs/adr/0084-a-project-scope-has-three-states-and-the-report-names-it.md' => 'Analysis.Run',
        'docs/adr/0085-a-copy-of-a-duplicate-block-is-a-finding-of-its-own.md' => 'Analysis.Evidence.Duplication',
        'docs/adr/0086-one-configuration-document-merged-by-declared-policy.md' => 'Analysis.Configuration',
        'docs/adr/0087-the-finding-gate-declares-measured-changes.md' => 'Architecture.Governance',
        'docs/adr/0088-atomic-section-declarations-and-format-vocabulary.md' => 'Analysis.Configuration',
        'docs/adr/0089-composer-manifest-facts-and-project-scope-reasons.md' => 'Analysis.ProjectManifest',
        'docs/adr/0090-exact-finding-gate-surface-deltas.md' => 'Architecture.Governance',
        'docs/adr/0091-declared-rule-options-and-enablement.md' => 'Analysis.Finding',
        'docs/adr/0092-typed-document-declarations-and-option-judgement.md' => 'Analysis.Configuration',
        'docs/adr/0093-measured-run-scope-and-project-tree-queries.md' => 'Analysis.Run',
        'docs/adr/0094-analysis-results-publish-subject-owned-values.md' => 'Analysis.Run',
        'docs/adr/0095-inline-directives-are-authored-sites-with-bounded-reach.md' => 'Analysis.Policy.Inline',
        'docs/adr/0096-file-target-claims.md' => 'Core.FileTarget',
        'docs/adr/0097-duplication-copy-evidence.md' => 'Analysis.Evidence.Duplication',
        'docs/adr/0098-baseline-entry-comparability.md' => 'Analysis.Policy.Baseline',
        'docs/adr/0099-rule-option-shape-is-a-declaration.md' => 'Analysis.Finding',
        'docs/adr/0100-core-ast-name-resolution-and-superglobal-reads.md' => 'Core.Neutral',
        'docs/adr/0101-class-count-judges-own-namespace.md' => 'Analysis.Evidence.Size',
        'docs/adr/0102-detector-verdicts-and-finding-identity.md' => 'Analysis.Finding',
        'docs/adr/0103-layer-policy-declaration-evidence-and-selection.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0104-source-bytes-and-prose-publication.md' => 'Reporting',
        'docs/adr/0105-finding-publication-and-drill-down.md' => 'Reporting',
        'docs/adr/0106-declaration-metric-records-and-declared-publication.md' => 'Analysis.Evidence.Measurement',
        'docs/adr/0107-inheritance-chain-outcomes.md' => 'Analysis.Evidence.Design',
        'docs/adr/0108-health-score-applicability-and-evaluation.md' => 'Analysis.Evidence.ComputedMetrics',
        'docs/adr/0109-rule-populations-and-coupling-units.md' => 'Analysis.Finding',
        'docs/adr/0110-complete-offender-ranking-and-catalog-thresholds.md' => 'Analysis.Evidence.ComputedMetrics.Health',
        'docs/adr/0111-resolved-rfc-targets-and-trait-composition.md' => 'Analysis.Evidence.Coupling',
        'docs/adr/0112-validation-check-scheduling.md' => 'Architecture.Governance',
        'docs/adr/0113-producer-declared-metric-reach.md' => 'Analysis.Evidence.Measurement',
        'docs/adr/0114-effective-methods-and-cohesion-populations.md' => 'Analysis.Evidence.Cohesion',
        'docs/adr/0115-defined-distance-and-type-weighted-project-fold.md' => 'Analysis.Evidence.Coupling',
        'docs/adr/0116-measured-health-score-recalibration.md' => 'Analysis.Evidence.ComputedMetrics',
        'docs/adr/0117-inheritance-depth-completeness-publication.md' => 'Reporting',
        'docs/adr/0118-phpunit-execution-working-directory.md' => 'Architecture.Governance',
        'docs/adr/0119-process-edge-answers-every-ending.md' => 'Infrastructure.Console',
        'docs/adr/0120-ast-cache-untrusted-outside-checkout.md' => 'Infrastructure.Cache',
        'docs/adr/0121-parallel-collection-judged-by-worker-start.md' => 'Infrastructure.Parallel',
        'docs/adr/0122-self-analysis-exceptions-remain-bounded.md' => 'Architecture.Governance',
        'docs/adr/0123-worker-process-boundary-and-strategy-port.md' => 'Infrastructure.Parallel',
        'docs/adr/0124-finding-publication-and-rule-execution-contracts.md' => 'Analysis.Finding',
        'docs/adr/0125-subject-boundaries-and-explicit-composition.md' => 'Architecture.Governance',
        'docs/adr/0126-warning-only-ratchet-and-exact-signal-decisions.md' => 'Architecture.Governance',
        'docs/adr/0128-subject-boundaries-with-one-way-operations.md' => 'Architecture.Governance',
        'docs/adr/0129-public-report-and-baseline-values-with-subject-owned-delivery.md' => 'Architecture.Governance',
        'docs/adr/0130-the-finding-gate-keeps-behaviour-tests-not-a-witness-registry.md' => 'Architecture.Governance',
        'docs/adr/0131-a-value-object-exposes-its-state.md' => 'Analysis.Evidence.CodeSmell',
        'docs/adr/0132-editor-schema-of-the-configuration-document.md' => 'Analysis.Configuration',
        'docs/adr/0133-removed-code-namespaces-narrow-the-suppression-namespace-audit.md' => 'Analysis.Run',
        'docs/adr/0134-attribute-argument-edges-are-their-own-kind.md' => 'Analysis.Evidence.DependencyModel',
        'docs/adr/0135-namespace-instability-judges-its-own-declarations.md' => 'Analysis.Evidence.Coupling',
        'docs/adr/0136-a-constructor-has-one-parameter-count-owner.md' => 'Analysis.Evidence.CodeSmell',
        'docs/adr/0137-constructor-only-helpers-leave-the-lcom4-graph.md' => 'Analysis.Evidence.Cohesion',
        'docs/adr/0138-closures-are-named-under-their-enclosing-declaration.md' => 'Analysis.Evidence.Measurement',
        'docs/adr/0139-configuration-imports.md' => 'Analysis.Configuration',
        'docs/adr/0140-built-in-preset-glob-and-nested-imports.md' => 'Analysis.Configuration',
        'docs/adr/0141-committed-dist-configuration-discovery.md' => 'Analysis.Configuration',
        'docs/adr/0142-installed-configuration-values.md' => 'Analysis.Finding',
        'docs/adr/0143-a-capture-called-at-once-is-an-invocation.md' => 'Core.Neutral',
        'docs/adr/0144-a-capture-in-a-branch-is-invoked-in-that-branch.md' => 'Core.Neutral',
        'docs/adr/0145-another-own-object-is-a-reference-and-own-name-calls-are-edges.md' => 'Analysis.Evidence.Cohesion',
        'docs/adr/0146-trait-failure-order.md' => 'Analysis.Evidence.Coupling',
        'docs/adr/0147-architecture-measurement-demand.md' => 'Analysis.Run',
        'docs/adr/0148-architecture-views.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0149-namespace-cbo-opt-in.md' => 'Analysis.Evidence.Coupling',
        'docs/adr/0150-group-cycles-judged-on-declared-views.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0151-class-cycle-sites.md' => 'Analysis.Evidence.CircularDependency',
        'docs/adr/0152-git-changed-lines.md' => 'Infrastructure.Git',
        'docs/adr/0153-git-layer-membership.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0154-git-change-events.md' => 'Analysis.Finding',
        'docs/adr/0155-streamed-publication.md' => 'Core.FileTarget',
        'docs/adr/0156-documented-type-dependencies.md' => 'Analysis.Evidence.DependencyModel',
        'docs/adr/0157-observing-parser-inputs.md' => 'Analysis.Run',
        'docs/adr/0158-collection-evidence-across-retries.md' => 'Analysis.Run',
        'docs/adr/0159-observing-file-selection.md' => 'Analysis.Run',
        'docs/adr/0160-reconciling-source-selection.md' => 'Analysis.Run',
        'docs/adr/0161-external-declarations-across-retries.md' => 'Analysis.Run',
        'docs/adr/0162-assignment-evaluation-order.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0163-observing-assignment-evaluation.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0164-accepted-assignment-schedule.md' => 'Analysis.Run',
        'docs/adr/0165-detached-observation.md' => 'Analysis.Snapshot',
        'docs/adr/0166-analysis-snapshots.md' => 'Analysis.Snapshot',
        'docs/adr/0167-static-reachability.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0171-outgoing-dependency-limits.md' => 'Analysis.Evidence.Coupling',
        'docs/adr/0168-template-instances-own-a-class.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0169-reach-follows-demanded-types.md' => 'Analysis.Evidence.DependencyModel',
        'docs/adr/0170-stale-entry-removal.md' => 'Analysis.Policy.Baseline',
        'docs/adr/0174-one-refusal-names-every-independent-mistake.md' => 'Analysis.Configuration',
        'docs/adr/0175-policy-expectations.md' => 'Analysis.Policy.Architecture',
        'docs/adr/0172-marked-return-directions.md' => 'Analysis.Policy.Architecture',
        'src/Analysis/README.md' => 'Analysis.Run',
        'src/Analysis/Configuration/DECISIONS.md' => 'Analysis.Configuration',
        'src/Analysis/Configuration/README.md' => 'Analysis.Configuration',
        'src/Analysis/ProjectManifest/DECISIONS.md' => 'Analysis.ProjectManifest',
        'src/Analysis/ProjectManifest/README.md' => 'Analysis.ProjectManifest',
        'src/Analysis/Evidence/CircularDependency/DECISIONS.md' => 'Analysis.Evidence.CircularDependency',
        'src/Analysis/Evidence/CircularDependency/README.md' => 'Analysis.Evidence.CircularDependency',
        'src/Analysis/Evidence/ComputedMetrics/DECISIONS.md' => 'Analysis.Evidence.ComputedMetrics',
        'src/Analysis/Evidence/ComputedMetrics/README.md' => 'Analysis.Evidence.ComputedMetrics',
        'src/Analysis/Evidence/DependencyModel/DECISIONS.md' => 'Analysis.Evidence.DependencyModel',
        'src/Analysis/Evidence/DependencyModel/README.md' => 'Analysis.Evidence.DependencyModel',
        'src/Analysis/Evidence/Duplication/DECISIONS.md' => 'Analysis.Evidence.Duplication',
        'src/Analysis/Evidence/Duplication/README.md' => 'Analysis.Evidence.Duplication',
        'src/Analysis/Evidence/Measurement/DECISIONS.md' => 'Analysis.Evidence.Measurement',
        'src/Analysis/Evidence/Measurement/README.md' => 'Analysis.Evidence.Measurement',
        'src/Analysis/Evidence/Prioritization/README.md' => 'Analysis.Evidence.Prioritization',
        'src/Analysis/Evidence/CodeSmell/DECISIONS.md' => 'Analysis.Evidence.CodeSmell',
        'src/Analysis/Evidence/CodeSmell/README.md' => 'Analysis.Evidence.CodeSmell',
        'src/Analysis/Evidence/Cohesion/DECISIONS.md' => 'Analysis.Evidence.Cohesion',
        'src/Analysis/Evidence/Cohesion/README.md' => 'Analysis.Evidence.Cohesion',
        'src/Analysis/Evidence/Complexity/DECISIONS.md' => 'Analysis.Evidence.Complexity',
        'src/Analysis/Evidence/Complexity/README.md' => 'Analysis.Evidence.Complexity',
        'src/Analysis/Evidence/Coupling/DECISIONS.md' => 'Analysis.Evidence.Coupling',
        'src/Analysis/Evidence/Coupling/README.md' => 'Analysis.Evidence.Coupling',
        'src/Analysis/Evidence/Design/DECISIONS.md' => 'Analysis.Evidence.Design',
        'src/Analysis/Evidence/Design/README.md' => 'Analysis.Evidence.Design',
        'src/Analysis/Evidence/Maintainability/README.md' => 'Analysis.Evidence.Maintainability',
        'src/Analysis/Evidence/Security/DECISIONS.md' => 'Analysis.Evidence.Security',
        'src/Analysis/Evidence/Security/README.md' => 'Analysis.Evidence.Security',
        'src/Analysis/Evidence/Size/DECISIONS.md' => 'Analysis.Evidence.Size',
        'src/Analysis/Evidence/Size/README.md' => 'Analysis.Evidence.Size',
        'src/Analysis/Finding/DECISIONS.md' => 'Analysis.Finding',
        'src/Analysis/Finding/README.md' => 'Analysis.Finding',
        'src/Analysis/Policy/Inline/DECISIONS.md' => 'Analysis.Policy.Inline',
        'src/Analysis/Policy/Inline/README.md' => 'Analysis.Policy.Inline',
        'src/Analysis/Run/DECISIONS.md' => 'Analysis.Run',
        'src/Analysis/Run/README.md' => 'Analysis.Run',
        'src/Analysis/Snapshot/DECISIONS.md' => 'Analysis.Snapshot',
        'src/Analysis/Snapshot/README.md' => 'Analysis.Snapshot',
        'src/Analysis/Policy/Architecture/AGENTS.md' => 'Analysis.Policy.Architecture',
        'src/Analysis/Policy/Architecture/CLAUDE.md' => 'Analysis.Policy.Architecture',
        'src/Analysis/Policy/Architecture/DECISIONS.md' => 'Analysis.Policy.Architecture',
        'src/Analysis/Policy/Baseline/AGENTS.md' => 'Analysis.Policy.Baseline',
        'src/Analysis/Policy/Baseline/CLAUDE.md' => 'Analysis.Policy.Baseline',
        'src/Analysis/Policy/Baseline/DECISIONS.md' => 'Analysis.Policy.Baseline',
        'src/Core/DECISIONS.md' => 'Architecture.Governance',
        'src/Core/FileTarget/DECISIONS.md' => 'Core.FileTarget',
        'src/Infrastructure/Cache/DECISIONS.md' => 'Infrastructure.Cache',
        'src/Infrastructure/Git/DECISIONS.md' => 'Infrastructure.Git',
        'src/Core/README.md' => 'Architecture.Governance',
        'src/Core/Profiler/README.md' => 'Core.Profiler',
        'src/Core/SourceText/DECISIONS.md' => 'Core.Neutral',
        'src/Core/SourceText/README.md' => 'Core.Neutral',
        'src/Core/Symbol/DECISIONS.md' => 'Core.Symbol',
        'src/Core/Symbol/README.md' => 'Core.Symbol',
        'src/Infrastructure/Ast/DECISIONS.md' => 'Infrastructure.Ast',
        'src/Infrastructure/Ast/README.md' => 'Infrastructure.Ast',
        'src/Infrastructure/DependencyInjection/README.md' => 'Infrastructure.DependencyInjection',
        'src/Infrastructure/Parallel/DECISIONS.md' => 'Infrastructure.Parallel',
        'src/Infrastructure/Parallel/README.md' => 'Infrastructure.Parallel',
        'src/Infrastructure/Rule/README.md' => 'Infrastructure.Rule',
        'src/Infrastructure/Console/DECISIONS.md' => 'Infrastructure.Console',
        'src/Infrastructure/Console/README.md' => 'Architecture.Governance',
        'src/Infrastructure/README.md' => 'Architecture.Governance',
        'src/Reporting/GraphProjection/README.md' => 'Reporting.GraphProjection',
        'src/Reporting/DECISIONS.md' => 'Reporting',
        'src/Reporting/README.md' => 'Architecture.Governance',
        'website/docs/getting-started/configuration.md' => 'Analysis.Run',
        'website/docs/getting-started/configuration.ru.md' => 'Analysis.Run',
        'website/docs/reference/health-scores.md' => 'Analysis.Evidence.ComputedMetrics',
        'website/docs/reference/health-scores.ru.md' => 'Analysis.Evidence.ComputedMetrics',
        'website/docs/reference/remediation-time.md' => 'Analysis.Evidence.Prioritization',
        'website/docs/reference/remediation-time.ru.md' => 'Analysis.Evidence.Prioritization',
        'website/docs/rules/baseline.md' => 'Analysis.Policy.Baseline',
        'website/docs/rules/baseline.ru.md' => 'Analysis.Policy.Baseline',
        'website/docs/rules/duplication.md' => 'Analysis.Evidence.Duplication',
        'website/docs/rules/duplication.ru.md' => 'Analysis.Evidence.Duplication',
        'website/docs/rules/architecture/coverage.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/coverage.ru.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/cycles.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/cycles.ru.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/dependencies.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/dependencies.ru.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/git-changes.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/git-changes.ru.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/policy-tests.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/policy-tests.ru.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/index.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/index.ru.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/layers.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/layers.ru.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/reachability.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/reachability.ru.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/views.md' => 'Architecture.Governance',
        'website/docs/rules/architecture/views.ru.md' => 'Architecture.Governance',
        'website/docs/usage/baseline.md' => 'Analysis.Policy.Baseline',
        'website/docs/usage/baseline.ru.md' => 'Analysis.Policy.Baseline',
        'website/docs/usage/snapshots.md' => 'Analysis.Snapshot',
        'website/docs/usage/snapshots.ru.md' => 'Analysis.Snapshot',
        'website/docs/usage/output-formats.md' => 'Analysis.Finding',
        'website/docs/usage/output-formats.ru.md' => 'Analysis.Finding',
    ];
    if (isset($exact[$path])) {
        return [$exact[$path], 'Move or update atomically with the named subject owner.'];
    }

    $prefixes = [
        'website/docs/rules/annotation' => 'Analysis.Policy.Inline',
        'website/docs/rules/code-smell' => 'Analysis.Evidence.CodeSmell',
        'website/docs/rules/cohesion' => 'Analysis.Evidence.Cohesion',
        'website/docs/rules/complexity' => 'Analysis.Evidence.Complexity',
        'website/docs/rules/coupling' => 'Analysis.Evidence.Coupling',
        'website/docs/rules/design' => 'Analysis.Evidence.Design',
        'website/docs/rules/discovery' => 'Analysis.Run',
        'website/docs/rules/maintainability' => 'Analysis.Evidence.Maintainability',
        'website/docs/rules/security' => 'Analysis.Evidence.Security',
        'website/docs/rules/suppression' => 'Analysis.Finding',
        'website/docs/rules/size' => 'Analysis.Evidence.Size',
    ];
    foreach ($prefixes as $prefix => $owner) {
        if (str_starts_with($path, $prefix)) {
            return [$owner, 'Move or update atomically with the named subject owner.'];
        }
    }

    $shared = [
        'README.md',
        'docs/README.md',
        'docs/adr/0002-html-report.md',
        'docs/adr/0003-reporting-ux-redesign.md',
        'docs/adr/0006-architecture-rules-declaration-order.md',
        'docs/adr/0008-architecture-processor-service.md',
        'docs/adr/0009-yaml-loader-normalization-model.md',
        'docs/adr/0010-architecture-vertical-slice.md',
        'docs/adr/0012-hybrid-architectural-direction.md',
        'docs/adr/0013-threshold-override-validators.md',
        'docs/adr/0014-deptrac-retirement.md',
        'docs/adr/0015-relative-path-vo.md',
        'docs/adr/0016-subject-cohesion.md',
        'docs/adr/0018-analysis-coverage-verdict-and-output-projection.md',
        'docs/adr/0019-namespace-metric-ownership-and-attribution.md',
        'docs/adr/0020-method-size-and-npath-semantics.md',
        'docs/adr/0024-channel-identity-and-selector-semantics.md',
        'docs/adr/0026-assigned-declaration-ordinal.md',
        'docs/adr/0038-an-options-class-names-its-own-warning-boundary.md',
        'docs/adr/0039-directive-audit-command-and-contract.md',
        'docs/adr/0040-narrow-directive-sweep.md',
        'docs/adr/0041-no-directive-may-silence-the-unused-directive-channel.md',
        'docs/adr/0043-late-assembled-findings-and-channel-selection.md',
        'docs/adr/0044-identifier-keyed-configuration-options.md',
        'docs/adr/0045-one-owner-for-the-error-stream.md',
        'docs/adr/0051-refusal-is-not-routed-by-command.md',
        'docs/adr/0056-source-composition-is-measured-and-left-alone.md',
        'docs/adr/0058-a-layers-value-survives-the-layers-above-it.md',
        'docs/adr/0060-published-vocabulary-and-name-ownership.md',
        'docs/adr/0061-configuration-miss-and-refusal-semantics.md',
        'docs/adr/0062-health-scores-measure-what-they-cover.md',
        'docs/adr/0064-the-html-viewer-lives-outside-the-psr-4-root.md',
        'docs/adr/0066-the-phar-is-built-by-a-tool-outside-the-graph-it-builds.md',
        'docs/internal/CLI_CONVENTIONS.md',
        'docs/internal/COMPETITOR_COMPARISON.md',
        'docs/internal/PRODUCT_ROADMAP.md',
        'docs/internal/PRODUCT_VISION.md',
        'docs/migration/v0.26-rename-map.md',
        'src/Core/Path/README.md',
        'src/Infrastructure/Cache/README.md',
        'src/Infrastructure/Composer/README.md',
        'src/Infrastructure/Git/README.md',
        'src/Infrastructure/Logging/README.md',
        'src/Infrastructure/Profiler/README.md',
        'website/docs/changelog.md',
        'website/docs/ci-cd/github-actions.md',
        'website/docs/ci-cd/github-actions.ru.md',
        'website/docs/ci-cd/other-ci.md',
        'website/docs/ci-cd/other-ci.ru.md',
        'website/docs/getting-started/installation.md',
        'website/docs/getting-started/installation.ru.md',
        'website/docs/getting-started/quick-start.md',
        'website/docs/getting-started/quick-start.ru.md',
        'website/docs/guides/architecture-investigation.md',
        'website/docs/guides/architecture-investigation.ru.md',
        'website/docs/guides/modular-monolith-boundaries.md',
        'website/docs/guides/modular-monolith-boundaries.ru.md',
        'website/docs/index.md',
        'website/docs/index.ru.md',
        'website/docs/rules/index.md',
        'website/docs/rules/index.ru.md',
        'website/docs/usage/cli-options.md',
        'website/docs/usage/cli-options.ru.md',
        'website/docs/usage/git-integration.md',
        'website/docs/usage/git-integration.ru.md',
        'website/docs/usage/usage-scenarios.md',
        'website/docs/usage/usage-scenarios.ru.md',
    ];
    if (in_array($path, $shared, true)) {
        return ['Architecture.Governance', 'Shared repository documentation; retain in place and update only when its governed surface changes.'];
    }

    return fail('unclassified committable documentation path: ' . $path);
}
