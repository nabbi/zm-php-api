<?php
// Tests what events, event_data and frames add, edit and delete answer
// (api/src/Controller/EventsController.php, EventDataController.php,
// FramesController.php), through the whole API in this process, as ZoneMinder
// master's API answers since 8df02cd79 (b6e37b24c3, 001f97069a, a1de3f229d,
// 6017ffbf44, 71edff8865, 8e7f937bf8, bad3940375, 8a3d9ff455, 8924411e68).
//
// What must hold, event 1 of monitor 1, its event_data 4 and its frame 2 existing:
//   - add: {"message": "Saved", "id"} (frames: {"message": "Saved"}); a failed
//     save 400 {"message": {field: [errors]}, "id": null} (frames: no id), not
//     400 "Invalid <fields>"; a GET 400 "Invalid method. Should be post"
//   - edit: {"message": "Saved"} (event_data also "event_data": the row); a
//     failed save 400 with the errors; a GET is refused: 405 (frames: 400
//     "Invalid method. Should be post or put"), not answered with the row;
//     a frame edit with no field 400 "No fields to save"; a frame edit checks
//     the values first, as an add does (master 7397e5f59, #8474)
//   - delete: {"message": "Deleted"}, 500 when the row is still there; an
//     archived event 400 (master 35b7d67921)
//
// Run: tests/run.sh test_api_event_answers.php

require_once __DIR__.'/support/api.php';

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
$event = array('Id' => 1, 'MonitorId' => 1, 'Name' => 'e1', 'Archived' => 1, 'StorageId' => 0, 'Scheme' => 'Medium');
$eventData = array('EventData.Id' => 4, 'EventData.EventId' => 1, 'EventData.MonitorId' => 1, 'EventData.Data' => 'd');
// $gone: event_data 4 vanishes after the first look, as a delete racing another one.
$gone = false;
$looks = 0;
$db = new FakeDb();
$db->table('Events', array('Id' => 'int(10) unsigned', 'MonitorId' => 'int(10) unsigned', 'Name' => 'varchar(64)',
    'Archived' => 'tinyint(3) unsigned', 'StorageId' => 'smallint(5) unsigned', 'Scheme' => "enum('Deep','Medium','Shallow')"))
  ->table('Event_Data', array('Id' => 'int(10) unsigned', 'EventId' => 'int(10) unsigned', 'MonitorId' => 'int(10) unsigned', 'Data' => 'varchar(64)'))
  ->table('Frames', array('EventId' => 'int(10) unsigned', 'FrameId' => 'int(10) unsigned', 'Score' => 'smallint(5) unsigned'))
  ->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Events` WHERE `Id` = \?/', function ($sql, $p) {
    return array(array('COUNT(*)' => $p[0] == 1 ? 1 : 0));
  })
  ->on('/^SELECT COUNT\(\*\) FROM `Event_Data` WHERE `Id` = \?/', function ($sql, $p) use (&$gone, &$looks) {
    $looks++;
    return array(array('COUNT(*)' => ($p[0] == 4 and !($gone and $looks > 1)) ? 1 : 0));
  })
  ->on('/^SELECT COUNT/', array(array('COUNT(*)' => 0)))
  ->on('/FROM `Events` AS `Event`/', function () use ($event) {
    $row = array();
    foreach ($event as $k => $v) $row["Event.$k"] = $v;
    return array($row);
  })
  ->on('/FROM `Events` WHERE `Id`\s*=\s*\?/', array($event))
  ->on('/FROM `Event_Data` AS `EventData`/', array($eventData))
  ->on('/FROM `Frames` AS `Frame`/', array(array('Frame.EventId' => 1, 'Frame.FrameId' => 2, 'Frame.Score' => 0)))
  ->on('/FROM `Monitors`/', array(array('Id' => 1, 'Name' => 'm1', 'Deleted' => 0, 'ServerId' => null)))
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);
$db->insertId = 8;

function errorMessage(array $a) {
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1]);
}
function fieldErrors(array $a) {
  return is_array($a[1]['message'] ?? null) ? array_keys($a[1]['message']) : ($a[1]['message'] ?? null);
}
function keys(array $a) {
  return is_array($a[1]) ? array_keys($a[1]) : null;
}
$long = str_repeat('x', 65);

echo "events\n";
check('add: Saved and the new id', answered(api('POST', 'events.json', 'admin', array('Event' => array('MonitorId' => 1, 'Name' => 'n')))),
  array(200, array('message' => 'Saved', 'id' => 8)));
$a = answered(api('POST', 'events.json', 'admin', array('Event' => array('MonitorId' => 1, 'Name' => $long))));
check('add, a Name too long: 400 with the field errors and a null id', array($a[0], fieldErrors($a), keys($a)),
  array(400, array('Name'), array('message', 'id')));
check('add by GET: 400', errorMessage(answered(api('GET', 'events/add.json', 'admin'))), array(400, 'Invalid method. Should be post'));
check('edit: Saved', answered(api('PUT', 'events/1.json', 'admin', array('Event' => array('Name' => 'n')))),
  array(200, array('message' => 'Saved')));
$a = answered(api('PUT', 'events/1.json', 'admin', array('Event' => array('Name' => $long))));
check('edit, a Name too long: 400 with the field errors', array($a[0], fieldErrors($a), keys($a)), array(400, array('Name'), array('message')));
check('edit by GET: 405', errorMessage(answered(api('GET', 'events/edit/1.json', 'admin'))), array(405, 'Method Not Allowed'));
check('delete of an archived event: 400', errorMessage(answered(api('DELETE', 'events/1.json', 'admin'))),
  array(400, 'The event is archived and cannot be deleted. Unarchive it first.'));

echo "event_data\n";
$fields = array('EventId' => 1, 'MonitorId' => 1, 'Data' => 'd');
check('add: Saved and the new id', answered(api('POST', 'event_data.json', 'admin', array('EventData' => $fields))),
  array(200, array('message' => 'Saved', 'id' => 8)));
$a = answered(api('POST', 'event_data.json', 'admin', array('EventData' => array('Data' => $long) + $fields)));
check('add, Data too long: 400 with the field errors and a null id',
  array($a[0], fieldErrors($a), keys($a), $a[1]['id']), array(400, array('Data'), array('message', 'id'), null));
check('add by GET: 400', errorMessage(answered(api('GET', 'event_data/add.json', 'admin'))), array(400, 'Invalid method. Should be post'));
$a = answered(api('PUT', 'event_data/4.json', 'admin', array('EventData' => array('Data' => 'e'))));
check('edit: Saved and the row', array($a[0], $a[1]['message'] ?? null, $a[1]['event_data']['EventData']['Id'] ?? null), array(200, 'Saved', 4));
$a = answered(api('PUT', 'event_data/4.json', 'admin', array('EventData' => array('Data' => $long))));
check('edit, Data too long: 400 with the field errors and the row', array($a[0], fieldErrors($a), keys($a)),
  array(400, array('Data'), array('message', 'event_data')));
check('edit by GET: 405', errorMessage(answered(api('GET', 'event_data/edit/4.json', 'admin'))), array(405, 'Method Not Allowed'));
check('delete: Deleted', answered(api('DELETE', 'event_data/4.json', 'admin')), array(200, array('message' => 'Deleted')));
$gone = true;
$looks = 0;
$a = answered(api('DELETE', 'event_data/4.json', 'admin'));
$gone = false;
check('delete that fails: 500', errorMessage($a), array(500, 'An Internal Error Has Occurred.'));

echo "frames\n";
check('add: Saved', answered(api('POST', 'frames.json', 'admin', array('Frame' => array('EventId' => 1, 'FrameId' => 3, 'Score' => 1)))),
  array(200, array('message' => 'Saved')));
$a = answered(api('POST', 'frames.json', 'admin', array('Frame' => array('EventId' => 1, 'FrameId' => 3, 'Score' => 'x'))));
check('add, a Score that is no number: 400 with the field errors', array($a[0], fieldErrors($a), keys($a)),
  array(400, array('Score'), array('message')));
check('add by GET: 400', errorMessage(answered(api('GET', 'frames/add.json', 'admin'))), array(400, 'Invalid method. Should be post'));
check('edit: Saved', answered(api('PUT', 'frames/edit/1/2.json', 'admin', array('Frame' => array('Score' => 5)))),
  array(200, array('message' => 'Saved')));
foreach (array('x' => 'no number', '70000' => 'out of range') as $score => $label) {
  $db->queries = array();
  $a = answered(api('PUT', 'frames/edit/1/2.json', 'admin', array('Frame' => array('Score' => $score))));
  $updates = array_filter($db->queries, function ($q) { return strpos($q[0], 'UPDATE `Frames`') === 0; });
  check("edit, a Score $label: 400 with the field errors, nothing written (master 7397e5f59, #8474)",
    array($a[0], fieldErrors($a), keys($a), count($updates)), array(400, array('Score'), array('message'), 0));
}
check('edit without a field: 400', answered(api('PUT', 'frames/edit/1/2.json', 'admin', array('Frame' => array('FrameId' => 9)))),
  array(400, array('message' => 'No fields to save')));
check('edit by GET: 400', errorMessage(answered(api('GET', 'frames/edit/1/2.json', 'admin'))),
  array(400, 'Invalid method. Should be post or put'));
check('delete: Deleted', answered(api('DELETE', 'frames/delete/1/2.json', 'admin')), array(200, array('message' => 'Deleted')));

done();
