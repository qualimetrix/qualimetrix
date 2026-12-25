# Project manifest decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**All consumers of one invocation share one reading of `composer.json`.** A
missing or broken file is remembered as well. Separate readers for the
configuration, the scope and the reports were rejected, as was a reset between
phases: they could see different contents and contradict each other in one
report. Do not add a fresh read to a formatter. The one deliberate second read
checks whether the installation behind a saved analysis has changed.

**A bad `autoload` entry is dropped alone, and its section is marked
incomplete.** Refusing the whole file was rejected, because the accepted paths
can still be analysed. Treating the remaining entries as the full project was
rejected too: checks for absent code would then accuse code that the dropped
entry declares. This module only records the damage; Run decides what may be
concluded from it.

**`autoload`, `autoload-dev` and the other fields are judged separately.** A
damaged development section does not spoil a run that leaves development code
out, and a wrong package name does not spoil any scope.
