<?php
// Tests what add, edit and delete answer for the resources CrudController
// serves (api/src/Controller/CrudController.php and the subclasses that write
// their own: logs, zone_presets, encoder_templates, roles, states), through
// the whole API in this process, as ZoneMinder master's API answers since
// 8df02cd79 (3272620019, 21348c3ae7, bad3940375, 8a3d9ff455, 2c1a36ee22,
// 8e7f937bf8, d13098901f, 71edff8865, 8bd3a4352a, 8924411e68, 327cd84217).
//
// What must hold, for each resource, row 3 existing:
//   - add: {"message": "Saved", "id": <new id>}; a failed save 400
//     {"message": {field: [errors]}, "id": null}; a GET 400 "Invalid method.
//     Should be post" (roles: "POST required")
//   - edit: {"message": "Saved"}; a failed save 400 {"message": {field: [errors]}};
//     a GET is refused (405; zone_presets and logs: 400 "Invalid method. Should
//     be post or put")
//   - delete: {"message": "Deleted"} (roles: "The role has been deleted."); a
//     delete that fails 500 (its "The <noun> could not be deleted." goes to the
//     log, as CakePHP's; encoder templates: 500 {"message": "Error"})
//   - encoder templates keep master's 422 {"message": "Error", "errors"} for a failed save
//
// Run: tests/run.sh test_api_crud_answers.php

require_once __DIR__.'/support/api.php';

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
// resource => array(model alias, table, fields of a valid add, the message of a failed delete)
$resources = array(
  'storage' => array('Storage', 'Storage', array('Name' => 'x', 'Path' => 'x'), 'The storage area could not be deleted.'),
  'servers' => array('Server', 'Servers', array('Name' => 'x'), 'The server could not be deleted.'),
  'server_stats' => array('ServerStat', 'Server_Stats', array('ServerId' => 1), 'The server stat could not be deleted.'),
  'camera_models' => array('CameraModel', 'Models', array('Name' => 'x', 'ManufacturerId' => 1), 'The model could not be deleted.'),
  'manufacturers' => array('Manufacturer', 'Manufacturers', array('Name' => 'x'), 'The manufacturer could not be deleted.'),
  'zone_presets' => array('ZonePreset', 'ZonePresets', array('Name' => 'x'), 'The zone preset could not be deleted.'),
  'logs' => array('Log', 'Logs', array('Message' => 'x', 'Component' => 'x', 'Level' => 1, 'Code' => 'x'), 'The log could not be deleted.'),
  'encoder_templates' => array('EncoderTemplate', 'EncoderTemplates', array('Name' => 'x', 'Encoder' => 'libx264', 'Params' => 'x'), null),
  'roles' => array('Role', 'User_Roles', array('Name' => 'x'), 'The role could not be deleted.'),
  'states' => array('State', 'States', array('Name' => 'x', 'Definition' => ''), 'The state could not be deleted.'),
);
$db = new FakeDb();
foreach ($resources as $r) {
  $columns = array('Id' => 'int(10) unsigned');
  foreach ($r[2] as $f => $v) $columns[$f] = is_int($v) ? 'int(10) unsigned' : 'varchar(64)';
  if ($r[1] == 'Logs') $columns['TimeKey'] = 'decimal(16,6)';
  $db->table($r[1], $columns);
}
// A role's dependent permission rows (none here).
foreach (array('Role_Groups_Permissions', 'Role_Monitors_Permissions') as $t) $db->table($t, array('Id' => 'int(10) unsigned', 'RoleId' => 'int(10) unsigned'));
$db->insertId = 7;
// Row 3 exists; $gone makes it vanish after the first look, as a delete racing another one.
$gone = false;
$looks = 0;
$db->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `\w+` WHERE `(Id|TimeKey)` = \?/', function ($sql, $p) use (&$gone, &$looks) {
    $looks++;
    return array(array('COUNT(*)' => ($p[0] == 3 and !($gone and $looks > 1)) ? 1 : 0));
  })
  ->on('/^SELECT COUNT/', array(array('COUNT(*)' => 0)))
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);

function errorMessage(array $a) {
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1]);
}

echo "logs: keyed by Id, TimeKey required on add (master 7c466cee05)\n";
$a = answered(api('POST', 'logs/add.json', 'admin', array('Log' => $resources['logs'][2])));
check('logs add without TimeKey: 400 naming it',
  array($a[0], is_array($a[1]['message'] ?? null) ? array_keys($a[1]['message']) : null), array(400, array('TimeKey')));
foreach (array(array('GET', 'logs/3.json'), array('GET', 'logs/view/3.json'), array('PUT', 'logs/edit/3.json'), array('DELETE', 'logs/delete/3.json')) as list($m, $uri)) {
  $db->queries = array();
  $a = answered(api($m, $uri, 'admin', $m == 'PUT' ? array('Log' => array('Message' => 'y')) : array()));
  $keyed = array_filter($db->queries, function ($q) { return preg_match('/`Logs`.*WHERE.*`Id` = \?/', $q[0]) and $q[1] == array(3) or $q[1] == array('y', 3); });
  $byTime = array_filter($db->queries, function ($q) { return strpos($q[0], '`TimeKey` = ?') !== false; });
  check("$m $uri: 200, row found by Id", array($a[0], count($keyed) > 0, count($byTime)), array(200, true, 0));
}

foreach ($resources as $name => $r) {
  list($alias, $table, $fields, $deleteFailed) = $r;
  $field = key($fields);
  $bad = is_int($fields[$field]) ? 'x' : str_repeat('x', 65);

  // A log needs its TimeKey and is keyed by Id, as on master (7c466cee05).
  $key = $name == 'logs' ? array('TimeKey' => '1700000000.5') : array();
  $a = answered(api('POST', "$name/add.json", 'admin', array($alias => $fields + $key)));
  check("$name add: Saved and the new id", $a, array(200, array('message' => 'Saved', 'id' => 7)));
  $a = answered(api('POST', "$name/add.json", 'admin', array($alias => array($field => $bad) + $fields + $key)));
  if ($name == 'encoder_templates') {
    check("$name add, invalid $field: 422 Error with the errors (master's)",
      array($a[0], $a[1]['message'] ?? null, array_keys($a[1]['errors'] ?? array())), array(422, 'Error', array($field)));
  } else {
    check("$name add, invalid $field: 400 with the field errors and a null id",
      array($a[0], is_array($a[1]['message'] ?? null) ? array_keys($a[1]['message']) : ($a[1]['message'] ?? null), array_key_exists('id', $a[1]) ? $a[1]['id'] : 'no id'),
      array(400, array($field), null));
  }
  check("$name add by GET: 400", errorMessage(answered(api('GET', "$name/add.json", 'admin'))),
    array(400, $name == 'roles' ? 'POST required' : 'Invalid method. Should be post'));

  $a = answered(api('PUT', "$name/edit/3.json", 'admin', array($alias => $fields)));
  check("$name edit: Saved", $a, array(200, array('message' => 'Saved')));
  $a = answered(api('PUT', "$name/edit/3.json", 'admin', array($alias => array($field => $bad))));
  if ($name == 'encoder_templates') {
    check("$name edit, invalid $field: 422 Error with the errors (master's)",
      array($a[0], $a[1]['message'] ?? null, array_keys($a[1]['errors'] ?? array())), array(422, 'Error', array($field)));
  } else {
    check("$name edit, invalid $field: 400 with the field errors",
      array($a[0], is_array($a[1]['message'] ?? null) ? array_keys($a[1]['message']) : ($a[1]['message'] ?? null), array_keys((array)$a[1])),
      array(400, array($field), array('message')));
  }
  $a = errorMessage(answered(api('GET', "$name/edit/3.json", 'admin', array($alias => $fields))));
  check("$name edit by GET: refused", $a, in_array($name, array('zone_presets', 'logs'), true)
    ? array(400, 'Invalid method. Should be post or put') : array(405, 'Method Not Allowed'));

  $a = answered(api('DELETE', "$name/delete/3.json", 'admin'));
  check("$name delete: answered", $a, array(200, array('message' => $name == 'roles' ? 'The role has been deleted.' : 'Deleted')));
  $gone = true;
  $looks = 0;
  $a = answered(api('DELETE', "$name/delete/3.json", 'admin'));
  $gone = false;
  check("$name delete that fails: 500", $name == 'encoder_templates' ? $a : errorMessage($a),
    $deleteFailed === null ? array(500, array('message' => 'Error')) : array(500, 'An Internal Error Has Occurred.'));
}

done();
