<?php
// Tests what monitor add and edit (api/src/Controller/MonitorsController.php)
// do besides saving the row, through the whole API in this process with a
// stand-in zmdc.pl, as ZoneMinder master's API does since 8df02cd79.
//
// What must hold:
//   - add starts the new monitor's zmc through ZM\Monitor::zmcControl(), unless
//     it doesn't capture or is a WebSite (master 22ab6b65e5)
//   - add creates the "All" zone, the whole picture in percent (master
//     d949f57f6f); 1.38 (zones in pixels): no zone, as its API added none
//   - add and edit start zmtrack.pl for a monitor that tracks motion (master
//     0eb2ac139f); 1.38 (no ZM\Monitor::zmtrackControl()): zmtrack.pl left alone
//   - edit to a new Width/Height moves the zones as the console's save does:
//     swapped for a rotation, a legacy pixel zone turned into percent, a
//     percent zone left as is for a plain resize (master f04da0ea71); 1.38:
//     zones untouched, as its API left them
//
// Run: tests/run.sh test_api_monitor_saves.php

define('ZM_PATH_BIN', __DIR__.'/monitor-saves-bin');
define('ZM_OPT_CONTROL', true);
require_once __DIR__.'/support/api.php';
require_once __DIR__.'/support/zmdc.php';
zmdcStub();

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
$columns = array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)',
  'Type' => "enum('Local','Remote','File','Ffmpeg','WebSite')", 'Capturing' => "enum('None','Always')",
  'Analysing' => "enum('None','Always')", 'Deleted' => 'tinyint(1)', 'ServerId' => 'int(10) unsigned',
  'Controllable' => 'tinyint(1)', 'TrackMotion' => 'tinyint(1)', 'Device' => 'tinytext',
  'Width' => 'smallint(5) unsigned', 'Height' => 'smallint(5) unsigned');
$monitors = array();
$zones = array();
$zoneWrites = array();
function resetRows() {
  global $monitors, $zones, $zoneWrites;
  $monitors = array(1 => array('Id' => 1, 'Name' => 'm1', 'Type' => 'Ffmpeg', 'Capturing' => 'Always', 'Analysing' => 'Always',
    'Deleted' => 0, 'ServerId' => null, 'Controllable' => 0, 'TrackMotion' => 0, 'Device' => '', 'Width' => 640, 'Height' => 480));
  $zones = array(
    5 => array('Id' => 5, 'MonitorId' => 1, 'Name' => 'left half', 'Units' => 'Percent',
      'Coords' => '0.00,0.00 50.00,0.00 50.00,100.00 0.00,100.00', 'Area' => 5000,
      'MinAlarmPixels' => 1, 'MaxAlarmPixels' => 50, 'MinFilterPixels' => 1, 'MaxFilterPixels' => 50,
      'MinBlobPixels' => 1, 'MaxBlobPixels' => null),
    6 => array('Id' => 6, 'MonitorId' => 1, 'Name' => 'legacy', 'Units' => 'Pixels',
      'Coords' => '0,0 319,0 319,479 0,479', 'Area' => 153600,
      'MinAlarmPixels' => 1536, 'MaxAlarmPixels' => 115200, 'MinFilterPixels' => 1536, 'MaxFilterPixels' => 115200,
      'MinBlobPixels' => 1536, 'MaxBlobPixels' => null),
  );
  $zoneWrites = array();
}
resetRows();

/** column => value of an INSERT (`a`, `b`) VALUES (?, ?) or an UPDATE SET `a` = ?, `b` = ? */
function written($sql, array $p) {
  if (preg_match('/^INSERT INTO `\w+` \((.*?)\) VALUES/', $sql, $m)) {
    preg_match_all('/`(\w+)`/', $m[1], $c);
    return array_combine($c[1], array_slice($p, 0, count($c[1])));
  }
  preg_match('/ SET (.*) WHERE/', $sql, $m);
  preg_match_all('/`(\w+)`\s*=\s*\?/', $m[1], $c);
  return array_combine($c[1], array_slice($p, 0, count($c[1])));
}

$db = new FakeDb();
$db->table('Monitors', $columns)
  ->table('Zones', array('Id' => 'int(10) unsigned', 'MonitorId' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Coords' => 'text'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Monitors` WHERE `Id` = \?/', function ($sql, $p) {
    global $monitors;
    return array(array('COUNT(*)' => isset($monitors[(int)$p[0]]) ? 1 : 0));
  })
  ->on('/FROM `Monitors` AS `Monitor`/', function ($sql, $p) {
    global $monitors;
    return aliased(rowsWhere($sql, $p, $monitors), 'Monitor');
  })
  ->on('/^SELECT .*FROM `Monitors`/', function ($sql, $p) {
    global $monitors;
    return rowsWhere($sql, $p, $monitors);
  })
  ->on('/^SELECT .*FROM `Zones`/', function ($sql, $p) {
    global $zones;
    return rowsWhere($sql, $p, $zones);
  })
  ->on('/^INSERT INTO `Monitors`/', function ($sql, $p) use (&$db) {
    global $monitors;
    $row = written($sql, $p);
    $monitors[$db->insertId] = array_merge(array('Id' => $db->insertId, 'Type' => 'Ffmpeg', 'Capturing' => 'Always',
      'Analysing' => 'Always', 'Deleted' => 0, 'ServerId' => null, 'Controllable' => 0, 'TrackMotion' => 0, 'Device' => '',
      'Width' => 640, 'Height' => 480), $row);
    return array();
  })
  ->on('/^UPDATE `Monitors` SET .* WHERE `Id` = \?/', function ($sql, $p) {
    global $monitors;
    $id = (int)end($p);
    $monitors[$id] = array_merge($monitors[$id], written($sql, $p));
    return array();
  })
  ->on('/^(INSERT INTO|UPDATE) `Zones`/', function ($sql, $p) {
    global $zoneWrites;
    $row = written($sql, $p);
    if (stripos($sql, 'UPDATE') === 0) $row['Id'] = end($p);
    $zoneWrites[] = $row;
    return array();
  })
  ->on('/./', array());
apiBoot($db);
// What the tree has, probed here rather than through Compat, so the test means the same without it.
require_once __DIR__.'/../../web/includes/functions.php';
require_once __DIR__.'/../../web/includes/Monitor.php';
$percent = function_exists('convertPixelPointsToPercent');  // master; 1.38: zones in pixels
$tracks = method_exists('ZM\\Monitor', 'zmtrackControl');  // master; 1.38: none

/** The start and stop commands zmdc.pl got (status and check asked on the way left out), quotes dropped. */
function commands() {
  return array_values(array_filter(array_map(function ($c) { return str_replace("'", '', $c); }, zmdcCalls()),
    function ($c) { return preg_match('/^(start|stop|restart|reload) /', $c) === 1; }));
}
function add(array $monitor) {
  global $db;
  resetRows();
  zmdcReset();
  $db->insertId = 8;
  $a = answered(api('POST', 'monitors.json', 'admin', array('Monitor' => $monitor)));
  return array($a[0], $a[1]['message'] ?? null, commands());
}
function edit(array $monitor, array $before = array()) {
  global $monitors;
  resetRows();
  $monitors[1] = array_merge($monitors[1], $before);
  zmdcReset();
  $a = answered(api('PUT', 'monitors/1.json', 'admin', array('Monitor' => $monitor)));
  return array($a[0], $a[1]['message'] ?? null, commands());
}

echo "add\n";
check('an Ffmpeg monitor: Saved, its zmc started', add(array('Name' => 'new', 'Type' => 'Ffmpeg', 'Capturing' => 'Always')),
  array(200, 'Saved', array('start zmc -m 8')));
$want = $percent ? array(array('MonitorId' => 8, 'Name' => 'All', 'Units' => 'Percent',
  'Coords' => '0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00', 'Area' => 10000)) : array();
check($percent ? 'the All zone in percent' : '1.38: no zone added', array_map(function ($z) {
  $z['MonitorId'] = (int)$z['MonitorId'];
  return array_intersect_key($z, array_flip(array('MonitorId', 'Name', 'Units', 'Coords', 'Area')));
}, $zoneWrites), $want);
check('a WebSite: no zmc', add(array('Name' => 'web', 'Type' => 'WebSite', 'Capturing' => 'Always')), array(200, 'Saved', array()));
check('Capturing None: no zmc', add(array('Name' => 'off', 'Type' => 'Ffmpeg', 'Capturing' => 'None')), array(200, 'Saved', array()));
check($tracks ? 'tracking motion: zmc and zmtrack.pl started' : '1.38: tracking motion, zmc only',
  add(array('Name' => 'ptz', 'Type' => 'Ffmpeg', 'Capturing' => 'Always', 'Controllable' => 1, 'TrackMotion' => 1))[2],
  $tracks ? array('start zmc -m 8', 'start zmtrack.pl -m 8') : array('start zmc -m 8'));

echo "edit\n";
check('a save restarts zmc', edit(array('Name' => 'renamed')), array(200, 'Saved', array('stop zmc -m 1', 'start zmc -m 1')));
check($tracks ? 'tracking motion: zmtrack.pl started too' : '1.38: tracking motion, zmtrack.pl left alone',
  edit(array('Name' => 'ptz'), array('Controllable' => 1, 'TrackMotion' => 1))[2],
  array_merge(array('stop zmc -m 1', 'stop zmcontrol.pl --id 1', 'start zmc -m 1', 'start zmcontrol.pl --id 1'),
    $tracks ? array('start zmtrack.pl -m 1') : array()));

check('the same size: zones untouched', array(edit(array('Width' => 640, 'Height' => 480))[0], $zoneWrites), array(200, array()));
edit(array('Width' => 480, 'Height' => 640));
$byId = array();
foreach ($zoneWrites as $w) $byId[$w['Id']] = $w;
if ($percent) {
  check('rotated: the percent zone\'s x and y swapped', $byId[5]['Coords'] ?? null, '0.00,0.00 0.00,50.00 100.00,50.00 100.00,0.00');
  check('rotated: the legacy pixel zone in percent', array($byId[6]['Units'] ?? null, strpos($byId[6]['Coords'] ?? '', '.') !== false),
    array('Percent', true));
  edit(array('Width' => 1280, 'Height' => 960));
  check('a plain resize: the percent zone untouched, the legacy pixel zone in percent',
    array_map(function ($w) { return array($w['Id'], $w['Units']); }, $zoneWrites), array(array(6, 'Percent')));
} else {
  check('1.38: rotated, zones untouched', $zoneWrites, array());
}

done();
