# Project instructions for GitHub Copilot

Before working, read the repository `AGENTS.md`, `README.md`, `docs/WORKLOG.md`, `docs/CURRENT_TASK.md`, `docs/DEVELOPMENT_STATUS.md`, and `docs/PROJECT_OVERVIEW.md`, plus documentation for the relevant module. Inspect Git status, relevant diffs, and the actual implementation before making changes.

- Treat handoff documents as context, not as a substitute for code inspection. Preserve existing changes and recorded decisions; ask about a specific uncertainty if it blocks the requested work.
- The target product is accounting focused, but the source also contains existing HR and settlement modules. Do not remove them without an explicit decision.
- Follow behavior through the API, service, database, and tests. A UI alone does not establish that a workflow is complete.
- Preserve accounting rules, company context, authorization, and audit history. Do not change accounting policy without appropriate validation.
- Do not run migrations or seeders against a non-test database. Keep `.env` content, secrets, and personal data out of tracked files.
- Update the work log when decisions, milestones, or next steps change. Keep project status, task, testing, decision, and issue records accurate without overwriting unrelated history.
- Do not commit or push unless explicitly requested.
