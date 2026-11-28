<?php
// Tests tags/assign and tags/unassign (api/src/Controller/TagsController.php), which add
// one tag to, or remove it from, many events, through the whole API in this process, as
// ZoneMinder master's API does since 6b9f89c1fc (web/ajax/event.php addtag/removetag).
//
// What must hold, for a user denied monitor 2, events 10 (monitor 1) and 20 (monitor 2),
// tag 5 existing:
//   - POST only: a GET is a 400 "Invalid method. Should be post", nothing written
//   - Events=Edit: a viewer gets 401, nothing written
//   - TagId must be a positive id and EventIds a non-empty list of them (a list, or
//     comma separated; Tag[...] or bare): else 400, nothing written
//   - every event must exist (404) and be editable by the user, which includes its
//     monitor (401): a refused event means nothing is written for the others either
//   - assign: INSERT IGNORE per event with AssignedBy, the tag's LastAssignedDate, bound,
//     in one transaction; an unknown tag is a 404; {"message": "Saved"}
//   - unassign: one bound DELETE per event; {"message": "Deleted"}; the tag itself stays
//
// Run: tests/run.sh test_api_event_tags_assign.php

require_once __DIR__.'/support/api.php';

$users = array(
  'scoped' => userRow('scoped', array('Events' => 'Edit', 'Monitors' => 'View')),
  'editor' => userRow('editor', array('Events' => 'Edit', 'Monitors' => 'View')),
  'viewer' => userRow('viewer', array('Events' => 'View', 'Monitors' => 'View')),
);
$events = array(10 => 1, 20 => 2);
$db = new FakeDb();
$db->table('Tags', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `Monitors_Permissions` WHERE/', function ($sql, $p) use ($users) {
    return ($p == array($users['scoped']['Id'])) ? array(array('Id' => 1, 'MonitorId' => 2, 'UserId' => $p[0], 'Permission' => 'None')) : array();
  })
  ->on('/FROM `Groups_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Tags` WHERE `Id` = \?/', function ($sql, $p) { return array(array('COUNT(*)' => $p[0] == 5 ? 1 : 0)); })
  ->on('/FROM `Events` WHERE `Id`\s*=\s*\?/', function ($sql, $p) use ($events) {
    return isset($events[$p[0]]) ? array(array('Id' => $p[0], 'MonitorId' => $events[$p[0]], 'Name' => "Event {$p[0]}", 'StorageId' => 0)) : array();
  })
  ->on('/FROM `Monitors` WHERE `Id`\s*=\s*\?/', function ($sql, $p) {
    return array(array('Id' => $p[0], 'Name' => "m{$p[0]}", 'Deleted' => 0, 'ServerId' => null));
  })
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);

function writes(FakeDb $db) {
  return array_values(array_filter($db->queries, function ($q) { return preg_match('/^(DELETE|INSERT|UPDATE|BEGIN|COMMIT)/', $q[0]); }));
}
function run($method, $uri, $user, $form, $json = null) {
  global $db;
  $db->queries = array();
  $a = answered($json === null ? api($method, $uri, $user, $form) : apiJson($method, $uri, $user, $json));
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1], writes($db));
}
$editor = $users['editor']['Id'];

echo "assign\n";
list($s, $b, $w) = run('POST', 'tags/assign.json', 'editor', array('Tag' => array('TagId' => '5', 'EventIds' => array('10', '20', '10'))));
check('Saved', array($s, $b), array(200, array('message' => 'Saved')));
check('INSERT IGNORE per event (once each), LastAssignedDate, in a transaction, bound', $w, array(
  array('BEGIN', array()),
  array('INSERT IGNORE INTO `Events_Tags` (`TagId`, `EventId`, `AssignedBy`) VALUES (?, ?, ?)', array(5, 10, $editor)),
  array('INSERT IGNORE INTO `Events_Tags` (`TagId`, `EventId`, `AssignedBy`) VALUES (?, ?, ?)', array(5, 20, $editor)),
  array('UPDATE `Tags` SET `LastAssignedDate` = NOW() WHERE `Id` = ?', array(5)),
  array('COMMIT', array()),
));
list($s, $b, $w) = run('POST', 'tags/assign.json', 'editor', array(), '{"TagId": 5, "EventIds": [10]}');
check('a JSON body with bare fields', array($s, count($w)), array(200, 4));
list($s, $b, $w) = run('POST', 'tags/assign.json', 'editor', array('TagId' => '5', 'EventIds' => '10,20'));
check('comma separated EventIds', array($s, count($w)), array(200, 5));
list($s, $b, $w) = run('POST', 'tags/assign.json', 'editor', array('TagId' => '6', 'EventIds' => '10'));
check('an unknown tag: 404, nothing written', array($s, $b, $w), array(404, 'Invalid tag', array()));

echo "refused\n";
list($s, $b, $w) = run('GET', 'tags/assign.json?TagId=5&EventIds=10', 'editor', array());
check('GET: 400, nothing written', array($s, $b, $w), array(400, 'Invalid method. Should be post', array()));
list($s, $b, $w) = run('POST', 'tags/assign.json', 'viewer', array('TagId' => '5', 'EventIds' => '10'));
check('Events View only: 401, nothing written', array($s, $w), array(401, array()));
list($s, $b, $w) = run('POST', 'tags/assign.json', 'scoped', array('TagId' => '5', 'EventIds' => '10,20'));
check('an event on a monitor the user may not view: 401, nothing written for the others', array($s, $w), array(401, array()));
list($s, $b, $w) = run('POST', 'tags/unassign.json', 'scoped', array('TagId' => '5', 'EventIds' => '20'));
check('unassign on that event: 401', array($s, $w), array(401, array()));
list($s, $b, $w) = run('POST', 'tags/assign.json', 'editor', array('TagId' => '5', 'EventIds' => '10,99'));
check('an event that does not exist: 404, nothing written', array($s, $b, $w), array(404, 'Invalid event', array()));
foreach (array(
  'no TagId' => array(array('EventIds' => '10'), 'TagId is required'),
  'TagId 0' => array(array('TagId' => '0', 'EventIds' => '10'), 'TagId is required'),
  'TagId a list' => array(array('TagId' => array('5'), 'EventIds' => '10'), 'TagId is required'),
  'TagId 5x' => array(array('TagId' => '5x', 'EventIds' => '10'), 'TagId is required'),
  'no EventIds' => array(array('TagId' => '5'), 'EventIds is required'),
  'EventIds empty' => array(array('TagId' => '5', 'EventIds' => ''), 'EventIds must be event ids'),
  'EventIds 10;1' => array(array('TagId' => '5', 'EventIds' => '10;1'), 'EventIds must be event ids'),
  'EventIds a nested list' => array(array('TagId' => '5', 'EventIds' => array(array('10'))), 'EventIds must be event ids'),
  'EventIds -1' => array(array('TagId' => '5', 'EventIds' => '-1'), 'EventIds must be event ids'),
) as $label => list($form, $message)) {
  list($s, $b, $w) = run('POST', 'tags/assign.json', 'editor', $form);
  check("$label: 400, nothing written", array($s, $b, $w), array(400, $message, array()));
}

echo "unassign\n";
list($s, $b, $w) = run('POST', 'tags/unassign.json', 'editor', array('Tag' => array('TagId' => '5', 'EventIds' => '10,20')));
check('Deleted', array($s, $b), array(200, array('message' => 'Deleted')));
check('one bound DELETE per event, the tag kept', $w, array(
  array('BEGIN', array()),
  array('DELETE FROM `Events_Tags` WHERE `TagId` = ? AND `EventId` = ?', array(5, 10)),
  array('DELETE FROM `Events_Tags` WHERE `TagId` = ? AND `EventId` = ?', array(5, 20)),
  array('COMMIT', array()),
));

done();
