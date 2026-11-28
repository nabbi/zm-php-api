<?php
// Tests events/archiveBulk (api/src/Controller/EventsController.php), which archives or
// unarchives many events in one request, through the whole API in this process, as
// ZoneMinder master's API does since 8e60f1f3a8.
//
// What must hold, for a user denied monitor 2, events 10 and 11 (monitor 1) and 20
// (monitor 2):
//   - POST only (405), ids a list (400), archived 0 or 1 (400): nothing written
//   - archived=1 archives and archived=0 unarchives each event: it sets the value, a
//     mixed selection ends up all one way; {"changed": [...], "refused": [...]}
//   - both ways need edit rights on each event, as events/archive does here (master
//     lets a viewer archive): a viewer's ids are all refused, nothing written
//   - an event the user may not edit (its monitor), that does not exist, or that is not
//     a whole number is refused and the rest still done; a repeated id is done once
//   - a write that changed no row and left no row with the value is refused
//
// Run: tests/run.sh test_api_events_bulk_archive.php

require_once __DIR__.'/support/api.php';

$users = array(
  'scoped' => userRow('scoped', array('Events' => 'Edit', 'Monitors' => 'View')),
  'editor' => userRow('editor', array('Events' => 'Edit', 'Monitors' => 'View')),
  'viewer' => userRow('viewer', array('Events' => 'View', 'Monitors' => 'View')),
);
$events = array(10 => 1, 11 => 1, 20 => 2);
$archived = array(10 => 0, 11 => 1, 20 => 0);
$stuck = null;  // an event whose UPDATE changes nothing
$db = new FakeDb();
$db->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `Monitors_Permissions` WHERE/', function ($sql, $p) use ($users) {
    return ($p == array($users['scoped']['Id'])) ? array(array('Id' => 1, 'MonitorId' => 2, 'UserId' => $p[0], 'Permission' => 'None')) : array();
  })
  ->on('/FROM `Groups_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT \* FROM `Events` WHERE `Id`\s*=\s*\?/', function ($sql, $p) use ($events, &$archived) {
    return isset($events[$p[0]]) ? array(array('Id' => $p[0], 'MonitorId' => $events[$p[0]], 'Name' => "Event {$p[0]}",
      'StorageId' => 0, 'Archived' => $archived[$p[0]])) : array();
  })
  ->on('/^UPDATE `Events` SET `Archived` = \? WHERE `Id` = \?/', function ($sql, $p) use (&$archived, &$stuck) {
    if ($p[1] == $stuck or $archived[$p[1]] == $p[0]) return array();
    $archived[$p[1]] = $p[0];
    return array(array('x' => 1));
  })
  ->on('/^SELECT `Archived` FROM `Events` WHERE `Id` = \?/', function ($sql, $p) use (&$archived) {
    return array(array('Archived' => $archived[$p[0]]));
  })
  ->on('/FROM `Monitors` WHERE `Id`\s*=\s*\?/', function ($sql, $p) {
    return array(array('Id' => $p[0], 'Name' => "m{$p[0]}", 'Deleted' => 0, 'ServerId' => null));
  })
  ->on('/./', array());
apiBoot($db);

function bulk($user, $form, $method = 'POST', $json = null) {
  global $db;
  $db->queries = array();
  $a = answered($json === null ? api($method, 'events/archiveBulk.json', $user, $form) : apiJson($method, 'events/archiveBulk.json', $user, $json));
  $writes = count(array_filter($db->queries, function ($q) { return strpos($q[0], 'UPDATE') === 0; }));
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1], $writes);
}

echo "archive and unarchive\n";
check('archived=1: each set, already archived counts as changed',
  bulk('editor', array('ids' => array('10', '11'), 'archived' => '1')),
  array(200, array('changed' => array(10, 11), 'refused' => array()), 2));
check('values', array($archived[10], $archived[11]), array(1, 1));
check('archived=0 in a JSON body, Event[ids], a repeated id once',
  bulk('editor', array(), 'POST', '{"Event": {"ids": [10, 11, 10]}, "archived": 0}'),
  array(200, array('changed' => array(10, 11), 'refused' => array()), 2));
check('values', array($archived[10], $archived[11]), array(0, 0));

echo "refused ids\n";
check('a monitor the user may not view, an unknown event, not whole numbers: refused, the rest done',
  bulk('scoped', array('ids' => array('20', '99', '10', 'x', '1.5', '-3', '0'), 'archived' => '1')),
  array(200, array('changed' => array(10), 'refused' => array(20, 99, 'x', '1.5', '-3', 0)), 1));
check('event 20 unchanged', $archived[20], 0);
check('Events View only (master lets a viewer archive): all refused, nothing written',
  bulk('viewer', array('ids' => array('10', '11'), 'archived' => '1')),
  array(200, array('changed' => array(), 'refused' => array(10, 11)), 0));
check('a list element that is a list: refused, not a 500',
  bulk('editor', array('ids' => array(array('10')), 'archived' => '1'))[0], 200);
$stuck = 11;
check('a write that changed nothing and left the old value: refused',
  bulk('editor', array('ids' => array('11'), 'archived' => '1')),
  array(200, array('changed' => array(), 'refused' => array(11)), 1));
$stuck = null;

echo "bad requests\n";
check('GET: 405, nothing written', bulk('editor', array(), 'GET'), array(405, 'Method Not Allowed', 0));
check('no ids: 400', bulk('editor', array('archived' => '1')), array(400, 'ids must be an array', 0));
check('ids a string: 400', bulk('editor', array('ids' => '10', 'archived' => '1')), array(400, 'ids must be an array', 0));
foreach (array('no archived' => null, 'archived=2' => '2', 'archived=yes' => 'yes', 'archived a list' => array('1')) as $label => $v) {
  $form = array('ids' => array('10'));
  if ($v !== null) $form['archived'] = $v;
  check("$label: 400", bulk('editor', $form), array(400, 'archived must be 0 or 1', 0));
}
check('no Events permission: 401', bulk('none', array('ids' => array('10'), 'archived' => '1'))[0], 401);

done();
