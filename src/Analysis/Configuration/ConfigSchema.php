<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration;

/**
 * Vocabulary for current configuration keys and legacy ingress mappings.
 *
 * Constants name the keys still carried through the legacy flat projection.
 * ENTRIES maps YAML paths to those keys.
 * Declared owner sections receive their form validation and merge policy from
 * the configuration document engine.
 *
 * Delivery adapters reference these constants instead of string literals.
 *
 * Adding a new config option:
 * 1. Add a constant below
 * 2. Add an entry to ENTRIES (if YAML-configurable)
 * 3. Add handling in the appropriate consumer
 */
final class ConfigSchema
{
    // -------------------------------------------------------------------------
    // Result keys (flat dot-notation)
    // -------------------------------------------------------------------------

    public const string PATHS = 'paths';
    public const string EXCLUDE = 'exclude';
    public const string FORMAT = 'format';
    public const string RULES = 'rules';
    public const string DISABLED_RULES = 'disabled_rules';
    public const string ONLY_RULES = 'only_rules';
    public const string SUPPRESS_PATHS = 'suppress_paths';
    public const string SUPPRESS_NAMESPACES = 'suppress_namespaces';
    public const string FAIL_ON = 'fail_on';
    public const string CACHE_DIR = 'cache.dir';
    public const string CACHE_ENABLED = 'cache.enabled';
    public const string PARALLEL = 'parallel';
    public const string PARALLEL_WORKERS = 'parallel.workers';
    public const string COUPLING = 'coupling';
    public const string COUPLING_FRAMEWORK_NAMESPACES = 'coupling.framework_namespaces';
    public const string COMPUTED_METRICS = 'computed_metrics';
    public const string EXCLUDE_HEALTH = 'exclude_health';
    public const string INCLUDE_GENERATED = 'include_generated';
    public const string INCLUDE_AUTOLOAD_DEV = 'include_autoload_dev';
    public const string MEMORY_LIMIT = 'memory_limit';
    public const string ARCHITECTURE = 'architecture';
    public const string IMPORTS = 'imports';

    /**
     * The production and `autoload-dev` targets `composer.json` declares —
     * every autoload form, not PSR-4 alone — contributed apart by composer
     * discovery. Which of them become the
     * default analysis paths depends on `include_autoload_dev`, which a later
     * source may write, so the choice is the run configuration's, not the
     * discovery stage's.
     */
    public const string DISCOVERED_AUTOLOAD_PATHS = 'discovered_autoload_paths';
    public const string DISCOVERED_AUTOLOAD_DEV_PATHS = 'discovered_autoload_dev_paths';

    // The syntax and merge semantics of the architecture root belong to its
    // owner and are not part of this neutral schema.

    /**
     * Keys that are intentionally internal (no YAML path in ENTRIES).
     *
     * Used by tests to verify that every public constant either has an
     * ENTRIES row or is explicitly listed here.
     *
     * @var list<string>
     */
    public const array INTERNAL_KEYS = [self::DISCOVERED_AUTOLOAD_PATHS, self::DISCOVERED_AUTOLOAD_DEV_PATHS];

    /**
     * Roots read from each file on its own before composition and never
     * composed: the import chain takes them out of every layer it hands on.
     * They have no ENTRIES row and are not {@see self::DOCUMENT_ROOTS}.
     *
     * @var list<string>
     */
    public const array PER_FILE_ROOTS = [self::IMPORTS];

    /** Capability-owned roots transported in ordered configuration documents. */
    public const array DOCUMENT_ROOTS = [self::COUPLING, self::COMPUTED_METRICS, self::EXCLUDE_HEALTH, self::ARCHITECTURE, self::FORMAT, self::PARALLEL, self::RULES];

    // -------------------------------------------------------------------------
    // Root key types
    // -------------------------------------------------------------------------

    private const string LIST = 'list';
    private const string SCALAR = 'scalar';
    private const string MIXED = 'mixed';
    private const string BOOLEAN = 'boolean';
    private const string INTEGER = 'integer';
    private const string STRING = 'string';

    /**
     * Unified config entries: [sourcePath, resultKey, rootKeyType, scalarType].
     *
     * Source key paths retain the dictionary spelling; owner declarations
     * govern accepted spellings in authored documents:
     * - 'key'           — top-level key
     * - 'section.key'   — nested key (dot = nesting level)
     *
     * Root key type:
     * - 'list'    — must be a sequential array (paths, disabled_rules, etc.)
     * - 'scalar'  — string, int, bool (format, memory_limit, etc.)
     * - 'mixed'   — array with special structure (rules, computed_metrics), or a word standing for one (fail_on)
     * - null      — sub-key of a section
     *
     * No product code reads the two type columns. The form of a root's value is
     * declared by its owner — {@see ConfigurationRoot} for Configuration's own
     * roots — and judged by the document engine; the columns stay until the rows
     * themselves go.
     *
     * @var list<array{string, string, string|null, string|null}>
     */
    public const array ENTRIES = [
        // Top-level keys with explicit types
        [self::PATHS, self::PATHS, self::LIST, null],
        [self::EXCLUDE, self::EXCLUDE, self::LIST, null],
        [self::FORMAT, self::FORMAT, self::SCALAR, null],
        [self::RULES, self::RULES, self::MIXED, null],
        ['disabledRules', self::DISABLED_RULES, self::LIST, null],
        ['onlyRules', self::ONLY_RULES, self::LIST, null],
        ['suppressPaths', self::SUPPRESS_PATHS, self::LIST, null],
        ['suppressNamespaces', self::SUPPRESS_NAMESPACES, self::LIST, null],
        ['failOn', self::FAIL_ON, self::MIXED, null],

        // Section sub-keys (no root type)
        ['cache.dir', self::CACHE_DIR, null, null],
        ['cache.enabled', self::CACHE_ENABLED, null, self::BOOLEAN],
        ['parallel.workers', self::PARALLEL_WORKERS, null, self::INTEGER],
        ['coupling.frameworkNamespaces', self::COUPLING_FRAMEWORK_NAMESPACES, null, null],

        // Top-level scalars
        ['includeGenerated', self::INCLUDE_GENERATED, self::SCALAR, self::BOOLEAN],
        ['includeAutoloadDev', self::INCLUDE_AUTOLOAD_DEV, self::SCALAR, self::BOOLEAN],
        ['memoryLimit', self::MEMORY_LIMIT, self::SCALAR, self::STRING],

        // Architecture: a single partition or a named map of views.
        // Treated as MIXED because sub-keys are user-defined layer names, not a fixed schema.
        [self::ARCHITECTURE, self::ARCHITECTURE, self::MIXED, null],
    ];

    /**
     * Returns every root key in this dictionary's own spelling: camelCase for
     * {@see self::ENTRIES}, snake_case for the declared document roots.
     * {@see DocumentRoots::known()} returns the canonical spelling.
     *
     * @return list<string>
     */
    public static function allowedRootKeys(): array
    {
        $keys = [];

        foreach (self::ENTRIES as [$sourcePath]) {
            $root = str_contains($sourcePath, '.') ? explode('.', $sourcePath, 2)[0] : $sourcePath;
            $keys[$root] = true;
        }

        return array_values(array_unique([...array_keys($keys), ...self::DOCUMENT_ROOTS, ...self::PER_FILE_ROOTS]));
    }
}
