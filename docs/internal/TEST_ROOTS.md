# Repository controls and test roots

Group `governance/` controls by the subject they guard. Register each flat
group separately in `phpunit.xml.dist` (`Governance`). For fixtures
add the `.gitignore` negation and `phpstan.neon` exclusion explicitly.

`--testsuite Functional` includes `tests/Infrastructure/Console/Functional`.
`--testsuite Infrastructure` excludes that directory. Run
`vendor/bin/phpunit tests/Infrastructure` for all Infrastructure tests.

When adding or moving a test root, recheck this list against the tree.
Search by path, name, hardcoded artifact counts and literal commands.
A green aggregate can miss an unregistered root or ship its files.

- Register development namespaces in `composer.json` `autoload-dev.psr-4`
  and the pending `dev-imports` layer in `qmx.architecture.yaml`. Verify
  `architecture.pending-layer-matched` on a production reference. Keep
  `pending: true` and remove the reference. This also applies to
  prefixes outside `Qualimetrix`. Check PHPStan `paths`,
  `.php-cs-fixer.dist.php`, PHPUnit suite directories and `.githooks/pre-commit`.
  Verify discovery: empty directories can pass locally and disappear in Git.
- Update `SUITES` in `scripts/phpunit-aggregate.py` and its copy in
  `scripts/phpunit-aggregate/tests/test_phpunit_aggregate.py`.
- In `governance/TestSuiteHygiene/`, register tooling inputs in
  `ToolingTestRoots::OWNERS`. Check `RegisteredDirectoriesReachTrackedFilesTest`
  for suite placement and justify any unscanned directory there.
  `TestArtifactsHaveOwnersTest` covers fixtures and support files;
  `HistoricalTestPathsTest` protects paths from earlier migrations.
  A root without a test-shaped name needs explicit suite coverage.
- For product tests check the `default` owner, exactly one level segment
  and the subject path against `TestPathsNameTheirSubjectTest`. Preserve
  the exception ceilings. Check `TestFilesAreExecutedTest` and compare
  PHPUnit's expanded case IDs before and after a move.
- Check `ScratchPathsCarryRealEntropyTest::ROOTS` and other independent
  root lists. Include all configured roots and required inputs in isolated
  project copy lists; verify the intended refusal.
- Audit `.dockerignore` and `scripts/init-environment.sh`. Each directory
  key in `ToolingTestRoots::OWNERS` needs its own final matching exclusion.
