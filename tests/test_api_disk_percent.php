<?php
// Tests the answer of host/getDiskPercent (api/src/Controller/HostController.php)
// through the whole API in this process, with real du on scratch directories,
// as ZoneMinder master's API answers since d57fc6339d.
//
// What must hold, monitor 1 in storage area 3 (a scratch directory holding
// 1 MiB of its events), monitor 2 with no storage area (ZM_DIR_EVENTS):
//   - one monitor answers {"usage": {name: {"space", "color"}}}, the shape of
//     the all-monitors answer, not du's bare number
//   - each monitor is measured under its storage area's Path, not always under
//     ZM_DIR_EVENTS
//   - all monitors: each by name, and Total
//
// Run: tests/run.sh test_api_disk_percent.php

require_once __DIR__.'/support/api.php';

$storage = __DIR__.'/disk-percent-storage';
@mkdir("$storage/1", 0777, true);
file_put_contents("$storage/1/event.mp4", str_repeat('x', 1 << 20));
$users = array('viewer' => userRow('viewer', array('Monitors' => 'View', 'System' => 'View')));
$monitors = array(
  1 => array('Id' => 1, 'Name' => 'front', 'WebColour' => '#ff0000', 'StorageId' => 3, 'Deleted' => 0, 'ServerId' => null),
  2 => array('Id' => 2, 'Name' => 'back', 'WebColour' => '#00ff00', 'StorageId' => 0, 'Deleted' => 0, 'ServerId' => null),
);
$db = new FakeDb();
$db->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/FROM `Monitors`/', function ($sql, $p) use ($monitors) { return rowsWhere($sql, $p, $monitors); })
  ->on('/FROM `Storage`/', function ($sql, $p) use ($storage) {
    return rowsWhere($sql, $p, array(3 => array('Id' => 3, 'Name' => 'scratch', 'Path' => $storage, 'Type' => 'local')));
  })
  ->on('/./', array());
apiBoot($db);

$a = answered(api('GET', 'host/getDiskPercent/1.json', 'viewer'));
$one = $a[1]['usage'] ?? null;
check('one monitor: 200, {name: {space, color}}', array($a[0], is_array($one) ? array_keys($one) : $one,
  is_array($one) ? array_keys($one['front']) : null, $one['front']['color'] ?? null),
  array(200, array('front'), array('space', 'color'), '#ff0000'));
check('measured under its storage area: at least 1 MiB', is_array($one) and (float)$one['front']['space'] >= 1 / 1024, true);

$a = answered(api('GET', 'host/getDiskPercent.json', 'viewer'));
$all = $a[1]['usage'] ?? array();
check('all: each monitor by name, and Total', array($a[0], array_keys($all)), array(200, array('front', 'back', 'Total')));
check('all: front under its storage area, as alone', $all['front']['space'] ?? null, $one['front']['space'] ?? 'none');
check('all: back under ZM_DIR_EVENTS, which is empty here', $all['back']['space'] ?? null, '0');

@unlink("$storage/1/event.mp4");
@rmdir("$storage/1");
@rmdir($storage);
done();
