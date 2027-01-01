# Configuration

## Subject and current boundary

`Analysis\\Configuration` owns loading, normalizing, ordering, validating, and
resolving the ordered `ConfigurationDocument` used for one analysis invocation.
It owns source resolution and schema semantics, not a cross-owner runtime DTO.
Each feature resolves its own immutable projection from that concrete document;
owner-local runtime state exists only where a long-lived service needs it.

The document is a narrow public source seam: it carries the invocation working
directory, a resolved document with provenance and diagnostics, and Composer's
two non-authored autoload-target facts. Finding declares `rules`, `only_rules`
and `disabled_rules` and reads their resolved nodes and authored history.
There are no raw rule contribution getters. Symfony input remains inside the Console adapter.
It does not expose a generic configuration interface, a universal invocation
context, or a carrier for feature fields.

## Structure

```text
Configuration/
├── Contract/
│   ├── Document/
│   │   ├── Schema/
│   │   │   ├── BareElementPolicy.php
│   │   │   ├── DocumentSectionSchemaInterface.php
│   │   │   ├── IntegerJudgement.php
│   │   │   ├── KeyDictionary.php
│   │   │   ├── MergePolicy.php
│   │   │   ├── NameVocabulary.php
│   │   │   ├── NodeCollectionFacts.php
│   │   │   ├── NodeMapFacts.php
│   │   │   ├── NodeScalarFacts.php
│   │   │   ├── NodeSchema.php
│   │   │   ├── NodeWording.php
│   │   │   ├── RefusedName.php
│   │   │   ├── ScalarForm.php
│   │   │   ├── SchemaWordSet.php
│   │   │   ├── SectionDeclaration.php
│   │   │   ├── Shorthand.php
│   │   │   ├── TextRequirement.php
│   │   │   └── WordComparison.php
│   │   ├── ConfigurationDiagnostic.php
│   │   ├── ConfiguredValueWriters.php
│   │   ├── Provenance.php
│   │   ├── ResolvedBareNameInterface.php
│   │   ├── ResolvedDocument.php
│   │   ├── ResolvedListInterface.php
│   │   ├── ResolvedMapInterface.php
│   │   ├── ResolvedOpaqueInterface.php
│   │   ├── ResolvedValueInterface.php
│   │   └── ResolvedWriteHistoryInterface.php
│   ├── Pipeline/
│   │   ├── CommandLinePathWrite.php
│   │   ├── ConfigurationPipelineInterface.php
│   │   └── ConfigurationResolutionRequest.php
│   ├── Refusal/
│   │   ├── ConfigurationOrigin.php
│   │   ├── ConfigurationRefusal.php
│   │   ├── ConfigurationSource.php
│   │   ├── IndependentRefusals.php
│   │   ├── RefusalInterface.php
│   │   └── RefusedPosition.php
│   └── ConfigurationDocument.php
├── Document/
│   ├── Merge/
│   │   ├── EmptyListOverrides.php
│   │   ├── EntryRemoval.php
│   │   ├── LayerMerge.php
│   │   ├── MapMerge.php
│   │   └── SectionMerge.php
│   ├── Resolved/
│   │   ├── FingerprintStream.php
│   │   ├── ObservationFingerprint.php
│   │   ├── ResolvedBareName.php
│   │   ├── ResolvedList.php
│   │   ├── ResolvedMap.php
│   │   ├── ResolvedOpaque.php
│   │   └── ResolvedScalar.php
│   ├── AuthoredLayer.php
│   ├── AuthoredNode.php
│   ├── AuthoredShape.php
│   ├── DocumentComposer.php
│   ├── DocumentSchema.php
│   ├── KeyClaims.php
│   ├── KeyRecognition.php
│   ├── LayerReading.php
│   ├── NameRecognition.php
│   ├── NamedEntryReading.php
│   ├── PendingName.php
│   ├── ReadingContext.php
│   ├── ScalarConstraints.php
│   ├── ShorthandExpansion.php
│   ├── ShorthandTarget.php
│   ├── WrittenForm.php
│   └── WrittenNames.php
├── EditorSchema/
│   ├── DefinitionPool.php
│   ├── EditorSchemaJson.php
│   ├── EditorSchemaProjection.php
│   ├── NodeProjection.php
│   ├── NullAdmission.php
│   ├── PooledNode.php
│   ├── PortableRegex.php
│   ├── ScalarProjection.php
│   └── ShorthandProjection.php
├── Loader/
│   ├── CommandLineLayer.php
│   ├── CommandLineSyntax.php
│   ├── CommandLineValue.php
│   ├── ConfigLoaderInterface.php
│   ├── ImportChain.php
│   ├── ImportEntries.php
│   ├── ImportLinearization.php
│   ├── ImportListSchema.php
│   ├── ImportSelection.php
│   ├── ImportTarget.php
│   ├── LoadedDocument.php
│   ├── ResolvedImportEntry.php
│   └── YamlConfigLoader.php
├── Pipeline/
│   ├── Stage/
│   │   ├── CliStage.php
│   │   ├── ComposerDiscoveryStage.php
│   │   ├── ConfigFileStage.php
│   │   ├── DefaultsStage.php
│   │   └── PresetStage.php
│   ├── ConfigurationLayer.php
│   ├── ConfigurationPipeline.php
│   └── ConfigurationStageInterface.php
├── Preset/
│   └── PresetResolver.php
├── ConfigKeySpelling.php
├── ConfigSchema.php
├── ConfigurationRoot.php
├── DocumentRoots.php
├── RetiredSuppressionOptions.php
└── SelectorYamlDecoder.php
```

`Document/` owns written nodes, layer identity and positioned reading
context. Both document composition and name recognition consume these facts; authored
facts depend on neither operation.

## Resolution model

`ConfigurationDocument::observationFingerprint(int $maxEntries, int $maxBytes)` returns a SHA-256 digest of
the ordered resolved roots except `format`, `parallel`, `cache`, `fail_on` and
`memory_limit`. New roots participate by default. It includes node shapes,
typed values, write histories, opaque contributions, authored paths, source
and importer names, CLI expressions and relative writer precedence. Line
numbers and gaps between contributing layers do not participate.

`ObservationFingerprint` streams implicit list writes and opaque contributions
directly. `FingerprintStream` counts each visited node, contributor, write,
raw value (including array containers and items), path component, origin
and distinct layer slot. Each slot covers its final precedence position.
Keys and fixed framing share their enclosing entry. Each string occurrence,
including keys and origin fields, consumes its byte length before hashing.
Unsupported data, exhausted limits, resolved nodes deeper than 512 levels
and raw arrays nested beyond 512 levels return `null` without affecting
ordinary resolution. Only the digest leaves Configuration. Invocation identity, discovery,
runtime selection and options outside the document are bound separately.

`ConfigurationPipelineInterface` runs ordered stages over a
`ConfigurationResolutionRequest`, then produces `ConfigurationDocument`.
`ConfigSchema` names canonical ingress keys and keeps the legacy flat mappings;
it is not the authority for value form or merge semantics. `ConfigurationRoot`
declares Configuration-owned roots, and a capability declares its own root
through `DocumentSectionSchemaInterface`. The precedence order, lowest first,
is defaults, Composer discovery, presets, the configuration file with the
files it imports, and CLI options — the stage priorities 0, 10, 15, 20 and 30. Stages preserve each
source contribution in that order; the document engine merges each declared
root by its `NodeSchema`. A scalar normally takes the last writer, while the
declared collection policy determines whether a list replaces or a set
accumulates. Composer discovery contributes the production and `autoload-dev`
targets — every autoload form, `psr-4`, `psr-0`, `classmap` and `files`, the
list the scope denominator also reads — under two internal keys rather than
`paths`: `include_autoload_dev`, which a later source may write, decides which
of them Run takes as the default paths. The lists are the manifest as written:
Run, not the reader, drops a target that lies inside `vendor`, `node_modules`
or `.git`, because that is Run's discovery rule.

A key is written once per document. `suppress_paths`, `suppress-paths` and
`suppressPaths` fold into one key, so writing two of them in one mapping is
refused rather than resolved by whichever comes last. Any other spelling of
the same words (`Fail_On`, `FAIL_ON`) is refused with the canonical key
offered, at every depth the engine reads. A refusal about a key answers in the
spelling its author used.
`RetiredSuppressionOptions` holds the retired suppression spellings and their
replacement hint. `DocumentSchema` retires two of them at the document root and
registered owner schemas retire them in their sections, before merging,
while authored nodes still retain the spelling, path and layer. `ConfigKeySpelling`
provides the shared spelling vocabulary; no later raw rule-option walk guesses
what an author wrote.

`ConfigurationDocument` exposes the resolved document, its diagnostics and the
working directory to named owners. `fileReadAs(?FileIdentity)` answers which
physical file an authored layer was read from — root, imports, presets — has a
given identity, named as refusals name it, or null. The identity is the one the
loader took from the handle it read through (none for another stream wrapper
than the plain filesystem, or inode 0), so a command that writes can refuse a
target that is one of those files without depending on a Configuration type.
`regularFileReadAs(string)` asks the same of the regular file a path leads to
now, and `writtenBy(...)` returns the sentence naming the sources that wrote the
value at a resolved path. `ResolvedDocument::origins()` lists every distinct
origin the resolved nodes still record (winners, write histories and opaque
contributions). `Document\ConfiguredValueWriters` is the provenance of one
configured value as a finding names it — distinct origins, the
`Written by ...` sentence, `commandLine(option)` for a value given as an
option, and `writtenOnlyBy(sources)` for the installed-writer question.
The `composer.json` the composer stage read is a source of its own with its
file identity, also when it declares no autoload target. Architecture reads its registered
`architecture` section from the resolved document after the Console logger
exists, then returns typed warnings through its own contract. ComputedMetrics
likewise reads its registered `computed_metrics` and `exclude_health` sections
and publishes an instance-owned catalog only after full validation. The central
pipeline neither contains an Architecture or ComputedMetrics object nor
transports feature-specific deferred warnings. Cache, Coupling, Console,
Parallel, Run and Reporting likewise resolve only their declared values; this
does not turn the document into a cross-owner runtime DTO.

The immutable schema exposes its facts through `scalar`, `map`, `collection`,
`wording` and `layerJudge`. `NodeSchema` owns child schemas directly:
`fields` for fixed fields, `element` for list and set elements, `entry`
for a fixed named map body and `entryForName(name)` for dynamic entries.
`KeyDictionary` stores nested dictionaries for deep maps and a null
marker for each declared terminal key. Required missing element
schemas refuse. Scalar vocabularies use `words(SchemaWordSet::of(...))` or
`words(SchemaWordSet::foldingCase(...))`; non-empty vocabularies may include a
blank word, preserving the former document declaration's domain. The separate
`nonEmpty()` constraint decides whether authored blank text is accepted.

## Configuration-file discovery

Automatic discovery compares directory entries byte for byte with `qmx.yaml`
and `qmx.yml`, then, when neither exists, with `qmx.dist.yaml` and
`qmx.dist.yml`. Both names of either pair together refuse with exit 3, the
dist pair also beside a local file; specify one through `--config`. With no
local name, a near name produces a document diagnostic rather than being
loaded, also beside a loaded dist file; a local name beside a near name is
loaded without that warning. A local file never merges a dist file
implicitly: when the local file's import chain reads no file with the dist
file's identity, a diagnostic names the dist file as unused. The dist file is
read through the same import chain a run without the local file would use, so
a refusal there (unreadable, not a regular file, invalid YAML, an unreadable
import) is reported with that run's words instead. A dist file
that is a selected preset is left to the preset band, neither discovered nor
reported. A layer carrying only diagnostics is not an applied source.
Explicit `--config` selects its named file directly.
An unlistable search directory refuses instead of inferring that no config exists.
The loader reads the physical file while an auto-discovered `qmx.yaml`,
`qmx.yml`, `qmx.dist.yaml` or `qmx.dist.yml` is named by its filename in authored origins, diagnostics and
refusals. An explicit `--config` keeps the supplied path as its source name;
a preset is named as it was written (`preset "strict"`, `preset "./team.yaml"`),
including when its file cannot be read. Directory discovery refusals name `.`
and near-file diagnostics name the observed directory entry.
Every document-reading command uses this same stage and judges the complete
context-free document before consuming its own values. Live snapshot requests
also resolve Finding options before freshness selection. Fixed snapshot reads
and comparisons bypass project configuration entirely.

## Configuration imports

The root configuration file — the discovered one or `--config` — may list
other files under `imports`, and any file read through `imports` may do the
same. `ConfigFileStage` hands the root's physical path and origin to
`Loader/ImportChain`, which returns the layers of the configuration-file band
in the C3 order of the import graph, the root last. Each layer's origin is
`importedThrough()` the file that named it. Refusals and `-v`
(`appliedSources()`, one entry per file) therefore name every file with its
importer chain, and JSON publishes it, nested, under `source[].imported_by`.
[DECISIONS.md](DECISIONS.md) records why the order is a C3 linearization.

- **Entries.** `Loader/ImportEntries` turns one list into
  `ResolvedImportEntry` values, each a position and the `ImportTarget`s it
  leads to, judging them in written order (a first pass only learns which files
  the strings name, without refusing). A string with no directory part and no
  extension is a built-in preset name (`PresetResolver::builtInPath()`); any
  other string is a file path, in which `*`, `?` and `[` are ordinary. A
  one-entry mapping is a selector. A preset's origin is `Preset(name)` imported
  through the file, and its applied-source name is the bare name, distinct from
  the `preset:<name>` of `--preset`.
- **Selectors.** A `subtree` or `regex` entry is decoded by
  `SelectorYamlDecoder::decodePath()` (`exact` is refused, a file is
  a string) and walked by `Loader/ImportSelection` over the `.yaml`/`.yml`
  files below the importing file's real directory, matched by the selector's
  full-path match on the path from that directory. The walk is ours because
  PHP's `glob()` skips an unreadable directory without saying so: a directory
  that cannot be listed or entered (read and search are different permission
  bits, both checked before listing) is refused; symlinked directories are
  followed once each by identity; a regex starts in its literal directory
  prefix, which must exist. No match is accepted silently. The matches of one
  selector form a group the linearization does not order internally.
- **Walk and order.** `ImportChain` walks depth-first with a stack keyed by
  target identity (a cycle is refused at the closing entry), reads each file
  once and names it by the first chain reaching it. `Loader/ImportLinearization`
  is pure C3: each list is given reversed as bases, groups as unordered
  members, and an unsolvable merge is refused on the stuck file naming the
  cycle of constraints. A `--preset` file still refuses `imports` (`PresetStage`).
- **Identity.** Files are compared by `Core\FileTarget\FileIdentity`
  (device, inode, type), so two spellings or a symlink of one file are one
  file. An entry naming its own file or a file an earlier entry placed is
  refused at that entry, naming both positions. A target that cannot be
  stat'ed ("not found or not accessible": PHP reports no reason), reports
  inode 0 or is not a regular file is refused before it is read, on the
  imported origin (`ImportTarget::ofFile()`). A built-in preset read from
  inside the phar has no identity and is keyed by name.
- **Path bases.** An entry resolves against the real directory of the file
  that writes it (a symlink resolves to its target's directory). Its display
  name is a path that leads to that file: the writing file's locator directory
  joined with the entry, dropping only `.` segments — `x/..` stays — or, when
  that file is a symlink, the physical path. Two files therefore never share a
  name. Every other path in any file keeps the request's working directory as
  its base.
- **Read per file, never composed.** `ConfigurationRoot::Imports` declares the
  key and `Loader/ImportListSchema` its grammar: a per-layer element judged in
  each layer as a non-empty string (no URL; a preset name or a local
  `.yaml`/`.yml` path) or a one-entry `subtree`/`regex` mapping. The element is
  not a typed scalar, so the editor schema describes it in words. The chain reads the entries by composing a
  one-key slice of each file, then hands every layer on without the key.
  `ConfigSchema::PER_FILE_ROOTS` names such roots: they join
  `allowedRootKeys()` but have no `ENTRIES` row and are not `DOCUMENT_ROOTS`;
  `ConfigurationPipeline` refuses to compose a layer that still carries one
  (a programmer error), and the merge-table generator describes them as read
  per file. `ResolvedDocument::get('imports')` is therefore always null.
  Helpers that compose directly, without the pipeline, merge the key as a
  plain list under the same grammar.

## Document engine

`Document/KeyRecognition` recognises authored dictionary keys.
`Document/WrittenNames` judges the names of a `namedMap` in their layer and holds
those only the merge can judge as `PendingName`s for `Document/NameRecognition`.

`Document/DocumentComposer` composes the layers, lowest precedence first, into
`Contract/Document/ResolvedDocument` in four fixed phases: (1) each layer alone
— every dictionary key recognised, every written value's form judged,
shorthands expanded, `~` under a map key dropped as "not written" (a list item
written `~` is refused, and a named-map
entry keeps its name, see below); (2) the layers
merged by each node's declared `MergePolicy`; (3) names whose vocabulary is
another node (`allow` keyed by the layer names `layers` declares) judged
against that node as merged, in the words of every layer that wrote the name;
(4) every leaf keeps the layer that won it and
every merged node its contributors (`Provenance`: source, the key path as the
author spelled it, the line when the format reports one, and the layer's
precedence index within this composed document).

Phases 1 and 3 name every independent mistake in one refusal. Keys of a map,
named entries, list items, shorthands and layers are visited through
`Contract/Refusal/IndependentRefusals::each()`, which goes on after a refusal and
throws the collected ones itself. A node with a refusal below it has no value,
so its owner's judgement, "writes nothing" and every later phase are skipped
rather than run on the remainder: no message is the shadow of another. Nothing
is judged below a refused key or name. The others travel on the first
`ConfigurationRefusal` as a flat `further()` list. An owner's judgement of one
node, the loader, the import graph and post-merge owners still stop at their
first refusal, except the loops of Finding named in its README and the
compilation of the root selector sets by Run and Reporting.
[DECISIONS.md](DECISIONS.md) records why.

- An owner declares its root through
  `Contract/Document/Schema/DocumentSectionSchemaInterface` — `declaration()` returns one immutable
  `SectionDeclaration` with readonly `key` and `schema`. The engine reads
  this pair once per provider in its fold. Its `NodeSchema` is built from `scalar`, `map` (with `Shorthand`s), `list`
  (replaced whole), `set` (accumulated), `namedMap` (with a `NameVocabulary`)
  or `opaque` (kept per layer for an owner that still folds it) — and
  `ConfigurationPipeline::addSection()` registers it. What the engine tells an
  author about a node beyond its form — `NodeSchema::withWording()`
  — travels as its `NodeWording`. A node may add `judgedInEachLayer()`: the owner's judgement of what the engine carries
  unread below it, run in phase 1 on each layer's value, so a malformed value a
  higher layer replaces is still refused in the layer that wrote it. An empty collection reads
  by the declaration: a map it changes nothing, a list it replaces, a set it
  adds nothing to.
- Invalidity visible without merged context is judged in every writing layer:
  form, forbidden emptiness and closed-dictionary membership. Reporting declares
  its format dictionary this way; `format: bogus` and `cache.dir: ""` refuse
  even under a valid CLI override. A constraint requiring merged context is
  judged only on the winning value.
- A dictionary key is accepted in its snake_case, camelCase or kebab-case
  spelling (`ConfigKeySpelling::acceptedSpellings()`); the same words in any
  other style are refused with the canonical key offered.
- A `namedMap`'s `NameVocabulary` is `fixed` (a dictionary, spelling rule
  included), `predicate` (an open grammar judged in the writing layer; a
  `RefusedName` says why and, for a few alternatives, which) or `fromSibling`
  (names another node declares, judged after the merge; exact unless the
  vocabulary's own judge says how a written name refers to the declared ones).
  `NameVocabulary::predicate()` can supply a canonical name after admission.
  That name identifies the entry for duplicate checks, merging and lookup.
  Provenance keeps the original spelling.
  `NameVocabulary::closed()` is a `predicate` whose judge is derived from a
  listed set of names: the owner words only the refusal, and `closedNames()`
  lets a projection enumerate exactly what the engine admits. Finding's
  `rules` uses it; the engine's branches on vocabulary kind see a predicate.
  A name is judged whatever is written under it: an entry whose body is `~`,
  `{}` or nothing but `~` stays in the document as a
  `ResolvedBareNameInterface`, which a body any layer wrote stands over. Its
  owner says what naming it alone means.
- A node may carry advice (`NodeSchema::withWording(hint:, literalHints:)`): the
  engine adds it to every refusal of a value written at that node, of its form
  or of a constraint (minimum, non-blank text, word set) — `paths: [2024]` is
  told to quote the name, a bare string in `exclude` is shown the selector
  kinds. A `LiteralHint` replaces the general hint for exactly one scalar,
  compared strictly; a collection matches no literal. `fail_on` declares one
  for `false` and one for `info` beside a general hint, and `format` one for
  the retired `text-verbose`. Two hints for one literal, or a hint for a word
  the node's set accepts, are refused at declaration.
- A named map of scalars may declare one entry that states it whole
  (`NodeSchema::namedMap(wholeEntry:)`): a bare scalar is that entry and replaces the
  map of the layers below, while a written map still merges entry by entry.
  `fail_on` uses it.
- A named map of records can opt into removal by supplying `removalNotice`.
  Literal `false` removes a whole entry. `ResolvedDocument::removals` records
  the canonical path, writer, whether a record was present and its contributors.
  An ineffective removal emits the notice. A later record starts with fresh
  writers; the removal remains in the history and the observation fingerprint.
- `ResolvedDocument::projectPolicy()` supplies the project inputs to policy
  and scope checks: `rules`, `architecture`, `paths`, `exclude`,
  `include_generated` and `include_autoload_dev`. The first local write
  forks the fold in `SectionMerge`. A prefix containing removals is folded
  again from typed policy entries to isolate their history. Later project
  contributions use the same typed nodes, including imported presets.
  `ConfigurationDocument::projectPolicySources()` lists defaults, Composer
  discovery and project files with their imports in application order.
  Both the projection and this list exclude explicit CLI presets and
  command-line writes using `AuthoredLayer::isInvocationOverride()`.
  Only the effective document is checked for sibling names and publishes
  diagnostics. Do not use the projection for general option resolution.
- A value outside a word set is refused at a closed position: `written` is the
  value and `accepted` the declared words, in declaration order.
- A node may carry a description (`NodeSchema::withWording(description:)`). The engine
  never reads it; it is what an editor shows for the node. Finding describes
  each rule entry with the rule's own description.
- The engine never learns the format: a loader hands it an `AuthoredLayer` —
  the source's `ConfigurationOrigin` and an `AuthoredNode` tree with the keys as
  written. A new format is a loader producing that tree (with lines, if it has
  them); an imported file is a layer whose origin names its importer through
  `ConfigurationOrigin::importedThrough()`, so a refusal names both files.
- A resolved value refuses through `ResolvedValueInterface::refuse()`: it throws
  a `ConfigurationRefusal` from `Provenance::refusalOf()`, naming the winning
  layer of a leaf or every contributor of a merged node. A caller that must
  carry the exception object creates it from the same provenance factory. The
  text presenter names those authors and the JSON refusal envelope publishes
  those sources as `source`.
  Joint refusals order writers by their document precedence, including
  several presets of the same source kind. Their default position belongs to
  the last writer; an explicit null preserves a positionless refusal.
  Provenance from different composed documents is not combined.
  Both configuration and environment refusals implement the shared
  `RefusalInterface`; only configuration refusals carry authored sources.
  Console owns environment wording and terminal stream selection.
- Diagnostics — warnings about accepted configuration — travel with the
  resolved document (`ConfigurationDocument::diagnostics()`). Every command
  that resolves the document prints them on stderr, and `check`'s JSON report
  publishes them under `configurationDiagnostics`; both are written by
  `Infrastructure\Console\ConfigurationInputAdapter`. Source-resolution
  warnings, including a near configuration filename, are retained by
  `ConfigurationLayer`, collected by `ConfigurationPipeline`, and joined to
  the engine's diagnostics by `ConfigurationDocument::diagnostics()`; authored
  merge warnings are preserved.

The author-facing table of every node's policy, `~` and empty value is
generated from these declarations — the sections the container registers,
the same complete registered section set the pipeline consumes — into `manual/getting-started/configuration.md` and its Russian
twin by `scripts/generate-configuration-merge-table.php`
(`composer configuration:merge-table`). `configuration:merge-table:check`, in
`check:artifacts`, fails when a declaration changed and the page did not. The
decision and what it leaves unexpressible are recorded in
[DECISIONS.md](DECISIONS.md).

The engine runs in every resolution. Cache, Coupling, Console, Parallel, Run,
Reporting, FindingProjection and Finding read their declared resolved values.
Finding registers a `RulesSection` for each of `rules`, `only_rules` and
`disabled_rules`; option keys, level slots, shorthands and values are judged
in every authored layer before winners are chosen.
Composer discovery uses the invocation facts supplied by
`Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface`.
Infrastructure's Composer adapter alone reads, decodes and caches the analysed
`composer.json`; Configuration, Run, Measurement, Design's install adapters and
HTML metadata share that root snapshot. Configuration owns neither the reader
nor a second decoder. Invalid records retain typed issues beside accepted
fragments; Run owns whether those fragments establish a project universe.

Composer discovery is not an authored layer: its production and development
targets are available only through `discoveredProductionAutoloadTargets()` and
`discoveredDevelopmentAutoloadTargets()`, while Run owns the decision whether
to use the development targets. Every authored stage hands its sources over as
written through
`ConfigurationLayer::$authored`, read before any key is folded or any `~`
erased: the defaults (empty), each preset as a layer of its own, the file, and
the command line — a layer without positions whose every value carries the
option that wrote it (`ConfigurationResolutionRequest::$cliOptionNames`), so a
refusal names `option --format`.

The root dictionary is closed: `ConfigSchema` enumerates the accepted root
keys. `ConfigurationRoot` declares the roots with Configuration-owned value
forms. Run declares `paths`, Console declares `fail_on` and `memory_limit`,
Parallel declares `parallel`, Infrastructure Cache declares `cache`, and Reporting declares `format`; the evidence
and policy owners declare their own sections. Each owner registers its section
autoconfigured, and the container hands those instances to
`ConfigurationPipeline`. Every accepted root has an actual registered declaration. A known but
undeclared root is a configuration error, not an unread transport escape;
an unknown root is refused, `~` or not. A suggestion offers the canonical key, whatever the style of the
key it answers.

`ConfigSchema::EXCLUDE` names both the authored `exclude` root and its resolved
result key. The former `EXCLUDES` constant and `excludes` result key are removed.
`Infrastructure\\Cache\\CacheSection` owns cache forms and the default directory;
`ParserConfigurator` registers that section explicitly with the document engine.

`YamlConfigLoader` returns the positioned authored document. The stage supplies
its real ConfigFile or Preset origin; the document engine reads it against all
registered declarations. There is no deferred raw-rule refusal or second
normalization pass after composition. Command-line values arrive as one authored
layer through the same schema, with their option locator and no file position.
`CommandLinePathWrite` requires the complete authored expression as well as the
option name. `ConfigurationOrigin` keeps that expression for statement/refusal
wording while the machine source locator remains the option name.

Symfony YAML owns value parsing. It reads unquoted `+2` and `2.0` as floats;
integer options refuse both with the parsed value and a hint to write `2`.
The file, rule-option and alias doors share `WrittenForm` admission. File
refusals retain their path and parsed value; CLI refusals also retain the authored
expression. No source rewriting or float-to-integer conversion occurs.

`SelectorYamlDecoder` is the configuration ingress for the shared selector
language. The authored schema refuses a bare string before decoder translation;
its diagnostic describes the selector mapping grammar. A selector list entry is
exactly one mapping — `{exact: value}`,
`{subtree: value}`, or `{regex: value}` — never a bare string. It retains the
document origin and list position when translating mapping or PCRE validation
failures to `ConfigurationRefusal`, then builds the separator-bound Core value.
The declared entry form preserves malformed selector mappings for an authored
refusal rather than silently converting them into unwritten configuration.

## Editor schema

`EditorSchema/` projects the same declarations into `qmx.schema.json`, a
draft-07 JSON Schema that gives editors completion and form validation for
one authored file. `EditorSchemaProjection::project()` takes the document
root (`DocumentSchema::root()`) and is the only entry;
`EditorSchemaJson::encode()` serializes it deterministically. It reads only
`NodeSchema` facts, so it knows nothing about Finding or the container:
`scripts/generate-configuration-schema.php` collects the registered sections
through `scripts/configuration-declarations.php`, the collection the merge
table generator shares.

Its promise is one-sided: on the same scalar typing, the schema never refuses
what the engine accepts in one layer. It expresses form — keys and their
three spellings, scalar forms, word sets, minimums, shorthand conflicts,
`~` and empty collections, and the collection shapes the YAML loader accepts.
Owner judges, merged-context constraints and opaque nodes stay outside it.
Where a form is expressible only approximately, the schema is wider, never
stricter. The decisions are recorded in
[DECISIONS.md](DECISIONS.md).

- `tests/Analysis/Configuration/Integration/EditorSchema/` holds the promise
  case by case: each case is read by the product's YAML loader and judged by
  `DocumentComposer`, and declares both verdicts; a case may not declare a
  refusal the engine does not make.
- `governance/ConfigurationEditorSchema/` holds it on real texts: tracked
  configurations and the documentation's YAML examples the engine accepts.
- `configuration:schema:check`, in `check:artifacts`, fails when a declaration
  changed and `qmx.schema.json` did not.

## Public contracts and adapters

External consumers use only declared `Contract/` promises. Loader types,
including `Loader/ConfigLoaderInterface`, are internal and are composed behind
the Configuration boundary. Infrastructure composition registers the pipeline
and its stages; Console adapts Symfony input into the resolution request.
The resolved-document read surface consists of `ResolvedValueInterface` and the
four shape contracts `ResolvedMapInterface`, `ResolvedListInterface`,
`ResolvedOpaqueInterface`, and `ResolvedBareNameInterface`. Consumers read
through those contracts; they do not construct, mutate, or import the concrete
forms under `Document/Resolved/`.
Consumers resolve only their named value: Run produces `RunConfiguration`,
Finding produces `FindingConfiguration`, Cache and Parallel produce their local
configurations, and Reporting resolves output and finding-projection values.
No consumer may construct a feature configuration factory through Configuration
or add a feature field to a shared carrier.

`IntegerJudgement` lets an owner supply a pure integer grammar returning a
refusal message or `null` to `NodeSchema::judgedInEachLayer()`. The declaration
accepts it only on an integer scalar. Layer reading establishes that form and
retains authored provenance when it raises the message; the grammar does not
need a resolved-node parameter to judge a numeric range.

`ResolvedDocument::get()` takes canonical schema paths. An undeclared path is
a programmer error (`LogicException`), including a misspelt child beneath an
unwritten parent. A declared but unwritten value remains `null`. The canonical
`ConfigSchema` roots are `computed_metrics` and `exclude_health`, matching the
document's section keys.
An open named map declares a name slot structurally: a read of an unwritten
name returns `null`. Lookup does not repeat the owner's authored-name judgement;
fixed dictionaries still reject an undeclared name.

`ConfigurationDocument` has no generic raw-value operation or temporary rule
contribution getters. Its two Composer discovery facts are source-specific;
all authored feature values are consumed through their declared resolved section.

## CLI option aliases

This is the canonical internal reference for aliases discovered from current
rule classes. `DocumentationRuleSurfaceTest` requires every alias to remain in
this moved README; the user-facing CLI reference remains under `manual/`.

| Option                                  | Rule                                 | Field                 |
| --------------------------------------- | ------------------------------------ | --------------------- |
| `--circular-deps`                       | architecture.circular-dependency     | enabled               |
| `--max-cycle-size=N`                    | architecture.circular-dependency     | maxCycleSize          |
| `--layer-violation`                     | architecture.layer-violation         | enabled               |
| `--layer-violation-severity=SEVERITY`   | architecture.layer-violation         | severity              |
| `--unassigned-class-mode=MODE`          | architecture.unassigned-class        | mode                  |
| `--constructor-overinjection-warning=N` | code-smell.constructor-overinjection | warning               |
| `--constructor-overinjection-error=N`   | code-smell.constructor-overinjection | error                 |
| `--long-parameter-list-warning=N`       | code-smell.long-parameter-list       | warning               |
| `--long-parameter-list-error=N`         | code-smell.long-parameter-list       | error                 |
| `--long-parameter-list-vo-warning=N`    | code-smell.long-parameter-list       | vo-warning            |
| `--long-parameter-list-vo-error=N`      | code-smell.long-parameter-list       | vo-error              |
| `--unreachable-code-warning=N`          | code-smell.unreachable-code          | warning               |
| `--unreachable-code-error=N`            | code-smell.unreachable-code          | error                 |
| `--cognitive-warning=N`                 | complexity.cognitive                 | callable.warning      |
| `--cognitive-error=N`                   | complexity.cognitive                 | callable.error        |
| `--cognitive-class-warning=N`           | complexity.cognitive                 | class.max_warning     |
| `--cognitive-class-error=N`             | complexity.cognitive                 | class.max_error       |
| `--cyclomatic-warning=N`                | complexity.ccn                       | callable.warning      |
| `--cyclomatic-error=N`                  | complexity.ccn                       | callable.error        |
| `--cyclomatic-class-warning=N`          | complexity.ccn                       | class.max_warning     |
| `--cyclomatic-class-error=N`            | complexity.ccn                       | class.max_error       |
| `--npath-warning=N`                     | complexity.npath                     | callable.warning      |
| `--npath-error=N`                       | complexity.npath                     | callable.error        |
| `--npath-class-warning=N`               | complexity.npath                     | class.max_warning     |
| `--npath-class-error=N`                 | complexity.npath                     | class.max_error       |
| `--wmc-warning=N`                       | complexity.wmc                       | warning               |
| `--wmc-error=N`                         | complexity.wmc                       | error                 |
| `--wmc-exclude-data-classes=N`          | complexity.wmc                       | excludeDataClasses    |
| `--cbo-warning=N`                       | coupling.cbo                         | class.warning         |
| `--cbo-error=N`                         | coupling.cbo                         | class.error           |
| `--cbo-ns-warning=N`                    | coupling.cbo                         | namespace.warning     |
| `--cbo-ns-error=N`                      | coupling.cbo                         | namespace.error       |
| `--class-rank-warning=N`                | coupling.class-rank                  | warning               |
| `--class-rank-error=N`                  | coupling.class-rank                  | error                 |
| `--distance-warning=N`                  | coupling.distance                    | max_distance_warning  |
| `--distance-error=N`                    | coupling.distance                    | max_distance_error    |
| `--instability-class-warning=N`         | coupling.instability                 | class.max_warning     |
| `--instability-class-error=N`           | coupling.instability                 | class.max_error       |
| `--instability-ns-warning=N`            | coupling.instability                 | namespace.max_warning |
| `--instability-ns-error=N`              | coupling.instability                 | namespace.max_error   |
| `--data-class-woc-threshold=N`          | design.data-class                    | wocThreshold          |
| `--data-class-wmc-threshold=N`          | design.data-class                    | wmcThreshold          |
| `--data-class-min-members=N`            | design.data-class                    | minMembers            |
| `--data-class-exclude-readonly=N`       | design.data-class                    | excludeReadonly       |
| `--data-class-exclude-promoted-only=N`  | design.data-class                    | excludePromotedOnly   |
| `--data-class-exclude-exceptions=N`     | design.data-class                    | excludeExceptions     |
| `--god-class-wmc-threshold=N`           | design.god-class                     | wmcThreshold          |
| `--god-class-lcom-threshold=N`          | design.god-class                     | lcomThreshold         |
| `--god-class-tcc-threshold=N`           | design.god-class                     | tccThreshold          |
| `--god-class-class-loc-threshold=N`     | design.god-class                     | classLocThreshold     |
| `--god-class-min-criteria=N`            | design.god-class                     | minCriteria           |
| `--god-class-min-methods=N`             | design.god-class                     | minMethods            |
| `--god-class-exclude-readonly=N`        | design.god-class                     | excludeReadonly       |
| `--dit-warning=N`                       | design.dit                           | warning               |
| `--dit-error=N`                         | design.dit                           | error                 |
| `--lcom-warning=N`                      | cohesion.lcom                        | warning               |
| `--lcom-error=N`                        | cohesion.lcom                        | error                 |
| `--lcom-exclude-readonly=N`             | cohesion.lcom                        | excludeReadonly       |
| `--lcom-min-methods=N`                  | cohesion.lcom                        | minMethods            |
| `--lcom-exclude-methods=V`              | cohesion.lcom                        | excludeMethods        |
| `--noc-warning=N`                       | design.noc                           | warning               |
| `--noc-error=N`                         | design.noc                           | error                 |
| `--param-type-coverage-warning=N`       | design.type-coverage.param           | warning               |
| `--param-type-coverage-error=N`         | design.type-coverage.param           | error                 |
| `--return-type-coverage-warning=N`      | design.type-coverage.return          | warning               |
| `--return-type-coverage-error=N`        | design.type-coverage.return          | error                 |
| `--property-type-coverage-warning=N`    | design.type-coverage.property        | warning               |
| `--property-type-coverage-error=N`      | design.type-coverage.property        | error                 |
| `--mi-warning=N`                        | maintainability.mi                   | warning               |
| `--mi-error=N`                          | maintainability.mi                   | error                 |
| `--mi-exclude-tests=N`                  | maintainability.mi                   | excludeTests          |
| `--mi-min-statements=N`                 | maintainability.mi                   | minStatements         |
| `--class-count-warning=N`               | size.class-count                     | warning               |
| `--class-count-error=N`                 | size.class-count                     | error                 |
| `--method-count-warning=N`              | size.method-count                    | warning               |
| `--method-count-error=N`                | size.method-count                    | error                 |
| `--property-count-warning=N`            | size.property-count                  | warning               |
| `--property-count-error=N`              | size.property-count                  | error                 |
| `--property-exclude-readonly=N`         | size.property-count                  | excludeReadonly       |
| `--property-exclude-promoted-only=N`    | size.property-count                  | excludePromotedOnly   |

Use `--rule-opt=RULE:OPTION=VALUE` for every option without a short alias.

## Definition of Done

- The same input layers resolve deterministically and invalid document data
  fails with `ConfigurationRefusal` (`Contract/Refusal/`).
- Two analysis invocations in one process do not leak owner-local runtime or
  rule-option state.
- Every new YAML key has a canonical ingress mapping where needed and is
  declared by its natural owner (`ConfigurationRoot` or an owner section),
  rather than extending a generic configuration carrier.


## Document and transport contracts

`ConfigurationResolutionRequest` accepts an optional final `protect` callback
that receives one `FileIdentity` at a time during synchronous resolution.
Composer discovery reports the manifest identity as soon as it obtains it.
The YAML loader identifies each regular plain file through its open handle
before reading bytes. This covers presets, roots, imports and the dist file
and imports read only for diagnostics, even if parsing or resolution fails.
Console can therefore protect these inputs from writes even when no document
is produced or a file contributes no layer. Only when automatic selection
refuses an ambiguous pair does it also report every identifiable regular
file among the four exact names in the directory listing. This does not
protect files before discovery or files without a usable identity.
Shared services, documents, observations and worker payloads retain no callback.

`ConfigLoaderInterface::read(physicalPath, origin, protect = null)` returns `LoadedDocument`
containing the positioned `AuthoredNode`, not a normalized rule contribution.
Every whole-document refusal it raises carries that origin, importer chain
included, and words its subject through `origin->describe()`.
The source stage carries its real origin in `ConfigurationLayer::authored` and
passes source diagnostics independently. `ConfigurationPipeline` composes those
layers against Configuration-owned roots and the registered owner sections.
`ConfigurationDocument::resolved()` is the authored feature read port; its
working directory, applied sources, diagnostics and two Composer discovery target
facts remain available. There are no raw rules/only/disabled contribution getters.

`ConfigSchema::DOCUMENT_ROOTS` includes `RULES`: this is one canonical dictionary
entry for the Finding-owned document root, not a legacy alias, another owner or
a second rule validator. `DocumentRoots` describes canonical keys/CLI paths;
actual `DocumentSectionSchemaInterface` declarations provide their forms and
merge semantics. The known dictionary alone cannot enroll an undeclared section.

## Locality

Keep code, tests, fixtures, support and documentation with their owner. Give
mutable state one owner, a reset point and typed readers. For public contracts
and DI exceptions, follow the [module boundaries](../../../docs/DECISIONS.md#module-boundaries).

Authored tree values, name recognition and reading context share the Document
operation: recognition reads the same authored nodes and provenance as layer
composition. They do not declare separate module lifecycles.
