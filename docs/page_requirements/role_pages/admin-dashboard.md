## 1. System Administrator (`/admin`)

The assignment defines this role as managing system configurations, global parameters, master data, audit logs, database backups, and provisioning internal staff accounts. So while the admin can view everything the other roles can, the dashboard should emphasize a set of admin-exclusive pages.


Dashboard
└── Overview, Quick Alerts

Properties
└── Property List, Registration Queue, Owners, Property Detail

People
└── Clients, Client Applications, Staff & Users, Roles & Permissions

Operations
└── Branches, Matching, Viewings & Leads, Maintenance, Messages & Support

Leases & Finance
└── Leases, Payments & Payouts, Disputes

Administration
└── Reports, Audit Logs, System Settings, Master Data, Backups & Health, Data Import/Export

### 1.1 System Health & Monitoring
- [x] as a SystemAdministrator I want to **view total properties, total users, active leases, and monthly revenue** metrics in a property booking system
- [x] as a SystemAdministrator I want to monitor system uptime percentage and pending verifications in a property booking system
- [x] as a SystemAdministrator I want to see API response time, error rate, active sessions, and database connections in a property booking system
- [x] as a SystemAdministrator I want to track Redis cache hit rate and storage usage in a property booking system
- [x] as a SystemAdministrator I want to view recent activity (user actions, property changes, lease events, system events) in a property booking system
- [x] as a SystemAdministrator I want to trigger manual database health checks and view backup status in a property booking system

### 1.2 User Management
- [x] as a SystemAdministrator I want to **filter users by role, branch, and status** in a property booking system,
- [x] especially viewing staff list, staff profiles and activity log
- [x] as a SystemAdministrator I want to **view a list of all users with avatars, emails, roles, branches, statuses, and last login** timestamps in a property booking system
- [x] as a SystemAdministrator I want to **create new users with username, email, password, role, branch, full name, and phone in a property booking system**
- [x] as a SystemAdministrator I want to **edit user details like role and permissions and deactivate/activate accounts** in a property booking system
- [x] as a SystemAdministrator I want to **assign or change user roles** (SystemAdministrator, BranchManager, Staff, Owner, Client) in a property booking system

### 1.3 Branch Management
- [x] as a SystemAdministrator I want to view a list of all branches with name, address, phone, email, staff count, property count, and status in a property booking system
- [x] as a SystemAdministrator I want to create new branches with name, address, phone, email, and initial manager assignment in a property booking system
- [x] as a SystemAdministrator I want to edit branch details and deactivate branches in a property booking system

### 1.4 System-Wide Property Oversight
- [x] as a SystemAdministrator I want to filter properties by status, branch, district, and search in a property booking system
- [x] as a SystemAdministrator I want to view all properties with owner (anonymized), branch, status, rent, and viewing count in a property booking system
- [x] as a SystemAdministrator I want to view and edit any property detail in a property booking system

### 1.5 Audit Logs
- [x] as a SystemAdministrator I want to filter audit logs by action (INSERT, UPDATE, DELETE), table, user, and date range in a property booking system
- [x] as a System Administrator, i want to have **complete action history across the system, login, property approval/rejections, role change, **lease creation/termination, payment  edits, data export, account suspenstions and record deletions, filterable by user, module, branch, date and outcome**
- [x] as a SystemAdministrator I want to view **audit log entries with timestamp, user, action, table, record ID, IP address, and details** in a property booking system
- [x] as a SystemAdministrator I want to expand JSON details for each audit entry in a property booking system
- [x] as a SystemAdministrator I want to export audit logs for compliance purposes in a property booking system

### 1.6 Security Monitoring
- [x] as a SystemAdministrator I want to view failed login attempts (24h), active MFA users, suspicious activity alerts, and rate limit violations in a property booking system
- [x] as a SystemAdministrator I want to view users with MFA enabled and their setup status in a property booking system
- [x] as a SystemAdministrator I want to force MFA reset for specific users in a property booking system
- [x] as a SystemAdministrator I want to enforce MFA (TOTP) for admin and manager roles in a property booking system

### 1.7 System Configuration
- [x] as a system admin, i want to have feature ot **change company name, logo, currecy, time-zone, branch details.**
- [x] as a system admin, i want to **change property types, leaese durations, payment methods, maintenance, fee percentages, deposit and renewal rules**
- [x] i want to **configure email and sms providers, reminder schedules, notification templates, sender identity**
- [x] as a SystemAdministrator I want to **configure rate limits, maintenance windows, and feature flags** in a property booking system
- [x] as a SystemAdministrator I want to **trigger manual database backups and monitor backup status** in a property booking system
- [x] as a system administrator, i want to **maintain global referencevalues such as branches, islands, property types, rejection reasons, ticket categories, and document types.**


**The scope need this guy to be**

- [ ] View and manage system-wide configurations and global parameters.
- [ ] Manage master data.
- [ ] View system-wide audit logs.
- [ ] Manage database backups.
- [ ] Create and provision internal staff accounts.
- [ ] Access unrestricted system-wide information and administrative functions.


