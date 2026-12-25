# Repository decisions

Rules in force for the whole repository, each with its reason and the
alternatives already rejected. How to keep this file and the ones beside the
modules: [module documentation](internal/MODULE_DOCS.md).

## Documentation

**Decisions live beside the code they govern and describe only the present.** A
numbered series of records was kept before. Records changed each other without
notice, so an old one still claimed to be in force; learning one rule could take
ten of them. A single text per module is rewritten in place, and Git keeps the
history. Dropping written reasons altogether was rejected: agents answer "why"
from code alone too, but read about twice as much to do it.

**Module documents stay short, and they do not promise faster search.** In trials
on two modules agents found the files to change equally well with long, short and
no module documents. A longer text costs upkeep and returns nothing measurable, so
add a line only for a mistake it prevents.
