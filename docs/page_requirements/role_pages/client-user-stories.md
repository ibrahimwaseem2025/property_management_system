# Client (`/client`) — Remade User Stories

> Aligned with assignment requirements: property search, applications, lease signing,
> payment tracking, maintenance requests, and mediated communication. [file:1]
> Kept minimal, tenant-focused, and consistent with your global profile spec.

---

## Sidebar

```
Home
Find a Home
My Applications
My Lease
Payments
Maintenance
Messages
──────────────
Profile
```

---

## 5.1 Dashboard Home

- [x] as a Client I want to view quick stat cards (lease status, next payment due, open maintenance requests, lease end date) on my Home page in a property booking system
- [x] as a Client I want to view an active lease summary card with property name, address, monthly rent, and lease period on my Home page in a property booking system
- [x] as a Client I want to see upcoming viewings and their status (scheduled/confirmed/cancelled) on my Home page in a property booking system
- [x] as a Client I want to see a notifications/messages summary (unread count and latest topic) on my Home page in a property booking system
- [x] as a Client I want to use quick actions (Find a Home, Report Issue, View Lease, Pay Rent, My Viewings) on my Home page in a property booking system

---

## 5.2 Find a Home

- [x] as a Client I want to search properties by location (Malé··Hulhumalé··Villingili), maximum rent, and room count in a property booking system
- [x] as a Client I want to filter properties by availability, property type, furnishing, and lease duration using advanced filters in a property booking system
- [x] as a Client I want to view a property list with property image, name, location, rooms, rent, and availability status in a property booking system
- [x] as a Client I want to view property details with photos, description, features, rent, deposit, available date, and lease-term options in a property booking system
- [x] as a Client I want to request a viewing from the property detail page in a property booking system
- [x] as a Client I want to submit a rental application for a property in a property booking system

---

## 5.3 My Applications

- [x] as a Client I want to view my applications list with property, submitted date, status, and next action in a property booking system
- [x] as a Client I want to view application details with property summary, requested lease period, documents, and status timeline in a property booking system
- [x] as a Client I want to upload or update documents for an application in a property booking system
- [x] as a Client I want to respond to staff requests for more information on an application in a property booking system
- [x] as a Client I want to withdraw my application before a lease is issued in a property booking system
- [x] as a Client I want to proceed to lease signing when my application is approved in a property booking system

---

## 5.4 My Lease

- [x] as a Client I want to view my lease overview with reference, property, address, monthly rent, deposit, advance payment, start date, end date, and remaining months in a property booking system
- [x] as a Client I want to view a lease timeline (application approved, lease prepared, owner signed, client signed, active, renewal window, end) in a property booking system
- [x] as a Client I want to view and download my lease contract PDF in a property booking system
- [x] as a Client I want to digitally sign my lease (review terms, confirm, sign) in a property booking system
- [x] as a Client I want to request a lease extension or renewal when my lease is nearing expiry in a property booking system
- [x] as a Client I want to view lease status (draft, awaiting my signature, active, expiring soon, expired, terminated) in a property booking system

---

## 5.5 Payments

- [x] as a Client I want to view a payment summary with next payment due, amount, due date, and outstanding balance in a property booking system
- [x] as a Client I want to view my payment history with date, type (rent, deposit, advance, fee), amount, method, and status in a property booking system
- [x] as a Client I want to pay rent online (select method, enter reference, upload proof if needed, confirm) in a property booking system
- [x] as a Client I want to view and download payment receipts in a property booking system
- [x] as a Client I want to see payment status labels (pending, paid, partially paid, overdue, failed, refunded) in a property booking system

---

## 5.6 Viewing Management

- [x] as a Client I want to view my upcoming viewings with date, time, property, staff assigned, and status in a property booking system
- [x] as a Client I want to confirm, reschedule, or cancel an upcoming viewing in a property booking system
- [x] as a Client I want to view my viewing history with date, property, status, and feedback category in a property booking system
- [x] as a Client I want to see viewing notes or outcomes (e.g., "applied", "not suitable") in a property booking system

---

## 5.7 Maintenance

- [x] as a Client I want to view a maintenance summary with counts for open, in progress, and resolved requests in a property booking system
- [x] as a Client I want to report a maintenance issue by selecting property, category, priority, description, and attaching photos in a property booking system
- [x] as a Client I want to view my maintenance requests list with ticket ID, property, issue summary, priority, status, and submitted date in a property booking system
- [x] as a Client I want to view maintenance request details with description, attachments, status timeline, and staff updates in a property booking system
- [x] as a Client I want to confirm resolution or reopen a maintenance request in a property booking system

---

## 5.8 Messages

- [x] as a Client I want to view my message inbox with conversations, participants (staff/owner), and last message preview in a property booking system
- [x] as a Client I want to open a conversation and see message history with attachments and related property/lease reference in a property booking system
- [x] as a Client I want to send messages to staff or owners within a supervised communication channel in a property booking system
- [x] as a Client I want to start a new conversation linked to a property, application, lease, or maintenance request in a property booking system

---

## 5.9 Profile Management

- [x] as a Client I want to view my profile summary with avatar, name, role (Client), and branch (if applicable) in a property booking system
- [x] as a Client I want to update my personal information (full name, email, phone, date of birth, address) in a property booking system
- [x] as a Client I want to manage my rental preferences (maximum rent, preferred districts, room count, property type, lease duration) in a property booking system
- [x] as a Client I want to change my password (current, new, confirm) with strength validation in a property booking system
- [x] as a Client I want to manage my notification preferences (email, SMS, in-app) for applications, viewings, lease, payments, and maintenance in a property booking system
- [x] as a Client I want to view my activity log (logins, profile changes, applications, leases, payments, maintenance) in a property booking system
- [x] as a Client I want to request a role upgrade from Client to Owner (if allowed) with verification steps in a property booking system

---

## Notes for implementation

- Keep Home calm and tenant-focused: no staff queues, no operational charts.
- Use the global Profile component (My Details, Security, Notifications, Preferences, Activity) so Client feels consistent with staff/owner.
- Ensure "Find a Home" supports the assignment's core requirement: filter by location, budget, and room count. [file:1]
- Lease signing must support dual digital signatures (owner + client) and show clear signature status. [file:1]
- Payments must allow rent/deposit/advance tracking and proof-of-payment upload for bank transfers. [file:1]
- Maintenance must hide internal assignment/cost details and show only tenant-relevant status and updates.


## Assignment Requirements

### Profile
- [ ] Maintain full name.
- [ ] Record sex and date of birth.
- [ ] Set maximum rent preferences.
- [ ] Maintain current contact information.

### Property Search
- [ ] Browse active property listings.
- [ ] Filter properties by room configuration.
- [ ] Filter properties by maximum budget.
- [ ] Filter properties by location.
- [ ] Support Malé, Hulhumalé, and Villingili as search locations.
- [ ] Browse properties with fixed lease periods ranging from monthly to multi-year terms.

### Rental Process
- [ ] Submit rental applications.
- [ ] Sign digital lease agreements.
- [ ] Track rental payments.
- [ ] View lease information and status.

### Maintenance and Communication
- [ ] Submit maintenance requests.
- [ ] Communicate securely with property owners under staff mediation.
- [ ] Discuss viewings, furnishing, and contract clarification through the communication hub.





## Assignment Requirements

- [ ] Automatically notify clients and owners about upcoming lease renewals.
- [ ] Notify clients and owners when rent payments are processed.
- [ ] Notify clients and owners when new maintenance requests are submitted.
- [ ] Support SMS or email notifications.
- [ ] Organise staff, properties, and clients by their assigned operational branches.
- [ ] Support the three operational branches: Malé, Hulhumalé, and Villingili.