# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project aims to
follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### HOUSING_4_RAAJJE — vertical slices R1–R9 (test-first)

- **R1 Identity & portal profiles** — identity registry (shared owner/client
  document uniqueness), hardened workspace profiles, structured client
  preferences (BR-15: no sex/DOB in criteria).
- **R2 Property foundation** — registrations (ST-01), approved properties,
  units, ownerships (multi-owner), management agreements, media, reference
  sequences; workspace anchors + composite branch FKs groundwork (R2-D1).
- **R3 Listings & availability** — publication lifecycle (ST-02), three-state
  availability lockdown, writer-exclusive rules, search surface with
  search-visibility rules.
- **R4–R5 Acquisition & viewings** — inquiries, matchmaker (preference-driven
  runs), rental applications with BR-32 duration / BR-33 caps, application
  review; viewings (ST-04) with BR-42 escort window, BR-44 feedback minimum,
  anonymised owner insights (UD-17 threshold).
- **R6 Leases** — ST-05 lifecycle, BR-52 four-eyes approval, BR-54
  duplicate-signature prevention via partial unique, immutable contract
  versions with SHA-256 document integrity, dual-signature evidence.
- **R7 Finance** — rent schedules on the activation seam, append-only payments
  with external-reference dedup, two-sided allocations, deposit dual-ledger,
  agreement-driven management fees (U5), monthly owner payouts with four-eyes.
- **R8 Maintenance & communication** — ST-07 triage lifecycle with BR-82
  visibility, four-eyes cost approval, mediated context threads (BR-84),
  delivery-logged notifications (BR-85), renewal-reminder scheduler
  (BR-85 windows, R8-D8).
- **R9 Validation** — integrated walkthrough (R1→R8 invariants), integrity
  sweep suites (anchor coverage, FK action matrix, partial uniques, orphans,
  index sanity), docs status pass, deviation closure R9-D1..D3.

### Fixed

- **G-0 (D-5)** — `AppSetting::current()` cache staleness on incrementally
  migrated environments: `CACHE_VERSION`-stamped payload + per-key presence
  validation; stale entries are re-forgotten and reloaded; legitimate nulls
  preserved. Regression suites added.
- **PostgreSQL 17 remediation (D-6)** — anchor migration
  `2026_06_11_000150` ordering fix (PG 42830 / Docker restart-loop), idempotent
  legacy `100100`, dual-engine partial unique indexes (PG 42883),
  `ProfileBackfillValidator` `havingRaw` (PG 42703), Pulse cache wiring.
- Live `migrate:fresh --seed` verified on disposable PostgreSQL 17.5
  (2026-12-19) — evidence in `docs/updates/`.

### Added

- **Decision governance (D-3)** — authoritative decision register
  (`docs/decisions/DECISIONS.md`: UD/U/D series consolidated), execution
  records in `docs/updates/` (repository reconciliation D-2, G-0 + PostgreSQL
  remediation, remediation test coverage map, PostgreSQL 17 verification).
- Dangling `IMPLEMENTATION-ROADMAP` references repointed to the superseding
  authoritative documents; `.kilo/plans` implementation notes relocated to
  `docs/updates/`.
- W-series delivery (W0 governance, W1 PostgreSQL verification chain,
  W2 branch authorization `BranchAccess`, W3 backend HTTP surfaces) — see the
  patch summaries for per-task scope.

## [1.0.1] - 2026-05-31

Repository polish for the public template — no application code changes.

### Added
- README badges (CI, latest release, license, PHP, Laravel), a screenshot gallery,
  and a **Use this template** quick-start section.
- App screenshots under `docs/screenshots/` (welcome, dashboard, admin, system).
- Community-health files: `CONTRIBUTING.md`, `SECURITY.md`, `CODE_OF_CONDUCT.md`,
  issue forms, and a pull-request template.
- Dependabot configuration for Composer, npm, and GitHub Actions (weekly).
- This changelog.

## [1.0.0] - 2026-05-31

Initial public release — a production-shaped, fully Dockerized starter kit.

### Added
- Laravel 13 · PHP 8.5 · Inertia v3 + Vue 3 + TypeScript, with PostgreSQL 17,
  Redis 7, and Mailpit. php-fpm, nginx, Vite, Reverb, Horizon, Pulse, and the
  scheduler run under supervisor.
- Authentication via Fortify (login, register, email verification, password reset,
  TOTP 2FA + recovery codes), Sanctum, and Spatie Permission (Admin / Editor / User).
- Admin area: users, roles & permissions, SMTP settings + test send, storage &
  quotas, backups, system health, and activity monitoring (Horizon · Pulse ·
  log-viewer).
- File manager (personal + company), share links, and trash; optional workspaces,
  an equipment demo module, chat, Inertia SSR, and an installable PWA.
- Pest + Vitest test suites, Pint, Larastan, Husky pre-commit hooks, and GitHub
  Actions CI.

[Unreleased]: https://github.com/ibrahimwaseem2025/property_management_system/compare/v1.0.1...HEAD
[1.0.1]: https://github.com/ibrahimwaseem2025/property_management_system/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/ibrahimwaseem2025/property_management_system/releases/tag/v1.0.0
