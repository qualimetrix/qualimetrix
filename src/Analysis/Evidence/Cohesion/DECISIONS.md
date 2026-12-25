# Cohesion decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Which edges the LCOM4 graph has

**An edge is a shared property or a call on the current object.** Such a call goes
through `$this`, `self`, `static`, the own class name or `$this::`, and names a
method literally. The own name counts because in an instance method PHP passes
`$this` on, as `self::` does. Calls written in closures count too. TCC and LCC
follow the same calls.

**Any other mention of an own method is a reference, not an edge.** Examples are a
callable array, a callable string, a reflection and a call on another object of the
class. A reference only keeps its target from being removed as an initialization
helper. Making every reference an edge was tried and rejected: one method that lists
route callbacks joined unrelated groups. A call on a second object does not share
the state of the first either.

**`$self = $this; $self->m()` is a reference as well.** Following the alias would
bring value flow into the graph, which it avoids for every other spelling. Accepted
cost: LCOM may be higher for a class that calls itself this way.

## Which methods are vertices

**The constructor and the destructor are not in the graph.** They touch most
properties, so they would join every group and hide the split. Names count after
trait composition: `boot as __construct` is a constructor, `__construct as init` is
an ordinary method.

**Private methods that only they reach leave with them.** Otherwise each
initialization step looks like a responsibility. Rejected: keeping the constructor's
call edges, which joins everything again; removing every method the constructor
calls, because public and protected ones have callers outside the class.

**Later behaviour is not initialization.** A method stays when a closure or a
callable kept for later names it, or when it hands state on itself: it touches a
property in a closure, binds one by reference or is a generator. A closure counts as
deferred even if it runs at once, as in `array_map`; telling the cases apart needs
the behaviour of the callee. A first-class callable that the pipe or an immediate
call runs is a direct call, because there the language decides.

**No helper leaves when the calls may be incomplete.** That is the case with an
unread trait or an own method named only dynamically. A wrong reference keeps a
vertex; a missed one removes real behaviour, so matching leans towards keeping.

**Accepted misses.** A helper is still taken for initialization when it is used only
through value flow, `parent::`, a callable string built by `sprintf()` or a
`getMethod()` lookup. Removing a helper can raise LCOM, when it was the only bridge
between two groups, or empty the graph. Neither is compensated.

**Uncalled methods that do nothing or only return constants share one vertex.**
They mostly answer an interface, such as `getName()`. One vertex each would
count metadata as responsibilities; dropping them would hide a real separate
group. One called by another method of the graph keeps its own vertex, because
the call is evidence of structure.

## What is published

**A class without graph methods has no `cohesion.lcom`, not zero.** Zero would read
as a measurement and enter the averages.

**The rule's `min_methods` counts graph vertices, not `size.method-count`.** The
size metric counts written methods other than accessors. It includes ones the
graph never sees and misses accessors and imported trait methods, so it cannot
tell whether the graph is large enough.

**Every composed metric declares that it needs the whole run,** even for a class
without traits. A trait outside the selected files can change the graph, and reach
is declared per producer, not per class. Accepted cost: a narrow run does not
compare these values with a whole-run baseline.
