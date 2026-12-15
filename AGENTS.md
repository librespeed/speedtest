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
