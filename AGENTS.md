# Agent guidance

LibreSpeed's core mission is a lightweight, self-hosted internet speed test.
Keep changes focused on that mission and the task at hand.

- Make the smallest surgical change that fully solves the problem. Avoid
  unrelated refactoring, unnecessary abstractions, and low-value features.
- Keep commits small and cohesive; do not bundle unrelated changes.
- Review your diff before finishing. Check for unintended changes, regressions,
  unnecessary complexity, and opportunities to reduce the change.
- Validate the behavior you changed with focused tests or checks. Follow existing
  project conventions and update directly affected documentation.

See [DEVELOPMENT.md](DEVELOPMENT.md) for development setup and project structure.

## Preparing a release

- Search the repository for the previous release number before editing, then
  update the LibreSpeed version in `doc.md`, `speedtest.js`, `package.json`, and
  both root version fields in `package-lock.json`.
- Update the Helm chart's `appVersion`, default image tag, and image examples
  in `charts/librespeed/Chart.yaml`, `values.yaml`, and `README.md`. Keep the
  chart's own version and `helm-v*` tag in sync when publishing a chart update.
- Check the diff and remaining references to the previous version before
  tagging. Publish the release Docker images before publishing a chart that
  defaults to those images.
