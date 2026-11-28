<?php
// Tests deletes of rows that others still use, through the whole API in this
// process, as ZoneMinder master's API answers since 8df02cd79 (122cc6893f,
// 0d2cdc7dbc, 92d88df34a, 220795dd33, dacc9725f5, 3de2512ea4).
//
// What must hold, row 3 existing:
//   - servers: 400 "The server is still used by 2 monitors, 1 storage area,
//     1 cron job" while (not deleted) monitors, storage areas or cron jobs
//     name it (cron jobs only where the CronJobs table exists), nothing deleted
//   - storage: 400 "The storage area is in use by events or monitors" while
//     events or (not deleted) monitors use it
//   - camera_models: 409 "The model is in use by monitors or presets."
//   - manufacturers: 409 "The manufacturer is in use by monitors or presets."
//     while monitors use it or one of its models, or presets use one of its
//     models; otherwise its models are deleted with it, in one transaction
//   - every count is bound to the id, never spliced into the SQL
//   - states: a delete that leaves no state active makes default active;
//     one that leaves an active state changes no other state
//
// Run: tests/run.sh test_api_delete_in_use.php

require_once __DIR__.'/support/api.php';

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
// The answer of each in-use count, by a pattern of its statement.
$counts = array();
$activeStates = 0;
$db = new FakeDb();
$db->table('Servers', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->table('Storage', array('Id' => 'smallint(5) unsigned', 'Name' => 'varchar(64)', 'ServerId' => 'int(10) unsigned'))
  ->table('Models', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'ManufacturerId' => 'int(10) unsigned'))
  ->table('Manufacturers', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->table('States', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Definition' => 'text', 'IsActive' => 'tinyint(3) unsigned'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `\w+` WHERE `Id` = \?$/', array(array('COUNT(*)' => 1)))
  ->on('/^SELECT COUNT\(\*\) FROM `States` WHERE `IsActive` = 1/', function () use (&$activeStates) {
    return array(array('COUNT(*)' => $activeStates));
  })
  ->on('/^SELECT COUNT\(\*\) FROM/', function ($sql) use (&$counts) {
    foreach ($counts as $pattern => $n) if (preg_match($pattern, $sql)) return array(array('COUNT(*)' => $n));
    return array(array('COUNT(*)' => 0));
  })
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);

function errorOf(array $a) {
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1]);
}
/** [statement, params] of the writes (and transaction boundaries) since the last reset. */
function writes() {
  global $db;
  return array_values(array_filter($db->queries, function ($q) { return preg_match('/^(DELETE|UPDATE|INSERT|BEGIN|COMMIT|ROLLBACK)/', $q[0]); }));
}
/** Whether every in-use count was bound to id 3. */
function countsBound() {
  global $db;
  foreach ($db->queries as $q) {
    if (preg_match('/^SELECT COUNT\(\*\) FROM `(Monitors|Storage|CronJobs|Events|MonitorPresets)`/', $q[0])) {
      if (preg_match('/\d/', preg_replace('/`\w+`|= 1|= 0/', '', $q[0])) or !count($q[1]) or array_unique($q[1]) != array('3')) return false;
    }
  }
  return true;
}
function deleting($uri, array $inUse) {
  global $db, $counts;
  $counts = $inUse;
  $db->queries = array();
  $a = errorOf(answered(api('DELETE', $uri, 'admin')));
  $counts = array();
  return $a;
}

echo "servers\n";
$a = deleting('servers/3.json', array('/FROM `Monitors` WHERE `Deleted` = 0 AND `ServerId` = \?/' => 2, '/FROM `Storage` WHERE `ServerId`/' => 1));
check('used by monitors and a storage area: 400', $a, array(400, 'The server is still used by 2 monitors, 1 storage area'));
check('nothing deleted, the counts bound', array(writes(), countsBound()), array(array(), true));
$db->table('CronJobs', array('Id' => 'int(10) unsigned', 'ServerId' => 'int(10) unsigned'));
\ZM\Api\Compat::reset();  // it probed for CronJobs above
$a = deleting('servers/3.json', array('/FROM `CronJobs` WHERE `ServerId`/' => 1));
check('used by a cron job (master\'s CronJobs table): 400', $a, array(400, 'The server is still used by 1 cron job'));
check('unused: deleted', deleting('servers/3.json', array()), array(200, array('message' => 'Deleted')));

echo "storage\n";
check('used by events: 400', deleting('storage/delete/3.json', array('/FROM `Events` WHERE `StorageId`/' => 4)),
  array(400, 'The storage area is in use by events or monitors'));
check('nothing deleted, the counts bound', array(writes(), countsBound()), array(array(), true));
check('used by a monitor that is not deleted: 400',
  deleting('storage/delete/3.json', array('/FROM `Monitors` WHERE `StorageId` = \? AND `Deleted` = 0/' => 1)),
  array(400, 'The storage area is in use by events or monitors'));
check('unused: deleted', deleting('storage/delete/3.json', array()), array(200, array('message' => 'Deleted')));

echo "camera models\n";
check('used by a monitor: 409', deleting('camera_models/delete/3.json', array('/FROM `Monitors` WHERE `ModelId`/' => 1)),
  array(409, 'The model is in use by monitors or presets.'));
check('nothing deleted, the counts bound', array(writes(), countsBound()), array(array(), true));
check('used by a preset: 409', deleting('camera_models/delete/3.json', array('/FROM `MonitorPresets` WHERE `ModelId`/' => 1)),
  array(409, 'The model is in use by monitors or presets.'));
check('unused: deleted', deleting('camera_models/delete/3.json', array()), array(200, array('message' => 'Deleted')));

echo "manufacturers\n";
check('used by a monitor: 409', deleting('manufacturers/3.json', array('/FROM `Monitors` WHERE `ManufacturerId`/' => 1)),
  array(409, 'The manufacturer is in use by monitors or presets.'));
check('nothing deleted, the counts bound', array(writes(), countsBound()), array(array(), true));
check('a preset uses one of its models: 409', deleting('manufacturers/3.json', array('/FROM `MonitorPresets` WHERE `ModelId` IN/' => 1)),
  array(409, 'The manufacturer is in use by monitors or presets.'));
check('unused: deleted', deleting('manufacturers/3.json', array()), array(200, array('message' => 'Deleted')));
check('its models first, in one transaction', array_map(function ($q) { return array($q[0], $q[1]); }, writes()), array(
  array('BEGIN', array()),
  array('DELETE FROM `Models` WHERE `ManufacturerId` = ?', array('3')),
  array('DELETE FROM `Manufacturers` WHERE `Id` = ?', array('3')),
  array('COMMIT', array()),
));

echo "states\n";
$activeStates = 0;
deleting('states/3.json', array());
check('none left active: default made active', array_map(function ($q) { return array($q[0], $q[1]); }, writes()), array(
  array('DELETE FROM `States` WHERE `Id` = ?', array('3')),
  array('UPDATE `States` SET `IsActive` = 1 WHERE `Name` = ?', array('default')),
));
$activeStates = 1;
deleting('states/3.json', array());
check('a state still active: nothing else changed', array_map(function ($q) { return $q[0]; }, writes()),
  array('DELETE FROM `States` WHERE `Id` = ?'));

done();
