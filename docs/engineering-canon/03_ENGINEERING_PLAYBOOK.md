# Engineering Canon — build and ship playbook
Created 2026-11-29 | v1 | Our proposed working standards, not a downloaded course

Use with 02_ENGINEERING_SOURCE_MAP.md. This is a first-pass synthesis and application to Fortepiano/WGS, not a claim of fully studying the original courses. The implementation choices below are proposals; verify against repository and current vendor documentation before adopting them.

## Our goal
Build a small dependable workflow that actually replaces work, then expand. No full portal rebuild, new framework, paid tool or deployment simply because a tutorial uses one. Keep existing public websites separate. Inspect existing repository first; preserve existing code and data unless the owner explicitly approves migration or replacement.

## Start each feature with a short contract
- Who uses it and what task does it replace?
- What is the single successful end-to-end flow? Which failures must be handled?
- What information is needed? Where does it live, who can read/write it, and what must never leave the system?
- What is explicitly out of scope? What is the acceptance test?
- What current repository and runtime will host it? Verify available commands and version constraints.

## Default architecture decision (adapt to actual project)
Use a straightforward React/TypeScript frontend and a relational database when persistent data is needed. Existing Vite/React/Supabase experience makes that a reasonable candidate, not a mandatory stack. Keep a one-user local tool local if it genuinely needs no remote persistence. A server-rendered app, Edge Function or another backend is warranted only when server credentials or runtime behavior require it. Evaluate deployment compatibility before choosing the framework. Prefer conventional deterministic functions for money, validation, authorization and scheduling; AI may draft content but cannot silently make consequential decisions.

## Build in vertical slices
1. Inspect repository, document current state and baseline test/build. Work in a branch or isolated new project with owner approval. No production change.
2. Specify and implement one complete user flow using synthetic fixtures. Keep domain logic independent from UI and database where practical.
3. Add persistence if needed: schema with constraints, clear record ownership, migration, development seed data. Avoid parallel data sources unless necessary.
4. Add auth and server/database authorization before real private data. Establish a role/permission matrix. Test denial paths (wrong owner, logged out, wrong teacher) alongside success paths. Review file storage policies independently.
5. Test the critical path locally: unit tests for domain logic, integration tests for persistence/authorization, browser smoke test for the user flow. Include invalid inputs, error state and retry. Test on mobile as relevant.
6. Review diff, dependency changes and secret exposure. Run real lint/typecheck/test/build commands that exist. Do not claim a pass if unavailable or not executed. Prepare a rollback plan and confirm environment variables and hosting compatibility.
7. Deploy to staging when requested, verify with synthetic data, and obtain approval before production changes. Verify backup/restore and monitoring appropriate to the application. Record actual outcome, remaining risks, and what to improve next.

## Fortepiano starting module: term plan generator
Proposed MVP: administrator inputs synthetic student profile, exam pathway, selected repertoire, term duration, lesson cadence, objectives and milestones; app generates editable term plan preview and PDF export. Start with manual input and a reusable template. Keep all fields editable; never invent a child's level, repertoire, attendance or exam requirement. Support real printed A4 layout. Do not store private student records or publish public share URLs until security design is approved. If local-only, no external AI calls with student data. Acceptance: one dummy plan can be created, edited, validated and exported as a legible PDF; invalid/missing required fields are clear; no real student data is transmitted during testing. Measure time to prepare a plan before/after with comparable work. No payment, teacher login or calendar sync in v1.

Next candidates, only after the first works: invoice generator (integer cents, explicit fee rules, approval, protected links); teacher progress reporting (assigned students only, shared structured records); read-only schedule integration; payments in test mode; later consolidate proven modules. Confirm GST, invoicing rules, actual pricing and employment arrangements with authoritative business records rather than assumptions.

## Non-negotiable privacy and reliability
- No credentials, access tokens, actual customer/student records or private PDFs in Git, prompts, test fixtures or public URLs. Use environment configuration; never expose privileged keys client-side.
- Authorization is tested at the server/database boundary, not simulated by hiding navigation. Default deny, least privilege. Test direct API calls with distinct users.
- Private document links need access checks or carefully scoped short-lived tokens; consider revocation and expiry. A random path alone is not sufficient.
- For payment integration verify webhook signatures, prevent duplicate processing, reconcile payments to actual records, and never trust a redirect alone. No live transactions in development.
- For calendar integration decide timezone, recurrence, cancellations, source of truth, least required scopes, duplicate handling and conflict policy. Begin read-only and do not edit calendars without authorization.
- Do not introduce infrastructure without a user need. Maintain a short ADR (decision, why, alternative, downside), a README and current test commands. Use small changes, avoid unrelated refactors.

## Definition of done
A working increment, reproducible instructions, tested success and failure paths, documented known limitations, no exposed secrets, and a concrete verification result. An attractive screenshot or generated code is not evidence of a working feature. Report change, test commands and outcomes, what still needs approval, and next smallest step. Update 01_CANON_PROGRESS.md only with actual results.

## Source basis
See E01–E12 in 02_ENGINEERING_SOURCE_MAP.md for original course and documentation links. The security and delivery standards above are our practical recommendations; they do not constitute a formal security audit or full source reproduction.
