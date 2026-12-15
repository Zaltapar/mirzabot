# Project instructions

## Release rule (mandatory)

After new commits are merged to `main` (PR merge), create a GitHub Release for the merge commit before considering the work done:

- Tag the release with the next version following existing tag/`version` conventions (feature = minor bump, fix = patch bump, breaking = major bump). Bump the `version` file in the tagged commit so the tag and the file agree — prior releases (e.g. `v1.11.0`) did exactly this, and runtime/install code reads `version`.
- Write a suitable human-readable release description: what changed, notable behavior/config/migration/deploy notes, and links to the PR(s)/commits. Do not leave a merged feature unreleased or ship a bare auto-generated tag with no description.
- Verify the release workflows succeed and the release assets are attached.
