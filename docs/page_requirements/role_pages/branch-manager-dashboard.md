
## 2. Branch Manager (`/manager`)

senior role with regional control over one branch (Malé, Hulhumalé, or Villingili). The assignment defines them as overseeing branch-specific staff performance, generating regional financial/occupancy reports, and resolving escalated disputes. They have full visibility into their own branch but cannot touch system-wide admin functions

**Sidebars**
[Dashboard]
[Properties]
[Clients]
[Leases]
[Payments]
[Maintenance]
[Reports]
└────────────────────
[Settings]        ← minimal footer, password/profile only

pls read pag_rules.md before starting


### 2.1 Branch Overview Dashboard
- [x] as a BranchManager I want to view branch summary cards (total properties, available, active leases, monthly revenue, occupancy rate, total staff,) in a property booking system. roll up
- [x] as a BranchManager I want to view staff performance metrics (viewings completed, leases signed, properties verified, performance rating) in a property booking system
- [x] as a BranchManager I want to view branch activity feed (new properties, leases,  expiring leases, overdue payments, clients, maintenance resolved) in a property booking system

### 2.2 Staff Management
- [x] as a BranchManager I want to view a list of branch staff with names, roles, emails, statuses, and monthly performance counts in a property booking system
- [x] as a BranchManager I want to view staff details (profile, performance metrics, task assignments) in a property booking system
- [x] as a BranchManager I want to assign tasks to staff members and monitor workload distribution in a property booking system
- [x] as a BranchManager I want to edit staff profiles and deactivate staff accounts in a property booking system

### 2.3 Branch Property Portfolio
- [x] as a BranchManager I want to filter branch properties by status (available, rented, maintenance, hidden, pending verification), district, owner, and search in a property booking system
- [x] reassign properties between property specialist within the branch
- [x] as a BranchManager I want to view branch property list with name, owner, status, rent, and viewing count in a property booking system
- [x] as a BranchManager I want to verify pending properties in the branch in a property booking system
- [x] as a Branch Manager, i want to access property details: "images, owner ifo, lease state, viewing history, mainttenance records.

### 2.4 Branch Lease Management
- [x] as a BranchManager I want to filter branch leases by status, property, client, and search in a property booking system
- [x] as a BranchManager I want to view branch lease list with reference, property, client, rent, dates, status, and actions in a property booking system
- [ ] as a BranchManager I want to view lease details, execute leases, and terminate leases in a property booking system

### 2.5 Branch Viewing Management
- [x] as a BranchManager I want to view a branch calendar with color-coded viewings (upcoming, completed, cancelled, no-show) in a property booking system
- [x] as a BranchManager I want to filter viewings by staff member in a property booking system
- [x] as a BranchManager I want to view branch viewing list with date, property, client, staff, status, and actions in a property booking system
- [x] as a BranchManager I want to edit and cancel viewings in a property booking system


### 2.6 Branch Reports
- [x] as a BranchManager I want to generate revenue reports (monthly/quarterly) with date range filters in a property booking system
- [x] as a BranchManager I want to generate occupancy reports with vacancy rates and trends in a property booking system
- [x] as a BranchManager I want to generate staff performance reports in a property booking system
- [x] as a BranchManager I want to generate viewing reports with conversion rates in a property booking system
- [x] as a BranchManager I want to generate maintenance reports with resolution times in a property booking system
- [x] as a BranchManager I want to generate lease reports with renewal rates in a property booking system
- [x] as a BranchManager I want to preview reports with summary cards, charts, data tables, and export as Excel in a property booking system

### 2.7 Maintenance (branch only)
- [x] view all maintenance request raised
- [x] assign request to staff or contractors
- [x] approve maintenance costs 
- [x] Monitor and enforce resolution timelines for their region's requests.
- [x] Escalate high-cost or unresolved maintenance to the System Administrator.



**main todo**

Branch management and staff oversight
- [ ] View staff assigned to the manager's branch.
- [ ] Monitor branch-specific staff performance.
- [ ] View branch properties, clients and operational activities within the assigned branch.
Reports
- [ ] Generate branch-level financial reports.
- [ ] Generate branch-level occupancy reports.
- [ ] View regional operational performance.
Disputes
- [ ] View disputes escalated to the Branch Manager.
- [ ] Review dispute details and associated records.
- [ ] Resolve escalated disputes.
e