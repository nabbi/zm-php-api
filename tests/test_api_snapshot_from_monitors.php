<?php
// Tests snapshots add with MonitorIds (api/src/Controller/SnapshotsController.php), a
// snapshot of monitors as the web snapshot action takes one, through the whole API in this
// process, with a stand-in zmu that records its calls (ZoneMinder master's API since
// c0e12c3ba2, by includes/SnapshotCreate.php's create_snapshot_from_monitors()).
//
// What must hold, monitors 1 and 2 editable by "editor", 2 denied to "scoped", 3 viewable
// only (Monitors View for "viewer"):
//   - on master: an alarm forced on each monitor (zmu -a, then -c), the snapshot saved,
//     each recorded event linked and archived; {"message": "Saved", "id"}
//   - Snapshots Edit (401); each id a positive whole number (400), an existing monitor
//     (404) the user may edit (401): else nothing done, no zmu run
//   - no event recorded: the snapshot removed, 400 {"message": "Error", "id": null}
//   - on 1.38 (no includes/SnapshotCreate.php): 404, no zmu run; a snapshot add without
//     MonitorIds works on both
//
// zmu is a shell script, so the scratch copy must be on a file system that allows exec
// (TMPDIR=<dir> tests/run.sh where /tmp is noexec).
//
// Run: tests/run.sh test_api_snapshot_from_monitors.php

define('ZM_PATH_BIN', __DIR__.'/snapshot-monitors-bin');
define('ZMU_PATH', ZM_PATH_BIN.'/zmu');
require_once __DIR__.'/support/api.php';
require_once __DIR__.'/support/zmdc.php';
zmdcStub();

$master = is_file(__DIR__.'/../../web/includes/SnapshotCreate.php');
$users = array(
  'editor' => userRow('editor', array('Snapshots' => 'Edit', 'Monitors' => 'Edit', 'Events' => 'View')),
  'scoped' => userRow('scoped', array('Snapshots' => 'Edit', 'Monitors' => 'Edit', 'Events' => 'View')),
  'viewer' => userRow('viewer', array('Snapshots' => 'Edit', 'Monitors' => 'View', 'Events' => 'View')),
  'reader' => userRow('reader', array('Snapshots' => 'View', 'Monitors' => 'Edit', 'Events' => 'View')),
);
$linked = array();  // Snapshots_Events rows written: EventId
$db = new FakeDb();
$db->table('Snapshots', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Description' => 'text',
    'CreatedBy' => 'int(10)', 'CreatedOn' => 'datetime'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `Monitors_Permissions` WHERE/', function ($sql, $p) use ($users) {
    return ($p == array($users['scoped']['Id'])) ? array(array('Id' => 1, 'MonitorId' => 2, 'UserId' => $p[0], 'Permission' => 'None')) : array();
  })
  ->on('/FROM `Groups_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/FROM `Monitors` WHERE `Id`\s*=\s*\?/', function ($sql, $p) {
    return in_array((int)$p[0], array(1, 2, 3), true)
      ? array(array('Id' => $p[0], 'Name' => "m{$p[0]}", 'Deleted' => 0, 'ServerId' => null, 'Type' => 'Ffmpeg')) : array();
  })
  ->on('/^INSERT INTO `?Snapshots_Events`?/', function ($sql, $p) use (&$linked) {
    foreach ($p as $v) if ($v >= 50) $linked[] = $v;
    return array();
  })
  ->on('/SELECT `EventId` FROM `Snapshots_Events`/', function () use (&$linked) {
    return array_map(function ($e) { return array('EventId' => $e); }, $linked);
  })
  ->on('/FROM `Events`/', function ($sql, $p) use (&$linked) {
    return array_map(function ($e) { return array('Id' => $e, 'MonitorId' => 1, 'Name' => "Event $e", 'StorageId' => 0, 'Archived' => 0); }, $linked);
  })
  ->on('/^SELECT COUNT/', array(array('COUNT(*)' => 0)))
  ->on('/./', array());
apiBoot($db);
$db->insertId = 12;

function snapshot($user, array $form) {
  global $db, $linked;
  $linked = array();
  $db->queries = array();
  zmdcReset();
  $a = answered(api('POST', 'snapshots.json', $user, $form));
  $writes = array_values(array_map(function ($q) { return preg_replace('/\s+/', ' ', $q[0]); },
    array_filter($db->queries, function ($q) { return preg_match('/^(INSERT|UPDATE|DELETE)/', $q[0]); })));
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1], zmdcCalls(), $writes);
}
function zmuFlags(array $calls) {
  return array_map(function ($c) { return preg_match('/ (-[ac]) -m (\d+)$/', $c, $m) ? "$m[1] $m[2]" : $c; }, $calls);
}
function wrote(array $writes, $pattern) {
  return count(preg_grep($pattern, $writes));
}

if ($master) {
  echo "master: a snapshot of monitors\n";
  zmdcReply('Alarmed event id: 55');
  list($s, $b, $calls, $writes) = snapshot('editor', array('Snapshot' => array('MonitorIds' => '1,2')));
  check('Saved, the new snapshot\'s id', array($s, $b), array(200, array('message' => 'Saved', 'id' => 12)));
  check('an alarm forced on each, then cancelled', zmuFlags($calls), array('-a 1', '-a 2', '-c 1', '-c 2'));
  check('zmu authenticated by a token', strpos($calls[0], ' -T ') !== false, true);
  check('the snapshot, its events linked and archived', array(wrote($writes, '/^INSERT INTO `?Snapshots`? /'),
    wrote($writes, '/^INSERT INTO `?Snapshots_Events`?/'), wrote($writes, '/^UPDATE `?Events`? SET .*Archived/')), array(1, 2, 2));
  list($s, $b, $calls) = snapshot('editor', array('MonitorIds' => array('1')));
  check('bare MonitorIds, a list', array($s, zmuFlags($calls)), array(200, array('-a 1', '-c 1')));

  echo "master: refused\n";
  foreach (array(
    'Snapshots View only' => array('reader', '1', 401, 'Insufficient Privileges'),
    'a monitor the user may not view' => array('scoped', '1,2', 401, 'Insufficient Privileges'),
    'a monitor the user may only view' => array('viewer', '1', 401, 'Insufficient Privileges'),
    'an unknown monitor' => array('editor', '1,9', 404, 'Invalid monitor'),
    'not a number' => array('editor', '1,x', 400, 'MonitorIds must be monitor ids'),
    'a negative id' => array('editor', '-1', 400, 'MonitorIds must be monitor ids'),
    'empty' => array('editor', '', 400, 'MonitorIds is required'),
  ) as $label => list($user, $ids, $status, $message)) {
    list($s, $b, $calls, $writes) = snapshot($user, array('MonitorIds' => $ids));
    check("$label: $status, no zmu, nothing written", array($s, $b, $calls, $writes), array($status, $message, array(), array()));
  }
  list($s, $b, $calls, $writes) = snapshot('editor', array('MonitorIds' => array(array('1'))));
  check('a nested list: 400', array($s, $calls), array(400, array()));

  echo "master: no event recorded\n";
  zmdcReply('');
  list($s, $b, $calls, $writes) = snapshot('editor', array('MonitorIds' => '1'));
  check('400 Error, the snapshot removed', array($s, $b, wrote($writes, '/^DELETE FROM `Snapshots` /')),
    array(400, array('message' => 'Error', 'id' => null), 1));
} else {
  echo "1.38: no SnapshotCreate.php\n";
  list($s, $b, $calls, $writes) = snapshot('editor', array('MonitorIds' => '1'));
  check('404, no zmu, nothing written', array($s, $calls, $writes), array(404, array(), array()));
}

echo "without MonitorIds\n";
list($s, $b) = snapshot('editor', array('Snapshot' => array('Name' => 'n')));
check('an ordinary add', array($s, $b), array(200, array('message' => 'Saved', 'id' => 12)));

done();
