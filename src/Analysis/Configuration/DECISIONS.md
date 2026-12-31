# Configuration decisions

**Keep the shared schema vocabulary.** Root and Loader exchange import
definitions; Document and Schema share resolved values. Duplicating key
spelling or merge policy to remove these cycles risks inconsistent reads.

## Merging layers

**Keep project policy by origin.** CLI presets precede project imports.
Taking the document just before CLI options would still include their changes.

**Each node declares how it merges, and one engine applies it.** Independent
section readers gave `~`, `{}` and lists different meanings. Add new policies
to the engine. Owners fold only values the engine cannot type, such as
architecture criteria.

**`~` means "not written" and `{}` changes nothing.** The layer below decides.
Neither resets nor deletes: a second meaning would make an ordinary empty value
unsafe to write. An empty list is different: it replaces a replaceable list and adds
nothing to an accumulated one.

**Only opted-in named records accept `false` as removal.** This keeps an
ordinary boolean unambiguous. Record the writer separately: deleting the
last entry leaves no map to carry its history. A single `fail_on` word
replaces its whole map; accumulated entries cannot be removed.

**A shorthand is expanded in the layer that wrote it, before the merge.** A file's
`warning` over a preset's `threshold` then keeps the preset's `error`. Dropping the
lower shorthand was rejected: the half nobody rewrote fell to a built-in default
that no layer had asked for.

**Every layer is judged, also where a higher one overrides it.** Judging only
the winner was rejected: a preset's broken value would appear on the day the
file stops overriding it. A relation between values that different layers may
write is judged only after the merge.

## Keys

**The loader passes keys on as written; the engine recognises them by declaration.**
Folding keys while loading was rejected. The loader cannot tell a schema key from a
name the author chose, so it damaged layer and channel names, and the original
spelling cannot be restored.

## Refusals

**One refusal type serves all modules, and it lives here, not in Core.** Its fields
are configuration vocabulary: key position, accepted spellings, source. Being
imported by many modules does not make it neutral. An exception per module was
rejected because every command then has to list them all.

**One refusal carries every independent mistake found in the same step.** It is one
exception with a list of further ones, so a `catch` clause names one type. Passing a
collector into each judgement was rejected: each would have to return something for
a refused value.

**A node with a refused part has no value, so nothing judges the rest of it.**
Otherwise a list that lost an item would be called too short. The price is
accepted: some mistakes appear only on the next run. Reading files, the import
graph, an owner's judgement of one value and most checks after the merge still
stop at the first refusal.

**What a value that matches nothing does depends on what the user loses.** If
they would get less analysis or a smaller report than they asked for, or if the
accepted names are known before the analysis, the value is refused. If the miss
can only leave extra findings, it is an ordinary warning. If the result is the
same as with a match, it is silent.

## Imports and presets

**Import order is a C3 linearization.** A file is above everything it imports, and a
later entry is above an earlier one. A shared base is placed once. Rejected:

- placing a repeated file again, because the later copy silently undoes an override;
- refusing repeats, because two parts could not share a base;
- a topological sort with a tie-break, because a file could then mean one thing
  alone and another when imported.

The price is that some graphs are refused although an order exists.

**The matches of one selector have no order among themselves until their imports or
other entries require one; then byte order decides the rest.** Treating byte order
as a written order was rejected: it could refuse a set in which one file imports
another. Accepted limit: the importer of a file that uses a selector sees the chosen
order as fixed, so a solvable graph can be refused there.

**An import selector that matches no file is silent, but the directory it starts
in must exist.** It serves optional files; a warning would repeat on every run
without them.

**Only `imports` entries resolve against the file that writes them.** Every other
path keeps the working directory as its base, so a block can move into an imported
file unchanged.

**A file given to `--preset` may not import.** It is undecided whether two
presets that import one base share its place.

## Committed `qmx.dist.yaml`

**A local file wins alone, and an unused dist file is reported.** Merging it
implicitly was rejected: it would be a layer that no file names and the local file
could not opt out. Staying silent was rejected: the local run would differ from CI
unnoticed. A file chosen by `--config`, or a dist file given as a preset, is a
deliberate choice and gets no warning.

**`qmx.yaml.dist` is not discovered.** The ending hides the YAML type from
editors, and an imported file must end in `.yaml` or `.yml`.

## Editor schema

**The schema may accept more than the engine, never less.** It judges the form
of one file; meaning depends on other layers or on the owner's code. A false
error would mark a working file as broken. Accepted limit: scalars that YAML
parsers type differently, such as `0755` or dates, are outside this promise.

**It is generated from the declarations and ships with the package and each release,
not on the website.** A schema written by hand would drift. The website can be
redeployed between releases, so its copy might match none. The file carries no
version and no `$id`, so it changes only when a declaration does.
