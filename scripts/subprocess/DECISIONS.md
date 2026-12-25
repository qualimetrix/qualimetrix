# Subprocess decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**`ChildProcess` only runs a command and captures its output.** It has no timeout
and does not stop descendants. Its callers run commands that end by themselves,
and a deadline would need rules for signals, open pipes and cleanup that none of
them would use. The finding gate and the pseudo-terminal runner of the console
tests keep their own loops: the first supervises whole process groups, the second
reads a terminal, which signals its end differently from a pipe. Give supervision
a home of its own when another caller needs it; do not add it here.

**Symfony Process was rejected for the scripts.** It reads both streams correctly, but several
scripts run without `vendor/`, and one way to start a process must work for them
too.

**Production code does not use this module.** It lives outside `src/` and is not
shipped. Production code that captures both streams reads through Symfony
Process or amphp, which drain both. A direct `proc_open` in `src/` keeps one
output pipe, reads it to the end and sends the other descriptors to a file;
`shell_exec` hands over no live stream. "One pipe is safe" is not the rule: a
single pipe into the process can block as well.

**Tests and the finding gate switch off Git's automatic maintenance through the
environment.** Git can start it in the background after a commit, where it still
writes while a test deletes its repository. Environment variables reach every
descendant and leave the configuration of the repository unchanged.
