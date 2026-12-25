# Repository decisions

Rules in force for the whole repository, each with its reason and the
alternatives already rejected. How to keep this file and the ones beside the
modules: [module documentation](internal/MODULE_DOCS.md).

## Documentation

**Decisions live beside the code they govern and describe only the present.** A
numbered series of records was kept before. Records changed each other without
notice, so an old one still claimed to be in force; learning one rule could take
up to ten of them. A single text per module is rewritten in place, and Git keeps the
history. Dropping written reasons altogether was rejected: in a trial, agents
answered "why" from the code too, but read about twice as much as with the short
documents.

**Module documents stay short, and they do not promise faster search.** In trials
on two modules agents found about the same share of the files to change with long
and with short documents, and on the one module tried without any the share was
similar. The longer text showed no benefit and costs upkeep, so add a line only for
a mistake it prevents.
