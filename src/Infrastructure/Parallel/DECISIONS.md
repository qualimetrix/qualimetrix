# Parallel decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**Workers are processes, not threads or forks, even when `ext-parallel` is
loaded.** Each worker starts with its own PHP settings, error log and output
streams. This lets qmx say why a worker died and keep the damage to one file.

**Unix worker sockets stay in a private directory under the chosen temporary
root.** PHP can silently truncate a long socket name, losing randomness and
leaving a socket behind on close. Refuse an overlong address before binding.
Moving to a shared root ignores the caller's choice; TCP would also expose
the listener to other local users.

**An explicit worker count is a promise.** If the first worker cannot start, a run
with an explicit count above one is refused, while automatic selection warns and
continues in one process. Falling back silently was rejected: the user would
believe in a parallel run. Creating the pool proves nothing, so a probe must
answer first; waiting for it can take ten seconds.

Two cases are not a broken promise. A run with too few files stays in one process
whatever the count. If a replacement worker cannot start later, the remaining
files are finished in one process with a warning, because results already exist.

**A dead worker costs its file, not the run.** The file is reported as failed and
the analysis as incomplete. While workers can be replaced, it is not tried again
in the main process: memory exhaustion there would end everything.

**A collector that cannot run in a worker refuses the run.** Skipping it was
rejected: a parallel run would measure less than a sequential one, with complete
coverage and a normal exit code.

**Parallel does not import Console.** Worker messages leave through its own small
port, and cleanup on memory exhaustion arrives as a closure. A general diagnostic
port in Core or Run was rejected, since only Parallel needs one.

**Cancellation covers the pool's entire lifetime.** Workers can start during
submission and replacement as well as the first probe. Killing the pool wakes
submitters before pending connections have unwound. Wait for those starts
before removing their IPC and log files. A periodic wake-up bounds the delay
if a signal queues cancellation just before a blocking poll.

**The code is not split into a coordinator side and a worker side.** The side of a
process is a role in the transport, not a subject: a change of the task or of the
notes touches both. Moving the worker classes, or adding a facade, only to lower
the coupling of the root namespace was rejected, because the same dependencies
would appear under another name. The coupling is accepted in the baseline. A split
needs a part that changes on its own.
