<?php
// Tests the event count tags index gives each tag (api/src/Controller/TagsController.php),
// through the whole API in this process, as ZoneMinder master's API answers since
// a66cf0bfeb.
//
// What must hold, tag 1 on events 1 (monitor 1) and 3 (monitor 2), tag 2 on event 3,
// tag 4 on none:
//   - each tag carries Tag.Events, the number of its events on monitors the user may view
//   - a user denied monitor 2 sees 1, 0 and 0, still every tag (the list is the label
//     vocabulary and stays unrestricted), and the monitor ids are bound, not in the SQL
//   - tags/index/Events.Id:<id> rows carry the count too
//
// Run: tests/run.sh test_api_tag_event_counts.php

require_once __DIR__.'/support/api.php';

$users = array(
  'viewer' => userRow('viewer', array('Monitors' => 'View', 'Events' => 'View')),
  'scoped' => userRow('scoped', array('Monitors' => 'View', 'Events' => 'View')),
);
// TagId, EventId, MonitorId
$links = array(array(1, 1, 1), array(1, 3, 2), array(2, 3, 2));
$tags = array(array('Tag.Id' => 1, 'Tag.Name' => 'person'), array('Tag.Id' => 2, 'Tag.Name' => 'car'),
  array('Tag.Id' => 4, 'Tag.Name' => 'unused'));
$db = new FakeDb();
$db->table('Tags', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'CreatedBy' => 'int(10)', 'CreateDate' => 'datetime',
    'LastAssignedDate' => 'datetime'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `Monitors_Permissions` WHERE/', function ($sql, $p) use ($users) {
    return ($p == array($users['scoped']['Id'])) ? array(array('Id' => 1, 'MonitorId' => 2, 'UserId' => $p[0], 'Permission' => 'None')) : array();
  })
  ->on('/FROM `Groups_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/FROM `Monitors`/', array(array('Id' => 1, 'Name' => 'front'), array('Id' => 2, 'Name' => 'hidden')))
  // The count query: answered from $links as the database would, by the bound monitor ids.
  ->on('/COUNT\(`Events`\.`Id`\)/', function ($sql, $p) use ($links) {
    $counts = array();
    foreach ($links as list($tag, $event, $monitor)) {
      if (strpos($sql, '`MonitorId` IN') !== false and !in_array($monitor, $p)) continue;
      $counts[$tag] = isset($counts[$tag]) ? $counts[$tag] + 1 : 1;
    }
    $rows = array();
    foreach ($counts as $tag => $n) $rows[] = array('TagId' => $tag, 'Events' => $n);
    return $rows;
  })
  ->on('/FROM `Tags` AS `Tag`/', function ($sql, $p) use ($tags) {
    if (strpos($sql, 'Events_Tags') === false) return $tags;
    return array(array('Tag.Id' => 1, 'Tag.Name' => 'person', 'Events_Tags.EventId' => 1));
  });
apiBoot($db);

function counts($answer) {
  $out = array();
  foreach ($answer[1]['tags'] ?? array() as $t) $out[$t['Tag']['Id']] = $t['Tag']['Events'] ?? 'missing';
  return $out;
}

echo "index\n";
$a = answered(api('GET', 'tags.json', 'viewer'));
check('every tag with its event count', array($a[0], counts($a)), array(200, array(1 => 2, 2 => 1, 4 => 0)));
$db->queries = array();
$a = answered(api('GET', 'tags.json', 'scoped'));
check('a monitor denied: its events not counted, every tag still listed', counts($a), array(1 => 1, 2 => 0, 4 => 0));
$q = array_values(array_filter($db->queries, function ($q) { return strpos($q[0], 'COUNT(`Events`.`Id`)') !== false; }));
check('the viewable monitors are bound', array(count($q), $q[0][1] ?? null, strpos($q[0][0] ?? '', '`MonitorId` IN (?)') !== false),
  array(1, array(1), true));
$a = answered(api('GET', 'tags/index/Events.Id:1.json', 'viewer'));
check('Events.Id rows carry the count', counts($a), array(1 => 2));

done();
