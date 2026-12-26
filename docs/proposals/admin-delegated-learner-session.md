# Proposal: open a learner session as an admin

*Status: request for comment, addressed to Learning Equality.*

## In short

A system that shows Kolibri content behind its own login needs a Kolibri session
for the learner at the screen. Today it can only get one with the learner's
password. We built a small plugin that lets a facility admin ask for that session
instead. It works, and we would like to know whether this belongs in Kolibri, and
in what form.

## The problem

KUBO is an offline-first school management platform. It runs next to Kolibri on
the same machine in the school, often a Raspberry Pi. Pupils open Kolibri
exercises inside KUBO, where they are already signed in.

For Kolibri to record progress on the right account, the browser needs a session
for that pupil. `POST /api/auth/session/` asks for a password, so KUBO has to know
it. It therefore sets every pupil's Kolibri password to a value derived from one
shared secret. If that secret leaks, so do all the passwords. No system that only
shows content should be in charge of passwords.

## What we built

[`kolibri-plugin/`](../../kolibri-plugin/README.md): one endpoint, less than 150
lines, no models, no settings, no frontend.

```
POST /delegated-session/api/session/   as a facility admin
{ "user": "<facility user id>" }
```

It answers with a session key and a CSRF token for that learner. Its limits:

- The caller must be an admin of the learner's facility. Such an admin can already
  set the learner's password and sign in with it, so nobody gains new reach.
- Only learners. Anyone with a role or device permission is refused.
- The session ends at sign-out, or after 20 minutes without use.
- Every session is logged, with ids only.

It is tested on Kolibri 0.17 to 0.20 beta 1. We also placed it in
`python_packages/` on a copy of `develop`, following `python_monorepo.md`. The only
change needed was the `[tool.uv.sources]` entry from that guide. Its tests and
Kolibri's lint rules pass there.

## Why not the OpenID Connect plugin?

It is the right choice when a school already has an identity provider. For a
system next to Kolibri it asks for more:

- The school system has to become an OpenID Connect provider, and the browser has
  to reach both systems at addresses that each of them knows. On a school network
  without fixed names that breaks easily.
- It finds the user by username, over all facilities, and creates one when there
  is none. An integration that already holds the facility user id wants exactly
  that user, or an error.

## Questions for Learning Equality

1. Is there already a supported way to do this that we missed?
2. If not, would you want it in Kolibri: in `kolibri.core.auth`, as a package in
   `python_packages/`, or as a plugin that others maintain?
3. The session can do everything the learner can. An embedded exercise needs only
   content and progress. Would a narrower session be welcome? A plugin cannot add
   that by itself.

We are glad to do the work, in the form you prefer.
