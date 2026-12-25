# Test working directories

Run focused PHPUnit commands with paths relative to the launch directory.
`tests/bootstrap.php` creates a
`QMX_TEST_PROCESS_ROOT` per parent. Providers resolve paths before the
extension enters `<root>/cwd`; keep providers free of writes. Use
`RunsFromRepositoryRoot` for repository configuration or select a fixture
directory explicitly for relative paths. Restore cwd in class hooks.

Keep the execution window clean. Only `declared-residue.tsv` exceptions
apply there; remove stale entries after checking the union of successful
suites. Shard launch directories allow no residue. Keep bootstrap and
extensions enabled for validation. Only the parent cleans the process root.
Use separate subdirectories for new concerns. For XDG cache isolation use
`<root>/xdg-cache` mode `0700`, setting `XDG_CACHE_HOME` via `putenv()`,
`$_ENV` and `$_SERVER`. Create disposable Git repositories for product tests;
governance needs readable checkout Git data.
