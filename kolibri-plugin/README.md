# Kolibri Delegated Session Plugin

## What is this?

A Kolibri plugin with one endpoint: a signed-in facility admin asks for a session
that belongs to a learner of their facility.

It is for systems that show Kolibri content behind their own login, such as a
school management system that already knows which learner is at the screen.
Without it, such a system can only reach a learner's session with the learner's
password, so it has to know or set that password. With it, passwords stay inside
Kolibri.

It has no settings, no database tables and no frontend, and needs no internet.

## How can I install this plugin?

1. Build the wheel, on any computer with Python and internet:

   `pip wheel --no-deps --wheel-dir dist ./kolibri-plugin`

2. Install it into the Python that runs Kolibri. For Kolibri from the Debian
   package, as on most Raspberry Pis, that is the system Python:

   `sudo pip install --no-index --break-system-packages kolibri_delegated_session_plugin-*.whl`

   Leave out `--break-system-packages` on Debian 11. For Kolibri in a virtual
   environment, use the `pip` of that environment, without `sudo`.

3. Enable it, as the user that runs Kolibri (`cat /etc/kolibri/username`):

   `kolibri plugin enable kolibri_delegated_session_plugin`

4. Restart Kolibri: `sudo systemctl restart kolibri`, or `kolibri-server` if that
   package is installed.

To upgrade, repeat steps 1, 2 and 4. After an upgrade of Kolibri or of the
operating system, check that `kolibri plugin list` still shows the plugin: a new
Python version does not see what was installed for the old one.

To remove it, run `kolibri plugin disable kolibri_delegated_session_plugin`,
uninstall it with `pip`, and restart Kolibri.

## Usage

```
POST /delegated-session/api/session/
Cookie: kolibri=<admin session>; kolibri_csrftoken=<token>
X-CSRFToken: <token>

{ "user": "<facility user id>" }
```

```
201 Created

{
  "session": { "cookie": "kolibri", "value": "<session key>" },
  "csrf": { "cookie": "kolibri_csrftoken", "token": "<token>" }
}
```

The caller sets the two cookies in the learner's browser, on the address where
that browser reaches Kolibri. The response carries a live session key: use
localhost or TLS, and do not log it.

Errors have the same shape as Kolibri's own, `[{ "id": "...", "metadata": {} }]`:

| Status | `id` | When |
|---|---|---|
| 400 | `REQUIRED`, `NULL`, `INVALID` | no user id, or not a valid one |
| 403 | `NOT_AUTHENTICATED` | nobody is signed in |
| 403 | `PERMISSION_DENIED` | the caller is not an admin, or the CSRF token is missing |
| 403 | `TARGET_IS_NOT_A_LEARNER` | the user has a role or device permissions |
| 404 | `NOT_FOUND` | no such user in a facility the caller is an admin of |

## Security

- **Who may ask.** An admin of the learner's facility, or a device superuser. Both
  can already set that learner's password in Kolibri and sign in with it, so this
  gives them no new reach.
- **For whom.** Learners only. A user with any role or device permission is
  refused, so the endpoint cannot be used to gain rights.
- **What it gives.** An ordinary learner session, opened with Django's `login`. It
  can do what the learner can do. Kolibri has no session limited to content.
- **How long.** Until sign-out, or 20 minutes without use, also on a device where
  Kolibri 0.20 is set to never sign anyone out. An open Kolibri page counts as use.
- **What it records.** One line in Kolibri's log for each session and each refused
  user, with ids and no names.

The admin's own session does not change. On a shared computer, the calling system
has to remove the two cookies when its own user signs out.

## Which versions of Kolibri?

Kolibri 0.17 and later.

| Kolibri | Automatic tests | Running server, 40 learners at once |
|---|---|---|
| 0.17.5 | pass | works |
| 0.18.4 | pass | works |
| 0.19.5 | pass | works, also with `kolibri-server` (nginx and uwsgi) |
| 0.20.0 beta 1 | pass | works |
| `develop` | pass, as a package in Kolibri's own repository | not tried |

On 0.19.5, two learners also did an exercise one after the other in the same
browser, and each answer was saved on the right account.

It has not been tried on a Raspberry Pi yet.

## Development

The package follows the recipe for Kolibri's own plugins in
[`python_packages/`](https://github.com/learningequality/kolibri/tree/develop/python_packages),
and Kolibri's lint rules. To run the tests against a released Kolibri, use a
scratch home, never that of a live Kolibri:

```
export KOLIBRI_HOME=/tmp/kolibri-test && mkdir -p $KOLIBRI_HOME
pip install kolibri setuptools .
kolibri plugin enable kolibri_delegated_session_plugin
kolibri manage test test
```

GitHub runs them on every supported release, and each week against Kolibri's
`develop`, so that a change there shows up before it reaches a school.

## Use with KUBO

Install the plugin, then let KUBO try it:

`php artisan kolibri:check-session`

It opens a session for one pupil, checks whose it is, signs it out, and says what
to do if any of that fails. When it works, set `KOLIBRI_DELEGATED_SESSION=true` in
KUBO's `.env`. Set it back to `false` before you remove the plugin.
