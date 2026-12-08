# UI and Module Design

Status: `[TARGET]`. **This is a specification for a prototype, not the prototype.** The assignment requires an approved prototype before development and ≥80% consistency in final screenshots (AR-36). See §6.

## 1. UI-01 Staff application sitemap

```mermaid
flowchart TD
    S[Staff app] --> D[Dashboard]
    S --> BR[Branches]
    BR --> BR1[Branch list]
    BR --> BR2[Branch detail: staff and manager]
    S --> PA[Parties]
    PA --> PA1[Owners]
    PA --> PA2[Clients]
    PA --> PA3[Registration checks queue]
    S --> PR[Properties]
    PR --> PR1[All properties]
    PR --> PR2[Verification queue]
    PR --> PR3[Property detail: media, reviews, viewings, lease]
    S --> RN[Rental]
    RN --> RN1[Matches]
    RN --> RN2[Applications]
    RN --> RN3[Viewings calendar]
    S --> LS[Leases]
    LS --> LS1[Lease list]
    LS --> LS2[Lease builder]
    LS --> LS3[Approval queue]
    S --> FN[Finance]
    FN --> FN1[Charges and overdue]
    FN --> FN2[Payments]
    FN --> FN3[Owner payouts]
    S --> MT[Maintenance board]
    S --> MS[Messages]
    S --> IQ[Inquiries]
    S --> RP[Reports]
    S --> AD[Admin]
    AD --> AD1[Staff accounts]
    AD --> AD2[Districts and master data]
    AD --> AD3[Settings, audit log, backups]
```

## 2. UI-02 Portal sitemap (owner and client)

```mermaid
flowchart TD
    P[Portal] --> H[Home dashboard]
    P --> PF[My profile and security - MFA]
    P --> O{Owner}
    P --> C{Client}
    O --> O1[My properties]
    O1 --> O2[Register property]
    O1 --> O3[Property dashboard: views, reasons, timeline]
    O1 --> O4[Lease ledger shortcut]
    O --> O5[Earnings and statements]
    O --> O6[Leases and signing]
    O --> O7[Maintenance]
    C --> C1[Search properties]
    C1 --> C2[Property detail]
    C --> C3[My applications]
    C --> C4[My viewings]
    C --> C5[My lease and signing]
    C --> C6[My payments]
    C --> C7[Maintenance requests]
    P --> M[Messages - mediated]
    P --> N[Notifications]
```

## 3. UI-03 Role-based navigation

| Menu item | Admin | Manager | Specialist | Receptionist | Owner | Client |
|---|---|---|---|---|---|---|
| Dashboard | ✔ system | ✔ branch | ✔ my work | ✔ today | ✔ | ✔ |
| Branches | ✔ | ✔ own | view | view | — | — |
| Parties (owners/clients) | ✔ | ✔ | ✔ | contact only | — | — |
| Properties / verification | ✔ | ✔ | ✔ | list | ✔ own | search |
| Applications, matches | ✔ | ✔ | ✔ | — | — | ✔ own |
| Viewings | ✔ | ✔ | ✔ | ✔ | — | ✔ own |
| Leases / approval | ✔ | ✔ | ✔ | status | ✔ own | ✔ own |
| Finance | ✔ | ✔ | ✔ | — | earnings | payments |
| Maintenance | ✔ | ✔ | ✔ | view | ✔ | ✔ |
| Messages | ✔ | ✔ | ✔ | read | ✔ | ✔ |
| Inquiries | ✔ | ✔ | ✔ | ✔ | — | — |
| Reports | ✔ | ✔ | own | — | — | — |
| Admin | ✔ | — | — | — | — | — |

Navigation is driven by permissions, not role names, using the kit's shared Inertia props (`modules`, `auth`); hide items the user cannot use, and never rely on hiding for security (SEC-03).

## 4. UI-04 Screen inventory

Priority: P = needed for the prototype gate. "Fig" = needs a Figma frame before coding (AR-36).

| ID | Screen | Route (proposed) | Roles | Phase | Fig | Existing? |
|---|---|---|---|---|---|---|
| S-01 | Staff login + MFA | `/login` | staff | 2 | P | kit |
| S-02 | Owner registration | `/register/owner` | owner | 3 | P | new |
| S-03 | Client registration | `/register/client` | client | 3 | P | new |
| S-04 | Branches index/detail | `/branches` | staff | 1 | P | `[PHASE-1]` |
| S-05 | Staff accounts (list, create wizard) | `/admin/staff` | admin | 2 | P | new |
| S-06 | Districts & master data | `/admin/master-data` | admin | 2 | — | new |
| S-07 | Owners / clients directory | `/owners`, `/clients` | staff | 3 | P | new |
| S-08 | Registration checks queue | `/parties/queue` | staff | 3 | — | new |
| S-09 | Owner portal home | `/portal` | owner | 3 | P | new |
| S-10 | Property registration form | `/portal/properties/create` | owner | 4 | P | new |
| S-11 | Property detail (owner) with status | `/portal/properties/{p}` | owner | 4 | P | new |
| S-12 | Verification queue + review screen | `/properties/queue` | staff | 4 | P | new |
| S-13 | Property list/detail (staff) | `/properties` | staff | 4 | — | new |
| S-14 | Client search + results | `/portal/search` | client | 5 | P | new |
| S-15 | Property detail (client) + apply/request viewing | `/portal/search/{p}` | client | 5 | P | new |
| S-16 | Matches panel | `/matches` | staff | 5 | — | new |
| S-17 | Applications queue + review | `/applications` | staff | 5 | P | new |
| S-18 | My applications | `/portal/applications` | client | 5 | — | new |
| S-19 | Viewings calendar/list + completion form | `/viewings` | staff | 6 | P | new |
| S-20 | Owner property dashboard (views, reasons chart, timeline) | `/portal/properties/{p}/insights` | owner | 6 | P | new |
| S-21 | Lease builder + approval | `/leases/create`, `/leases/{l}` | staff | 7 | P | new |
| S-22 | Contract preview + sign | `/portal/leases/{l}/sign` | owner, client | 7 | P | new |
| S-23 | Lease ledger (anonymised) | `/portal/properties/{p}/ledger` | owner | 7–8 | P | new |
| S-24 | Charges / record payment | `/finance/charges` | staff | 8 | P | new |
| S-25 | Client "my payments" | `/portal/payments` | client | 8 | P | new |
| S-26 | Owner earnings + statements | `/portal/earnings` | owner | 8 | P | new |
| S-27 | Payout approval | `/finance/payouts` | manager | 8 | — | new |
| S-28 | Maintenance request form | `/portal/maintenance/create` | client, owner | 9 | P | new |
| S-29 | Maintenance board/detail | `/maintenance` | staff | 9 | P | new |
| S-30 | Mediated messages | `/chat` | all | 9 | — | kit (extended) |
| S-31 | Inquiries inbox | `/inquiries` | receptionist | 9 | — | new |
| S-32 | Branch reports | `/reports` | manager, admin | 10 | P | new |
| S-33 | Role dashboards | `/dashboard` | staff | 10 | P | kit (widgets) |
| S-34 | Audit log, backups, settings | `/admin/...` | admin | — | — | kit |

## 5. Interaction flows and component guidelines

### UI-05 Key user journeys

```mermaid
flowchart LR
    subgraph Owner journey
        a1[Register] --> a2[Verify phone] --> a3[Add property] --> a4[Wait for approval] --> a5[See views and reasons] --> a6[Sign lease] --> a7[Read earnings]
    end
```
```mermaid
flowchart LR
    subgraph Client journey
        b1[Register] --> b2[Search] --> b3[Request viewing] --> b4[Apply] --> b5[Sign lease] --> b6[Track payments] --> b7[Report maintenance]
    end
```
```mermaid
flowchart LR
    subgraph Specialist journey
        c1[Verification queue] --> c2[Review applications] --> c3[Log viewing outcome] --> c4[Draft lease] --> c5[Record payments] --> c6[Triage maintenance]
    end
```

### Guidelines (grounded in R-10: Nielsen's heuristics)

| Heuristic | Rule for this project |
|---|---|
| Visibility of system status | Every lifecycle entity shows a colour-coded status badge and a timeline (property verification, application, lease, maintenance). Flash messages after each action |
| Error prevention | Confirmation dialog (kit's PrimeVue confirm) before: lease approval, lease signature, payment reversal, termination, branch delete, availability change on a listed property |
| Recognition over recall | Selected property/client summary stays visible in applications, viewings, lease builder |
| Consistency | Reuse kit Command components for tables, filters, forms; same status colour mapping everywhere (draft grey, pending amber, active green, rejected/terminated red) |
| Match with real world | Labels use the assignment's vocabulary: Goalhi, District/Island, Advance/Security deposit |
| Help users recover | Domain errors (422) explain what to do ("This property already has a live lease") |
| Minimalist design | Role-based dashboards show only role-relevant widgets via `DashboardWidgetRegistry` |
| Flexibility | Saved filters on queues, keyboard-friendly forms for receptionists |

**Reuse list (verify names in the code base):** data table with live-row updates (as in Equipment/Branch Index), `ResourceChanged` live refresh, i18n keys, form request error display, file upload component, notification bell.
**Responsive:** portal must work on mobile widths (NFR-U02); staff app desktop-first.

## 6. Prototype and screenshot requirements (kept separate on purpose)

| Item | Status | Action |
|---|---|---|
| Interface prototype approved before development (assignment §6) | **Unknown. Not evidenced anywhere in the supplied files** | Confirm. If absent, build Figma frames for every screen marked P above and get approval before Phase 3 coding |
| Final screenshots ≥80% consistent with prototype | Not started | Plan in `development/compliance-and-templates.md` §4 |
| Prototype covers owner, client, staff, manager, admin, receptionist flows | Unknown | Check against UI-03/UI-04 |

## 7. Prototype content gates

The prototype must not show owner phone numbers or exact property addresses to a client before a viewing/application approval state is confirmed. BR-31 and PC-07 remain unresolved and therefore take precedence over a screen mock.

MFA wording must be consistent: staff MFA is mandatory in the target design; owner/client MFA is optional, but re-authentication is required immediately before signing. Do not label MFA as universally mandatory unless the assignment decision changes.

No prototype charge, label or sample may show 10% as an approved management fee. Use a placeholder such as `Fee rate: PENDING CONFIRMATION` until UD-03/PC-05 is resolved.

Approval status for the prototype is not evidenced. The prototype is not approved until its owner, staff, client/owner routes and key screens are reviewed and recorded as approved. The final implementation must retain screenshot-matching evidence for every approved key screen.
