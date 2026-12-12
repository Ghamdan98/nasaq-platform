# Project handoff

This file is the version-controlled handoff for continuing work across devices and assistants. Keep it current as decisions and milestones change. Read it together with `AGENTS.md` before editing.

## Current goal

The current uncommitted code changes implement deletion of accounting journal drafts. This description is inferred from the working-tree diff; the exact user-approved acceptance criteria and broader roadmap were not available when this handoff was prepared.

## Current checkpoint

- Branch: `main`.
- Before this handoff, the working tree contained six modified files related to accounting journal draft deletion.
- Backend adds a `DELETE /api/accounting/journal-entries/{entryId}` action. The current implementation allows draft deletion, writes an audit event, removes entry lines and status history, and blocks deletion when the entry is not a draft or has specified ledger, reversal, or opening-balance links.
- Frontend adds the delete API call and a confirmation action for draft entries.
- A feature test was added for deletion, audit retention, repeat deletion, and protecting a posted entry.
- Branding defaults in `config/system.php` were also changed to accounting-system text; confirm this is intended and in scope.
- No verification of these changes is recorded here. Do not assume the added test has passed.

## Decisions visible in the implementation (not confirmed as user-approved)

- Only drafts are intended to be deletable; entries in other workflow states are protected.
- Deletion retains audit history and is presented in the UI as irreversible.
- Accounting branding defaults are changed from HR settlement branding to accounting branding.

These points are observations from the current diff, not a recovered record of prior conversation. Confirm or amend them with the user before treating them as accepted requirements.

## Next action

Ask the user to confirm the intended acceptance criteria for deleting journal drafts and whether the branding change belongs in this task. Then review the current diff against those criteria, complete any requested changes, and report verification results accurately.

## Continuation rule

Do not re-derive the product plan from code alone. Preserve confirmed decisions here as they are clarified. When a decision changes, record the new decision and why, instead of silently replacing the earlier one.
