# Repository controls and test roots

Group `governance/` controls by the subject they guard. Register each flat
group separately in `phpunit.xml.dist` (`Governance`) and `testSuitePrefixTable()`
in `scripts/generate-modular-architecture-test-inventory.php`. For fixtures
add the `.gitignore` negation and `phpstan.neon` exclusion explicitly.
Check `\dirname(__DIR__, 2)` resolves to the repository: a wrong depth
can silently pass an assertion over an empty population.

When adding or moving a test root, recheck this list against the tree.
Search by path, name, hardcoded artifact counts and literal commands.
A green aggregate can miss an unregistered root or ship its files.

- Register development namespaces in `composer.json` `autoload-dev.psr-4`;
  only those roots get the production import ban. Check PHPStan `paths`,
  `.php-cs-fixer.dist.php`, PHPUnit suite directories and `.githooks/pre-commit`.
  Verify discovery: empty directories can pass locally and disappear in Git.
- Update `SUITES` in `scripts/phpunit-aggregate.py` and its copy in
  `scripts/phpunit-aggregate/tests/test_phpunit_aggregate.py`.
- Check the test inventory generator's `inventoryScanScope()`,
  `testSuitePrefixTable()`, `currentSuite()`, `classifyOwner()`,
  `dispositionFor()` and `targetPath()`. Justify every
  `NON_SCANNED_TEST_DIRECTORIES` exception. A root without a test-shaped
  name needs explicit suite coverage; discovery can miss it entirely.
- Check `ScratchPathsCarryRealEntropyTest::ROOTS` and other independent
  root lists. Include all configured roots and generator inputs in isolated
  project copy lists (`createIsolatedProject()`); verify the intended refusal.
- Audit `.dockerignore` and `scripts/init-environment.sh`. Each directory
  key in `TOOLING_TEST_ROOT_OWNERS` needs its own final matching exclusion.
