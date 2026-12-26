# Changelog

## 0.3.0

- The package is now `kolibri-delegated-session-plugin`, and the plugin
  `kolibri_delegated_session_plugin`, like Kolibri's own plugins. The address of
  the endpoint is the same. If an earlier version is installed, disable and
  uninstall `kolibri_delegated_session` first.
- The answer no longer repeats the user id and the facility.
- The tests moved to `test/` and also run inside Kolibri's own repository.

## 0.2.0

### Security

- A user who may manage the content of the device is refused. Before, only roles
  and superusers were, so a session could carry more rights than a learner has.
- An admin gets the same answer for a user of another facility as for a user who
  does not exist.
- A session expires after 20 minutes without use, also on a device where
  Kolibri 0.20 is set to never sign anyone out.
- The response, which carries a live session key, is marked `no-store`.

### Changed

- Errors use Kolibri's own ids: `PERMISSION_DENIED` replaces
  `NOT_AN_ADMIN_OF_THIS_FACILITY`, and `NOT_FOUND` replaces `USER_NOT_FOUND`.
- A malformed request answers 400. Before it was 404, or a server error.
- The log names the admin and the learner by id only. Refused targets are logged.
- Needs Kolibri 0.17 or later. On 0.16 the plugin could not load its address.

### Added

- The plugin appears in `kolibri plugin list`.

## 0.1.0

- First version.
