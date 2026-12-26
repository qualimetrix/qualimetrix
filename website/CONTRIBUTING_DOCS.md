# Website Documentation Guide

This document defines the structure and style rules for the texts in `manual/` and for the website that publishes them.

- `manual/` holds `llms.txt` and every page except the home page and the changelog, in English and Russian. It does not depend on the site generator.
- `website/` holds the theme, the navigation, the home page and the changelog link. Each directory of `manual/` is linked into `website/docs/`; edit the files in `manual/`. A new directory there needs its own link.

Besides CommonMark and tables, the texts use only these extensions: `{#id}` on headings and links, an `<a id="…"></a>` line, `!!!` and `???` callouts, `===` tabs and the [markers for page copies](#skip-markers).

---

## Bilingual Policy

All documentation pages exist in two versions:

- English: `page.md`
- Russian: `page.ru.md`

Both versions must be updated simultaneously. Content parity is required.

---

## Rule Pages (`manual/rules/`)

### Page Structure

Each rule group page (e.g., `rules/complexity.md`, `rules/design.md`) follows this structure:

```
# {Group Name} Rules

{1-3 sentence introduction explaining what this group of rules checks and why it matters.}

---

## {Rule Name}

**Rule ID:** `group.rule-name`

**Judged metric:** `group.metric-key`   <!-- only where the rule reads its number from the metric catalog -->

### What it measures

{Clear explanation of the metric/check. Use analogies and plain language.
For metrics with a formula, show the formula here.}

### Thresholds

{Table with Value/Severity/Meaning columns.
Include all configurable options if there are 3 or fewer (besides enabled).
For rules with multiple levels (method/class/namespace), use separate sub-tables.}

### Example

{10-30 lines of PHP code demonstrating the problem.
Show the BAD code, not the solution. Add inline comments showing the metric count.}

### How to fix

{Concrete refactoring steps with short code examples of the GOOD approach.}

### Implementation notes                     <!-- optional -->

{Include this section when:
- The algorithm differs from the industry standard
- Users comparing values with other tools would see discrepancies
- The formula or scope needs clarification (e.g., callable-level vs class-level)

Content: which variant/algorithm is used, how it differs, why the choice was made.}

### Configuration

{Always show YAML first, then CLI:}

    ```yaml
    # qmx.yaml
    rules:
      group.rule-name:
        warning: 10
        error: 20
    ```

    ```bash
    bin/qmx check src/ --rule-opt="group.rule-name:warning=10"
    ```
```

### Code Smell Rules Exception

Code smell rules use a simplified structure (no thresholds, no formula):

```
## {Rule Name}

**Rule ID:** `code-smell.rule-name`
**Severity:** {Warning|Error}

### What it measures
### Example
### How to fix
```

Shared configuration section goes at the bottom of the page.

---

## LLM Documentation (`llms.txt` and page copies)

An agent reads one short index and then only the pages it needs:

- **`llms.txt`** is the index: a hand-written static file in `manual/`. An agent starts here and must learn from it alone everything the tool can do and which page to open. Give each capability one line; leave options and edge cases to the page.
- **Page copies** are plain markdown versions of the English pages, served under their source paths (`https://qualimetrix.dev/rules/architecture/cycles.md`). `hooks/publish_llm_pages.py` writes them during `mkdocs build` with `scripts/publish-manual-pages.php`, so the build needs PHP and `composer install`.

There is no single file with the whole documentation: it exceeds 100,000 tokens and displaces the agent's task from its context.

| New or changed in the product                 | Update in `llms.txt`                                                                    |
| --------------------------------------------- | --------------------------------------------------------------------------------------- |
| Something a user can now do                   | "What you can do": task, command or key, page                                           |
| Rule                                          | "Rules": ID and what it finds, in a few words; mark *off* if it does not run by default |
| Architecture key or rule                      | the "Architecture checks" table; a rule also goes to "Rules"                            |
| Query of saved analyses                       | "Commands", and "What you can do" for a new kind of question                            |
| Command, format, preset, root key, inline tag | its list in "Commands"                                                                  |

`LlmsIndexRegisteredSurfaceTest` refuses a missing rule, command, format, preset, root key, architecture key or inline tag. `LlmsIndexSynopsisTest` compares the arguments in "Commands" and the long options on `vendor/bin/qmx` lines of code blocks with the command definitions. A missing task, a wrong description and an option in a table, prose or comment are for you to notice.

When you add a page to the nav, link its copy from `llms.txt`. The build warns, and fails under `--strict`, when:

- a page in the nav has no link in `llms.txt`;
- `llms.txt` links to a qualimetrix.dev address that is not a page copy, or names one outside a complete link;
- a page links to a markdown file outside the nav, or a relative link leaves the documentation;
- a code block is never closed, or a link is written in another form than `[text](address "title"){ #id }`, or a comment takes more than one line;
- the anchors that PHP computes for a page differ from those on the built page, for example after `##Heading` without a space;
- the markers described below are unbalanced, nested or share a line with text.

Only the home page and `changelog.md` have no copy (`HTML_ONLY_PAGES` in `scripts/manual-publication/PageCopies.php`). Fenced code is copied as written, and markers inside it are not executed.

### Single-source-of-truth principle

For LLM consumption, every fact should live in **one canonical place**. Other pages reference rather than duplicate:

| Topic                                                | Canonical page                     |
| ---------------------------------------------------- | ---------------------------------- |
| Rule warning/error threshold values                  | `reference/default-thresholds.md`  |
| YAML configuration schema (all keys, types, effects) | `getting-started/configuration.md` |
| CLI flag reference                                   | `usage/cli-options.md`             |
| `@qmx-ignore` / `@qmx-threshold` suppression syntax  | `usage/baseline.md`                |
| GitHub Actions reference                             | `ci-cd/github-actions.md`          |
| Health score formulas                                | `reference/health-scores.md`       |
| Metric keys: meaning and levels                      | `reference/metrics.md`             |
| Remediation time estimate per rule                   | `reference/remediation-time.md`    |

The thresholds of a rule are the one exception: its own page repeats them. When another fact appears in a non-canonical location, wrap it with skip markers so it only renders on the website and is stripped from the page copy.

### Addresses for `qmx man`

The command prints the English pages by address: a catalog and a name. A heading gets one from a comment directly below it, and may have several:

```markdown
## Cyclomatic Complexity
<!-- man: rule complexity.ccn -->
```

The entry is the text up to the next heading of the same or a higher level. An entry inside another one is listed there, not printed. The first heading of a page always has an address. Russian pages have none.

A command line option needs no address: `qmx man --fail-on` finds the heading that names it in a code span, or else the table rows whose first cell holds options only. Describe every new option in one of these ways.

| Catalog   | Names                                                                                                                                                            |
| --------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `rule`    | every rule, rule group and finding code                                                                                                                          |
| `metric`  | every published metric key that has no entry in `rule`                                                                                                           |
| `config`  | every root key of `qmx.yaml`, every direct key of `architecture`, and the keys of a layer, a permission and a view; `NAME` stands for a name the project chooses |
| `command` | every command                                                                                                                                                    |
| `format`  | every output format                                                                                                                                              |
| `guide`   | anything else a reader may ask for: a page, a concept, an inline tag                                                                                             |

`ManualAddressesTest` refuses a registered name without an address, an address of the first four catalogs that names nothing registered, and a printed command that opens nothing.

### Related entries

An entry may end with links to what else helps the reader, on both languages:

```markdown
**See also:**

- [`complexity.cognitive`](#cognitive-complexity) — how hard the code is to read, not how many paths it has
```

Give two to four links, each with the reason to follow it, and only where there is one: a neighbour easily confused with the entry, or the tool for the next step. The Russian label is `**См. также:**`. The website shows links and `qmx man` prints commands, so write a link, never a command. A link must not lead into a part left out by skip markers. Put the block last in the text of the entry, before the entries inside it and outside skip markers: `qmx man` prints everything below the label even in an excerpt.

### Skip markers

Two markers control per-section visibility in the page copies. Both are HTML comments — invisible on the rendered website.

**`<!-- llms:skip-begin --> ... <!-- llms:skip-end -->`** — content rendered on the website but stripped from the page copy. Use for tutorial prose, screenshots, duplicate examples, large JSON example blobs, CI variations and "Read more →" cross-links. Keep canonical configuration examples, commands, limitations and interpretation rules visible. Fix guidance stays visible when it depends on the tool (which key to change, which command to run) and is skipped when it is general refactoring advice.

```markdown
<!-- llms:skip-begin -->
### Example

```php
// ... code example
```

### How to fix

- Extract methods...
<!-- llms:skip-end -->
```

**`<!-- llms-only ... -->`** — single multi-line HTML comment whose body is hidden from the rendered website (MkDocs renders nothing for an HTML comment) but extracted into the page copy. Use when you need a compact, agent-friendly version of a section that the human page renders verbosely.

```markdown
<!-- llms:skip-begin -->
[Verbose table for humans, 30 lines]
<!-- llms:skip-end -->

<!-- llms-only
Compact list for agents. See [Default Thresholds](../reference/default-thresholds.md) for values.
- `complexity.ccn`, `complexity.cognitive`, ...
-->
```

> **Important — single comment:** the opener `<!-- llms-only` and the closer `-->` must enclose the body inside a **single** HTML comment. Do **not** split it into two markers (`<!-- llms:only-begin --> ... <!-- llms:only-end -->`) — MkDocs treats those as two separate comments and the markdown between them renders on the website.

> **Important — no `-->` inside the body:** the body must not contain `-->`, in code either. Browsers and the renderer both terminate the comment at the first `-->`. If you need to mention the closing sequence, escape it (e.g. `--&gt;`). The site build names every block that does not pair up.

> **Important — no nesting:** skip and only blocks cannot be nested, and the build refuses a marker inside a block. A compact body has no headings or ids either: the website would not have their anchors. Place them sequentially instead.

### What to skip in rule pages

- `### Example` — illustrations of the problem
- `### How to fix` — general refactoring walkthroughs
- Educational page intros and analogies ("Think of complexity like…")
- "Read more →" cross-links

### What to keep in rule pages

- `### What it measures` — without it an agent sees a rule ID and no meaning
- `### Thresholds` — `qmx man` prints one rule at a time, so its limits have to be there
- `### Implementation notes` — the page is the canonical home of these nuances
- Rule ID (e.g., `**Rule ID:** complexity.ccn`)
- Judged metric, where the rule declares one (e.g., `**Judged metric:** complexity.ccn`) — the rule ID and the metric key are separate names in separate vocabularies, and this line is the only place the pair is written down for a reader. Take the keys from `bin/qmx rules`, never from the spelling of the rule ID. RU pages use `**Судимая метрика:**` / `**Судимые метрики:**`
- `### Configuration` — YAML/CLI option syntax and non-default options (`exclude_data_classes`, `min_afferent`, `max_warning`, `threshold` shorthand, etc.) — these are canonical here, not in `reference/default-thresholds.md`.

    Take the rule's **option set** from `bin/qmx rules`: accepted root options,
    declared level lines and the shared framework-option footer are independent
    of the dedicated CLI alias list. Reassemble the set at the depth you document;
    do not treat a level slot name or an alias as a root option.

    A real unknown-option refusal is an independent cross-check at that depth:

    ```bash
    bin/qmx check <path> --rule-opt='<rule>:zzNotAnOption=1'
    ```

    It exits 3 and names the admitted keys. For a declared level, address that
    level explicitly. Write YAML keys in `snake_case`; declared kebab and camel
    spellings also work, so mixed examples can drift unnoticed. The listing does
    not prove effective-band validation: it does not build/conclude rule options.

When adding a new rule page, mirror the skip-marker placement from existing pages. Both EN and RU versions must have identical markers.

---

## Admonitions

Use MkDocs Material admonitions sparingly and consistently:

| Type          | When to use                                                            |
| ------------- | ---------------------------------------------------------------------- |
| `!!! note`    | Methodology nuances, scope clarifications, comparison with other tools |
| `!!! warning` | Inverted logic, counterintuitive behavior                              |
| `!!! tip`     | Practical advice, common false positive workarounds                    |

Place admonitions immediately after the section they relate to, not grouped at the end.
On Russian pages, give each admonition a Russian title. An explicitly empty
title (`""`) is allowed when the admonition needs no visible heading.

---

## Writing Style

- **Tone:** Conversational but precise. Explain concepts with analogies ("Think of it like...").
- **Formulas:** Show them when the metric uses one. Use plain text notation: `MI = 171 - 5.2 x ln(V) - 0.23 x CCN - 16.2 x ln(LOC)`.
- **Examples:** Show real-world scenarios, not toy code. Use domain names like `OrderService`, `UserRepository`.
- **Thresholds:** Always explain what the numbers mean in practice, not just the values.
- **Cross-references:** Link to related rules when they share metrics (e.g., WMC references CCN).

---

## When to Update Documentation

### Website documentation

| Change type                 | Pages to update                                                                          |
| --------------------------- | ---------------------------------------------------------------------------------------- |
| Rule added/changed/removed  | `rules/{group}.md` + `reference/default-thresholds.md` + `reference/remediation-time.md` |
| Metric key added/removed    | `reference/metrics.md`                                                                   |
| Remediation minutes changed | `reference/remediation-time.md`                                                          |
| Metric algorithm changed    | `rules/{group}.md` (Implementation notes section)                                        |
| CLI option added/changed    | `usage/cli-options.md`                                                                   |
| Output format added/changed | `usage/output-formats.md`                                                                |
| Baseline behavior changed   | `usage/baseline.md`                                                                      |
| Git integration changed     | `usage/git-integration.md`                                                               |
| Configuration option added  | `getting-started/configuration.md` + `usage/cli-options.md`                              |
| Editor schema hosting/scope | `getting-started/configuration.md` (Editor support section)                              |
| CI/CD integration changed   | `ci-cd/`                                                                                 |
| Default thresholds changed  | `reference/default-thresholds.md` + `rules/{group}.md`                                   |

### Internal documentation

A module that has its own `AGENTS.md` has no README. Update its documents only as
[Module documentation](../docs/internal/MODULE_DOCS.md) says.

| Change type                            | Files to update                                                                                                                                                             |
| -------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Rule added/changed/removed             | Owning `src/Analysis/Evidence/{Capability}/README.md` + `rules/{group}.md` + `CLAUDE.md` (feature list)                                                                     |
| Metric collector added/changed         | Owning `src/Analysis/Evidence/{Capability}/README.md` + `rules/{group}.md`                                                                                                  |
| CLI alias added for a rule             | `src/Analysis/Configuration/README.md` (CLI aliases table)                                                                                                                  |
| Pipeline phase changed                 | `src/Analysis/README.md` + `docs/ARCHITECTURE.md` + `CLAUDE.md`                                                                                                             |
| DI registration mechanism changed      | [Registering components](../src/Infrastructure/DependencyInjection/README.md#registering-components) + `docs/ARCHITECTURE.md`                                               |
| Formatter added/changed                | `src/Reporting/README.md`                                                                                                                                                   |
| Configuration pipeline stage added     | `src/Analysis/Configuration/README.md`                                                                                                                                      |
| Baseline/suppression mechanism changed | [`src/Analysis/Policy/Baseline/AGENTS.md`](../src/Analysis/Policy/Baseline/AGENTS.md) and [`src/Analysis/Policy/Inline/README.md`](../src/Analysis/Policy/Inline/README.md) |

**Note:** `DocumentationRuleSurfaceTest` automatically validates rule names in `reference/default-thresholds.md`,
CLI aliases in `src/Analysis/Configuration/README.md`, and YAML examples in `README.md` against source code.
If you add a rule or CLI alias, the test will catch missing documentation.
