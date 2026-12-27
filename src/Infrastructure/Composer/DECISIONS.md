# Composer installation decisions

**Keep installation and declaration observation tied to the same reader.**
Observation checks the installation inputs; Declaration/Observation checks
the autoload map across the read interval. Reciprocal references let both
verify the inputs used for resolution without reconstructing the installation.
