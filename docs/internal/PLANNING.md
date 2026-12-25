# Planning

Where a plan lives and how it moves from draft to closure.

## Choose the home

- One delivery with no stages: keep the plan in the conversation and put its
  goal, decisions and checks in the pull request description.
- Several separately delivered stages, or work that outlives the session:
  publish the approved plan as GitHub issues.
- An existing issue already tracks the problem: put the plan in its body. Do
  not open a second issue for the same mechanism.
- Never commit plans, drafts, review reports or measurement logs.

## Draft and review

1. Record the base commit the plan was measured against.
2. Write the draft in a temporary directory outside the repository, one file
   for the overview and one per stage. Review it there.
3. Publish only after the review findings are applied.

## Publish

Issues are public. Apply rule 10 of the [agent guide](../../AGENTS.md) to every
body and comment: describe private corpora generically. The leak scan does not
read issues, so check the text by hand before publishing.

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

## Execute and revise

- Before starting a stage, read the parent and the stage, and recheck their
  premises against current `main`.
- When a decision, contract or order changes, rewrite the affected section of
  the issue body and search the other stages for the replaced statement. Use
  comments for progress and evidence only; a plan change left in a comment is
  not part of the plan.
- Close a stage from its pull request with `Closes #<stage>`.

## Close

1. Move non-obvious decisions to an ADR using the [ADR guide](../adr/README.md).
2. Open a separate issue for each remaining obligation and index it under
   "Open Work" in the [roadmap](PRODUCT_ROADMAP.md).
3. Close the parent issue.
