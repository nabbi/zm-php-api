<?php
// Tests which zmc commands zone add, edit and delete (api/src/Controller/
// ZonesController.php) run, through the whole API in this process with a
// stand-in zmdc.pl, as ZoneMinder master's API does since 8df02cd79.
//
// What must hold, monitors 1 and 2 capturing, 3 a WebSite, 4 deleted:
//   - add restarts the monitor's zmc (master a6a0cb33f4)
//   - edit reloads it, and the zmc of the monitor a zone moves to as well
//     (master a6a0cb33f4)
//   - delete restarts it (master a6a0cb33f4)
//   - nothing for a WebSite, which has no zmc (master 43cc08e198), or a
//     deleted monitor (master 0b2eea0e72)
//
// Run: tests/run.sh test_api_zone_daemons.php

define('ZM_PATH_BIN', __DIR__.'/zone-daemons-bin');
require_once __DIR__.'/support/api.php';
require_once __DIR__.'/support/zmdc.php';
zmdcStub();

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
$monitors = array();
foreach (array(1 => array('Ffmpeg', 0), 2 => array('Ffmpeg', 0), 3 => array('WebSite', 0), 4 => array('Ffmpeg', 1))
    as $id => list($type, $deleted)) {
  $monitors[$id] = array('Id' => $id, 'Name' => "m$id", 'Type' => $type, 'Capturing' => 'Always', 'Deleted' => $deleted,
    'ServerId' => null, 'Device' => '');
}
// zone id => its monitor
$zones = array(5 => 1, 6 => 3, 7 => 4);
$db = new FakeDb();
$db->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)',
    'Type' => "enum('Local','Remote','File','Ffmpeg','WebSite')", 'Capturing' => "enum('None','Always')",
    'Deleted' => 'tinyint(1)', 'ServerId' => 'int(10) unsigned', 'Device' => 'tinytext'))
  ->table('Zones', array('Id' => 'int(10) unsigned', 'MonitorId' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Coords' => 'text',
    'NumCoords' => 'tinyint(3) unsigned', 'Area' => 'int(10) unsigned'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Zones` WHERE `Id` = \?/', function ($sql, $p) use (&$zones) {
    return array(array('COUNT(*)' => isset($zones[(int)$p[0]]) ? 1 : 0));
  })
  ->on('/^SELECT COUNT\(\*\) FROM `Monitors` WHERE `Id` = \?/', function ($sql, $p) use (&$monitors) {
    return array(array('COUNT(*)' => isset($monitors[(int)$p[0]]) ? 1 : 0));
  })
  ->on('/FROM `Zones` AS `Zone`/', function ($sql, $p) use (&$zones) {
    $id = isset($p[0]) ? (int)$p[0] : 0;
    if (!isset($zones[$id])) $id = 9;  // the zone just added
    return array(array('Zone.Id' => $id, 'Zone.MonitorId' => $zones[$id] ?? 1, 'Zone.Name' => 'z',
      'Zone.Coords' => '0,0 1,0 1,1'));
  })
  ->on('/FROM `Monitors` AS `Monitor`/', function ($sql, $p) use (&$monitors) {
    return aliased(rowsWhere($sql, $p, $monitors), 'Monitor');
  })
  ->on('/FROM `Monitors`/', function ($sql, $p) use (&$monitors) { return rowsWhere($sql, $p, $monitors); })
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);
$db->insertId = 9;

/** status and the zmc commands zmdc.pl got, quotes dropped (1.38's daemonControl() escapes them) */
function zmc($method, $uri, array $form = array()) {
  global $zones;
  zmdcReset();
  $a = answered(api($method, $uri, 'admin', $form));
  return array($a[0], array_values(array_map(function ($c) { return str_replace("'", '', $c); },
    array_filter(zmdcCalls(), function ($c) { return preg_match('/^(start|stop|reload) zmc /', $c) === 1; }))));
}
$zone = function ($monitorId) { return array('Zone' => array('MonitorId' => $monitorId, 'Name' => 'z', 'Coords' => '0,0 1,0 1,1')); };

echo "add\n";
$zones[9] = 1;
check('restarts the monitor\'s zmc', zmc('POST', 'zones.json', $zone(1)), array(200, array('stop zmc -m 1', 'start zmc -m 1')));
$zones[9] = 3;
check('a WebSite: no zmc', zmc('POST', 'zones.json', $zone(3)), array(200, array()));
unset($zones[9]);

echo "edit\n";
check('reloads the monitor\'s zmc', zmc('PUT', 'zones/5.json', array('Zone' => array('Name' => 'renamed'))),
  array(200, array('reload zmc -m 1')));
check('moved to monitor 2: both reload', zmc('PUT', 'zones/5.json', array('Zone' => array('MonitorId' => 2))),
  array(200, array('reload zmc -m 1', 'reload zmc -m 2')));
check('moved to a WebSite: only the old monitor reloads', zmc('PUT', 'zones/5.json', array('Zone' => array('MonitorId' => 3))),
  array(200, array('reload zmc -m 1')));
check('a WebSite\'s zone: no zmc', zmc('PUT', 'zones/6.json', array('Zone' => array('Name' => 'renamed'))), array(200, array()));
check('a deleted monitor\'s zone: no zmc', zmc('PUT', 'zones/7.json', array('Zone' => array('Name' => 'renamed'))),
  array(200, array()));

echo "delete\n";
check('restarts the monitor\'s zmc', zmc('DELETE', 'zones/5.json'), array(200, array('stop zmc -m 1', 'start zmc -m 1')));
check('a WebSite\'s zone: no zmc', zmc('DELETE', 'zones/6.json'), array(200, array()));
check('a deleted monitor\'s zone: no zmc', zmc('DELETE', 'zones/7.json'), array(200, array()));

done();
