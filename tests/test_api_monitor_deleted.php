<?php
// Tests what the API does with a deleted monitor (Deleted=1: the console's soft
// delete keeps the row for an undelete) through the whole API in this process,
// as ZoneMinder master's API does since 8df02cd79.
//
// What must hold, monitor 1 live and monitor 2 deleted:
//   - monitors.json leaves monitor 2 out, unless a filter names Deleted
//     (Deleted:1, Monitor.Deleted:1) (master 42a2345a88); monitors/2.json
//     still shows it
//   - monitors/alarm, monitors/daemonStatus and monitors/daemonControl answer
//     404 Invalid monitor for it and run nothing (master 99a6d95957)
//   - zones/forMonitor/2 and a zone added to it answer 404 (master a6a3a0bb1c)
//   - deleting it again answers 404 (master 2922c1bee3)
//   - host/getDiskPercent/2 answers 404 and host/getDiskPercent leaves it out
//     (master 4f011a8f9b, 7c177ace7c)
//
// Run: tests/run.sh test_api_monitor_deleted.php

define('ZM_PATH_BIN', __DIR__.'/monitor-deleted-bin');
require_once __DIR__.'/support/api.php';
require_once __DIR__.'/support/zmdc.php';
zmdcStub();
zmdcReply('1');  // zmu -s: the alarm state

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
$monitors = array();
foreach (array(1 => 0, 2 => 1) as $id => $deleted) {
  $monitors[$id] = array('Id' => $id, 'Name' => "m$id", 'Type' => 'Ffmpeg', 'Capturing' => 'Always', 'Deleted' => $deleted,
    'ServerId' => null, 'StorageId' => 0, 'Controllable' => 0, 'Device' => '', 'WebColour' => '#ff0000');
}

/** The rows of $rows whose columns equal the statement's `Col` = ? parameters, in order. */
function rowsWhere($sql, array $p, array $rows) {
  $where = strstr($sql, 'WHERE');
  if ($where === false) return array_values($rows);
  preg_match_all('/`(\w+)`\s*=\s*(\?|\d+)/', $where, $m, PREG_SET_ORDER);
  return array_values(array_filter($rows, function ($row) use ($m, $p) {
    $i = 0;
    foreach ($m as list(, $col, $value)) {
      if ($value === '?') $value = isset($p[$i]) ? $p[$i++] : null;
      if ($value === null or !array_key_exists($col, $row)) continue;
      if ((string)$row[$col] !== (string)$value) return false;
    }
    return true;
  }));
}
function aliased(array $rows, $alias) {
  return array_map(function ($row) use ($alias) {
    $out = array();
    foreach ($row as $k => $v) $out["$alias.$k"] = $v;
    return $out;
  }, $rows);
}

$db = new FakeDb();
$db->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)',
    'Type' => "enum('Local','Remote','File','Ffmpeg','WebSite')", 'Capturing' => "enum('None','Always')",
    'Deleted' => 'tinyint(1)', 'ServerId' => 'int(10) unsigned', 'StorageId' => 'smallint(5) unsigned',
    'Controllable' => 'tinyint(1)', 'Device' => 'tinytext', 'WebColour' => 'varchar(32)'))
  ->table('Manufacturers', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->table('Models', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->table('Monitor_Status', array('MonitorId' => 'int(10) unsigned', 'Status' => 'varchar(16)'))
  ->table('Event_Summaries', array('MonitorId' => 'int(10) unsigned', 'TotalEvents' => 'int(10)'))
  ->table('Zones', array('Id' => 'int(10) unsigned', 'MonitorId' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Coords' => 'text'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Monitors` WHERE `Id` = \?/', function ($sql, $p) use (&$monitors) {
    return array(array('COUNT(*)' => isset($monitors[(int)$p[0]]) ? 1 : 0));
  })
  ->on('/FROM `Monitors` AS `Monitor`/', function ($sql, $p) use (&$monitors) {
    return aliased(rowsWhere($sql, $p, $monitors), 'Monitor');
  })
  ->on('/FROM `Monitors`/', function ($sql, $p) use (&$monitors) { return rowsWhere($sql, $p, $monitors); })
  ->on('/FROM `Zones`/', array())
  ->on('/FROM `Storage`/', array())
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);

function ids($answer) {
  return array_map(function ($m) { return $m['Monitor']['Id']; }, $answer[1]['monitors'] ?? array());
}
/** status, the error's name and the daemon calls made */
function refused($method, $uri) {
  zmdcReset();
  $a = answered(api($method, $uri, 'admin'));
  return array($a[0], $a[1]['data']['name'] ?? null, zmdcCalls());
}
$notFound = array(404, 'Invalid monitor', array());

echo "monitors index and view\n";
check('index: the deleted monitor left out', ids(answered(api('GET', 'monitors.json', 'admin'))), array(1));
check('index, Deleted:1: only the deleted one', ids(answered(api('GET', 'monitors/index/Deleted:1.json', 'admin'))), array(2));
check('index, Monitor.Deleted:1', ids(answered(api('GET', 'monitors/index/Monitor.Deleted:1.json', 'admin'))), array(2));
check('index, Name:m2 without Deleted: none', ids(answered(api('GET', 'monitors/index/Name:m2.json', 'admin'))), array());
$a = answered(api('GET', 'monitors/2.json', 'admin'));
check('view of the deleted monitor: 200, as on master', array($a[0], $a[1]['monitor']['Monitor']['Id'] ?? null), array(200, 2));

echo "alarm and daemons\n";
foreach (array('on', 'off', 'status') as $cmd) {
  check("alarm $cmd: 404, no zmu", refused('POST', "monitors/alarm/id:2/command:$cmd.json"), $notFound);
}
check('daemonStatus: 404, no zmdc', refused('GET', 'monitors/daemonStatus/id:2/daemon:zmc.json'), $notFound);
check('daemonControl start: 404, no zmdc', refused('POST', 'monitors/daemonControl/2/start.json'), $notFound);
check('daemonControl status: 404, no zmdc', refused('GET', 'monitors/daemonControl/2/status.json'), $notFound);
zmdcReset();
check('alarm status of the live monitor still runs zmu',
  array(answered(api('POST', 'monitors/alarm/id:1/command:status.json', 'admin'))[0], count(zmdcCalls())), array(200, 1));

echo "zones\n";
check('forMonitor: 404', refused('GET', 'zones/forMonitor/2.json'), $notFound);
$inserts = count($db->queries);
$a = answered(api('POST', 'zones.json', 'admin', array('Zone' => array('MonitorId' => 2, 'Name' => 'z', 'Coords' => '0,0 1,0 1,1'))));
$written = array_filter(array_slice($db->queries, $inserts), function ($q) { return stripos($q[0], 'INSERT') === 0; });
check('add on the deleted monitor: 404, nothing written', array($a[0], $a[1]['data']['name'] ?? null, count($written)),
  array(404, 'Invalid monitor', 0));
check('forMonitor of the live monitor: 200', answered(api('GET', 'zones/forMonitor/1.json', 'admin'))[0], 200);

echo "delete\n";
$before = count($db->queries);
$a = answered(api('DELETE', 'monitors/2.json', 'admin'));
$updates = array_filter(array_slice($db->queries, $before), function ($q) { return stripos($q[0], 'UPDATE') === 0; });
check('deleting it again: 404, nothing written', array($a[0], $a[1]['data']['name'] ?? null, count($updates)),
  array(404, 'Invalid monitor', 0));

echo "getDiskPercent\n";
check('one deleted monitor: 404', refused('GET', 'host/getDiskPercent/2.json')[0], 404);
$a = answered(api('GET', 'host/getDiskPercent.json', 'admin'));
check('all: the deleted monitor left out', array_keys($a[1]['usage'] ?? array()), array('m1', 'Total'));

done();
