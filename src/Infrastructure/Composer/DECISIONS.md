# Composer installation decisions

**Keep readable classmap matches and verify completeness separately.**
`GLOB_ERR` can still return a partial list when an inaccessible directory
precedes a literal suffix. Dropping every match would also lose real inputs.
Check the mask against accessible directory entries and keep uncertainty
local to the section that declared it.

**Keep installation and declaration observation tied to the same reader.**
Observation checks the installation inputs; Declaration/Observation checks
the autoload map across the read interval. Reciprocal references let both
verify the inputs used for resolution without reconstructing the installation.
