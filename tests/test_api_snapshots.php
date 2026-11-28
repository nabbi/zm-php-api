<?php
// Tests who and when of /snapshots writes (api/src/Model/Snapshot.php)
// through the whole API in this process, as ZoneMinder master's API answers
// since 8df02cd79.
//
// What must hold:
//   - add records CreatedBy as the authenticated user and CreatedOn as now,
//     whatever the body says (master 7348cc0318, 2609b71119)
//   - edit never changes CreatedBy or CreatedOn
//
// Run: tests/run.sh test_api_snapshots.php

require_once __DIR__.'/support/api.php';

$users = array('snap' => userRow('snap', array('Snapshots' => 'Edit', 'Events' => 'View', 'Monitors' => 'View')));
$snapId = $users['snap']['Id'];
$db = new FakeDb();
$db->table('Snapshots', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Description' => 'text',
    'CreatedBy' => 'int(10)', 'CreatedOn' => 'datetime'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Snapshots` WHERE `Id` = \?/', function ($sql, $p) {
    return array(array('COUNT(*)' => $p[0] == 3 ? 1 : 0));
  })
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);

/** The columns and values of the first write. */
function written(FakeDb $db) {
  foreach ($db->queries as $q) {
    if (!preg_match('/^(INSERT INTO|UPDATE) `Snapshots`/', $q[0])) continue;
    preg_match_all('/`(\w+)`/', $q[0], $m);
    $columns = array_values(array_diff($m[1], array('Snapshots', 'Id')));
    return array_combine($columns, array_slice($q[1], 0, count($columns)));
  }
  return null;
}

echo "add\n";
$db->queries = array();
$before = date('Y-m-d H:i:s');
$a = answered(api('POST', 'snapshots.json', 'snap', array('Snapshot' => array('Name' => 'n'))));
$w = written($db);
check('200', $a[0], 200);
check('CreatedBy: the user', isset($w['CreatedBy']) ? $w['CreatedBy'] : null, $snapId);
check('CreatedOn: now', isset($w['CreatedOn']) and $w['CreatedOn'] >= $before and $w['CreatedOn'] <= date('Y-m-d H:i:s'), true);

$db->queries = array();
answered(api('POST', 'snapshots.json', 'snap', array('Snapshot' => array('Name' => 'n', 'CreatedBy' => 1, 'CreatedOn' => '2000-01-01 00:00:00'))));
$w = written($db);
check('a CreatedBy in the body: the user still', isset($w['CreatedBy']) ? $w['CreatedBy'] : null, $snapId);
check('a CreatedOn in the body: now still', isset($w['CreatedOn']) ? $w['CreatedOn'] !== '2000-01-01 00:00:00' : null, true);

echo "edit\n";
$db->queries = array();
answered(api('PUT', 'snapshots/3.json', 'snap', array('Snapshot' => array('Name' => 'm', 'CreatedBy' => 1, 'CreatedOn' => '2000-01-01 00:00:00'))));
check('only Name written', written($db), array('Name' => 'm'));

done();
