<?php
// Tests what monitors and zones add, edit and delete answer (api/src/
// Controller/MonitorsController.php, ZonesController.php), through the whole
// API in this process, as ZoneMinder master's API answers since 8df02cd79
// (a82c9170c1, 5e583f09a3, d57488b81e, 8a3d9ff455, 8924411e68).
//
// What must hold, monitor 1 (a WebSite: no daemons) and its zone 5 existing:
//   - monitors add: {"message": "Saved", "id"}; a failed save 400 {"message":
//     {field: [errors]}, "id": null}; a GET 400 "Invalid method. Should be post"
//   - monitors edit: a failed save 400 {"message": "Error", "errors": {field:
//     [errors]}} (master's message is "Error " and a print_r of them); a GET
//     400 "Invalid method. Should be post or put"
//   - monitors delete: a soft delete that fails is a 500, not an empty 200
//   - zones add: a failed save 400 {"message": {field: [errors]}, "zone": false}
//   - zones edit: a failed save 400 {"message": "Error", "errors"} as monitors
//     edit; a GET 400 "Invalid method. Should be post or put", not 200 ""
//   - zones delete: {"message": "Deleted"}
//
// Run: tests/run.sh test_api_monitor_zone_answers.php

require_once __DIR__.'/support/api.php';

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
$monitorRow = array('Id' => 1, 'Name' => 'm1', 'Type' => 'WebSite', 'Capturing' => 'None', 'Deleted' => 0,
  'ServerId' => null, 'Controllable' => 0, 'Device' => '');
$db = new FakeDb();
$db->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)',
    'Type' => "enum('Local','Remote','File','Ffmpeg','WebSite')", 'Capturing' => "enum('None','Always')",
    'Deleted' => 'tinyint(1)', 'ServerId' => 'int(10) unsigned', 'Controllable' => 'tinyint(1)', 'Device' => 'tinytext'))
  ->table('Zones', array('Id' => 'int(10) unsigned', 'MonitorId' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Coords' => 'text'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `(Monitors|Zones)` WHERE `Id` = \?/', function ($sql, $p) {
    return array(array('COUNT(*)' => in_array($p[0], array(1, 5)) ? 1 : 0));
  })
  ->on('/FROM `Zones` AS `Zone`/', array(array('Zone.Id' => 5, 'Zone.MonitorId' => 1, 'Zone.Name' => 'z')))
  ->on('/FROM `Monitors` AS `Monitor`/', function () use ($monitorRow) {
    $row = array();
    foreach ($monitorRow as $k => $v) $row["Monitor.$k"] = $v;
    return array($row);
  })
  ->on('/FROM `Monitors` WHERE `Id`\s*=\s*\?/', array($monitorRow))
  // ZM\Monitor::delete()'s soft delete fails
  ->on('/^UPDATE `Monitors` SET /', function () { throw new \PDOException('refused'); })
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);
$db->insertId = 8;

function errorMessage(array $a) {
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1]);
}
function fieldErrors(array $a, $key = 'message') {
  return is_array($a[1][$key] ?? null) ? array_keys($a[1][$key]) : ($a[1][$key] ?? null);
}
$long = str_repeat('x', 65);

echo "monitors\n";
check('add: Saved and the new id', answered(api('POST', 'monitors.json', 'admin', array('Monitor' => array('Name' => 'new')))),
  array(200, array('message' => 'Saved', 'id' => 8)));
$a = answered(api('POST', 'monitors.json', 'admin', array('Monitor' => array('Name' => $long))));
check('add, a Name too long: 400 with the field errors and a null id',
  array($a[0], fieldErrors($a), array_key_exists('id', (array)$a[1]) ? $a[1]['id'] : 'no id'), array(400, array('Name'), null));
check('add by GET: 400', errorMessage(answered(api('GET', 'monitors/add.json', 'admin'))),
  array(400, 'Invalid method. Should be post'));
$a = answered(api('PUT', 'monitors/1.json', 'admin', array('Monitor' => array('Name' => $long))));
check('edit, a Name too long: 400 Error with the field errors',
  array($a[0], $a[1]['message'] ?? null, fieldErrors($a, 'errors')), array(400, 'Error', array('Name')));
check('edit by GET: 400', errorMessage(answered(api('GET', 'monitors/edit/1.json', 'admin', array('Monitor' => array('Name' => 'x'))))),
  array(400, 'Invalid method. Should be post or put'));
check('delete that fails: 500', errorMessage(answered(api('DELETE', 'monitors/1.json', 'admin'))),
  array(500, 'An Internal Error Has Occurred.'));

echo "zones\n";
$a = answered(api('POST', 'zones.json', 'admin', array('Zone' => array('MonitorId' => 1, 'Name' => $long, 'Coords' => '0,0 1,0 1,1'))));
check('add, a Name too long: 400 with the field errors and zone false',
  array($a[0], fieldErrors($a), $a[1]['zone'] ?? null), array(400, array('Name'), false));
$a = answered(api('PUT', 'zones/5.json', 'admin', array('Zone' => array('Name' => $long))));
check('edit, a Name too long: 400 Error with the field errors',
  array($a[0], $a[1]['message'] ?? null, fieldErrors($a, 'errors')), array(400, 'Error', array('Name')));
check('edit by GET: 400', errorMessage(answered(api('GET', 'zones/edit/5.json', 'admin'))),
  array(400, 'Invalid method. Should be post or put'));
check('delete: Deleted', answered(api('DELETE', 'zones/5.json', 'admin')), array(200, array('message' => 'Deleted')));

done();
