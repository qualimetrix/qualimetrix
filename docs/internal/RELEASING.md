# Releasing

The tag starts the release and the documentation deploy, so it goes last, on a
commit already in `main`. Pushing a tag succeeds even when `main` rejects the
commit; a release would then be built from code that was never merged.

1. Create `release/vX.Y.Z` from fresh `origin/main`.
2. In `CHANGELOG.md`, rename `## [Unreleased]` to `## [X.Y.Z] - YYYY-MM-DD`, add
   an empty `## [Unreleased]` section above it and update the comparison links at
   the bottom of the file. Set the same version in the `uses:` lines of
   `manual/ci-cd/github-actions.md` and `manual/getting-started/quick-start.md`
   and their translations.
3. Commit `chore: release vX.Y.Z`, open a pull request into `main` and merge it
   after CI passes.
4. Fetch `main`, wait for its CI to pass on the merge commit and tag exactly that
   commit with an annotated tag:

   ```bash
   git fetch origin main
   git merge-base --is-ancestor <merge-commit> origin/main && git tag -a vX.Y.Z -m "Release vX.Y.Z" <merge-commit>
   git push origin vX.Y.Z
   ```

5. Watch the runs on the tag until they pass. `.github/workflows/release.yml`
   creates the GitHub Release with the version's CHANGELOG section, install
   commands and a compare link, then attaches the phar and the editor schema.
   `.github/workflows/docs.yml` publishes the website.
6. Check that the release page has its notes and both files, and that the archive
   GitHub makes of the tag contains `action.yml`.
