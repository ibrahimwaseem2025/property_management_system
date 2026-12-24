# Authentication — Unified for All Roles

> Goal: one consistent authentication experience across six roles
> (Admin, Branch Manager, Property Specialist, Receptionist, Owner, Client).
> Shared flows: register, login, MFA, password reset, session management.
> Role-specific differences: who can register which role, and what extra fields are collected.

---

## Entry points

### 1. Landing / Role selection

- [ ] as a User I want to choose my role (Client, Owner, Staff) on the landing page in a property booking system
- [ ] as a User I want to see clear descriptions of each role and who should use it on the landing page in a property booking system
- [ ] as a User I want to be redirected to the correct login/register flow based on my role selection in a property booking system

Staff roles (Admin, Branch Manager, Property Specialist, Receptionist) share one login path; Owners and Clients have their own registration paths.

---

## 2. Login (shared for all internal + external)

### 2.1 Login page

- [ ] as a User I want to log in with email/username and password in a property booking system
- [ ] as a User I want to see role-specific login hints (e.g., “Staff: use your work email”) on the login page in a property booking system
- [ ] as a User I want to see clear error messages for invalid credentials, locked accounts, and expired passwords in a property booking system
- [ ] as a User I want to use a “Remember me” option to stay logged in on trusted devices in a property booking system
- [ ] as a User I want to navigate to “Forgot password?” and “Resend verification email” from the login page in a property booking system

### 2.2 Multi-factor authentication (MFA)

- [ ] as a Staff user I want to be required to complete MFA (OTP via email/SMS/authenticator) on every login in a property booking system
- [ ] as an Owner/Client I want to optionally enable MFA for extra security in a property booking system
- [ ] as a User with MFA enabled I want to enter a one-time code after my password in a property booking system
- [ ] as a User I want to see a countdown timer and “Resend code” option if my OTP expires in a property booking system
- [ ] as a User I want to use backup codes when I cannot access my primary MFA device in a property booking system

MFA is mandatory for all staff roles and optional but recommended for Owners and Clients.

---

## 3. Registration (role-specific flows)

### 3.1 Client registration

- [ ] as a Prospective Tenant I want to register as a Client with full name, email, phone, password, and confirm password in a property booking system
- [ ] as a Prospective Tenant I want to provide demographic details (sex, date of birth) during Client registration in a property booking system
- [ ] as a Prospective Tenant I want to set my rental preferences (maximum rent, preferred districts/islands, room count, property type, lease duration) during registration in a property booking system
- [ ] as a Prospective Tenant I want to verify my email (via link) and phone (via OTP) during Client registration in a property booking system
- [ ] as a Prospective Tenant I want to accept terms of service and privacy policy during Client registration in a property booking system
- [ ] as a New Client I want to be redirected to my Home dashboard after successful registration and verification in a property booking system

The assignment specifies client profile fields: full name, sex, DOB, max rent preference, and contact info. [file:1]

### 3.2 Owner registration

- [ ] as a Property Owner I want to register with full name, email, phone, password, and confirm password in a property booking system
- [ ] as a Property Owner I want to provide my national ID or passport details during registration in a property booking system
- [ ] as a Property Owner I want to provide my address and verified contact numbers during registration in a property booking system
- [ ] as a Property Owner I want to add my bank account details for payouts (bank name, account number/IBAN, account holder name, branch) during or after registration in a property booking system
- [ ] as a Property Owner I want to verify my email and phone during registration in a property booking system
- [ ] as a Property Owner I want to accept terms of service and privacy policy during registration in a property booking system
- [ ] as a New Owner I want to be redirected to my Home (portfolio) dashboard after successful registration and verification in a property booking system

Owner registration must capture personal data, ID, and bank details for payouts. [file:1]

### 3.3 Staff registration (Admin-provisioned only)

- [ ] as a System Administrator I want to create staff accounts (Admin, Branch Manager, Property Specialist, Receptionist) from the admin panel in a property booking system
- [ ] as a System Administrator I want to set staff details (full name, staff ID, email, phone, job title, role, assigned branch) when creating an account in a property booking system
- [ ] as a System Administrator I want to set a temporary password or send an invitation email to new staff members in a property booking system
- [ ] as a New Staff member I want to receive an invitation email with a secure activation link in a property booking system
- [ ] as a New Staff member I want to complete my first login by setting a new password and enabling MFA in a property booking system
- [ ] as a Staff member I want to be blocked from self-registering; only Admin can create staff accounts in a property booking system

Staff enrollment is restricted to admin provisioning; no public staff registration form. [file:1]

---

## 4. Password reset and account recovery

### 4.1 Forgot password

- [ ] as a User I want to request a password reset by entering my email or username in a property booking system
- [ ] as a User I want to receive a password-reset link via email in a property booking system
- [ ] as a User I want the reset link to expire after a short time window (e.g., 1 hour) in a property booking system
- [ ] as a User I want to set a new password (current not required) using the reset link in a property booking system
- [ ] as a User I want to see password-strength requirements and validation when resetting my password in a property booking system

### 4.2 Account recovery (locked or compromised)

- [ ] as a User I want to request account recovery if my account is locked due to failed login attempts in a property booking system
- [ ] as a User I want to verify my identity via email/phone before recovering my account in a property booking system
- [ ] as a User I want to see active sessions and sign out from all devices after a password reset or recovery in a property booking system

---

## 5. Session and security management

### 5.1 Active sessions

- [ ] as a User I want to view my active sessions (device, browser, location, last active time) in my Profile > Security in a property booking system
- [ ] as a User I want to sign out from selected sessions in a property booking system
- [ ] as a User I want to sign out from all devices with one action in a property booking system
- [ ] as a User I want to see a warning when a new login is detected from an unknown device/location in a property booking system

### 5.2 Security policies

- [ ] as a System Administrator I want to enforce password complexity rules (length, character types) for all users in a property booking system
- [ ] as a System Administrator I want to enforce MFA for all staff roles in a property booking system
- [ ] as a System Administrator I want to configure session timeout and idle logout policies in a property booking system
- [ ] as a System Administrator I want to view login history (date, time, IP, device) for audit purposes in a property booking system

---

## 6. Email verification and onboarding

### 6.1 Email verification

- [ ] as a New User I want to receive a verification email after registration in a property booking system
- [ ] as a New User I want to click a verification link to confirm my email address in a property booking system
- [ ] as a New User I want to be blocked from key actions (e.g., applying, listing property) until my email is verified in a property booking system
- [ ] as a User I want to request a new verification email if I did not receive the first one in a property booking system

### 6.2 Onboarding after registration

- [ ] as a New Client I want to see an onboarding checklist (complete profile, set preferences, start searching) after my first login in a property booking system
- [ ] as a New Owner I want to see an onboarding checklist (complete profile, add bank details, register first property) after my first login in a property booking system
- [ ] as a New Staff member I want to see an onboarding guide (role overview, key tasks, links to dashboards) after my first login in a property booking system

---

## 7. Unified login/register UI patterns

### 7.1 Shared components

- [ ] as a User I want consistent login/register forms across all roles (same fields, labels, validation) in a property booking system
- [ ] as a User I want clear inline validation (email format, password strength, phone format) on all forms in a property booking system
- [ ] as a User I want to see/hide my password using a toggle icon in login and registration forms in a property booking system
- [ ] as a User I want to navigate between login and register easily (“Already have an account? Log in” / “No account? Register”) in a property booking system

### 7.2 Role-gated access

- [ ] as a User I want to be redirected to my role-specific dashboard after login in a property booking system
- [ ] as a User I want to see an “Access denied” page if I try to access a route my role is not permitted to use in a property booking system
- [ ] as a System Administrator I want to configure role-based access rules (which roles can access which routes/pages) in a property booking system

---

## 8. Security and compliance notes

- [ ] as a System Administrator I want all passwords stored as secure hashes (never plain text) in a property booking system
- [ ] as a System Administrator I want all authentication traffic (login, registration, password reset) to use HTTPS only in a property booking system
- [ ] as a System Administrator I want to log authentication events (login success/failure, password reset, MFA changes) for audit in a property booking system
- [ ] as a System Administrator I want to implement rate limiting on login and password-reset endpoints to prevent brute-force attacks in a property booking system
- [ ] as a System Administrator I want to support account lockout after N consecutive failed login attempts in a property booking system

---

## Suggested page map for authentication

```text
/auth
  /login              → shared login (role detected or selected)
  /register
    /client
    /owner
    /staff            → internal only, behind admin provisioning
  /forgot-password
  /reset-password
  /verify-email
  /mfa
  /onboarding
    /client
    /owner
    /staff
```

All roles share the same base auth system; differences are in registration fields and post-login onboarding.

---

**heres important thing**

- Provide secure login and registration workflows for Owners and Clients.
- [ ] Restrict staff account creation to System Administrator provisioning.
- [ ] Allow Owners to enter personal information, National ID/passport details, bank details for payouts and verified contact numbers.
- [ ] Allow Clients to enter full name, sex, date of birth, maximum rent preference and contact information.
- [ ] Enforce MFA for administrative roles.
- [ ] Allow optional MFA for external users.