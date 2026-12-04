# AGENTS.md — proposed repository template

This is a template to adapt to each repository before use. It is not installed in any repository yet. Replace placeholders with verified information; remove irrelevant rules. Source guidance: https://learn.chatgpt.com/guides/best-practices and the Engineering Canon playbook.

## Project context
- Purpose: [one sentence]
- Current stack and runtime: [verify package.json and deployment configuration]
- Layout: [actual paths]
- Key workflow: [one sentence]

## Work rules
- Inspect applicable repository instructions, existing code, dependencies and tests before modifying. Keep changes small and limited to the request. Do not rebuild working systems unnecessarily.
- If requirements are ambiguous in ways that affect data, security, billing or architecture, resolve them first. Write brief acceptance criteria before implementation.
- Preserve existing production data and functionality. Never deploy, run destructive migrations, send communications, make live payments or expose data without appropriate authorization.
- Use synthetic test records. No secrets or real student/customer data in code, commits, test fixtures or logs. Keep privileged keys server-side. Enforce access control in server/database, not solely UI. Review private file access.
- Verify official documentation for version-sensitive APIs. Prefer deterministic business logic; use AI only for appropriate tasks.
- For schema changes, version migrations and test both valid and unauthorized requests. For integration events, use signature verification and idempotency where relevant.
- Keep reusable business logic testable. Handle empty/loading/error states and validation. Avoid needless libraries and refactors.

## Actual project commands (fill from repo)
- Install: [verified command]
- Local start: [verified command]
- Lint: [verified command or unavailable]
- Typecheck: [verified command or unavailable]
- Test: [verified command or unavailable]
- Build: [verified command]
- Database migration/test: [verified command if applicable]

## Before handing back work
Run applicable checks, review the diff, and report exact command outcomes. Do not claim unrun tests passed. Explain what changed, how to verify it, limitations and any necessary owner decisions. Update README or decision records only as needed. Do not silently change the architecture or add paid dependencies.
