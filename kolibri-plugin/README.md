# kolibri-delegated-session

A small Kolibri plugin with one endpoint: a signed-in facility admin asks Kolibri
for a session that belongs to a learner of their facility.

It is meant for server-side integrations that show Kolibri content behind their
own login, such as a school management system that already knows which pupil is
at the screen. Without it, the only way to a learner session is the learner's
password, so the integration has to know or set that password. With it, password
management stays inside Kolibri.

Nothing in the plugin is specific to KUBO.

## Kolibri versions

| Kolibri | Plugin tests | Real server |
|---|---|---|
| 0.17.5 | pass | not tried |
| 0.18.4 | pass | not tried |
| 0.19.5 | pass | works, from pip and from the Debian package on Debian 12 |
| 0.20.0 beta 1 | pass | works, from pip |

Kolibri 0.16 and older do not work.

## Install

The plugin is one small file, a wheel, and needs no internet. Build it once on
any computer with Python and carry it to the school:

```
pip wheel --no-deps --wheel-dir dist ./kolibri-plugin
```

Install it into the Python that runs Kolibri. If Kolibri came from the Debian
package, as on most Raspberry Pis, that is the system Python:

```
sudo pip install --no-index --break-system-packages kolibri_delegated_session-*.whl
```

Debian 11 has an older `pip`: leave out `--break-system-packages` there. If
Kolibri runs from its own virtual environment, use the `pip` of that environment
without `sudo` or that option. When `pip` says it cannot find `kolibri`, it is
not the Python that runs Kolibri.

Then enable the plugin as the user that runs Kolibri, and restart Kolibri:

```
kolibri plugin enable kolibri_delegated_session
kolibri plugin list
```

With the Debian package, `cat /etc/kolibri/username` tells which user that is,
and `sudo systemctl restart kolibri` restarts it (`kolibri-server` if that
package is installed). Enabling it as another user changes that user's own
Kolibri settings and not the ones the server reads.

### With KUBO

```
php artisan kolibri:check-session
```

It opens a session for one pupil, checks whose it is, signs it out again, and
says what to do if any of that fails. Then set `KOLIBRI_DELEGATED_SESSION=true`
in KUBO's `.env`.

### Upgrade

Install the new wheel in the same way and restart Kolibri. The plugin stores
nothing, so there is nothing to migrate. After an upgrade of Kolibri or of the
operating system, check with `kolibri plugin list` that it is still there: a new
Python version does not see the old installation, and Kolibri then starts without
the plugin and disables it. Install and enable it again.

### Remove

```
kolibri plugin disable kolibri_delegated_session
sudo pip uninstall --break-system-packages kolibri-delegated-session
```

Restart Kolibri. In KUBO, first set `KOLIBRI_DELEGATED_SESSION=false`.

## The endpoint

```
POST /delegated-session/api/session/
Cookie: kolibri=<admin session>; kolibri_csrftoken=<token>
X-CSRFToken: <token>

{ "user": "<facility user id>" }
```

```
201
{
  "user_id": "...",
  "facility": "...",
  "session": { "cookie": "kolibri", "value": "<session key>" },
  "csrf":    { "cookie": "kolibri_csrftoken", "token": "<token>" }
}
```

The caller places the two values as cookies in front of the learner's browser.
The response body carries a live session key: call this over localhost or TLS,
and do not log it.

Errors have the shape of Kolibri's own, `[{ "id": "...", "metadata": {} }]`:

| Status | `id` | When |
|---|---|---|
| 400 | `REQUIRED`, `INVALID`, `NULL` | no user id, or not a valid one |
| 403 | `NOT_AUTHENTICATED` | no signed-in user |
| 403 | `PERMISSION_DENIED` | caller is not a facility admin, or the CSRF token is missing |
| 403 | `TARGET_IS_NOT_A_LEARNER` | target has a role or device permissions |
| 404 | `NOT_FOUND` | no such user in a facility the caller is an admin of |

## Rules

- The caller must be a device superuser, or an admin of the facility the learner
  belongs to. Coaches and learners are refused.
- A session is only opened for a learner. A user with any role or any device
  permission is refused, so the endpoint cannot be used to gain rights.
- Deleted users are not found, and Kolibri ends their open sessions itself.
- The caller's own session is left as it was.
- Every session is written to Kolibri's log with the ids of the admin and the
  learner, without names. It goes through Django's regular `login`, so the usual
  sign-in signals fire.

A facility admin can already set a learner's password in Kolibri and sign in with
it. This endpoint gives the same reach without changing the password, and leaves
a line in the log.

There is no rate limit. Only an admin can call it, and a whole class opening an
exercise at the same moment is normal use.

## How long a session lives

It is an ordinary Kolibri learner session. It ends:

- when it is signed out: `DELETE /api/auth/session/current/` with its own cookies
- after 20 minutes without use, or sooner if the device is set to less
- when the learner is deleted

An open Kolibri page counts as use, because it calls Kolibri every few minutes.
On a shared computer, the integration has to remove the cookies when its own user
signs out.

The session is not narrowed to content: it can do everything the learner can,
such as change their own profile where the facility allows that. Kolibri has no
narrower session to offer today.

## Tests

Run them in a scratch `KOLIBRI_HOME`, not in the home of a live Kolibri: the test
setup clears Kolibri's on-disk cache. Install the plugin first, and run them from
another folder than this one, or Python finds the plugin twice.

```
export KOLIBRI_HOME=/tmp/kolibri-test
mkdir -p $KOLIBRI_HOME
kolibri plugin enable kolibri_delegated_session
kolibri manage test kolibri_delegated_session
```

The code follows Kolibri's own lint rules: `ruff check .` and `ruff format .`

## License

MIT, like Kolibri.
