# Compatibility with CakePHP's API

The goal is the same answers for every request a client sends. A contract
suite (`testing.md`) checks recorded answers (522 records, identical to stock master),
and a parsing audit compared both APIs live, request shape by request shape.
Security differences are in `../SECURITY.md`; this file lists the rest.

## Request shapes clients send

| Client | Shapes |
|---|---|
| zmNinjaNg | Named filters with each segment `encodeURIComponent`-ed (`events/index/MonitorId%3A1/StartDateTime%20%3E%3D%3A….json?page&limit&sort&direction`), `logs/index/Component%3A…`, `server_stats/index/TimeStamp%20%3E%3D%3A…`, raw `tags/index/Events.Id:1,2`, `monitors/alarm/id:N/command:…`, `configs/viewByName/X`, `zones.json?MonitorId=`, form bodies, token in the query |
| pyzmNg (and zmeventnotificationNg's hooks) | Raw named filters with spaces (`StartTime >=:…`, `Notes REGEXP:detected`), `frames/index/EventId:`, `zones/forMonitor/N`, `PUT configs/<Id>` and `events/N` with `Model[Field]` forms, token or legacy `auth=`/`user=`+`pass=` |
| zm-py (Home Assistant) | `events/consoleEvents/1%20hour/Archived=:0`, `states/change/<quoted>`, alarm/daemonStatus named arguments |

All of them parse as in CakePHP: the path is URL-decoded once and then split
(`%3A` and `%2F` act as `:` and `/`, `+` is a space), named arguments repeat into
lists and nest with `[key]`, the query string filters `events` only when there
are no named arguments.

## ZoneMinder 1.38

The same API runs on 1.38 (`api/src/Compat.php`). It answers as it does on
master, so where 1.38's CakePHP API differs from master's, it follows master:

| Request | 1.38's CakePHP API | This API on 1.38 |
|---|---|---|
| `encoder_templates`, `notifications` | 404 (no such controller) | 404, the same: 1.38 has no such tables |
| `frames/<Id>`, `frames/view/<Id>` (and edit/, delete/) | the frame with that Id | the same: 1.38's Frames has an Id. On master one number finds no frame (master keys frames by event and frame number) |
| `frames/view/<EventId>/<FrameId>` (and edit/, delete/) | 404 `Invalid frame` (it read the first number as the Id) | that frame, as on master |
| `POST frames` for a frame number the event has already | a second row with that number | 400, as on master |
| Logins (`username=`/`password=`) | 1.38's session handling | master's (`zm_authenticate_request()`) |
| Requests authenticated by password or session (`host/getVersion`, `host/login`, ...) | no cache headers | `Cache-Control: no-store, no-cache, must-revalidate`, `Expires`, `Pragma: no-cache`, as master: its login code starts the session, and PHP adds them |
| `POST monitors` with a refused `Device` | `message` is `{"Device": ["..."]}` | `message` is a string, as master |
| `monitors/alarm/.../command:on` with `cause=` | cause dropped, the event says "Forced Web" | the same: 1.38's zmu has no `--cause`, so it isn't passed (`Compat::zmuTakesCause()`). With a zmu that has it, the filtered cause is recorded |
| `tags` add, edit, delete | 500 | they work, as on master |
| `PUT configs/edit/ZM_AUTH_HASH_SECRET` with a Value shorter than 32 characters, or the shipped default | saved (1.38's php-jwt 5 takes any key) | 400, as on master (`Compat::authHashSecretValid()`), so the secret still works after an upgrade |
| `events/video/<id>`, `events/archiveBulk`, `tags/assign`, `tags/unassign`, `controls/command/<id>`, `monitors/<id>/control` | 404 (no such action or route) | they work, as on master: 1.38 has what they use (`ZM\Event::createVideo()`, the `Events_Tags` table, `buildControlCommand()`) |
| `controls/command/<id>` with `presetSet` by a user with Control View | (no such action) | 401, as master's `buildControlCommand()` refuses it; 1.38's would send it to the camera |
| `controls/command/<id>` for a monitor another server records | (no such action) | 400 `Failed`, as master; 1.38's `sendControlCommand()` would pass the command to that server's daemonControl |
| `tags` index | no `Events` count in each tag | each tag's `Events`, as on master |
| `POST snapshots` with `MonitorIds` | ignored: a snapshot without events | 404: 1.38 has no `includes/SnapshotCreate.php` (`Compat::snapshotsFromMonitors()`) |

The contract suite on 1.38 (see `testing.md`) differs from stock 1.38 in exactly
these rows, and each answer equals master's.

Where master's API relies on something 1.38 doesn't have, this API does on 1.38
what 1.38's CakePHP API did:

| Request | master | This API on 1.38 |
|---|---|---|
| `POST monitors` | adds the "All" zone in percent (d949f57f6f) | no zone: 1.38 keeps zones in pixels (`Compat::zonesArePercent()`) |
| `PUT monitors/<id>` with a new `Width`/`Height` | moves the zones as the console's save does (f04da0ea71) | zones untouched: 1.38's are in pixels, and its console rescales them itself |
| `POST monitors`, `PUT monitors/<id>` for a monitor that tracks motion | starts zmtrack.pl (0eb2ac139f) | zmtrack.pl left to zmpkg.pl: 1.38 has no `ZM\Monitor::zmtrackControl()` (`Compat::monitorControlsZmtrack()`) |

## Deliberate differences

Each answers where CakePHP failed; no client depends on the failure.

| Request | CakePHP | This API |
|---|---|---|
| No, uppercase or unknown extension (`monitors/1`, `.JSON`) | 500, an HTML error page | JSON (XML with `Accept: application/xml` or `.xml`) |
| `.xml` | the view template's source | XML |
| `events/INDEX/…` (action in another case) | 500 (no template) | the action |
| `monitors//1.json` | 404 | the view |
| `events.json?sort=Id&direction=desc` without `limit`/`page` | order ignored | ordered |
| `events/index/MonitorId in:3,5` (lowercase operator) | 400 | applied |
| `events/index/Name IS:TRUE` (`IS`/`IS NOT` with `TRUE`, `FALSE` or `UNKNOWN`) | 400: only `NULL` (66534da715) | applied; any other value is a 400, as on master |
| `configs/<Id>.json`, `PUT configs/<Id>.json` (pyzmNg `set_config`) | 404: CakePHP keys Config by Name | the option with that Id (or Name) |
| `_method=put` (lowercase override) | kept as is, routes nowhere | upper-cased |
| `?_=<n>` and credentials on `events.json` without named arguments | 400 / 500 (taken as filters) | ignored; other unknown parameters are a 400, as in CakePHP |
| XML request bodies (`Content-Type: application/xml`) | decoded | not supported (no client sends them) |
| With authentication off, writes from a browser app on another origin (zmNinjaNg's web build behind its dev proxy) | accepted | refused; reads and login work. Serve the app from ZoneMinder's origin, or turn authentication on |
| `users` add and edit by an admin with a `Language` that is no lang file's name (`../x`, `xx_yy`) | saved; the web UI then includes that path | 400 `Invalid Language`, as for a self edit; the web UI's user save refuses it too (master 5ff3e2710a) |
| An area permission (System, Monitors, Groups, ...) the user holds through their role (User_Roles), not their own field | refused, except Events (`$user->canView('Events')`) | granted, as the web UI grants it (`ZM\User::canView()/canEdit()`): own field or role |
| Saves checked against the columns (master 66619319d9 and after): a `MEDIUMINT` value outside 24 bits, `''` for a NOT NULL `TIME`/`YEAR` column | 500 from MySQL (master checks `MEDIUMINT` as 32 bits) | 400 with the field error |
| null or an empty list for a NOT NULL `TIMESTAMP` (`Frames.TimeStamp`, `Server_Stats.TimeStamp`), or for a column the model fills itself (StateId, Zone NumCoords/Area, TokenMinExpiry) that it leaves null on that save (master 65730848d) | let through: the current time on a server with `explicit_defaults_for_timestamp` off, a 500 from MySQL otherwise | 400 with the field error |
| `true`/`false` for a number column | 400 `must be a number` for `false` | stored as 1 / 0, as this API stored them before |
| A monitor Name or a notification Interval ending in a newline (`"cam\n"`, `"5\n"`) | saved: the rules' `$` matches before a final newline (master 7ed5e0be24, 79f9f593b8) | 400 with the field error |
| A monitor or zone edit that fails validation (`PUT monitors/<id>`, `PUT zones/<id>`) | 400 `{"message": "Error Array\n(\n    [Name] => ..."}`, a `print_r()` of the errors | 400 `{"message": "Error", "errors": {"Name": ["..."]}}`: the same status and leading word, the errors as data |
| `POST snapshots` with `MonitorIds` | a monitor the user may not edit, or an id that is not one, is skipped; no event recorded answers 200 `{"message": "Error"}` | 401 / 404 / 400 for the whole request, before any alarm is forced; no event recorded is a 400, as other failed adds |
| `controls/command/<id>`, `monitors/<id>/control` | any command whose name, less trailing digits, the control offers (`wake5`); x/y map commands on any control; numbers as given; `presetSet` by a Control viewer answers 400 `No command received` | numbered only `presetGoto<n>`/`audioPlay<n>`; map commands only on a control that moves; xge, yge, x, y, scale, preset must be numbers (400 `Invalid <name>`); `presetSet` by a Control viewer is a 401 and needs a preset |
| `events/archive/<id>`, `events/archiveBulk` with `archived=1`, by a user with Events View | archived: archiving needs only view rights (master 8e60f1f3a8) | refused (401; in `refused` for the bulk form): both ways need edit rights on the event, as the web UI's archive action |

The contract suite keeps a record of each CakePHP bug this API fixes; each
matches its fix.
