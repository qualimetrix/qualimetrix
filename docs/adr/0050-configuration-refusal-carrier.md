# 0050. The Configuration Refusal Carrier: Placement and Contract

**Date:** 2026-09-09
**Status:** Accepted; a refusal can carry others since [ADR 0174](0174-one-refusal-names-every-independent-mistake.md)

## Context

Before this round, a configuration refusal was five unrelated exception
classes — `ConfigLoadException`, `ArchitectureConfigurationException`,
`ArchitecturePreparationException`, `BaselineLoadException`,
`ComputedMetricConfigurationException` — thrown by four different owners
(`Analysis.Configuration`, `Analysis.Policy.Architecture`,
`Analysis.Policy.Baseline`, `Analysis.Evidence.ComputedMetrics`) and caught by
a growing, hand-maintained `catch (A|B|C|D)` clause in
`src/Infrastructure/Console/Command/CheckCommand.php` and its siblings. Each
class carried different fields, so `src/Infrastructure/Console/ConfigurationFailure.php`
existed only to re-frame whichever one had been caught into one printable
sentence — the same routing-by-taxonomy the round set out to remove.

The round needed one carrier type all four owners could throw and every
console command could catch without branching on which owner threw it, plus
enough structure (the refused key's position, the document or input it came
from, its source) for a machine-readable envelope to report the same refusal
that a human-readable message describes in prose.

## Decision

**The carrier lives in `Analysis.Configuration`, not `Core`.** Its fields —
key position, the spelling written, the spellings accepted at that position,
the configuration source — are the vocabulary `Analysis.Configuration`
already owns. `ConfigurationLayer::$source` is a free-form string covering
seven kinds of layer (`defaults`, `composer.json`, a config file's base
name, `preset:<names>`, `cli`, a baseline file, and the merged/resolved
document); the carrier's `ConfigurationOrigin` draws its source from
{@see ConfigurationSource}, a five-case enum over the same vocabulary minus
`Defaults` and `ComposerJson` — the two layers that can never fail to parse
into a `ConfigurationRefusal`, because nothing reads them through a
refusing path (`ConfigFile`, `Preset`, `CommandLine`, `BaselineFile`,
`Resolved`; see the enum's own docblock). The argument for
`Core` — "many owners throw it" — is the one CLAUDE.md §1 and ADR 0022
reject by name: many imports do not make a type neutral. Moving it to `Core`
would mean `Core` adopting the concept "configuration source", and every new
configuration layer would then be a `Core` change. `Core` has no dependency
cycle argument for owning it: `Analysis.Configuration` imports nothing from
`Analysis.Policy`, `Analysis.Finding`, `Analysis.Evidence`, `Infrastructure`
or `Reporting`, so the four other throwing owners can depend inward on it
without a cycle.

**One carrier type, not a marker interface over the five retired classes.**
A marker interface would have been the smaller diff, but it leaves every
catching command branching on concrete type — the same taxonomy routing
moved from the command layer into an interface. `ConfigurationRefusal` is
instead one `final class` with three named static factories —
`at()` (a position inside a document: an unknown key, a malformed value),
`aboutDocument()` (the document itself: unreadable, unparsed, wrong envelope
version), and `aboutInput()` (a value with no position in any document: a CLI
argument, a selector, a path) — so a catching command reads one type and asks
it for `origin()`, `position()` (`null` for the last two forms) and
`summary()`, never for its concrete throwing class.

**The contract directory is `Contract/Refusal/`, not `Contract/Exception/`.**
`Contract/Exception/` names a role ("exceptions live here"), not a subject;
`Contract/Refusal/` names what the four types it holds — `ConfigurationRefusal`,
`ConfigurationOrigin`, `ConfigurationSource`, `RefusedPosition` — are jointly
about. `Contract/Exception/` is deleted along with `ConfigLoadException`, the
one class it held.

**`summary()` carries no framing.** It is one sentence, with no `<error>`
markup, no "Configuration error:" prefix and no exit code baked in.
Presentation — the prefix, the markup, the stream, the machine-readable
envelope — belongs to `Infrastructure.Console`'s presenter, which frames
every refusal identically regardless of which of the four owners threw it.
A carrier that pre-framed its own message would make that presenter's
uniformity accidental instead of enforced.

## Consequences

- `Analysis.Policy.Architecture`, `Analysis.Policy.Baseline` and
  `Analysis.Evidence.ComputedMetrics` gain a new coarse dependency edge onto
  `Analysis.Configuration` for the carrier's contract types. This is a new
  edge each of those owners did not have before (verified against
  `docs/internal/generated/modular-architecture/production-cross-owner-imports.tsv`
  before this round), not a widening of an existing one.
- The five retired exception classes are deleted, not deprecated: the
  project's backward-compatibility policy (`AGENTS.md`, "Backward
  Compatibility Policy") treats a cleaner internal contract as worth more
  than a compatibility shim nobody outside the project depends on.
- A future second "refusal with no configuration source" concern — an input
  refused for a reason that names neither a key nor a configuration source —
  is a distinct subject with its own owner, not a reason to move this
  carrier to `Core`. The condition for revisiting this decision is the
  arrival of that concern, not a rising import count on this one.

## Amendment, 2026-09-10 (X16)

The Decision above says "three named static factories", and that is what the
carrier had when this record was written. It now has three forms plus nine
shortcuts that delegate into them, one per form and configuration source
(`atConfigFileKey()`, `aboutCommandLineInput()` and their siblings). The
decision is not rewritten — an ADR is a journal, not a description of the
current state — so this paragraph records what changed and why.

The shortcuts were forced by measurement, not preference. Refusing from a new
place cost coupling: assembling an origin at the call site names three types,
and self-analysis crossed its project-level `health.coupling` floor at 49.7
against 50.0. Rather than move the floor, the carrier now offers one shortcut per form and
source, so a call site names one type instead of three; 116 of 119 call sites
migrated, and the three that remain build an origin they need for their own
sake. The forms themselves are unchanged, and the class still has no public
constructor.

The wider decision this sits under — what shape the product gives a value that
binds to nothing — is [ADR 0061](0061-configuration-miss-and-refusal-semantics.md).
