# Owner (`/owner`) — Updated Dashboard

> Aligned with assignment requirements: list properties, toggle availability,
> track rental income and viewings, monitor leases, and interact on maintenance/contracts. [file:1]
> Priorities: calm investor view, clear money story, simple property controls, no internal staff queues.

---

## Sidebar

```
Home
My Properties
Leases
Viewings & Feedback
Earnings
Maintenance
Messages
──────────────
Profile
```

Seven focused pages plus global Profile. Each page has one clear job.

---

## 4.1 Home (Portfolio Dashboard)

- [x] as an Owner I want to **view portfolio summary cards (total properties, available, occupied/rented, under maintenance) on my Home page** in a property booking system
- [x] as an Owner I want to **view financial summary cards (earned this month, pending payout, platform fees, estimated annual yield) on my Home page** in a property booking system
- [x] as an Owner I want to **view a simple 12‑month revenue trend chart (gross vs net toggle)** on my Home page in a property booking system
- [x] as an Owner I want to **see recent activity (new viewings, lease signed, payment received, maintenance request)** on my Home page in a property booking system
- [x] as an Owner I want to **use quick actions (Register New Property, View All Properties, View Earnings, Report Maintenance Issue)** on my Home page in a property booking system

---

## 4.2 My Properties

- [x] as an Owner I want to **filter my properties by status (available/rented/under maintenance), district/island, and search by name or address** in a property booking system
- [x] as an Owner I want to **view my properties as cards with thumbnail, name, address, status badge, monthly rent, viewing count, active lease indicator, and quick actions** in a property booking system
- [x] as an Owner I want to **register a new property with type, rooms, address (house/plot, goalhi, district/island), target rent, amenities, photos, and availability date** in a property booking system
- [x] as an Owner I want to **edit my property details (rooms, rent, address, amenities, photos)** in a property booking system
- [x] as an Owner I want to **toggle property availability status (Available / Rented / Under Maintenance)** in a property booking system
- [x] as an Owner I want to **view property details with gallery, specs, pricing, viewing stats, active/past lease summary, and actions** in a property booking system
- [x] as an Owner I want to **hide or deactivate a property listing (without deleting historical data)** in a property booking system

Note: deletion should be soft (archive/hide) rather than hard delete so lease and payment history remain consistent.

---

## 4.3 Leases

- [x] as an Owner I want to **filter my leases by status (draft/awaiting owner signature/active/expiring/terminated), property, and search by tenant name or lease reference** in a property booking system
- [x] as an Owner I want to **view my lease list with reference, property, tenant (anonymized until signed), rent, start/end dates, status, payment status, and actions** in a property booking system
- [x] as an Owner I want to **view full lease details with tenant info, financial summary (rent, deposit, advance), timeline, payment history, contract preview, and signature status** in a property booking system
- [x] as an Owner I want to **digitally sign my lease and download the final contract** in a property booking system
- [x] as an Owner I want to **request lease termination or non‑renewal with reason and proposed end date** in a property booking system
- [x] as an Owner I want to **see lease status labels (draft, awaiting my signature, active, expiring soon, expired, terminated)** in a property booking system

The system must support dual digital sign‑off (owner + client) and show clear signature status for each party. [file:1]

---

## 4.4 Viewings & Feedback

- [x] as an Owner I want to **view viewing summary cards (total viewings, last 30 days, upcoming, conversion to lease rate)** on the Viewings page in a property booking system
- [x] as an Owner I want to **filter viewings by status (scheduled/completed/cancelled), property, date range, and feedback category** in a property booking system
- [x] as an Owner I want to **view a viewing list with date, property, client (anonymized), staff member, status, feedback category, and short notes*** in a property booking system
- [x] as an Owner I want to **view full viewing details with client info (as allowed), staff info, status, feedback, follow‑up actions, and timeline** in a property booking system
- [x] as an Owner I want to **view feedback analytics (charts for pricing/location/condition feedback, sentiment over time) and export summary as CSV** in a property booking system
- [x] as an Owner I want to **see an anonymized viewing timeline per property (dates, staff notes, outcomes)** in a property booking system

The assignment explicitly requires owners to see total view counter and aggregated rejection reasons with charts. [file:1]

---

## 4.5 Earnings (Payment Tracking)

- [x] as an Owner I want to **view payment summary cards (total earned, earned this month, pending payouts, platform fees) on the Earnings page** in a property booking system
- [x] as an Owner I want to **filter payments by property, date range, and status (paid/pending/overdue/refunded)** in a property booking system
- [x] as an Owner I want to **view a payment ledger with date, property, tenant (anonymized), gross rent, platform fee, net payout, status, and receipt download** in a property booking system
- [x] as an Owner I want to **view payment details with transaction breakdown, tenant info, and receipt** in a property booking system
- [x] as an Owner I want to **download monthly statements, annual summaries, and tax‑ready reports** in a property booking system
- [x] as an Owner I want to **see payout status (scheduled, processed, failed) and expected payout dates** in a property booking system

This matches the assignment’s “Earnings & Payout Dashboard” with downloadable statements. [file:1]

---

## 4.6 Maintenance

- [x] as an Owner I want to **view maintenance summary cards (open requests, in progress, resolved last 30 days, average resolution time)** on the Maintenance page in a property booking system
- [x] as an Owner I want to **filter maintenance requests by status, property, priority, and category** in a property booking system
- [x] as an Owner I want to **view a maintenance list with ticket ID, property, issue summary, priority, status, submitted date, assigned staff/contractor, and actions** in a property booking system
- [x] as an Owner I want to **view full maintenance details with description, attachments, activity log, and vendor/contractor info** in a property booking system
- [x] as an Owner I want to **add notes and request escalation for high‑cost or sensitive maintenance issues** in a property booking system
- [x] as an Owner I want to **approve or acknowledge major maintenance costs before work proceeds** **(if required by policy)** in a property booking system

Owners see oversight and cost impact, but not internal staff assignment logic.

---

## 4.7 Messages

- [x] as an Owner I want to **view my message inbox with conversations, participants (staff/tenant), and last message preview** in a property booking system
- [x] as an Owner I want to **open a conversation and see message history with attachments and related property/lease reference** in a property booking system
- [x] as an Owner I want to **send messages to staff or tenants within a supervised communication channel** in a property booking system
- [x] as an Owner I want to **start a new conversation linked to a property, lease, or maintenance request** in a property booking system

Communication remains mediated by staff where appropriate, consistent with the assignment’s communication hub. [file:1]

---

## 4.8 Profile (global, owner‑specific fields)

Use the shared global Profile component:

```text
My Details
Security
Notifications
Preferences
Activity
```

Owner‑specific additions:

- [x] as an Owner I want to **update my personal info (full name, email, phone, national ID/passport) in the My Details tab** in a property booking system
- [x] as an Owner I want to **manage my bank account details for payouts (bank name, account number/IBAN, account holder name, branch) in the My Details tab** in a property booking system
- [x] as an Owner I want to **toggle notification preferences (new viewing, lease signed, payment received, maintenance request, monthly report ready) in the Notifications tab** in a property booking system
- [x] as an Owner I want to **set my earnings statement frequency (monthly/quarterly) in the Preferences tab** in a property booking system
- [x] as an Owner I want to **view my activity log (logins, profile changes, properties registered, leases signed, payouts received) in the Activity tab** in a property booking system

This reuses your global profile design so Owner feels consistent with Client and Staff.

---



## Assignment Requirements

### Profile
- [ ] Maintain personal information.
- [ ] Provide National ID or passport details.
- [ ] Provide bank payout details.
- [ ] Maintain verified contact numbers.

### Properties
- [ ] Register apartments through a digital apartment registration form.
- [ ] Enter property type.
- [ ] Enter room count.
- [ ] Enter exact property address, including house/plot name, goalhi, and district/island.
- [ ] Enter target monthly rent.
- [ ] Automatically associate the verified owner phone number with the listing.
- [ ] Automatically assign the nearest operational branch based on the property district.
- [ ] Set property availability to Available, Rented, or Under Maintenance.
- [ ] Prevent properties with active rental contracts from being freely marked as Available.
- [ ] Hide Under Maintenance properties from active client searches.

### Rental Information
- [ ] View active lease status.
- [ ] View anonymised active lease information, including start date, duration, and payment status.
- [ ] View total property viewing count.
- [ ] View viewing dates and anonymised staff notes.
- [ ] View aggregated reasons clients rejected properties, such as pricing or location.

### Earnings
- [ ] View monthly rental income.
- [ ] View management fees deducted.
- [ ] View historical rental earnings.
- [ ] Download earnings statements.

### Communication
- [ ] Communicate with staff about maintenance and contracts.
- [ ] Participate in secure, staff-mediated communication with clients regarding viewings, furnishing, and contract clarification.