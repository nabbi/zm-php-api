<?php
// Tests the MonitorId of /zones add and edit (api/src/Controller/
// ZonesController.php) through the whole API in this process, as ZoneMinder
// master's API answers since 73f02ce2e1.
//
// What must hold:
//   - a MonitorId that is not a plain value (Zone[MonitorId][Id]=1, a JSON
//     object or list) is a 400 "MonitorId must be a number" on add and edit,
//     before any monitor is checked; nothing is written. Read as a monitor's
//     row, it would pass the monitor check and be saved as the zone's MonitorId
//   - a plain MonitorId is checked as before
//
// Run: tests/run.sh test_api_zones.php

require_once __DIR__.'/support/api.php';

$users = array('medit' => userRow('medit', array('Monitors' => 'Edit')));
$db = new FakeDb();
$db->table('Zones', array('Id' => 'int(10) unsigned', 'MonitorId' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Zones` WHERE `Id` = \?/', array(array('COUNT(*)' => 1)))
  ->on('/FROM `Zones` AS `Zone`/', array(array('Zone.Id' => 5, 'Zone.MonitorId' => 1, 'Zone.Name' => 'z')))
  // Monitor 1, which zone 5 is on
  ->on('/FROM `Monitors` WHERE `Id`\s*=\s*\?/', function ($sql, $p) {
    return $p[0] == 1 ? array(array('Id' => 1, 'Name' => 'm1', 'Deleted' => 0, 'ServerId' => null)) : array();
  })
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);

function writes(FakeDb $db) {
  return count(array_filter($db->queries, function ($q) { return preg_match('/^(DELETE|INSERT|UPDATE)/', $q[0]); }));
}

function failure($a) {
  return array($a[0], isset($a[1]['data']['exception']['message']) ? $a[1]['data']['exception']['message'] : null);
}

$want = array(400, 'MonitorId must be a number');
foreach (array('add' => array('POST', 'zones.json'), 'edit' => array('PUT', 'zones/5.json')) as $action => $request) {
  $db->queries = array();
  $a = answered(api($request[0], $request[1], 'medit', array('Zone' => array('MonitorId' => array('Id' => 1), 'Name' => 'x'))));
  check("$action, Zone[MonitorId][Id]=1: 400", failure($a), $want);
  check("$action: nothing written", writes($db), 0);
  $db->queries = array();
  $a = answered(apiJson($request[0], $request[1], 'medit', '{"Zone":{"MonitorId":[1],"Name":"x"}}'));
  check("$action, a JSON list: 400", failure($a), $want);
  check("$action: nothing written", writes($db), 0);
  $db->queries = array();
  $a = answered(api($request[0], $request[1], 'medit', array('Zone' => array('MonitorId' => 99, 'Name' => 'x'))));
  check("$action, a plain MonitorId of no monitor: 404 as before", failure($a), array(404, 'Invalid monitor'));
}

done();
