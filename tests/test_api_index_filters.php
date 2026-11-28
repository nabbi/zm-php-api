<?php
// Tests the named-argument filters of the indexes that take them since
// ZoneMinder master 8df02cd79 (42837b5593, dacc9725f5, 007aff0529,
// ed7fa99931, 33b4c40368, 7c466cee05), through the whole API in this process.
//
// What must hold:
//   - servers, states, manufacturers, camera_models, encoder_templates, zones,
//     zone_presets and logs: <resource>/index/<Field>:<value> is a bound
//     condition on the resource's column, written Alias.Column; an unknown
//     field is a 400 "Unknown filter field", never SQL
//   - camera_models also filter on the joined Manufacturer's columns
//     (Manufacturer.Name); a bare Name or Id is the model's own
//   - zones: the filter is ANDed with the viewable-monitor restriction, and a
//     column of the monitor (Monitor.Name) is no filter field
//   - encoder_templates: a named filter and ?Encoder= both apply
//   - logs: the filter is in the paged query and in its count
//
// Run: tests/run.sh test_api_index_filters.php

require_once __DIR__.'/support/api.php';

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all), 'scoped' => userRow('scoped', array('Monitors' => 'View')));
$db = new FakeDb();
$db->table('Servers', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Hostname' => 'varchar(64)'))
  ->table('States', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Definition' => 'text', 'IsActive' => 'tinyint(3) unsigned'))
  ->table('Manufacturers', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->table('Models', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'ManufacturerId' => 'int(10) unsigned'))
  ->table('EncoderTemplates', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Encoder' => 'varchar(64)'))
  ->table('Zones', array('Id' => 'int(10) unsigned', 'MonitorId' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Type' => 'varchar(16)'))
  ->table('ZonePresets', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Type' => 'varchar(16)'))
  ->table('Logs', array('Id' => 'int(10) unsigned', 'TimeKey' => 'decimal(16,6)', 'Component' => 'varchar(32)', 'Message' => 'text'))
  ->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  // scoped may not view monitor 2
  ->on('/FROM `Monitors_Permissions` WHERE/', function ($sql, $p) use ($users) {
    return ($p == array($users['scoped']['Id'])) ? array(array('Id' => 1, 'MonitorId' => 2, 'UserId' => $p[0], 'Permission' => 'None')) : array();
  })
  ->on('/FROM `Groups_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/FROM `Monitors`/', array(array('Id' => 1, 'Name' => 'a'), array('Id' => 2, 'Name' => 'b')))
  ->on('/^SELECT COUNT\(\*\)/', array(array('COUNT(*)' => 1)))
  ->on('/FROM `Logs` AS `Log`/', array(array('Log.Id' => 1, 'Log.TimeKey' => '1.5', 'Log.Component' => 'zmc', 'Log.Message' => 'm')))
  ->on('/./', array());
apiBoot($db);

/** status, and the WHERE and params of the statement reading $alias's table. */
function filtered($uri, $alias, $user = 'admin') {
  global $db;
  $db->queries = array();
  list($status, $body) = answered(api('GET', $uri, $user));
  foreach ($db->queries as $q) {
    if (preg_match('/^SELECT (?!COUNT).* AS `'.$alias.'`/', $q[0])) {
      $where = strstr($q[0], ' WHERE ');
      $where = ($where === false) ? '' : preg_replace('/ (ORDER BY|LIMIT) .*$/', '', substr($where, 7));
      return array($status, $where, $q[1]);
    }
  }
  return array($status, isset($body['data']['message']) ? $body['data']['message'] : null);
}

$plain = array(
  'servers' => array('Server', 'Hostname'), 'states' => array('State', 'Name'), 'manufacturers' => array('Manufacturer', 'Name'),
  'camera_models' => array('CameraModel', 'Name'), 'encoder_templates' => array('EncoderTemplate', 'Encoder'),
  'zones' => array('Zone', 'Type'), 'zone_presets' => array('ZonePreset', 'Type'), 'logs' => array('Log', 'Component'),
);
foreach ($plain as $resource => list($alias, $field)) {
  echo "$resource\n";
  check("$field:x is a bound condition", filtered("$resource/index/$field:x.json", $alias),
    array(200, "`$alias`.`$field` = ?", array('x')));
  check("$field LIKE:x, an operator", filtered("$resource/index/$field%20LIKE:x.json", $alias),
    array(200, "`$alias`.`$field` LIKE ?", array('%x%')));
  check('an unknown field: 400', filtered("$resource/index/NoSuchField:1.json", $alias), array(400, 'Unknown filter field: NoSuchField'));
}

echo "camera_models, joined\n";
check('Manufacturer.Name:Acme', filtered('camera_models/index/Manufacturer.Name:Acme.json', 'CameraModel'),
  array(200, '`Manufacturer`.`Name` = ?', array('Acme')));
check('a bare Id is the model\'s', filtered('camera_models/index/Id:3.json', 'CameraModel'), array(200, '`CameraModel`.`Id` = ?', array('3')));
check('a column no model has: 400', filtered('camera_models/index/Manufacturer.Nope:1.json', 'CameraModel'),
  array(400, 'Unknown filter field: Manufacturer.Nope'));

echo "zones, restricted\n";
check('a filter and the viewable monitors, both bound', filtered('zones/index/Type:Active.json', 'Zone', 'scoped'),
  array(200, '(`Zone`.`Type` = ?) AND (`Zone`.`MonitorId` IN (?))', array('Active', 1)));
check('a monitor column is no zone filter: 400', filtered('zones/index/Monitor.Name:a.json', 'Zone'),
  array(400, 'Unknown filter field: Monitor.Name'));
check('without filters: the restriction alone', filtered('zones.json', 'Zone', 'scoped'),
  array(200, '`Zone`.`MonitorId` IN (?)', array(1)));

echo "encoder_templates, with ?Encoder=\n";
check('a named filter and ?Encoder= both apply', filtered('encoder_templates/index/Name:n.json?Encoder=libx264', 'EncoderTemplate'),
  array(200, '(`EncoderTemplate`.`Name` = ?) AND (`EncoderTemplate`.`Encoder` = ?)', array('n', 'libx264')));

echo "logs, paged\n";
$db->queries = array();
$a = answered(api('GET', 'logs/index/Component:zmc.json?limit=5', 'admin'));
$count = array_values(array_filter($db->queries, function ($q) { return strpos($q[0], 'SELECT COUNT(*) FROM `Logs`') === 0; }));
check('filtered, the count too', array($a[0], count($a[1]['logs']), strstr($count[0][0] ?? '', 'WHERE'), $count[0][1] ?? null),
  array(200, 1, 'WHERE `Log`.`Component` = ?', array('zmc')));

done();
