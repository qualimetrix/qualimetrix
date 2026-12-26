# Qualimetrix Product Vision

**Updated:** 2026-12-25

What the product is for, whom it serves and what it promises. This is the target state; the work is in
GitHub issues, its order in milestones, and [Planning](PLANNING.md#select) says how a feature is selected.

## Purpose

**Qualimetrix explores and controls the architecture of PHP projects.**

- **Exploration** recovers the structure of a system from its code, shows where it looks weak and what
  causes that.
- **Control** shows whether a change breaks declared boundaries or worsens what is measured, and can stop it.

The two feed each other. Exploration shows which boundaries are worth declaring and what a refactoring
achieved. Control keeps the result, and a question worth asking regularly can become a check.

It sees structure, not meaning: dependencies, complexity, cohesion. It can show that two modules are tangled
together, but not that the domain was divided wrongly. That conclusion belongs to the architect and the agent.

AI agents have made code cheap to write. Understanding the combined result is still expensive: ten agents
can each do their task well and together tangle modules that were meant to be independent. The architect
needs to see that result without reading every line. An agent needs facts about the structure that are slow
or unreliable to collect by reading files, and an independent check of its own change.

## Whom It Serves

**The architect benefits; the agent operates.** The architect is whoever answers for the structure of the
code, and acts mostly through agents.

| User          | What Qualimetrix gives                                                                    |
| ------------- | ----------------------------------------------------------------------------------------- |
| **Architect** | A view of dependencies, complexity and cohesion, how they change, and a way to set limits |
| **Agent**     | Exact, compact facts about the structure and about its own change                         |
| **CI**        | A verdict that does not depend on what the author of the change claims                    |

A developer working by hand gets the same. The command line and machine formats are designed for the
agent first, visual reports for the architect.

## Exploration

It starts from modules and the links between them and goes down to the classes and lines that explain them.
It answers questions such as:

- Where do the boundaries between modules really run, and do they match the intended ones?
- What ties two parts of the system together, and what stands in the way of separating them?
- Who depends on this class or module, and by what path?
- Which places look weakest, and what makes them so?
- Did a refactoring reduce coupling or only move it?
- What would change if this class moved or this link were removed?
- What changes together although nothing in the code links it?

The first run is useful without configuration: before exploring a system nobody knows what to declare.
Facts about code, metrics and dependencies can be combined to answer a question that no ready-made command
foresaw.

## Control

- **Declared boundaries:** layers, permitted and forbidden dependencies. A breach is a fact.
- **Measurements:** complexity, coupling, cohesion, size, duplication, code smells and the like. They are
  signs of weakness, not proof of it: a class with many dependents may be a good abstraction.
- **Accepted state:** the project records the problems it already has, and control reports what is new or
  worse. A legacy project can start without fixing everything first.

## What the Product Promises

1. **Findings can be trusted.** Metrics follow their published definitions, and default limits are
   calibrated on real projects. A heuristic would rather stay silent than be wrong.

2. **A conclusion shows its grounds.** It gives enough evidence to be checked in the code, and says whether
   it rests on a declared boundary, a limit set by the project or a default of the tool.

3. **The tool says what it does not know.** Code outside the declared boundaries, unread files, truncated
   output and links that static analysis cannot see are not passed over in silence. A failure of the tool
   never looks like a failure of the code, or like success.

4. **Better and worse are claimed only from comparable data.** A problem that vanished because less was
   analysed is not reported as fixed.

5. **It is clear why a finding disappeared.** Either the code was corrected, or the control was loosened: a
   limit raised, a finding suppressed, a boundary moved, a problem accepted. The second never looks like the
   first.

6. **A verdict is reproducible.** The same code, configuration, accepted state and tool version give the
   same result on any machine, without a service, an account or a network.

7. **One analysis stands behind every output.** The terminal, JSON, the visual report and CI show the same
   facts.

8. **Every answer leads to the next step.** An overview leads to the weak place, a finding to its cause, a
   refusal to the corrected command. Answers are short by default and use names that can be passed to the next
   command.

9. **A check fits after every edit.** It is fast enough to be part of the work, not a nightly report.

## What It Is Not

| Not                                      | Because                                                                       |
| ---------------------------------------- | ----------------------------------------------------------------------------- |
| A judge of good architecture             | It sees the structure of the code, not the domain, the business or the plans  |
| An auto-fixer                            | It never edits code; Rector does mechanical changes                           |
| A type checker or formatter              | PHPStan and Psalm check types; PHP-CS-Fixer and PHPCS check style             |
| A full security scanner                  | It matches patterns and does not track tainted data                           |
| A test-coverage tool or runtime profiler | It reads source code and never runs it                                        |
| A hosted service or management dashboard | The product is a local CLI, project files and CI. A local report file is fine |

## How We Know It Works

- An architect finds a structural problem nobody knew about, explains it by concrete dependencies, confirms
  the correction and sets a control that catches its return.
- An agent can explain the structure of an unfamiliar project from the tool's answers.
- An agent gets from a finding to a verified correction on its own.
- All of this holds on the author's own projects in daily work with agents.
