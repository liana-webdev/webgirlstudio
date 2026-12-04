# The Engineering Canon — source map
Created 2026-11-29 | Sydney | v1

Status: PRIMARY SOURCE LINKS + SELECTED PAGE REVIEW, not an offline copy of the courses. Direct downloads from the working environment failed (network/DNS or binary fetch restrictions). No full course, commercial book or transcript has been imported. Original links below remain authoritative; check current versions before coding. Use alongside 03_ENGINEERING_PLAYBOOK.md and 04_AGENTS_TEMPLATE.md. Do not treat our notes as a vendor's exact wording.

## Priority 1 — core implementation

E01 — University of Helsinki, Full Stack Open
- Course: https://fullstackopen.com/en/
- Course source: https://github.com/fullstack-hy2020/fullstack-hy2020.github.io
- Reviewed: course overview and repository landing page. Individual lesson fetches for parts 4, 5, 9, 11 and 13 were unavailable in the web reader. Original archive pending.
- Coverage: modern React, Node REST services, databases, TypeScript and related development practices. Use the course navigation for the current lessons on testing, TypeScript, CI/CD and relational databases. Skip elementary sections unless a project reveals a gap. Consult license on the original course page before reuse, especially commercially.

E02 — Next.js Foundations, financial dashboard
- https://nextjs.org/learn/dashboard-app
- Reviewed: course introduction and feature overview; not all chapters. Relevant examples: protected dashboard, invoice creation/edit/delete, database-backed views, routing, forms, search, pagination and error handling.
- Use as a comparison/reference for Fortepiano, not as a requirement to switch from Vite to Next.js. The tutorial's hosting/database/auth choices do not automatically fit our stack.

E03 — Supabase React user management
- https://supabase.com/docs/guides/getting-started/tutorials/with-react
- https://supabase.com/docs/guides/database/postgres/row-level-security
- Reviewed: overview, client credential setup and RLS introduction. Provides auth, profile database and file storage example. User identity and authorization are different; private rows need actual database policies. Enable RLS explicitly on exposed tables created via SQL. Never expose service-role or other privileged keys in browser code. Test permissions using distinct real test identities, not only the admin.

E04 — Supabase development workflow
- https://supabase.com/docs/guides/getting-started/the-supabase-way-to-build
- https://supabase.com/docs/guides/local-development/database-migrations
- Reviewed: official progression guide (search result) and migration overview. Add database/auth/policies/storage/server functions only as justified. Maintain schema changes in version control and test locally before deploying. Private file policies are separate from application table policies. Integration secrets belong on the server. Before release review performance, backups and permissions. Reopen the current docs for actual commands.

E05 — OpenAI Codex practices and skills
- https://learn.chatgpt.com/guides/best-practices
- https://learn.chatgpt.com/docs/build-skills
- Reviewed: repository instructions, verification/review and skill structure. Keep repo-specific agent guidance concise and grounded in actual commands. Skills are reusable folders with instructions and optional resources/scripts. Add a skill after a workflow is repeated successfully, not before. Verify actual build/test results. Template in this collection is our own, not the official guide.

## Priority 2 — engineering principles and quality

E06 — Harvard CS50 Web Programming with Python and JavaScript
- https://cs50.harvard.edu/web/
- Reviewed course navigation; full lectures not downloaded. Prioritize SQL/models/migrations, testing/CI/CD and scalability/security. The Django examples are conceptual references rather than a requirement to change our application language.

E07 — MIT 6.005 Software Construction (Spring 2016)
- https://ocw.mit.edu/courses/6-005-software-construction-spring-2016/pages/readings/
- Official course download page: https://ocw.mit.edu/courses/6-005-software-construction-spring-2016/download/
- Direct official ZIP: https://ocw.mit.edu/courses/6-005-software-construction-spring-2016/6.005-spring-2016.zip
- Reviewed course listing and readings index. ZIP fetch unsuccessful. Use readings on specifications, testing, debugging, code review, abstraction and version control for transferable engineering judgment; language-specific older examples are not our production stack. Respect MIT's applicable license.

E08 — Playwright
- https://playwright.dev/docs/intro
- Reviewed navigation. Reference for browser-level acceptance tests, CI, traces, fixtures, accessibility and authentication testing. Start with the critical user journey; confirm actual install and test commands in repo.

E09 — Security
- https://portswigger.net/web-security/
- https://owasp.org/projects/ASVS
- https://asvs.owasp.org/
- Reviewed official landing pages. Use PortSwigger training in authorized labs for understanding web risks; OWASP ASVS as a versioned verification standard, not a certification claim. ASVS 5.0.0 is listed as stable at review. Official downloads available from ASVS website. Prioritize identity, authorization, input validation, secrets and private file access. Do not put real student data into test fixtures or training resources.

## Priority 3 — integrations and hosting, when needed

E10 — Stripe hosted checkout, subscriptions and webhooks
- https://docs.stripe.com/checkout/quickstart
- https://docs.stripe.com/billing/subscriptions/overview
- https://docs.stripe.com/webhooks
- https://docs.stripe.com/skills.md (linked in official docs; skill page itself not reviewed)
- Reviewed the three main pages, including duplicate-event guidance. Hosted checkout reduces custom payment UI; subscription states and payment events must be reconciled rather than assumed from redirect success. Verify webhook signatures, record processed event IDs and make handlers idempotent. Develop in test mode first. Do not add actual billing until user has approved scope and tested it.

E11 — Google Calendar API
- https://developers.google.com/workspace/calendar/api/quickstart/js
- Reviewed quickstart introduction. Demonstrates API calls with simplified auth intended for testing. Production integration needs an appropriate OAuth flow and scoped access. For Fortepiano start with read-only schedule access; decide source of truth and conflict rules before adding edits.

E12 — Hostinger Node.js app deployment
- https://www.hostinger.com/support/how-to-deploy-a-nodejs-website-in-hostinger/
- Reviewed plan requirements. Official article describes support on Business and Cloud plans; VPS configurations differ. Actual user plan and runtime support not verified. Keep existing hosting and sites unchanged until chosen architecture and deployment target are tested. A static React build and a server-rendered Next.js application have different requirements.

## Books — acquisition pending, not copied

E13 — John Ousterhout, A Philosophy of Software Design, 2nd edition. Official author extract: https://web.stanford.edu/~ouster/cgi-bin/aposd2ndEdExtract.pdf (copyright notice verified; full book not acquired). Use lawful edition for complexity, modularity and interface design.

E14 — Martin Kleppmann and Chris Riccomini, Designing Data-Intensive Applications, 2nd edition (O'Reilly, February 2026). https://www.oreilly.com/library/view/designing-data-intensive/9781098119058/ ; author's site https://dataintensive.net/ . Publisher listing/contents reviewed; full text not acquired. Use for data consistency, reliability and architectural trade-offs when justified. No need to purchase before building the first module.

## Retrieval workflow
1. Identify the application outcome and smallest releasable feature.
2. Open the relevant official source above; check installed framework versions and read the applicable API details rather than guessing.
3. Keep stable design decisions and tests in the repository. Update the Canon with reusable lessons only after observing a result.
4. Source acquisition statuses: links + selected excerpts reviewed (E01–E14 as described); complete courses, official ZIPs and books remain pending. This map does not replace them or establish human mastery.
