# File target decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Who can change a target

**A symbolic link is trusted for the directory that holds it, not for its owner.**
Whoever can write to that directory can put a link there, and the owner of the
link does not show who put it there. The sticky bit does not help: it protects
existing entries from replacement, not a free name from being taken.

**Group write counts as exposure unless the group is proven private.** The proof
needs a complete list of members; an unsupported platform, an unknown name service
or a failed listing counts as no proof. Trusting a group because it is the user's
primary one was rejected, since other users may belong to it. The proof lives in
Core because static callers need the same answer and cannot receive an
Infrastructure adapter.

**Exposure is refused for links and for streams such as a FIFO, and only recorded
for a regular file or a new name.** The caller decides whether to warn. Refusing
every exposed directory would reject ordinary shared directories.

**The process owner is the effective user ID, never the owner of the script.**
Without the POSIX extension it is read from an empty temporary file that is
removed at once. This file is the one exception to judging a target without
creating anything.

## Writing

**A regular file is not truncated until the opened file is known to be the judged
one.** Otherwise a file swapped in at the last moment is destroyed before the
refusal. A complete document goes to a private sibling first and replaces the old
file by rename. Other hard links to the old file therefore keep the old bytes;
this is intended.

**A name that must be new is published with a hard link, with no fallback.** A
rename would silently overwrite a file that appeared meanwhile, and checking first
leaves a gap. The price is a refusal on filesystems without hard links.

**The sibling for a replacement is created private; `chmod` afterwards is not enough.** Between the
two calls another user could open it and keep a readable descriptor.

**A publication attempt has three outcomes, and an uncertain one is not a
failure.** The state is `pending`, `attempting` or `committed`. An error during
later checks or cleanup does not undo a committed name, so callers report it
beside the published file and do not write again.

**Unknown temporary files next to a user's target are left alone.** An interrupted
writer can leave them, even as a second link to a published file, and neither
their age nor a lock proves that the writer has stopped. Only the cache, which owns
its directories, removes old ones by age.

## Accepted limits

Do not add partial cures for these; each needs support PHP or the platform does
not give.

- Only mode bits are judged. macOS access lists are not read, and network
  filesystems may behave differently.
- A user with write access can place a hard link to another file.
- A path component can be swapped between inspection and use. In particular, a
  process of the same user can replace a FIFO before it is opened, and the new
  file is truncated before the identity check refuses it.
- A duplicate opened through `php://fd` may be inherited by a child process; PHP
  does not keep the close-on-exec flag there.
