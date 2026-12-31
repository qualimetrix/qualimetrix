# Infrastructure Parallel

Parallel execution adapters own worker configuration and runtime transport.
The `api` view exposes direct members of `Parallel\Contract` to permitted
modules. DI references are listed separately in `wiring`.

`Bootstrap/` holds `WorkerSettings`, `WorkerComposition`, `WorkerBootstrap` and
`WorkerFatalNotes`. They describe the worker's services, rebuild a processor
and capture failures in that process. The parent owns requests, task
construction and interpretation of failure notes. Deploy the coordinator
and workers together: the serialized composition includes its class name.

`ParallelConfigurationResolver` declares the `parallel.workers` section and
reads its resolved scalar. Every layer that writes it must supply an integer
of at least zero, even when another layer overrides it. The section and the
resolved reader share the same range validator. The worker memory limit
remains a Console runtime concern, not Parallel configuration.
`ParallelConfiguration::workerCountRefusal()` owns that integer grammar;
its constructor rejects a negative programmatic count with
`InvalidArgumentException`. The schema keeps authored provenance when
refusing the same count through a pure `IntegerJudgement` declaration.

**Worker count.** With no configured count, `StrategySelector` validates
CPU detection for both modes and keeps declaration collection in-process.
This avoids retaining deserialized file results in the coordinator. Explicit
counts still apply to both modes. An in-process memory fatal ends the run;
only a separate worker can isolate that failure to one file.

`WorkerCountDetector` reads `NUMBER_OF_PROCESSORS` only on
Windows, accepting a positive decimal integer within PHP's integer range and
refusing another authored value. On Linux it takes the smaller of the CPU
stanza count and `Cpus_allowed_list`. It then caps that count by the smallest
cgroup quota from the process's own group to its mount root, for both v2
`cpu.max` and v1 `cpu.cfs_quota_us`/`cpu.cfs_period_us`. A readable v2 file is
authoritative, including an unlimited or malformed value; it never falls back
to v1 behind that answer. An unavailable namespace path uses the mount root.
`CgroupLocation` owns the mounted group ancestry, and `CgroupCpuQuota` owns the
inherited whole-CPU limit; both are private Parallel implementation types.
No quota means no cap. The detector accepts a filesystem root, OS family and
environment values so tests do not mutate process-global environment. Native
shell probes run only without a planted root; unavailable `shell_exec` skips
them, leaving the documented fallback of four processors when no probe answers.

**The worker's parser.** `WorkerComposition` constructs the traversal
participant with a fresh syntax adapter from `DocumentedTypeSyntaxFactory`.
The participant resets lexical state before each file. `WorkerBootstrap` asks
[`WorkerParserFactory`](../Ast/WorkerParserFactory.php) for it rather than
assembling it. The assembly is the same subject as the container's
`FileParserFactory`, and keeping it there is what keeps the cache vocabulary out
of this namespace.

**What a task carries.** A worker process has no container, so
`FileProcessingTask` carries by name what the container registered —
`WorkerComposition`: collectors, derived collectors, the traversal participant
and the rules — beside the per-file path, the cache directory, the Cohesion
configuration current at task creation, and the memory limit. It also carries
the registered `RuleOptionDocumentFormsInterface` service instance through PHP
serialization. Main DI and worker inline validators therefore use the same
Finding interpretation; workers import only its public interface. The task
factory builds `WorkerSettings` for each task and probe. Both pass the settings
to `WorkerBootstrap::getFileProcessor()`. `WorkerSettings::cacheKey()` uses the
project root, cache directory, `WorkerComposition`, document forms and LCOM
configuration. The file path, source request and memory limit stay outside the key.
`WorkerComposition` validates its own collector and traversal class names
before startup; bootstrap applies the same checks when rebuilding a processor.

**Source requests.** Call `StrategySelector::select($root, $mode)` without
the former version map. For version matching or source observation, supply
Run's optional resolver as the third argument to `execute()`. At dispatch
`AmphpParallelStrategy` passes the original `getPathname()` and the judged
relative path to that resolver. Run looks up the slot by original name and
the version by published path. The strategy forwards the request through
the callable surface of `ExecutionStrategyInterface`; the task factory and
task declare the native parameter type. Only the per-file `SourceRequest`
crosses IPC. It replaces the version argument to `FileProcessingTaskFactory::create()`,
`FileProcessingTask` and `process()`. Files with no demand use `null`.

The coordinator retains the submitted request to recover its slot on task
failure. The resolver stays local to the invocation. Startup and partial
fallback use Run's one-argument callback, which resolves the same request
even when pending files are reindexed. Run verifies versions and observations
on receipt. Probes, worker settings and cached processors remain independent
of these requests.

**Worker startup.** `WorkerRequest` keeps the accepted count and whether it was
explicitly requested. Before collecting files, `WorkerPool` runs a
`WorkerProbeTask` through the same serialized configuration as real tasks.
Only process workers are supported; `ext-parallel` threads and forks are not
alternative transports.
`WorkerRequest` owns the shared ten-second startup and diagnostic-drain bound.
`AmphpParallelStrategy` checks process capability and probes the current
worker pool before submitting file tasks. Explicit requests refuse startup
failure; automatic requests warn and collect in-process.
`WorkerContextFactory` gives process startup that deadline and
returns a `WorkerStartFailure` with the request and native cause when it cannot
connect. `WorkerPhpFailure` carries a worker's private PHP fatal diagnostic back
through IPC so the failed file retains its actual cause.
Process startup maps every descriptor the coordinator holds onto `/dev/null`
at the same number in the worker, so a descriptor inherited at or above the
open-files soft limit makes `proc_open()` fail. Before the first start,
`WorkerContextFactory` raises the soft limit to the highest open
descriptor plus one, within the hard limit, for the rest of the run; workers
inherit the raised limit. When the hard limit is too low, the factory refuses
with the descriptor and both limits instead of attempting a start.

**Memory limit.** A worker is a separate process that starts under `php.ini`,
and the coordinator's `ini_set()` does not cross the process boundary.
`FileProcessingTaskFactory` puts the coordinator's `memory_limit` on every
task and `FileProcessingTask` applies it before processing. `WorkerContextFactory`
starts only PHP processes, keeps a private PHP error log per process, and
captures stdout and stderr through `WorkerNotes`. `WorkerContext` reads that
log when IPC fails: PHP records a fatal before its shutdown callback runs, and
on Linux that callback may never run before the context is closed. The failed
file retains the PHP diagnostic and worker limit; a missing diagnostic falls
back to the bounded shutdown-note drain and then a generic cause. `WorkerPool`
re-submits a task the dead worker refused before starting it and routes pool
crash notices to the log instead of stdout. The private log is removed when
the pool closes. Cleanup reads the literal startup directory and checks only
each entry name; temporary-parent metacharacters do not select sibling trees.
DI supplies Console's exhaustion registration as a closure,
so coordinator memory exhaustion also removes the private startup directory
without a Parallel-to-Console dependency. Once the failed context's streams
reach EOF, a missing shutdown note returns immediately; SIGKILL cannot emit one.
`WorkerNotes` sends child diagnostics through the Parallel-owned
`WorkerDiagnosticsInterface`; Console's run-bound `ErrorStream` implements this
one-method port. Its separate stdout and stderr readers decode nonce-bearing
PHP notes only on stderr; other lines remain visible as worker diagnostics.
`WorkerFatalNotes` owns the worker's nonce, active-file state,
error handler and shutdown note. Console retains only the coordinator's memory
refusal, keeping dependencies in the Console-to-Parallel direction.

`WorkerIpc` owns one `SocketIpcHub` per pool. On Unix the socket lives in
its own private directory under the configured temporary root. The full
pathname must fit before binding: 107 bytes on Linux, 103 elsewhere, including
15 bytes for the private directory and socket. Windows uses IPv4 loopback.
The startup logs have a separate lifetime and directory.

An unavailable local IPC socket or startup-log directory is a worker startup
failure. An explicit worker count is refused with its native cause; automatic
selection warns once and collects in-process. A partially opened IPC hub is
closed when its startup-log directory cannot be created.

If a replacement worker fails to start during collection, the strategy keeps
completed results, including ordinary file failures, at their input positions.
It warns once and processes only missing positions in order, followed by the
unsubmitted tail. Run receives one result per input for progress and registration.
Each submitted slot retains its expected relative path. A response for another
path aborts collection before registration, even during startup recovery:
swapping two valid responses can change which trait consumers survive a retry.

**Interruption.** `Amp\CancelledException` bypasses per-file error recovery.
The pool kills pending workers on cancellation instead of awaiting graceful
shutdown, so an interrupted coordinator does not wait for another file result.
`AmphpParallelStrategy` receives a cooperative cancellation scope through DI.
`WorkerPool` observes its token and waits for `WorkerContextFactory` to finish
pending starts before closing IPC. Any sequential remainder runs outside the
scope and the `collection.workers` span.
Console installs its optional pcntl guard for every claimed run, including
stdout reports. With ext-pcntl and exclusive SIGINT/SIGTERM ownership, signal
interruption removes claimed staged outputs and parallel-worker startup files.
Without that guard, direct process termination can leave those temporary paths
for manual cleanup. The Docker image includes pcntl so its PID 1 handles SIGTERM.

**Collector marker.** A registered collector that does not implement
`ParallelSafeCollectorInterface` is refused, like a collector class that does not
exist. Skipping it instead made `--workers=N` measure less than `--workers=0`
with nothing said anywhere a caller looks: the metrics were absent, the rules
reading them reported nothing, coverage stayed complete and the exit code stayed
normal.

The selector obtains the accepted cache directory through the Cache-owned
`CacheOpener`, including sequential selection. Workers use the supplied directory
directly and do not open or sweep the coordinator cache.
