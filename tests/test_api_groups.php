<?php
// Tests /groups writes (api/src/Controller/GroupsController.php) as ZoneMinder
// master's API answers them since 8df02cd79.
//
// What must hold:
//   - delete moves the child groups up to the deleted group's parent, in one
//     transaction (Groups.ParentId cascades: a bare delete took them along),
//     and answers {"message": "Deleted"}
//   - edit refuses a ParentId that is the group itself or one of its
//     descendants (a loop makes the group code recurse forever), and a
//     ParentId that names no group; it needs POST or PUT
//   - add answers {"message": "Saved", "id"}; without a Name, 400 with the
//     field errors; a GET is a 400
//   - view of a group none of whose monitors the user may view is a 404
//
// Run: tests/run.sh test_api_groups.php

require_once __DIR__.'/support/api.php';

$users = array(
  'grp' => userRow('grp', array('Groups' => 'Edit', 'Monitors' => 'Edit')),
  'blind' => userRow('blind', array('Groups' => 'View', 'Monitors' => 'None')),
);
// Groups: 1 (root) > 2 > 3; 3 holds monitor 7. (ZM\Group::canView() counts an
// empty child group as viewable, so only a leaf with monitors can be hidden.)
$groups = array(1 => null, 2 => 1, 3 => 2);
$db = new FakeDb();
$db->table('Groups', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'ParentId' => 'int(10) unsigned'))
  ->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Deleted' => 'tinyint(1)'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Groups` WHERE `Id` = \?/', function ($sql, $p) use (&$groups) {
    return array(array('COUNT(*)' => array_key_exists((int)$p[0], $groups) ? 1 : 0));
  })
  ->on('/^SELECT `ParentId` FROM `Groups` WHERE `Id` = \?/', function ($sql, $p) use (&$groups) {
    return array_key_exists((int)$p[0], $groups) ? array(array('ParentId' => $groups[(int)$p[0]])) : array();
  })
  ->on('/FROM `Groups_Monitors` WHERE `GroupId`=\?/', function ($sql, $p) {
    return $p[0] == 3 ? array(array('MonitorId' => 7)) : array();
  })
  ->on('/SELECT \* FROM `Groups` WHERE `Id`=\?/', function ($sql, $p) use (&$groups) {
    $id = (int)$p[0];
    return array_key_exists($id, $groups) ? array(array('Id' => $id, 'Name' => "g$id", 'ParentId' => $groups[$id])) : array();
  })
  ->on('/SELECT \* FROM `Groups` WHERE `ParentId`=\?/', function ($sql, $p) use (&$groups) {
    $rows = array();
    foreach ($groups as $id => $parent) if ($parent == $p[0]) $rows[] = array('Id' => $id, 'Name' => "g$id", 'ParentId' => $parent);
    return $rows;
  })
  ->on('/FROM `Groups` AS `Group`/', function ($sql, $p) use (&$groups) {
    $id = isset($p[0]) ? (int)$p[0] : 2;
    return array(array('Group.Id' => $id, 'Group.Name' => "g$id", 'Group.ParentId' => isset($groups[$id]) ? $groups[$id] : null));
  })
  ->on('/FROM `Monitors`/', array(array('Id' => 7, 'Name' => 'm7', 'Deleted' => 0, 'ServerId' => null)))
  ->on('/^UPDATE `Groups` SET `ParentId` = \? WHERE `ParentId` = \?/', function ($sql, $p) use (&$groups) {
    foreach ($groups as $id => $parent) if ($parent == $p[1]) $groups[$id] = $p[0];
    return array();
  })
  ->on('/^DELETE FROM `Groups` WHERE/', function ($sql, $p) use (&$groups) { unset($groups[(int)$p[0]]); return array(); })
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);

function statements(FakeDb $db, $pattern) {
  return array_values(array_map(function ($q) { return $q[0]; },
    array_filter($db->queries, function ($q) use ($pattern) { return preg_match($pattern, $q[0]); })));
}

// First: visibleMonitor() keeps the first user's permissions for the process.
echo "visibility\n";
$a = answered(api('GET', 'groups/3.json', 'blind'));
check('a group of monitors the user may not view: 404', $a[0], 404);
$a = answered(api('GET', 'groups/3.json', 'grp'));
check('the same group for a user who may: 200', $a[0], 200);

echo "delete\n";
$db->queries = array();
$a = answered(api('DELETE', 'groups/2.json', 'grp'));
check('200 {"message": "Deleted"}', array($a[0], $a[1]), array(200, array('message' => 'Deleted')));
check('group 3 moved up to group 1', isset($groups[3]) ? $groups[3] : 'gone', 1);
check('group 2 gone', array_key_exists(2, $groups), false);
check('in one transaction', statements($db, '/^(BEGIN|COMMIT|ROLLBACK)$/'), array('BEGIN', 'COMMIT'));
$groups = array(1 => null, 2 => 1, 3 => 2);

echo "edit\n";
$db->queries = array();
$a = answered(api('PUT', 'groups/1.json', 'grp', array('Group' => array('ParentId' => 3))));
check('under its own grandchild: 400', array($a[0], $a[1]['data']['message']),
  array(400, 'A group cannot be placed under itself or one of its own groups'));
check('nothing written', statements($db, '/^UPDATE `Groups`/'), array());
$a = answered(api('PUT', 'groups/2.json', 'grp', array('Group' => array('ParentId' => 2))));
check('under itself: 400', $a[0], 400);
$a = answered(api('PUT', 'groups/3.json', 'grp', array('Group' => array('ParentId' => 99))));
check('under no group: 400 with the field error', array($a[0], $a[1]['message']),
  array(400, array('ParentId' => array('ParentId does not match a group'))));
$a = answered(api('PUT', 'groups/3.json', 'grp', array('Group' => array('Name' => 'renamed'))));
check('a rename: 200 Saved with the group', array($a[0], $a[1]['message'], isset($a[1]['group'])), array(200, 'Saved', true));
$a = answered(api('GET', 'groups/edit/3.json', 'grp'));
check('GET: refused', $a[0], 405);

echo "add\n";
$db->insertId = 12;
$a = answered(api('POST', 'groups.json', 'grp', array('Group' => array('Name' => 'new'))));
check('200 {"message": "Saved", "id": 12}', array($a[0], $a[1]), array(200, array('message' => 'Saved', 'id' => 12)));
$a = answered(api('POST', 'groups.json', 'grp', array('Group' => array('ParentId' => 1))));
check('no Name: 400 with the field error', array($a[0], $a[1]),
  array(400, array('message' => array('Name' => array('A group needs a name')), 'id' => null)));
$a = answered(api('POST', 'groups.json', 'grp', array('Group' => array('Name' => str_repeat('n', 65)))));
check('a Name longer than its column: 400 with the field error (master b5fa1aa4b3)', array($a[0], $a[1]),
  array(400, array('message' => array('Name' => array('Name must be at most 64 characters')), 'id' => null)));
$a = answered(api('POST', 'groups.json', 'grp', array('Group' => array('Name' => 'n', 'ParentId' => array(1, 2)))));
check('a list for ParentId: 400 with the field error (master b1251a623a)', array($a[0], $a[1]),
  array(400, array('message' => array('ParentId' => array('ParentId must be a single value')), 'id' => null)));
$a = answered(api('GET', 'groups/add.json', 'grp'));
check('GET: 400', $a[0], 400);

done();
