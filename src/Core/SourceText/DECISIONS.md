# Source text decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**Identity keeps every byte; display may repair.** PHP allows names that are not
valid UTF-8. Replacing bad bytes with one substitute character was rejected: two
different classes would share one identity. Identities therefore escape bad bytes
and a literal percent sign, so they can be decoded. Do not use a displayed name or
file as a key: a real `%FF` and an escaped byte can look the same.

**Prose escapes only the bad bytes.** Escaping percent signs as well would turn
"50%" into "50%25" whenever an unrelated name in the same text is broken.

**Hash input that is valid stays unchanged.** Invalid input gets a frame of its
own. Encoding everything the same way was rejected: it would change existing
identities for ordinary code.
