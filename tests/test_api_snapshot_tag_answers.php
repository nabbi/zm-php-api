<?php
// Tests what snapshots and tags add, edit and delete answer (api/src/
// Controller/SnapshotsController.php, TagsController.php), through the whole
// API in this process, as ZoneMinder master's API answers since 8df02cd79
// (ba75cbe982, 38680474bd, c56b69d992, a37b7c0952, 9bb77bbf6b, bad3940375, 8924411e68).
//
// What must hold, snapshot 3 and tag 3 existing:
//   - add: {"message": "Saved", "id"}; a failed save 400 {"message": {field:
//     [errors]}, "id": null}, not 400 "Invalid <fields>"; a GET 400 "Invalid
//     method. Should be post"
//   - edit: {"message": "Saved", "<snapshot|tag>": the row}; a failed save 400
//     with the errors and the row; a GET is refused (405), not answered with the row
//   - delete: {"message": "Deleted"}; 500 when the delete fails
//
// Run: tests/run.sh test_api_snapshot_tag_answers.php

require_once __DIR__.'/support/api.php';

$users = array('admin' => userRow('admin', array('Snapshots' => 'Edit', 'Events' => 'Edit', 'System' => 'Edit')));
// $gone: row 3 vanishes after the first look, as a delete racing another one.
$gone = false;
$looks = 0;
$db = new FakeDb();
$db->table('Snapshots', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'CreatedBy' => 'int(10)', 'CreatedOn' => 'datetime'))
  ->table('Tags', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'CreatedBy' => 'int(10)', 'CreatedDate' => 'datetime'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `(Snapshots|Tags)` WHERE `Id` = \?/', function ($sql, $p) use (&$gone, &$looks) {
    $looks++;
    return array(array('COUNT(*)' => ($p[0] == 3 and !($gone and $looks > 1)) ? 1 : 0));
  })
  ->on('/^SELECT COUNT/', array(array('COUNT(*)' => 0)))
  ->on('/FROM `Snapshots` AS `Snapshot`/', array(array('Snapshot.Id' => 3, 'Snapshot.Name' => 's')))
  ->on('/FROM `Tags` AS `Tag`/', array(array('Tag.Id' => 3, 'Tag.Name' => 't')))
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);
$db->insertId = 8;

function errorMessage(array $a) {
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1]);
}
function fieldErrors(array $a) {
  return is_array($a[1]['message'] ?? null) ? array_keys($a[1]['message']) : ($a[1]['message'] ?? null);
}
function keys(array $a) {
  return is_array($a[1]) ? array_keys($a[1]) : null;
}
$long = str_repeat('x', 65);

foreach (array('snapshots' => array('Snapshot', 'snapshot'), 'tags' => array('Tag', 'tag')) as $name => list($alias, $key)) {
  echo "$name\n";
  check('add: Saved and the new id', answered(api('POST', "$name.json", 'admin', array($alias => array('Name' => 'n')))),
    array(200, array('message' => 'Saved', 'id' => 8)));
  $a = answered(api('POST', "$name.json", 'admin', array($alias => array('Name' => $long))));
  check('add, a Name too long: 400 with the field errors and a null id', array($a[0], fieldErrors($a), keys($a), $a[1]['id']),
    array(400, array('Name'), array('message', 'id'), null));
  check('add by GET: 400', errorMessage(answered(api('GET', "$name/add.json", 'admin'))), array(400, 'Invalid method. Should be post'));
  $a = answered(api('PUT', "$name/3.json", 'admin', array($alias => array('Name' => 'm'))));
  check('edit: Saved and the row', array($a[0], $a[1]['message'] ?? null, $a[1][$key][$alias]['Id'] ?? null), array(200, 'Saved', 3));
  $a = answered(api('PUT', "$name/3.json", 'admin', array($alias => array('Name' => $long))));
  check('edit, a Name too long: 400 with the field errors and the row', array($a[0], fieldErrors($a), keys($a)),
    array(400, array('Name'), array('message', $key)));
  check('edit by GET: 405', errorMessage(answered(api('GET', "$name/edit/3.json", 'admin'))), array(405, 'Method Not Allowed'));
  check('delete: Deleted', answered(api('DELETE', "$name/3.json", 'admin')), array(200, array('message' => 'Deleted')));
  $gone = true;
  $looks = 0;
  $a = answered(api('DELETE', "$name/3.json", 'admin'));
  $gone = false;
  check('delete that fails: 500', errorMessage($a), array(500, 'An Internal Error Has Occurred.'));
}

done();
