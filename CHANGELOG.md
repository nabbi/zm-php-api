# Changelog

## 2.0.0-rc.3 (2026-11-28)

Parity with ZoneMinder master `561b3810c`.

- A save with null for a NOT NULL column is a 400 with the field error, as
  an empty list already was, not a 500 (master 65730848d). A NOT NULL
  `TIMESTAMP`, and a column the model fills itself but left null on that
  save, are refused too; `docs/compatibility.md` lists them.
- A tag add needs a Name: a missing or blank one is a 400 (master
  8a107cfef).
- A frame edit checks its values first: a bad Score, Type or TimeStamp is a
  400 with the field errors and nothing is written (master 7397e5f59).
- Tests pin two fixes this API already had: a filter list given with `=` or
  `<>` is IN or NOT IN (master 7b832e366), and an edit never takes the row's
  Id from the body (master 561b3810c).

## 2.0.0-rc.2 (2026-11-28)

Parity with ZoneMinder master `8df02cd79` (the CakePHP API's fixes and
features since `855683051`), each port with a unit test that fails before it,
on master and release-1.38. Where master is looser, this API keeps its own
rule; `docs/compatibility.md` lists every difference.

- Answers: add answers `{"message":"Saved","id"}` and a non-POST add is a
  400; edit takes only POST or PUT and answers with `message`; a failed save
  is a 400 with the field errors; delete answers `{"message":"Deleted"}`, or
  a 500 when it fails.
- Validation: values are checked against their column (single value, NOT
  NULL, number range, decimal, date, enum, length) and against master's
  per-model rules (required names, unique names, monitor references and
  paths, zone coordinates, config values by type, and more). A field
  answers its first failing rule, as CakePHP does.
- Groups: a delete moves the child groups up in one transaction instead of
  dropping them; a parent loop is refused; groups the user may not view are
  hidden.
- Monitors and zones: deleted monitors are hidden from the list and are a
  404 to their actions; monitor add starts zmc and creates the All zone;
  zone writes reload zmc; daemon status and control report failures.
- Deletes still in use are refused (servers, storage areas, camera models,
  manufacturers); a user delete removes their preferences in the same
  transaction.
- Secrets: storage Url credentials are shown only to System Edit and Url is
  not filterable; config delete refuses System and Readonly options; a short
  auth hash secret is refused; an admin edit with an empty Password keeps the
  password; a password of "0" is now hashed.
- Filters: named filters on servers, states, manufacturers, camera models,
  encoder templates, zones, zone presets and logs; monitors take sort,
  direction and query-string filters; malformed IS, IN, nested lists, sort
  lists, limit and page are a 400.
- New: `events/video`, `events/archiveBulk`, `tags/assign` and
  `tags/unassign`, PTZ commands (`controls/command/<id>`,
  `monitors/<id>/control`), snapshots from `MonitorIds` (master only), and
  an event count per tag.
- CORS matches an IPv6 Origin.
- Filter operators are master's list: AND, &&, &, ~, ^, DIV, -, %, MOD, +,
  SOUNDS LIKE and NOT IN are a 400 (66534da715).
- Events index: an event without a stored MaxScoreFrameId gets the FrameId
  of its highest scoring frame, as view does (c9de8488d5).
- Controls: index and view need System View or Control View, as on master,
  so PTZ clients can read a monitor's control definition.
- Logs: entries are addressed by Id (view, edit, delete `logs/<Id>`) and add
  answers the new Id, as on master; an add without TimeKey is a 400 instead
  of being stamped now (7c466cee05).

## 2.0.0-rc.1 (2026-11-08)

First public release, as a release candidate: the ZoneMinder release that
carries the API fixes its unit tests reproduce is still in the works, so the
2.0.0 final follows that release. Packaged as a tarball on the GitHub release
(`tools/package.sh`), built and tested by CI (`.github/workflows/`) against
ZoneMinder master and release-1.38 on PHP 8.1, 8.3 and 8.4. Gentoo: the
`www-misc/zoneminder` ebuild in the
[oubliette overlay](https://github.com/nabbi/oubliette-overlay) builds
ZoneMinder with this API (`USE=apiv2-php`) or with CakePHP (`USE=apiv2-cake`).

Numbered after the API it serves (API v2, `apiversion` 2.0); was 0.1.0 before.

First version as its own repository. It began as a ZoneMinder branch that
replaced CakePHP in the tree, then:

- Packaging: `tools/zm-overlay.sh` layers it onto a ZoneMinder source tree,
  for distribution packages and test builds.
- Ported from ZoneMinder master since the import: restart zmc and zmcontrol.pl
  after an API monitor edit through `ZM\Monitor` (`25dba3267`); a password
  change sets `TokenMinExpiry`, so the user's tokens issued before it are
  refused (`#5455`, GHSA-5w6w); area permission checks
  (`Controller::requirePermission()`) count the user's role (User_Roles) as
  well as their own field, as `ZM\User::canView()/canEdit()` and the web UI
  do, in every area (CakePHP's API does so for Events only, GHSA-rmf7), and an
  area that is not a permission fails closed. All-digit filter field names
  (`0:1=1`, GHSA-xqfr) were already refused as unknown columns; a test pins it.
- Security: 18 hardening changes over CakePHP's behaviour, each with a unit
  test (`SECURITY.md`).
- zmu gets `-U` with `-A` when it has to use an auth hash.
- Runs on ZoneMinder 1.38 as well as master: `api/src/Compat.php` probes
  for what 1.38 lacks (`zm_authenticate_request()`, `zmDbConn()`,
  `zm_session_regenerate_id_login()`, the EncoderTemplates and Notifications
  tables, frames keyed by event and frame number) and answers as on master.
  `tests/run.sh` passes against both trees.
- Fewer database round trips: table columns are kept in APCu (60 s, keyed
  by ZoneMinder's version and database version) instead of a `SHOW COLUMNS`
  per model and joined table on every request, and the API's statements are
  prepared client-side (one round trip instead of three; PHP 8.1 and later,
  where the value types are the same).
- Fewer statements per call: an access token's user and permissions are kept
  5 s in APCu (`TokenCache`; changes made outside the API apply within those
  5 s, user edits through the API at once); event lists and views skip reading
  every monitor when the user may view them all; monitor and event view drop
  their existence check, and event view reads its neighbours and frame ids in
  one statement (monitor view 8 statements to 3 with a cached token, event view
  18 to 7, monitor list 7 to 3).
- Measured on ZoneMinder master (`1fc6630d7`, 9 common API calls, 64
  concurrent clients): 2,624 requests/s, p95 22.4 ms, against CakePHP's 1,581
  requests/s, p95 58.7 ms, on the same build and data (~1.7x); responses
  byte-identical to CakePHP's.

- API reference: `docs/openapi/openapi.json` (OpenAPI 3.1) documents every
  action, its URLs, parameters, the permissions it needs, and its answers'
  statuses and bodies, taken from the contract suite's recorded answers.
  `make docs` serves it rendered (Redoc). `test_api_openapi.php` fails when an
  action is added or removed without the document following, or when a
  documented URL routes to another action. A row field whose column may be
  NULL is documented as nullable, inside join rows (`EventsTag`) too.

- Web server: `docs/webserver.md` (nginx location order, Apache, next to API
  v3, the API reference); `contrib/webserver/nginx.conf` sends every `/zm/api/`
  path to the front controller, as Apache's rules already do.

- `monitors/alarm/.../command:on` takes an optional `cause` (query or body),
  passed to `zmu --cause` so the event records it in place of "Forced Web"
  (the ZoneMinder change that adds it). Only letters, digits, spaces and plain
  punctuation are kept, cut to 31 bytes on a character boundary. Where zmu has no `--cause` (1.38,
  master before that change) it is not passed: such a zmu would print its
  usage and not force the alarm. `test_api_alarm_cause.php`.

See `SECURITY.md` for every intended difference from CakePHP's API.
