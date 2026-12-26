# kubo-kolibri

Shows [Kolibri](https://learningequality.org/kolibri/) exercises and videos inside
[KUBO](https://github.com/kubo-global/kubo-school-platform), matched to the school's curriculum.
Pupils sign in once, in KUBO, and practise there. Their results come back to KUBO.

It is a Laravel package. KUBO and Kolibri run on the same server in the school, often a Raspberry
Pi, and need no internet. It is experimental: in KUBO the modules *Kolibri Library* and *Student
Learn* are off until a school turns them on.

This repository also holds [`kolibri-plugin/`](kolibri-plugin/README.md), a small Kolibri plugin
that opens a learner's session without the learner's password.

## What it does

- **Maps content to the curriculum.** Each skill has its Kolibri exercises and videos, and knows
  which skills come before it. A ready-made mathematics curriculum for The Gambia is included.
- **Shows the content in KUBO.** Kolibri draws the exercise, KUBO passes it on. The browser never
  talks to Kolibri directly.
- **Brings results back.** KUBO reads the attempts from Kolibri, updates how well the pupil masters
  the skill, and picks what to practise next.
- **Lets teachers write exercises.** They become a Kolibri channel on the same server.

## Set up

KUBO installs this package with Composer from a folder next to it, so clone both side by side:

```
git clone https://github.com/kubo-global/kubo-kolibri
git clone https://github.com/kubo-global/kubo-school-platform
```

Set up KUBO as [its README](https://github.com/kubo-global/kubo-school-platform#development) says,
and add Kolibri to its `.env`:

```
KOLIBRI_URL=http://localhost:8080
KOLIBRI_USERNAME=<kolibri superuser>
KOLIBRI_PASSWORD=<their password>
KOLIBRI_LEARNER_SECRET=<a long random text>
```

Learner passwords are made from `KOLIBRI_LEARNER_SECRET`. Choose it once and keep it: with another
secret, KUBO can no longer sign in the accounts it made.

Then, in KUBO's folder:

```
php artisan kolibri:reconcile                             # check the connection, repair it if needed
php artisan kolibri:install-curriculum gambia-mathematics # skills and the content that goes with them
php artisan kolibri:check-content                         # is that content in this Kolibri?
php artisan kolibri:provision                             # a Kolibri account for every pupil
```

The subject and grades of the curriculum must already exist in KUBO, and its channel must be
imported in Kolibri. All of these can be run again safely.

## Commands

| Command | What it does |
|---|---|
| `kolibri:reconcile` | Checks that Kolibri answers, has one facility and accepts the admin from `.env`. Repairs the admin account only when signing in fails. `--dry-run` shows the repair. |
| `kolibri:provision` | Makes a classroom per class and a learner per pupil for the current school year, or for `--schoolyear=<id>`. Reuses what is already there, also after a restored backup. `--dry-run` shows what it would make. |
| `kolibri:install-curriculum` | Installs an included curriculum. `--list` shows them. Keeps what teachers mapped themselves. |
| `kolibri:check-content` | Checks that all mapped content is in this Kolibri, and says which channel is missing. Fails when anything is. |
| `kolibri:check-session` | Checks the [plugin](kolibri-plugin/README.md) by opening a session for one pupil and closing it again. |
| `kolibri:sync` | Reads progress from Kolibri and updates the skills. |
| `kolibri:backfill-map-titles` | Fills in missing titles of mapped content. |
| `kolibri:remove-maps-by-keyword` | Lists mapped content with certain words in its title, by default US units and dollars. `--apply` removes it. |
| `kubo:generate-channel` | Makes a Kolibri channel of the exercises teachers wrote. |

## How a pupil reaches the content

KUBO signs the pupil in to Kolibri on the server and passes the content on through its own address,
`/kolibri-proxy/…`. Only the KUBO server has to reach Kolibri, so Kolibri can stay closed to the
network, also when KUBO is on the public internet.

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

- The pupil works as their own Kolibri learner, with a learner's rights only.
- The proxy is behind KUBO's sign-in. It passes on Kolibri's cookies only, never KUBO's session or
  the admin's, and sends every request to the one Kolibri server.
- Signing out of KUBO removes the Kolibri cookies too, and so does a failed Kolibri sign-in. On a
  shared computer the next pupil never continues in someone else's session.

### Without the derived password

With the [plugin](kolibri-plugin/README.md) in Kolibri and `KOLIBRI_DELEGATED_SESSION=true` in
KUBO's `.env`, KUBO asks Kolibri for the pupil's session as the admin and does not need the
password. The rest stays the same.

If the plugin does not answer, KUBO uses the derived password and logs a warning with the reason.
There is one exception: when Kolibri says that the account has more rights than a learner, KUBO does
not try the password and the pupil sees that signing in failed. `KOLIBRI_LEARNER_SECRET` stays
needed, for new accounts and for this fallback.

## When `kolibri:reconcile` repairs the wrong Kolibri

The repair uses `kolibri manage`, which opens the data folder of the user who runs it. When Kolibri
runs as a service under another user, that is the wrong folder. Set `KOLIBRI_HOME=<path>` to the folder of the running
server, or run the command as the user Kolibri runs as.

## In the code

| Folder | What is there |
|---|---|
| `src/Client` | Talks to Kolibri's API |
| `src/Services` | Accounts, sessions, progress, the skill graph and making channels |
| `src/Http/Controllers/ProxyController.php` | Passes Kolibri's pages on to the browser |
| `resources/curricula` | The included curricula, as JSON |
| `kolibri-plugin` | The Kolibri plugin (Python), with its own tests |
| `docs/proposals` | Our proposal to Learning Equality about learner sessions |

The PHP code is tested in `kubo-school-platform` (`tests/Feature`).

## Where it comes from

In 2017, KA Lite content was mapped by hand to the Gambian mathematics curriculum at a primary school
in The Gambia ([the story](https://blog.learningequality.org/curriculum-mapping-ka-lite-in-the-gambia-aligning-content-to-facilitate-adoption-in-a-primary-f53f1dceed28)).
Matching content to the lesson plan worked, because teachers did not have to learn another tool. This
package does the same with Kolibri, the successor of KA Lite.

## License

[MIT](LICENSE)
