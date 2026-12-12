# Project instructions

Before changing code, read `README.md` and `docs/WORKLOG.md`, then inspect `git status` and the relevant diff. Treat the work log as the shared record of the current goal, accepted decisions, completed work, and next step across devices and assistants.

Preserve existing user changes. Do not silently replan, broaden scope, or reverse an accepted decision. If the work log is incomplete or conflicts with the code, stop before dependent changes and ask the user to resolve the specific uncertainty.

When a material decision is made, a milestone is completed, or the next step changes, update `docs/WORKLOG.md` in the same change set. Record decisions and their reasons, implementation status, verification performed and results, remaining risks, and one concrete next action. Mark inferred details as unconfirmed; never present guesses as user-approved decisions.

Keep credentials, `.env` values, personal data, and machine-specific state out of tracked files. Do not commit or push unless the user explicitly requests it.
