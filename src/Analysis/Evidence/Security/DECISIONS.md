# Security decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**A lowercase dotted value is treated as a configuration key, not a secret.** A
secret phrase written that way is missed; this is accepted, because keys such as
`auth.password.reset` are far more common. Exempting every dotted value was
rejected because it would hide secrets with capitals.
