<?php
// Tests that an add (<resource>/add.json) never writes to an existing row (api/src/Controller/
// CrudController.php and the controllers that write their own add) through the
// whole API in this process, as ZoneMinder master's API answers since
// 8df02cd79 (pinRequestId($model, null) in every add).
//
// What must hold, for each resource and row 3 existing:
//   - an add whose body names Id 3 (Model[Id] or a bare Id) inserts a new row
//     without that Id; nothing is updated
//   - an edit of row 3 whose body names another Id, or Id null, updates row 3
//     and never sets Id (master 561b3810c, #8484)
//
// Run: tests/run.sh test_api_add_ids.php

require_once __DIR__.'/support/api.php';

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
// resource => array(model alias, table, fields of a valid add)
$resources = array(
  'storage' => array('Storage', 'Storage', array('Name' => 'x', 'Path' => 'x')),
  'servers' => array('Server', 'Servers', array('Name' => 'x')),
  'server_stats' => array('ServerStat', 'Server_Stats', array('ServerId' => 1)),
  'camera_models' => array('CameraModel', 'Models', array('Name' => 'x', 'ManufacturerId' => 1)),
  'manufacturers' => array('Manufacturer', 'Manufacturers', array('Name' => 'x')),
  'zone_presets' => array('ZonePreset', 'ZonePresets', array('Name' => 'x')),
  'encoder_templates' => array('EncoderTemplate', 'EncoderTemplates', array('Name' => 'x', 'Encoder' => 'libx264', 'Params' => 'x')),
  'roles' => array('Role', 'User_Roles', array('Name' => 'x')),
  'states' => array('State', 'States', array('Name' => 'x', 'Definition' => '')),
);
$db = new FakeDb();
foreach ($resources as $r) {
  $columns = array('Id' => 'int(10) unsigned');
  foreach ($r[2] as $f => $v) $columns[$f] = is_int($v) ? 'int(10) unsigned' : 'varchar(64)';
  $db->table($r[1], $columns);
}
$db->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `\w+` WHERE `Id` = \?/', function ($sql, $p) {
    return array(array('COUNT(*)' => $p[0] == 3 ? 1 : 0));
  })
  ->on('/^SELECT COUNT/', array(array('COUNT(*)' => 0)))
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);

function writes(FakeDb $db) {
  return array_values(array_map(function ($q) { return $q[0]; },
    array_filter($db->queries, function ($q) { return preg_match('/^(DELETE|INSERT|UPDATE)/', $q[0]); })));
}

foreach ($resources as $name => $r) {
  list($alias, $table, $fields) = $r;
  foreach (array("$alias"."[Id]" => array($alias => array('Id' => 3) + $fields), 'a bare Id' => array('Id' => 3) + $fields) as $how => $form) {
    $db->queries = array();
    $a = answered(api('POST', "$name/add.json", 'admin', $form));
    $w = writes($db);
    check("$name, $how: one INSERT without the Id, no UPDATE",
      array(count($w), isset($w[0]) ? strpos($w[0], "INSERT INTO `$table`") === 0 : false, isset($w[0]) ? strpos($w[0], '`Id`') : null),
      array(1, true, false));
  }
}

// master 561b3810c (#8484): CakePHP's State had no $primaryKey, so a body Id renumbered the
// state an edit was addressed to, and {"Id": null} was written as Id = NULL (a 500).
foreach ($resources as $name => $r) {
  list($alias, $table, $fields) = $r;
  foreach (array("$alias"."[Id] 9" => array('form', array($alias => array('Id' => 9) + $fields)),
      'a bare Id 9' => array('form', array('Id' => 9) + $fields),
      'a JSON Id null' => array('json', array($alias => array('Id' => null) + $fields))) as $how => list($kind, $body)) {
    $db->queries = array();
    $a = ($kind == 'json') ? answered(apiJson('PUT', "$name/edit/3.json", 'admin', json_encode($body)))
      : answered(api('PUT', "$name/edit/3.json", 'admin', $body));
    $updates = array_values(array_filter($db->queries, function ($q) use ($table) { return strpos($q[0], "UPDATE `$table`") === 0; }));
    $set = isset($updates[0]) ? preg_replace('/ WHERE .*/s', '', $updates[0][0]) : null;
    check("$name edit, $how: 200, one UPDATE of row 3, Id not set",
      array($a[0], count($updates), $set === null ? null : strpos($set, '`Id`'), isset($updates[0]) ? (string)end($updates[0][1]) : null),
      array(200, 1, false, '3'));
  }
}

done();
