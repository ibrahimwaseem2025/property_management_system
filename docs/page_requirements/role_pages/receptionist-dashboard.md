# Receptionist / Front Desk — Complete Dashboard Specification

## Role Overview

**Receptionist / Front Desk** is the first point of contact for clients and owners. This role handles initial inquiries, schedules appointments/viewings, updates basic contact profiles, and routes support tickets to specialised staff.

**Purpose**: Fast, minimal, front-desk friendly interface for capturing and triaging first-contact interactions. No leases, no payments, no approvals — just inquiry capture and routing.

---

## Sidebar Navigation (5 Items + Profile Footer)

```
┌─────────────────────┐
│  [Dashboard]         │  ← Today's appointments + inquiries
│  [Inquiries]         │  ← Capture & triage first contact
│  [Appointments]      │  ← Schedule & manage viewings
│  [People]            │  ← Basic client/owner contact cards
│  [Tickets]           │  ← Support ticket routing
├─────────────────────┤
│  [Profile]           │  ← Own account settings (footer)
└─────────────────────┘
```

## Scrum To‑Do List — Receptionist

### Authentication & Setup
- [x] as a Receptionist I want to **login with username and password** in a property booking system
- [x] as a Receptionist I want to **logout** in a property booking system
- [x] as a Receptionist I want to **reset my password** in a property booking system

### Dashboard
- [x] as a Receptionist I want to **view today's appointments** (time, client, property, status) in a property booking system
- [x] as a Receptionist I want to **view open inquiries count and quick list** in a property booking system
- [x] as a Receptionist I want to **view my open support tickets count** in a property booking system
- [x] as a Receptionist I want to **use quick actions (New Inquiry, Schedule Viewing, Update Contact, Create Ticket)** in a property booking system

### Inquiries
- [x] as a Receptionist I want to **filter inquiries by status, type, and branch** in a property booking system
- [x] as a Receptionist I want to **view a list of all inquiries with name, type, contact, branch, interest, status, created date, and assigned staff** in a property booking system
- [x] as a Receptionist I want to **create a new inquiry with name, phone, email, inquiry type, preferred branch, interest, status, assigned staff, and notes** in a property booking system
- [x] as a Receptionist I want to **view inquiry detail with full contact info, inquiry type, notes, preferred branch, interest summary, status, and assigned staff** in a property booking system
- [x] as a Receptionist I want to **update inquiry status and assignment** in a property booking system
- [x] as a Receptionist I want to **view activity timeline (calls, messages, assignments)** in a property booking system
- [x] as a Receptionist I want to **create a support ticket from an inquiry** in a property booking system
- [x] as a Receptionist I want to **schedule a viewing from a client inquiry** in a property booking system

### Appointments (Viewings)
- [x] as a Receptionist I want to **filter appointments by date range, status, and branch** in a property booking system
- [x] as a Receptionist I want to **view appointments list with date/time, client, property, branch, assigned staff, status, and created by** in a property booking system
- [x] as a Receptionist I want to **schedule viewings with client search, property search (branch-filtered), date/time picker, assigned staff, and notes** in a property booking system
- [x] as a Receptionist I want to **view appointment detail with all info, status, notes, and related links** in a property booking system
- [x] as a Receptionist I want to **reschedule viewings** in a property booking system
- [x] as a Receptionist I want to **cancel viewings** in a property booking system
- [x] as a Receptionist I want to **mark viewings as completed or no-show** in a property booking system

### People (Basic Profiles)
- [x] as a Receptionist I want to **switch between Clients and Owners tabs** in a property booking system
- [x] as a Receptionist I want to **search people by name or phone** in a property booking system
- [x] as a Receptionist I want to **view people list with name, phone, email, branch, status, and last updated** in a property booking system
- [x] as a Receptionist I want to **view person detail with basic fields (name, sex, DOB, phone, email, address, branch, status)** in a property booking system
- [x] as a Receptionist I want to **update basic contact info** in a property booking system
- [x] as a Receptionist I want to **view read-only summary (properties count for owners, applications count for clients)** in a property booking system
- [x] as a Receptionist I want to **create tickets from person profiles** in a property booking system
- [x] as a Receptionist I want to **link to inquiry and appointment history from a person profile** in a property booking system

### Tickets (Support Routing)
- [x] as a Receptionist I want to **filter tickets by status, category, and priority** in a property booking system
- [x] as a Receptionist I want to **view tickets list with ID, subject, requester, category, priority, status, assigned staff, and created date** in a property booking system
- [x] as a Receptionist I want to **create new tickets with subject, requester, category, priority, description, and attachments** in a property booking system
- [x] as a Receptionist I want to **view ticket detail with subject, requester info, category, priority, description, conversation log, and assigned staff** in a property booking system
- [x] as a Receptionist I want to **update ticket status and assignment** in a property booking system
- [x] as a Receptionist I want to **add notes to ticket conversation log** in a property booking system
- [x] as a Receptionist I want to **reassign tickets to other staff** in a property booking system
- [x] as a Receptionist I want to **resolve and close tickets** in a property booking system

### Profile (Own Account)
- [x] as a Receptionist I want to **view my own profile with name, email, phone, role (read-only), and branch (read-only)** in a property booking system
- [x] as a Receptionist I want to **update my name, email, and phone** in a property booking system
- [x] as a Receptionist I want to **change my password with current, new, and confirm fields** in a property booking system
- [x] as a Receptionist I want to **toggle email and SMS notification preferences** in a property booking system
- [x] as a Receptionist I want to **view my active sessions** in a property booking system
- [x] as a Receptionist I want to **sign out everywhere** in a property booking system

### Navigation & Layout
- [x] as a Receptionist I want to **see a persistent header with brand and profile avatar** in a property booking system
- [x] as a Receptionist I want to **see a collapsible sidebar with 5 navigation items (Dashboard, Inquiries, Appointments, People, Tickets)** in a property booking system
- [x] as a Receptionist I want to **see Profile as a footer item in the sidebar** in a property booking system
- [x] as a Receptionist I want to **see content in a centred container with #F5F5F5 background** in a property booking system



main scope: 

## Assignment Requirements

- [ ] Receive and manage initial client and owner inquiries.
- [ ] Schedule appointments and property viewings.
- [ ] Update basic client contact information.
- [ ] Update basic property owner contact information.
- [ ] Route support requests and tickets to the appropriate specialised staff.