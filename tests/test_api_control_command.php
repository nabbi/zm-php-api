<?php
// Tests the PTZ command API, monitors/<id>/control and controls/command/<id>
// (api/src/Controller/ControlsController.php), through the whole API in this process, as
// ZoneMinder master's API does since 2649b3cf4d: ZoneMinder's buildControlCommand()
// builds the command and ZM\Monitor::sendControlCommand() sends it to zmcontrol.pl's
// socket, which stand-ins here record.
//
// What must hold, monitors 1 and 2 controllable (2 denied to "scoped"), 3 not, 4 recorded
// by another server:
//   - POST only (405); Control View (401); the monitor exists (404) and is viewable (401);
//     controllable (400): nothing sent
//   - the command is one the monitor's control offers (Control::commands()), presetGoto<n>
//     and audioPlay<n> numbered, or a map command with x and y on a control that moves;
//     anything else is a 400 "Invalid control command", nothing sent
//   - xge, yge, x, y, scale and preset are numbers (400 otherwise), arrays are ignored, as
//     are other parameters
//   - presetSet needs Control Edit (master's buildControlCommand() refuses it too; 1.38's
//     sends it) and a preset
//   - {"message": "Success"} once sent; a monitor another server records: 400 "Failed",
//     nothing sent (master's sendControlCommand() refuses it; 1.38's would send the
//     command to that server's daemonControl)
//   - the request's own $_REQUEST is put back afterwards
//
// Run: tests/run.sh test_api_control_command.php

define('ZM_SERVER_ID', 1);
require_once __DIR__.'/support/api.php';

// zmcontrol.pl's socket: what sendControlCommand() writes to it.
$GLOBALS['controlSent'] = array();
eval('namespace ZM;
const AF_UNIX = 1;
const SOCK_STREAM = 1;
function socket_create($d, $t, $p) { return 1; }
function socket_connect($s, $file) { $GLOBALS["controlSocket"] = $file; return true; }
function socket_write($s, $data) { $GLOBALS["controlSent"][] = json_decode($data, true); return strlen($data); }
function socket_close($s) {}
function socket_strerror($e) { return ""; }
function socket_last_error($s = null) { return 0; }');

$users = array(
  'operator' => userRow('operator', array('Control' => 'View', 'Monitors' => 'View')),
  'scoped' => userRow('scoped', array('Control' => 'View', 'Monitors' => 'View')),
  'admin' => userRow('admin', array('Control' => 'Edit', 'Monitors' => 'View')),
  'watcher' => userRow('watcher', array('Monitors' => 'View')),
  'system' => userRow('system', array('System' => 'View', 'Monitors' => 'View')),
);
$monitors = array(
  1 => array('Controllable' => 1, 'ServerId' => 1), 2 => array('Controllable' => 1, 'ServerId' => 1),
  3 => array('Controllable' => 0, 'ServerId' => 1), 4 => array('Controllable' => 1, 'ServerId' => 2),
);
$control = array('Id' => 7, 'Name' => 'ptz', 'Type' => 'Ffmpeg', 'Protocol' => 'onvif', 'CanMove' => 1, 'CanMoveCon' => 1,
  'CanPan' => 1, 'CanTilt' => 1, 'HasPanSpeed' => 1, 'MinPanSpeed' => 1, 'MaxPanSpeed' => 100, 'HasTiltSpeed' => 1,
  'MinTiltSpeed' => 1, 'MaxTiltSpeed' => 100, 'HasPresets' => 1, 'NumPresets' => 10, 'HasHomePreset' => 1, 'CanZoom' => 0,
  'CanFocus' => 0, 'CanIris' => 0, 'CanWhite' => 0, 'CanGain' => 0);
$db = new FakeDb();
$db->table('Controls', array_map(function ($v) { return is_int($v) ? 'int(10)' : 'varchar(64)'; }, $control))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `Monitors_Permissions` WHERE/', function ($sql, $p) use ($users) {
    return ($p == array($users['scoped']['Id'])) ? array(array('Id' => 1, 'MonitorId' => 2, 'UserId' => $p[0], 'Permission' => 'None')) : array();
  })
  ->on('/FROM `Groups_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/FROM `Monitors` WHERE `Id`\s*=\s*\?/', function ($sql, $p) use ($monitors) {
    if (!isset($monitors[$p[0]])) return array();
    return array($monitors[$p[0]] + array('Id' => $p[0], 'Name' => "m{$p[0]}", 'Deleted' => 0, 'ControlId' => 7,
      'Orientation' => 'ROTATE_0', 'AutoStopTimeout' => 0, 'Width' => 640, 'Height' => 480));
  })
  ->on('/FROM `Controls` WHERE `Id`\s*=\s*\?/', array($control))
  ->on('/FROM `ControlPresets`/', array())
  ->on('/FROM `Servers`/', array(array('Id' => 2, 'Name' => 'other', 'Hostname' => 'other.invalid')))
  ->on('/^(REPLACE|DELETE)/', array())
  ->on('/./', array());
apiBoot($db);

/** status, body (or the error message), and what was sent to the control socket */
function control($uri, $user, array $form = array(), $method = 'POST') {
  $GLOBALS['controlSent'] = array();
  $a = answered(api($method, $uri, $user, $form));
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1], $GLOBALS['controlSent']);
}
$success = array('message' => 'Success');

echo "commands\n";
check('monitors/<id>/control: sent to the monitor\'s zmcontrol socket', control('monitors/1/control.json', 'operator', array('control' => 'moveConUp')),
  array(200, $success, array(array('command' => 'moveConUp'))));
check('the socket', $GLOBALS['controlSocket'], ZM_PATH_SOCKS.'/zmcontrol-1.sock');
check('controls/command/<id>, Control[control]', control('controls/command/1.json', 'operator', array('Control' => array('control' => 'moveStop'))),
  array(200, $success, array(array('command' => 'moveStop'))));
check('from the query string', control('controls/command/1.json?control=wake', 'operator')[2], array(array('command' => 'wake')));
check('presetGoto<n>', control('monitors/1/control.json', 'operator', array('control' => 'presetGoto3'))[2],
  array(array('preset' => '3', 'command' => 'presetGoto')));
check('presetGoto with preset', control('monitors/1/control.json', 'operator', array('control' => 'presetGoto', 'preset' => '4'))[2],
  array(array('preset' => '4', 'command' => 'presetGoto')));
$sent = control('monitors/1/control.json', 'operator', array('control' => 'moveConLeft', 'xge' => '50', 'yge' => '0'))[2];
check('xge: a pan speed', array(isset($sent[0]['panspeed']), $sent[0]['command'] ?? null), array(true, 'moveConLeft'));
check('moveMap with x, y and scale: coordinates', array_keys(control('monitors/1/control.json', 'operator',
  array('control' => 'moveMap', 'x' => '320', 'y' => '240', 'scale' => '100'))[2][0] ?? array()), array('xcoord', 'ycoord', 'command'));
check('moveMap without scale: no 500', control('monitors/1/control.json', 'operator', array('control' => 'moveMap', 'x' => '3', 'y' => '4'))[0], 200);
check('presetSet with Control Edit', control('monitors/1/control.json', 'admin', array('control' => 'presetSet', 'preset' => '2', 'newLabel' => 'door'))[2],
  array(array('preset' => '2', 'command' => 'presetSet')));
check('other parameters are not passed on, $_REQUEST put back', array(control('monitors/1/control.json?id=2&response=1', 'operator',
  array('control' => 'wake', 'action' => 'monitorAction'))[2], $_REQUEST['response'] ?? null), array(array(array('command' => 'wake')), '1'));

echo "refused\n";
check('GET: 405, nothing sent', control('monitors/1/control.json?control=wake', 'operator', array(), 'GET'), array(405, 'Invalid method. Should be post', array()));
check('no Control permission: 401', control('monitors/1/control.json', 'watcher', array('control' => 'wake')), array(401, 'Insufficient Privileges', array()));
check('System View, no Control: 401', control('monitors/1/control.json', 'system', array('control' => 'wake')), array(401, 'Insufficient Privileges', array()));
check('a monitor the user may not view: 401', control('monitors/2/control.json', 'scoped', array('control' => 'wake')), array(401, 'Insufficient Privileges', array()));
check('an unknown monitor: 404', control('monitors/9/control.json', 'operator', array('control' => 'wake')), array(404, 'Invalid monitor', array()));
check('not controllable: 400', control('monitors/3/control.json', 'operator', array('control' => 'wake')), array(400, 'Monitor is not controllable', array()));
check('recorded by another server: 400 Failed, nothing sent', control('monitors/4/control.json', 'operator', array('control' => 'wake')),
  array(400, array('message' => 'Failed'), array()));
check('presetSet with Control View: 401, nothing sent', control('monitors/1/control.json', 'operator', array('control' => 'presetSet', 'preset' => '2')),
  array(401, 'Insufficient Privileges', array()));
check('presetSet without preset: 400, nothing sent', control('monitors/1/control.json', 'admin', array('control' => 'presetSet')),
  array(400, 'preset is required', array()));
foreach (array(
  'no control' => array(),
  'a command the control lacks (zoomConTele)' => array('control' => 'zoomConTele'),
  'a command with a space' => array('control' => 'wake --file=x'),
  'a numbered command that is not a preset (wake5)' => array('control' => 'wake5'),
  'moveMap without y' => array('control' => 'moveMap', 'x' => '1'),
  'a list' => array('control' => array('wake')),
) as $label => $form) {
  check("$label: 400, nothing sent", control('monitors/1/control.json', 'operator', $form), array(400, 'Invalid control command', array()));
}
foreach (array('xge' => 'fast', 'yge' => '1;2', 'x' => '-1', 'y' => '1.5', 'scale' => '0', 'preset' => '2 --x') as $name => $value) {
  check("$name=$value: 400, nothing sent", control('monitors/1/control.json', 'operator',
    array('control' => 'moveMap', 'x' => '1', 'y' => '1', $name => $value)), array(400, "Invalid $name", array()));
}
check('a monitor id that is not a number: not routed here', control('controls/command/x.json', 'operator', array('control' => 'wake'))[0], 400);

echo "reading control definitions (master ControlsController::beforeFilter)\n";
// System View or Control View: a PTZ client builds its command from the
// monitor's control definition, as the web UI lets a Control viewer do.
foreach (array('operator' => 200, 'admin' => 200, 'system' => 200, 'watcher' => 401) as $who => $status) {
  check("controls index as $who: $status", answered(api('GET', 'controls.json', $who))[0], $status);
  check("controls/7 as $who: $status", answered(api('GET', 'controls/7.json', $who))[0], $status);
}

done();
