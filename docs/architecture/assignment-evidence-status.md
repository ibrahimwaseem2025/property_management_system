# Assignment Evidence Status — Reports E and F

**Deliverable:** E. Scrum Meeting Logs · F. Application Screenshots
**Date:** 2026-12-16

These two items are team submission artefacts. They cannot be created from source code, and this package does not invent them. This file records what exists, what is missing and what must be checked before submission.

---

## E. Scrum meeting logs

**Repository search result:** no Scrum log, sprint log or meeting minutes file exists under `docs/` or at the repository root. `docs/phases/*/PHASE-LOG.md` files are engineering phase records (test-first evidence, migration lists, deviation registers), not Scrum meeting logs. They record one developer's or one phase run's technical work, not team meetings.

**Status:** Missing — must be provided by the team.

**Minimum content the assignment expects (from the assignment structure):**
- Date and attendees.
- Sprint or increment goal.
- What was completed since the last meeting.
- What is planned next.
- Blockers and decisions.

**Suggested source material:** the phase history in this repository can support the "what was completed" column factually:

| Phase record | What it reports |
|---|---|
| `docs/phases/phase_1/PHASE-LOG.md`, `branches.md` | Branch module: schema, routes, pages, tests |
| `docs/phases/phase_2/PHASE-LOG.md`, `roles-and-profiles.md` | Role mapping, profiles, MFA enforcement |
| `docs/phases/phase_02_profiles/PHASE-LOG.md`, `profiles.md` | R1 identity registry, profile rebuild, preferences |
| `docs/phases/phase_03_properties/PHASE-LOG.md`, `properties.md` | R2 property foundation |
| `docs/phases/phase_04_listings/PHASE-LOG.md`, `listings.md` | R3 listings backend |

Do not copy test counts or dates from these logs into meeting minutes without checking they match the team's actual meetings. The logs contain dates and commit references for engineering work only.

---

## F. Application screenshots

**Repository search result:** four PNG files exist in `docs/screenshots/`:

| File | Likely subject (from file name; contents not verified visually in this documentation session) | Assignment feature it can support |
|---|---|---|
| `docs/screenshots/welcome.png` | Public welcome page | Landing page / entry |
| `docs/screenshots/dashboard.png` | Workspace dashboard | Generic dashboard |
| `docs/screenshots/admin.png` | Admin overview page | System Administrator features |
| `docs/screenshots/system.png` | Admin system information page | System Administrator features |

**Status:** Partially available.

To satisfy the assignment's Report F, the team still needs screenshots of the implemented housing features, for example:
- Login, registration as Owner or Client, and two-factor challenge.
- Branch list and branch detail with service areas.
- Owner profile list/detail and verification actions (with sensitive values masked).
- Client profile list/detail with preferences.
- Property registration list/detail and approval/rejection actions.
- Property list/detail with units, ownership and management agreement.
- Admin users, roles and settings pages.

The team must also:
1. Verify that each screenshot shows the real running application and contains no real personal data or secrets.
2. Apply the assignment rule: implementation screenshots must be at least 80 % consistent with the approved prototype. The prototype approval record and the consistency check are team responsibilities; this package makes no claim about that check.
3. Mark any screenshot of a planned feature as not applicable, because no planned feature exists to screenshot.

**Note on this session:** screenshots were not taken and the existing PNG files were not opened or visually checked. This file only lists them from the filesystem.
