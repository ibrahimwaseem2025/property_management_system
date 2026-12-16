# Supplement S1 — Container Architecture (C4 Level 2) & Deployment

**Status:** New supplement; does not modify `02-conceptual-and-domain-model.md` §1
(the C4 **Level 1** context diagram lives there and is not redrawn).
**Notation:** C4 container diagram and UML deployment diagram, rendered with Mermaid
`flowchart` (Mermaid has no native C4/deployment syntax — see `06-…` §3).
**Question answered:** which runtime containers/nodes exist, what runs in each, and
how do they communicate? (`02` answers only "who uses the system".)

## 1. Container diagram (C4 Level 2) — Implemented

```mermaid
flowchart TB
    Browser["Browser<br/>Vue 3 + TypeScript SPA<br/>(Inertia pages, Echo client)"]
    subgraph AppC["Container: app (Docker, supervisor-managed)"]
        NGINX["nginx<br/>HTTP entry, static /build/assets"]
        PHP["php-fpm — Laravel 13<br/>Inertia responses, Fortify auth,<br/>workspace middleware, Horizon entry"]
        VITE["Vite dev server<br/>(development only)"]
        REV["Reverb<br/>WebSocket server :8080"]
        HOR["Horizon (queue workers)<br/>Redis queue consumer"]
        SCHED["Scheduler<br/>schedule:work"]
        PULSE["Pulse check/work<br/>monitoring recorders"]
    end
    PG[("PostgreSQL 17<br/>primary datastore<br/>SQLite in tests only")]
    REDIS[("Redis 7<br/>cache, sessions, queue,<br/>permission cache, locks")]
    MAILPIT["Mailpit (dev)<br/>SMTP sink :8025/1025"]
    GOT["Gotenberg 8<br/>Office/PDF -> image previews"]
    NGINX --> PHP
    Browser --> NGINX
    Browser -. "dev assets/HMR" .-> VITE
    Browser -- "Echo/WebSocket" --> REV
    PHP --> PG
    PHP --> REDIS
    HOR --> REDIS
    HOR --> PG
    SCHED --> PG
    PHP --> GOT
    PHP -. "dev mail" .-> MAILPIT
    REV -. "broadcasts via Redis/module events" .-> PHP
```

**Reading notes (each link evidenced):**

- The `app` service is **one Docker container** running many supervisor programs — not
  microservices: `docker/supervisord.conf` defines `php-fpm`, `vite`, `nginx`, `reverb`,
  `horizon`, `pulse-check`, `pulse-work`, `scheduler` (plus `inertia-ssr`, autostart off).
  Frontend and backend are therefore *not* separately deployed containers in development.
- Browser↔Laravel is Inertia (server‑rendered page props + XHR visits), not a public
  REST API split; `Browser --> NGINX --> PHP` is the only HTTP path. Vite is published
  1:1 (`docker-compose.yml:9-12`) so the browser loads HMR/assets from the same host.
- PostgreSQL and Redis are separate compose services with healthchecks and named volumes
  (`docker-compose.yml:29-53`); the app `depends_on` both as healthy (`:23-27`).
- Redis carries **five** evidenced roles: cache (`CACHE_STORE=redis`), queue
  (`QUEUE_CONNECTION=redis`), sessions, Spatie permission cache, locks
  (`.env.example:46,53`; `AGENTS.md` performance posture).
- Reverb (`BROADCAST_CONNECTION=reverb`, `.env.example:54`) serves Echo; domain mutations
  dispatch generic `ResourceChanged` broadcasts (`01-…:31`, `05-…:224`).
- Horizon workers consume the Redis queue (conversions, notifications, mail jobs);
  the scheduler runs `schedule:work` (Pulse checks, planned R6/R7 reminders would join here).
- Gotenberg is a real compose service (`docker-compose.yml:63-68`) used for document
  previews — a fourth infrastructure container beyond the classic three.
- **Status:** Implemented. Dashed = development‑only or indirect. No SMS/payment/
  e‑signature container exists (planned/unchosen — `02-…:54`, `06-…` §4).

**Evidence:** `docker-compose.yml`, `docker/supervisord.conf`, `docker/nginx.conf`,
`Dockerfile` (supervisor entrypoint), `.env.example`, `04-…` §§2.1–2.7.

**Limitation:** container≠process. PHP‑FPM pool sizing, Horizon supervisor counts and
Reverb scaling are configuration details deliberately omitted — they are not evidenced
differences between environments in the files read.

## 2. Deployment diagram — Implemented (development compose) / Proposed (production shape)

```mermaid
flowchart LR
    subgraph Host["Developer / single-host machine"]
        subgraph Compose["docker compose stack (docker-compose.yml)"]
            A["app container<br/>nginx + php-fpm + vite + reverb<br/>+ horizon + scheduler + pulse"]
            P[("postgres:17-alpine<br/>volume postgres-data")]
            R[("redis:7-alpine<br/>volume redis-data")]
            M["mailpit<br/>(dev only)"]
            G["gotenberg:8"]
            A --> P
            A --> R
            A --> M
            A --> G
        end
        SRC["Bind-mounted source tree<br/>.:/var/www/html (+ vendor/node_modules volumes)"]
        SRC --> A
    end
    TEST["Test runtime<br/>SQLite + sync/array drivers<br/>(phpunit.xml / .env.testing)"]
    TEST -. "replaces" .-> P
```

- **Development (Implemented):** exactly the compose file above — one host, five services,
  bind‑mounted code with named `vendor`/`node_modules` volumes shadowing the mount
  (`docker-compose.yml:13-22`). Ports are env‑parameterised (`APP_HOST_PORT`,
  `VITE_HOST_PORT`, `REVERB_HOST_PORT`, `MAILPIT_HOST_PORT`).
- **Tests (Implemented):** tests do **not** deploy this stack; SQLite + in‑memory drivers
  stand in for PostgreSQL/Redis (hence driver‑guarded Pg‑only migrations, `AGENTS.md`).
  Any diagram showing tests on PostgreSQL would be wrong.
- **Production:** `Dockerfile`/entrypoint cache config/routes/views and tune OPcache in
  production (`AGENTS.md`); beyond that, **no production topology (host count, TLS,
  scaling, managed services) is evidenced in the repo.** Drawing one as fact would
  violate the evidence rule — so it is **Proposed, not drawn**: the minimum honest
  production reading is "same compose services, Mailpit replaced by real SMTP,
  Vite dev server and debug tooling off". Mark any such figure Proposed in a report.

## 3. What this supplement deliberately does not show

Separate frontend/backend deployment, Kubernetes, load balancers, CDN, or multi‑host
database replication — none is evidenced. `inertia-ssr` exists as a supervisor program
with `autostart=false` (opt‑in SSR, `AGENTS.md`) and is therefore mentioned in text,
not drawn as a live container.
