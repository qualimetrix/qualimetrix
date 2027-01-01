# Architecture policy

Owns the `architecture:` configuration section, layer membership, and every
`architecture.*` finding except `architecture.circular-dependency`
(`Analysis/Evidence/CircularDependency`).

Not here: the dependency graph and path search (`Analysis/Evidence/DependencyModel`),
the order of a run and Git inputs (`Analysis/Run`), files of saved analyses
(`Analysis/Snapshot`), reading of installed packages (`Infrastructure/Composer`).
Consumers use exposed `Contract/` types; DI follows `wiring`.

Before changing who owns a class, what is reported or when the policy stays
silent, read [DECISIONS.md](DECISIONS.md). Configuration keys and findings as
users see them: `manual/rules/architecture/`.

## Flow

1. **Configure.** `ArchitectureSection` declares keys, value forms and merging;
   `ArchitectureConfigurationFactory` runs the validators and builds a `ViewSet`
   of `ViewDefinition`.
2. **Prepare.** `ArchitecturePolicy::prepare()` binds one `ClassContextFactory`
   to the graph; `LayerExpansionStage` turns templates into concrete layers.
3. **Assign.** `LayerRegistry::evaluate()` walks the layers of a view in order;
   `LayerCriteriaMatcher` answers each criterion with yes, no or undecidable.
4. **Observe.** `LayerEvidenceCollector` runs `EdgeEvidenceWalk` and
   `ClassEvidenceWalk` before `Observation/DirectionUse/DirectionWalk`.
   Keep direction judgement outside the assignment schedule.
5. **Report.** Edge rules: `LayerViolation/`, `InternalAccess/`, `ContractLeak/`, `GroupCycle/`.
   Declaration checks: `LayerDeclaration/`. Classes outside every layer:
   `UnassignedClass/`. Indirect routes: `Reach/`.
   Unreached classes: `EntryPoint/`. Git comparison: `Movement/`.

`LayerAssignment/` repeats preparation and assignment for snapshots.
`Expectation/` judges `architecture:test-policy` cases.
Trace `Run/Observation/RootCheck` through `RequiredRootEvidence` to
`LayerDeclaration/RequiredRoot/` and `DirectionUse/`. Verify live coverage
with `RequiredRootsTest` and `DirectionUseTest`.

## Common changes

| Change                                           | Start at                                                                                    | Also touch                                                                                                                                                                                                                                                                   | Proved by                                                                                                           |
| ------------------------------------------------ | ------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------- |
| Which layer wins, or when the answer is in doubt | `LayerRegistry::evaluate()`                                                                 | its named exits, read by every diagnostic; `possibleOwners()` repeats the walk for reach and `architecture:test-policy`; `WitnessTally` calls `evaluate()` for templates                                                                                                     | `LayerRegistryTest`, `UndecidableMembershipTest`                                                                    |
| New membership criterion                         | `MembershipSpec`, `LayerCriteriaMatcher`                                                    | every list of kinds written by hand: search for `memberAttributes` and `member_attributes`. Easy to miss: `LayerEvidence::contests()`, `AssignmentEvidence::namedTypes()`, `UnmatchedExcludeDiagnostic`, `StatedFacts`, the limit in `CriteriaEvaluation`; saved form: below | `UndecidableMembershipTest`, `LayerInstantiatorTest`                                                                |
| New key of a view                                | `ArchitectureSection`, `ViewDefinition`                                                     | `ArchitectureConfigurationFactory`, `ViewDefinition::withExpansion()`; saved form: below                                                                                                                                                                                     | `ArchitectureSectionTest`, a case that runs `prepare()`                                                             |
| New key of an `allow` target                     | `LongFormAllowEntryNormalizer`, `AllowTarget`                                               | `AllowValidator`, `LayerPolicy`; saved form: below                                                                                                                                                                                                                           | `ArchitectureConfigurationFactoryTest`, `LayerPolicyTest`                                                           |
| Which template instances exist                   | `TupleExtractor`, `WitnessTally`                                                            | `TemplateEvidence`; `TemplateInstanceDiagnostic`; `InstanceRecords` replays it for snapshots                                                                                                                                                                                 | `LayerTemplateExpansionIntegrationTest`, `TupleExtractorTest`, `UndecidableMembershipTest`, `AssignmentCaptureTest` |
| Verdict on one dependency                        | `EdgeEvidenceTally`                                                                         | `EdgeEvidenceWalk` for what is judged at all; the `*Finding` class for text and identity                                                                                                                                                                                     | `EvidenceWalkTest`, `DeclaredBoundariesTest`                                                                        |
| Group cycles                                     | `EdgeEvidenceTally` for which edges count, `GroupCycle/Topology` for components             | `ExactAllowCycleValidator` refuses the same cycles on load, `PermissionRecords` repeats that check for a snapshot                                                                                                                                                            | `GroupCycleTest`, `ArchitectureConfigurationFactoryTest`, `AssignmentCaptureTest`                                   |
| Overlap and shadow exemptions                    | `LayerShadowing`, `PatternScope`                                                            | `DuplicatePatternRejector` must accept what the exemption accepts                                                                                                                                                                                                            | `LayerShadowingTest`, `RepeatedPatternShadowIntegrationTest`                                                        |
| New check of a declaration                       | `LayerDeclarationRule` for a finding, `LayerDeclarationValidator` for a configuration error | `ArchitectureChannels` with `PROJECT_SCOPED_CHANNELS`                                                                                                                                                                                                                        | the diagnostic's own test                                                                                           |
| New rule                                         | its folder, `*Rule.php`                                                                     | folder list in `ArchitectureConfigurator`, producer lists in `ArchitectureChannels`; for a rule that reads `LayerEvidence` also a gate in `LayerEvidenceCollector`, or it stays silent when selected alone                                                                   | its own test and a run with `--only-rule`                                                                           |
| `forbid_reach`                                   | `ForbiddenRoutes`, `RouteBoundaries`                                                        | search itself: `DependencyModel/Reach`, shared with snapshot queries                                                                                                                                                                                                         | `ForbiddenRoutesTest`, `ReachIndexTest`                                                                             |
| Entry points and unreached classes               | `EntryCriteria`, `Contract/Observation/EntryReach`                                          | the snapshot queries read `EntryReach` too                                                                                                                                                                                                                                   | `EntryReachTest`, `EntryCriteriaTest`                                                                               |
| `architecture:test-policy`                       | `EntryReader`, `CaseBuilder`, `HypotheticalPolicy`, `CaseComparison`                        | `Run/ArchitectureJudgement`, `PolicyTestCommand` in Console                                                                                                                                                                                                                  | `EntryReaderTest`, `PolicyTestAgainstCheckTest`                                                                     |

**Saved form**: update `AssignmentView`, `AssignmentRows`, both `AssignmentStream`
paths (`hydrate` reads stored answers; `decode` recomputes them), and
`Snapshot/Query/Diff/ViewPolicy`. Cover both in `AssignmentCaptureTest` and
`SnapshotDiffTest`. For new configuration keys run `composer configuration:schema`.

## Traps

- **A key left out of the saved form disappears without an error** in
  comparison and replay: `equivalentTo()` compares only what was projected.
- **Do not work out doubt from the order of layers.** Take `undecidedLayers()`,
  `contenders()`, `establishedMatches()` or `possibleOwners()`; each answers a
  different question.
- **Two dependency lists.** Class facts come from `getDeclarationDependencies()`,
  verdicts from `getAllDependencies()`. The second leaves out edges to PHP's own
  types except `extends`. Skip `describesNestedAnonymousClass` edges when reading
  facts about a class.
- **Never complete the accepted context factory** for a snapshot or comparison:
  a late lookup changes later answers. Bind a fresh one.
- **Preparation is gated by producer.** A producer missing from
  `HEAD_PRODUCERS` meets an unprepared policy when it is selected alone. The two
  Git comparison rules are left out on purpose. Check encapsulation on template
  entries before expansion; gate contract leaks consistently in Run, collection and reporting.
- **An identity key holds no text, line of configuration or path of a route.**
  Those change without the finding changing and would make baselines stale.
- Declare zones and directions in `qmx.architecture.yaml` → `architecture-parts`.
  Keep `ArchitecturePolicy` exact (`class(FQN)`).
