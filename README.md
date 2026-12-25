# kubo-kolibri

**Curriculum-mapped bridge between KUBO and Kolibri — one interface, content comes to the student.**

## The Problem

Schools in low-resource contexts that use both a school management system and a content platform end up with two disconnected interfaces. Teachers must manually find content that matches their lesson plan. Students must navigate a content library designed for self-directed learners, not for a classroom following a curriculum.

## The Vision

KUBO knows *what* is being taught — subjects, topics, terms, assessments, which student is in which class. Kolibri knows *how* to teach it — exercises, videos, interactive content, all working offline on a Raspberry Pi.

**kubo-kolibri** connects them so that:

- A **student** opens KUBO and sees exercises and videos matched to what they're studying this week — no second login, no navigating Kolibri's menu
- A **teacher** assigns a topic and the relevant Kolibri content is already there — exercises for practice, videos for explanation
- **Progress flows back** into KUBO's reporting — the teacher sees one unified view of scores, attendance, and content mastery
- The **adaptive difficulty** engine serves the right exercise at the right level (the binary-search approach from the [original 2017 prototype](https://blog.learningequality.org/curriculum-mapping-ka-lite-in-the-gambia-aligning-content-to-facilitate-adoption-in-a-primary-f53f1dceed28))

## How It Works

```
┌─────────────────────────────────────────────────┐
│                  KUBO (Laravel)                  │
│                                                  │
│  Student Dashboard / Teacher View / Reports      │
│       ┌──────────────────────────────┐           │
│       │     kubo-kolibri bridge      │           │
│       │                              │           │
│       │  Curriculum ←→ Content Map   │           │
│       │  Embedded Renderer (iframe)  │           │
│       │  Progress Sync               │           │
│       │  Adaptive Engine             │           │
│       └──────────┬───────────────────┘           │
└──────────────────┼───────────────────────────────┘
                   │ REST API (localhost)
┌──────────────────┼───────────────────────────────┐
│              Kolibri (Django)                     │
│                                                  │
│  ContentNode API    Channel API    Progress API   │
│  Perseus Renderer   Video Player   HTML5 Apps     │
│                                                  │
│  All running on the same Raspberry Pi / server    │
└──────────────────────────────────────────────────┘
```

### What we build vs. what we reuse

**We reuse from Kolibri** (not reinvented):
- Content renderers — Perseus for Khan-style exercises, video player, HTML5 app container, PDF viewer
- Content packaging — channels, content nodes, metadata, difficulty tagging
- Offline content distribution — importing channels without internet
- The entire content library — Khan Academy, CK-12, PhET, and hundreds of openly licensed channels

**We build in kubo-kolibri:**
- **Curriculum mapping model** — links KUBO topics/subjects to Kolibri content nodes
- **Embedded content renderer** — serves Kolibri's renderers inside KUBO's UI via iframe with message passing
- **Progress sync** — reads Kolibri attempt/mastery logs, writes them into KUBO's assessment/reporting pipeline
- **Adaptive content engine** — given a topic and a student's level, selects the right content node
- **Teacher tools** — assign content to a class/topic, preview, override the automatic mapping

### Kolibri API surface used

| Kolibri Endpoint | Purpose |
|---|---|
| `ContentNodeViewset` | Browse and filter content by topic, kind, difficulty |
| `ContentNodeTreeViewset` | Navigate content hierarchy (topic → subtopic → exercise) |
| `ContentNodeSearchViewset` | Full-text search when mapping curriculum |
| `ChannelMetadataViewSet` | List available content channels |
| `ContentNodeProgressViewset` | Read student mastery and progress |
| `UserContentNodeViewset` | Personalized recommendations (next steps, resume) |

### Data model

```
curriculum_maps
├── id
├── school_id          → KUBO school
├── subject_id         → KUBO subject
├── topic_id           → KUBO topic (nullable — subject-level mapping)
├── kolibri_channel_id → Kolibri channel UUID
├── kolibri_node_id    → Kolibri content node UUID
├── content_kind       → exercise | video | html5 | document
├── display_order
└── mapped_by          → user who created the mapping

content_progress
├── id
├── user_id            → KUBO student
├── curriculum_map_id  → which mapping
├── kolibri_log_id     → reference to Kolibri attempt log
├── score              → normalized 0-100
├── completed          → boolean
├── time_spent         → seconds
└── synced_at
```

## Origin

This project continues work started in 2017 at The Swallow school in The Gambia, where KA Lite content was manually mapped to the Gambian Math curriculum to facilitate adoption in a primary school. The original approach — aligning content with lesson plans so teachers don't need to learn a new tool — proved effective. Nine years later, both platforms have matured:

- **KUBO** now supports multi-school deployments, configurable assessment types, grading scales, and school-level tenancy
- **Kolibri** (KA Lite's successor by Learning Equality) has a rich REST API, plugin architecture, content renderers, and hundreds of openly licensed content channels

The missing piece has always been the bridge.

## Tech Stack

- **KUBO side**: Laravel package, installable in any KUBO instance
- **Kolibri side**: Standard Kolibri installation, accessed via its REST API on localhost
- **Communication**: HTTP between Laravel and Django on the same machine (both on the Pi)
- **Content rendering**: Kolibri's built-in renderers served via iframe in KUBO's Blade/Vue templates
- **Progress sync**: Cron or event-driven polling of Kolibri's progress API

## Setup & Operations

The bridge talks to Kolibri over HTTP using the credentials in your KUBO `.env`:

```
KOLIBRI_URL=http://localhost:8080
KOLIBRI_USERNAME=<kolibri superuser>
KOLIBRI_PASSWORD=<their password>
KOLIBRI_LEARNER_SECRET=<random string for derived learner passwords>
```

Different Kolibri installs end up with different device settings depending on
how the setup wizard was run (server mode vs. app mode, whether a
`DeviceSettings` row exists, etc.). To keep that drift out of day-to-day
concerns, run:

```
php artisan kolibri:reconcile
```

It checks that Kolibri is reachable, that there is exactly one facility, and
that the `.env` admin can log in over HTTP. If login already works, it is a
no-op — three HTTP calls and done. If login fails, it falls through to a
`kolibri manage shell` repair: flips `allow_other_browsers_to_connect`,
creates the admin user if missing, resets the password if it has drifted, and
grants superuser permission if needed. Then it re-verifies login.

`start.sh` runs reconcile automatically before Laravel and Vite, so a fresh
laptop or reflashed Pi reaches the same baseline as a working production
install without manual setup-wizard steps.

`--dry-run` shows what the repair script would do without writing anything.

### Mirror the school into Kolibri

Kolibri needs its own classrooms and learner accounts before a pupil can open an
exercise. `kolibri:provision` creates them from KUBO's roster:

```
php artisan kolibri:provision [--schoolyear=<id>] [--all] [--dry-run]
```

For the current school year (or the one you pass), it provisions the facility,
one Kolibri classroom per class, and one learner per enrolled pupil, and writes
the resulting Kolibri ids back onto the KUBO records (`kolibri_facility_id`,
`kolibri_classroom_id`, `kolibri_user_id`). Learner passwords are derived from
`KOLIBRI_LEARNER_SECRET`, so KUBO can open a pupil's Kolibri session server-side
without ever storing one.

It is idempotent, and safe to re-run against a Kolibri that already holds some of
this: a classroom is matched by name and a learner by username *before* either is
created. So a re-provision — after restoring a KUBO backup onto a Kolibri that
was left in place, say — reuses the existing accounts instead of failing on
Kolibri's duplicate-name rejection (which, because provisioning a class aborts
when its classroom can't be made, would otherwise silently link no learners at
all). `--dry-run` reports what it would create without writing.

### How a pupil reaches the content

A pupil's browser never talks to Kolibri directly. When a pupil opens an
exercise, KUBO establishes their Kolibri session server-side (with the derived
password above) and serves the content back through its own reverse proxy at
`/kolibri-proxy/…`, same-origin with the rest of KUBO. So Kolibri only has to be
reachable *from the KUBO server*: it can stay bound to localhost and never needs
to be exposed publicly — true on a classroom Pi, and true when KUBO itself sits
on the public internet (e.g. a hosted demo).

```
  Browser                     KUBO (Laravel)              Kolibri (Django,
  (pupil already              + kubo-kolibri              bound to localhost —
   signed into KUBO)                                       never public)
      │                            │                            │
      │  GET /learn/exercise/42    │                            │
      ├───────────────────────────>                            │
      │                            │  POST /api/auth/session/   │
      │                            │  username + password       │
      │                            │  derived from the secret   │  ← browser never
      │                            ├───────────────────────────>│    sees a Kolibri
      │                            │     Set-Cookie: kolibri=…   │    password
      │                            │<───────────────────────────┤
      │  200, Set-Cookie:          │                            │
      │  kolibri=… ;               │  (KUBO hands the browser   │
      │  Path=/kolibri-proxy/ ;    │   only this cookie, scoped │
      │  HttpOnly                  │   to the proxy path)       │
      │<───────────────────────────                            │
      │                            │                            │
      │  GET /kolibri-proxy/…      │                            │
      │  Cookie: kolibri=…         │  forwards ONLY Kolibri     │
      ├───────────────────────────>  cookies, host pinned      │
      │   (KUBO auth required)     │  (no admin creds, no       │
      │                            │   KUBO session, SSRF-      │
      │                            │   guarded)                 │
      │                            ├───────────────────────────>│
      │                            │      exercise HTML / JS    │
      │        content             │<───────────────────────────┤
      │<───────────────────────────                            │
```

**Without the derived password.** With the `kolibri-delegated-session` plugin
enabled in Kolibri (see [`kolibri-plugin/`](kolibri-plugin/README.md)) and
`KOLIBRI_DELEGATED_SESSION=true` in KUBO's `.env`, KUBO asks Kolibri for the
pupil's session as the admin instead of logging in with a derived password. The
rest of the flow above is unchanged. To see whether the plugin is installed and
working:

```
php artisan kolibri:check-session
```

It opens a session for one pupil, checks whose it is, signs it out again, and says
what to do when something is wrong. If the plugin does not answer while the switch
is on, pupils can still work: KUBO falls back to the derived password and logs a
warning with the reason. There is one exception. When Kolibri says the account has
more rights than a learner, KUBO does not try the password, and the pupil sees that
the sign-in failed.

`KOLIBRI_LEARNER_SECRET` stays needed, for new accounts and for the fallback.

On a shared computer, signing out of KUBO removes the Kolibri cookies too, and so
does a failed Kolibri sign-in. The next pupil never continues in the previous
pupil's session.

The pupil acts as their own Kolibri learner, with learner-only privileges. The
proxy route is behind KUBO's own auth; it forwards only Kolibri's cookies (never
KUBO's session or an admin credential) and pins every request to the Kolibri
host, so a crafted sub-path can't be turned into a request to somewhere else.

To verify that the curriculum mappings stored in KUBO still resolve to
content that lives in the local Kolibri (catches missing channels or
nodes after a backup/restore or partial import):

```
php artisan kolibri:check-content [--detail]
```

It groups by channel so the failure mode "channel never imported" reports
once instead of N times. Exits non-zero if anything is missing.

### Bundled curricula

The package ships ready-made curricula (skill graph, prerequisite edges, and
Kolibri content mappings) as JSON fixtures in `resources/curricula/`. Installing
one gives a fresh school a working /learn surface without hand-mapping content:

```
php artisan kolibri:install-curriculum --list
php artisan kolibri:install-curriculum gambia-mathematics [--dry-run]
```

It is idempotent: skills match on (school, subject, grade, name) and mappings
on (school, subject, node id), so re-running updates in place and keeps
anything a teacher mapped locally. Headmasters can also install from the KUBO
Settings UI via `POST kolibri/curricula/{slug}/install`. The subject and the
grades named in the fixture must already exist in the school; the mapped
channel must be imported in Kolibri (`kolibri:check-content` verifies).

### KOLIBRI_HOME caveat

If the running Kolibri server is started by a systemd unit under a different
user than the one running `php artisan` (common on Pi deployments),
`kolibri manage shell` reads a different SQLite file than the live server,
so any repair would write into the wrong DB. Reconcile only invokes the
shell when login actually fails; in that case set `KOLIBRI_HOME=<path>` to
point at the live server's home directory, or run the command as the same
user that runs the Kolibri service.

## Status

Early development. Architecture and curriculum mapping model in progress.

## License

MIT
