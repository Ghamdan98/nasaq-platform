# Project instructions

## Before work

- Read `README.md`, `docs/WORKLOG.md`, `docs/CURRENT_TASK.md`, `docs/DEVELOPMENT_STATUS.md`, and `docs/PROJECT_OVERVIEW.md`. Read the relevant module documentation before changing that module.
- Treat the work log and project status documents as handoff context, not a substitute for inspecting the current code.
- Inspect `git status`, the relevant diffs, and actual implementation before deciding on changes.
- Preserve existing user changes. Do not silently replan, broaden scope, reverse an accepted decision, or attribute pre-existing changes to the current task.
- If project records conflict in a way that blocks the requested work, pause before dependent changes and ask about the specific uncertainty. Label inferences as unconfirmed.

## Implementation

- Preserve the existing architecture unless a documented reason supports a change.
- Explain and validate accounting rule changes with the appropriate owner or specialist; do not invent accounting policy.
- Do not remove existing functionality because its name or current product identity differs from the target.
- Do not modify a production database or real data, or run migrations or seeders against them.
- For broad changes, split work into small tasks, add tests for new behavior, and run relevant checks safely. Do not claim completion without checking the required workflow.
- Keep credentials, `.env` values, personal data, and machine-specific state out of tracked files.
- Do not commit, push, or perform destructive or irreversible actions without explicit authorization.

## Handoff records

- Update `docs/WORKLOG.md` in the same change set when a material decision, milestone, or next step changes. Record the reason, implementation status, verification and results, remaining risks, and one concrete next action.
- After a task, update `docs/DEVELOPMENT_STATUS.md`, `docs/CURRENT_TASK.md`, and `docs/TESTING.md`; record decisions in `docs/DECISIONS.md` and issues in `docs/KNOWN_ISSUES.md` as applicable. Do not overwrite unrelated or unconfirmed project history.
- GitHub Copilot also reads `.github/copilot-instructions.md`. `CLAUDE.md` points to this file.
