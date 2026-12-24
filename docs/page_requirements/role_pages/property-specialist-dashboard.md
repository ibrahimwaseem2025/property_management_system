
## 3. Staff (`/staff`)

### sidebar layout

[Dashboard]
[Verifications]
[Viewings]
[Leases]
[Maintenance]
[Properties]
[Clients]
└────────────────────
[Profile]          ← footer, own profile only

pls read pag_rules.md before starting


What each page includes
Dashboard (Daily Task Hub)

Summary cards: pending verifications, today's viewings, pending applications, open maintenance.

Priority tasks grouped by urgency (urgent/high/medium/low).

Recent activity feed (verifications, viewings, leases, maintenance).

Quick actions: verify, schedule viewing, create lease, assign maintenance.

Verifications (Approval Queue)

Tabs: Property Registrations | Client Applications.

List with reference, type, submitter, branch, submitted date, status, actions.

Filters: type, status, branch, date range.

Detail page: full submission, attachments, compliance checklist.

Actions: approve with note, reject with reason, request re-submission.

Viewings (Calendar + Lead Funnel)

Calendar view (month/week/day) with color-coded events.

List view with date, property, client, staff, status, feedback, actions.

Schedule viewing form: client, property, date/time, type, staff, notes.

Viewing detail: edit, cancel, complete, feedback (category + sentiment + notes), schedule follow-up, send lease application.

Leases (Execution & Lifecycle)

List with reference, property, client, rent, dates, status, signatures, actions.

Filters: status, property, client, branch.

Create lease form: property, client, terms, payment details, special conditions, uploads.

Lease detail: contract preview, financial summary, timeline, signatures, payment history, actions (send for signatures, execute, download, terminate).

Maintenance (Request Handling)

Summary cards: open requests, assigned to me, urgent, average resolution time.

List with ticket ID, property, client, issue, priority, status, submitted date, assigned to, actions.

Filters: status, priority, category, property.

Detail: client info, description, attachments, activity log.

Actions: assign, update status, add note, resolve, escalate.

Properties (Portfolio View)

List with property name/ID, owner, district, branch, status, rent, viewings, actions.

Filters: status, district, branch, owner search.

Detail: property info, owner summary, status, viewings summary, maintenance summary.

Actions: edit details, verify pending, schedule viewing, view lease.

Clients (Tenant Management)

List with name, contact, branch, status, active lease, viewings, maintenance, actions.

Filters: status, branch, name/contact search.

Profile: personal info, preferences, active lease, lease history, viewing history, maintenance history.

Actions: contact client, create lease, update preferences.

Profile (own account)

Name, email, phone, role (read-only), branch (read-only).

Change password, notification preferences, active sessions, sign-out-everywhere.

Element budgets
Each page has a hard cap (e.g., Dashboard ≤7 elements, Verifications detail ≤12, Leases detail ≤14, etc.) so the UI stays focused and operable. The file includes a summary table you can use as a checklist when building or reviewing screens.

What Property Specialist CANNOT access
To keep the role distinct from Branch Manager and Admin:

No branch-wide financial/occupancy reports.

No staff account management or role changes.

No system settings, master data, audit logs, backups.

No dispute resolution beyond escalation.

No owner payout data or bank details.



### 3.1 Daily Task Dashboard
- [x] as a Staff I want to view summary cards for pending verifications, today's viewings, pending applications, and open maintenance requests in a property booking system.
- [x] as a Staff I want to view tasks prioritised as urgent, high, medium, and low in a property booking system
- [x] as a Staff I want to view recent activity feed (verifications, viewings, leases, maintenance) in a property booking system
- [x] as a Staff I want to use quick actions (Verify Properties, Schedule Viewing, Create Lease, Assign Maintenance) in a property booking system
- [x] as a Staff, i want quick actions like verify property/clients, schedule viewing, create lease and assign maintenance

### 3.2 Verification Queue
- [x] as a Staff I want to filter verifications by type (property registration, client application), status (pending, approved, rejected), branch, and date range in a property booking system
- [x] as a Staff I want to view verification list with reference, type, submitter, branch, submitted date, status, and actions in a property booking system
- [x] as a Staff I want to review full submission details with attachments in a property booking system
- [x] as a Staff I want to approve with note, reject with reason, or request re-submission in a property booking system

### 3.3 Viewing Management
- [x] as a Staff I want to view a calendar with color-coded viewings in a property booking system
- [x] as a Staff I want to schedule viewings with property, client, date/time, type (in-person/virtual), staff assignment, and notes in a property booking system
- [x] as a Staff I want to view viewing list with date, property, client, staff, status, feedback, and actions in a property booking system
- [x] as a Staff I want to edit, cancel, complete, and add feedback to viewings in a property booking system
- [x] as a Staff I want to collect feedback with category (pricing, location, connectivity, condition, other), notes, and sentiment in a property booking system
- [x] as a Staff I want to schedule follow-up viewings or send lease applications after feedback in a property booking system

### 3.4 Lease Management
- [x] as a Staff I want to filter leases by status, property, client, and branch in a property booking system
- [x] as a Staff I want to view lease list with reference, property, client, rent, dates, status, signatures, and actions in a property booking system
- [x] as a Staff I want to create leases with property, client, terms, payment details, special conditions, and document uploads in a property booking system
- [x] as a Staff I want to view full lease details with financial summary, timeline, signatures, payment history, and contract preview in a property booking system
- [x] as a Staff I want to send for signatures, execute, download, and terminate leases in a property booking system

### 3.5 Maintenance Management
- [x] as a Staff I want to view summary cards for open requests, assigned to me, urgent requests, and average resolution time in a property booking system
- [x] as a Staff I want to filter maintenance by status, priority, category, and property in a property booking system
- [x] as a Staff I want to view maintenance list with ticket ID, property, client, issue, priority, status, submitted date, assigned to, and actions in a property booking system
- [x] as a Staff I want to assign, update status, add notes, resolve, and escalate maintenance requests in a property booking system
- [x] as a Staff I want to view full maintenance details with client info, description, attachments, and activity log in a property booking system

### 3.6 Property Portfolio (Staff View)
- [x] as a Staff I want to filter properties by status, district, branch, owner, and search in a property booking system
- [x] as a Staff I want to view property list with name, owner, district, branch, status, rent, viewings, and actions in a property booking system
- [x] as a Staff I want to view and edit property details in a property booking system
- [x] as a Staff I want to verify pending properties in a property booking system

### 3.7 Client Management
- [x] as a Staff I want to filter clients by status, branch, and search in a property booking system
- [x] as a Staff I want to view client list with name, contact, branch, status, active lease, viewings, maintenance, and actions in a property booking system
- [x] as a Staff I want to view client profile with personal info, preferences, active lease, lease history, viewing history, and maintenance history in a property booking system
- [x] as a Staff I want to contact clients and create leases from client profiles in a property booking system


### 3.8 Profile (own account)

- [ ]

---

## Assignment Requirements (main scope)

- [ ] View incoming Apartment Registration Forms.
- [ ] Review and verify property registration details before listings become active.
- [ ] View and process incoming Client Registration Forms and rental applications.
- [ ] Manage property viewings.
- [ ] Record the client, property, and viewing date for each viewing.
- [ ] Record qualitative client feedback after viewings.
- [ ] Process property-to-client matches.
- [ ] Use client maximum rent and preferred location when matching properties.
- [ ] Prepare and execute lease agreements.
- [ ] Record monthly rent and advance payment/security deposit.
- [ ] Record the payment method.
- [ ] Obtain digital signatures from both the client and property owner.
- [ ] Record the lease start date and calculate its expiry based on the agreed term.
- [ ] Generate a legally binding digital contract when a match is processed.
- [ ] Record the executing staff member, execution date, and fixed lease duration.