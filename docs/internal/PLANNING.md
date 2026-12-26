# Planning

How work is selected, where a plan lives and how it moves from draft to closure.

## Select

Before proposing a feature, read the [vision](PRODUCT_VISION.md) and the ideas
[already rejected](../DECISIONS.md#product), and answer in the issue, or in the
plan when there is no issue:

- **For exploration:** which question does it answer that is expensive or
  unreliable to answer today? How can the user check the answer, and what does an
  incomplete one cost?
- **For control:** which breach or worsening does it catch, and how reliably? What
  does a false positive cost? How could an agent game or silence it, and who would
  notice?
- **For both:** is it needed on the author's own projects more than the work it
  delays?

If there is no good answer, do not plan the feature. If it conflicts with the
vision, stop: the owner decides whether the vision changes first. Do not justify
a feature by replacing another tool or by a user who does not exist yet. Make a
single result trustworthy before building comparisons on it, and correct an
analysis before adding a new way to show it.

Milestones hold the planned work; the milestone description gives the order. An
issue without a milestone is not planned: state in its body when to take it up.

## Choose the home

Take the first case that applies:

1. An issue already tracks the problem: put the plan in its body. For staged
   work it becomes the parent. Do not open a second issue for the same mechanism.
2. Several separately delivered stages, or work that outlives the session:
   publish the approved plan as GitHub issues.
3. Otherwise keep the plan in the conversation and put its goal, decisions and
   checks in the pull request description.

Never commit plans, drafts, review reports or one-off measurement logs.

## Draft and review

1. Record the base commit the plan was measured against.
2. Write the draft in a temporary directory outside the repository, one file
   for the overview and one per stage. Review it there.
3. Publish only after the review findings are applied.

## Publish

Issues, comments and pull request descriptions are public. Apply rule 10 of the
[agent guide](../../AGENTS.md) to each: describe private corpora generically.
Before publishing, run `bash scripts/check-private-leaks.sh --message <file>` on
every text. It checks private names only, and passes with a notice when no term
list is configured. Check home paths and project inventories by hand, and names
too when it reports the name check as skipped.

- **Parent issue:** goal, scope, base commit, decisions shared by the stages,
  stage order with dependencies, common definition of done.
- **Sub-issue per stage** that can be delivered and verified on its own. It
  must be executable from its own body plus the parent. Include its contracts,
  affected consumers, checks and definition of done.
- **Checklist inside the stage** for smaller steps. Do not open issues for them.
- For large enumerations publish the conclusion, the command that reproduces it
  and the counts instead of the full table.

Link each stage to the parent as a native sub-issue, not only as text:
`gh issue create --parent <parent>` or `gh issue edit <stage> --parent <parent>`.
Put the parent in its milestone.

## Execute and revise

- Before starting a stage, read the parent and the stage, and recheck their
  premises against current `main`.
- When a decision, contract or order changes, rewrite the affected section of
  the issue body and search the other stages for the replaced statement. Use
  comments for progress and evidence only; a plan change left in a comment is
  not part of the plan.
- Close a stage with `Closes #<stage>` in the pull request that targets `main`.
  GitHub ignores the keyword elsewhere, so for stages merged into an integration
  branch list them in the integration pull request, repeating the keyword before
  every number.

## Close

1. Record non-obvious decisions with the module that owns the rule, as
   [Module documentation](MODULE_DOCS.md) says.
2. Open a separate issue for each remaining obligation.
3. Close the parent issue and drop it from the order in the milestone description.
