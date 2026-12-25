# Security decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**A lowercase dotted value is treated as a configuration key, not a secret,** unless a
hyphenated segment contains a digit (`sk-live.abc123-def456`). A
secret phrase written that way is missed; this is accepted, because keys such as
`auth.password.reset` are far more common. Rejected:

- exempting every dotted value: it would hide secrets with capitals;
- judging one for a digit or a hyphen alone: each is ordinary in keys.

**A value that names a PHP function is reported like any other.** Asking the running PHP
for its functions would tie the verdict to the host. A fixed list or any snake-case word
would also free weak passwords such as `system` and `super_secret_123`. An intended alias
map carries a reasoned `@qmx-ignore`.
