<?php
// Tests monitors/daemonStatus and monitors/daemonControl (api/src/Controller/
// MonitorsController.php, Model/Monitor.php::daemonControl()) through the whole
// API in this process, with a stand-in zmdc.pl, as ZoneMinder master's API
// answers since 8df02cd79. This server is server 1.
//
// What must hold:
//   - daemonStatus counts the daemon running only when zmdc.pl says "running
//     since" or "pending at"; "not running", an error or no answer (zmdc down)
//     is not running (master 27e0da25f4)
//   - daemonStatus for a monitor on another server answers false, "Monitor is
//     assigned to a different server", without asking the local zmdc.pl
//     (master 51c9a58479)
//   - daemonControl answers {"status": "error", "statustext": why} when the
//     command did not run (Capturing None, another server) or zmdc.pl exited
//     non-zero (its output, or "zmdc.pl exited with status N"); "ok" and
//     zmdc's answer otherwise (master af5821e04a)
//
// Run: tests/run.sh test_api_monitor_daemons.php

define('ZM_PATH_BIN', __DIR__.'/monitor-daemons-bin');
define('ZM_SERVER_ID', 1);
require_once __DIR__.'/support/api.php';
require_once __DIR__.'/support/zmdc.php';
zmdcStub();

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
$monitors = array();
// 1 here, 2 on server 2, 3 not capturing, 4 a local camera
foreach (array(1 => array(1, 'Always', 'Ffmpeg'), 2 => array(2, 'Always', 'Ffmpeg'), 3 => array(1, 'None', 'Ffmpeg'),
    4 => array(1, 'Always', 'Local')) as $id => list($server, $capturing, $type)) {
  $monitors[$id] = array('Id' => $id, 'Name' => "m$id", 'Type' => $type, 'Capturing' => $capturing, 'Deleted' => 0,
    'ServerId' => $server, 'Controllable' => 0, 'Device' => '/dev/video0');
}
$db = new FakeDb();
$db->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)',
    'Type' => "enum('Local','Remote','File','Ffmpeg','WebSite')", 'Capturing' => "enum('None','Always')",
    'Deleted' => 'tinyint(1)', 'ServerId' => 'int(10) unsigned', 'Controllable' => 'tinyint(1)', 'Device' => 'tinytext'))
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
  ->on('/./', array());
apiBoot($db);

/** [status, statustext] of a daemon action, and the zmdc.pl calls it made */
function daemon($method, $uri) {
  zmdcReset();
  $a = answered(api($method, $uri, 'admin'));
  return array($a[0], $a[1]['status'] ?? null, $a[1]['statustext'] ?? null, zmdcCalls());
}

echo "daemonStatus\n";
$status = 'monitors/daemonStatus/id:1/daemon:zmc.json';
zmdcReply("'zmc -m 1' running since 26/11/28 10:00:00, pid = 4242");
check('running since: running', daemon('GET', $status),
  array(200, true, "'zmc -m 1' running since 26/11/28 10:00:00, pid = 4242", array('status zmc -m 1')));
zmdcReply("'zmc -m 1' pending at 26/11/28 10:00:00");
check('pending at: running', daemon('GET', $status)[1], true);
zmdcReply("'zmc -m 1' not running");
check('not running', daemon('GET', $status)[1], false);
zmdcReply('');
check('no answer (zmdc down): not running', daemon('GET', $status)[1], false);
zmdcReply('Unable to connect to server using socket at /run/zm/zmdc.sock');
check('an error: not running', daemon('GET', $status)[1], false);
zmdcReply("'zmc -m 1' running since 26/11/28 10:00:00, pid = 4242");
check('another server: false, said so, local zmdc not asked', daemon('GET', 'monitors/daemonStatus/id:2/daemon:zmc.json'),
  array(200, false, 'Monitor is assigned to a different server', array()));
check('Capturing None: false, zmdc not asked', daemon('GET', 'monitors/daemonStatus/id:3/daemon:zmc.json'),
  array(200, false, 'Monitor capturing is set to None', array()));
check('a local camera is asked about by device', daemon('GET', 'monitors/daemonStatus/id:4/daemon:zmc.json')[3],
  array('status zmc -d /dev/video0'));

echo "daemonControl\n";
zmdcReply("'zmc -m 1' started at 26/11/28 10:00:00");
check('started: ok and zmdc\'s answer', daemon('POST', 'monitors/daemonControl/1/start.json'),
  array(200, 'ok', "'zmc -m 1' started at 26/11/28 10:00:00\n", array('start zmc -m 1')));
zmdcReply("Can't connect: No such file or directory", 255);
check('zmdc.pl fails: error and its output', daemon('POST', 'monitors/daemonControl/1/start.json'),
  array(200, 'error', "Can't connect: No such file or directory", array('start zmc -m 1')));
zmdcReply('', 2);
check('zmdc.pl fails silently: error with its exit status', daemon('POST', 'monitors/daemonControl/1/restart/zma.json'),
  array(200, 'error', 'zmdc.pl exited with status 2', array('restart zma -m 1')));
zmdcReply('');
check('another server: error, nothing run', daemon('POST', 'monitors/daemonControl/2/start.json'),
  array(200, 'error', 'Monitor is assigned to a different server', array()));
check('Capturing None: error, nothing run', daemon('POST', 'monitors/daemonControl/3/start.json'),
  array(200, 'error', 'Monitor capturing is set to None', array()));
check('Capturing None, stop: ok, run', daemon('POST', 'monitors/daemonControl/3/stop.json'),
  array(200, 'ok', "\n", array('stop zmc -m 3')));

done();
