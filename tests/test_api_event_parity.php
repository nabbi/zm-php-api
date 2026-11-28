<?php
// Tests what /events answers as ZoneMinder master's API answers since
// 8df02cd79 (35b7d67921, 9d7f95538f, aac769dd54, 8599c75703, 50b900cb57,
// ab5f1bca2d, 0c6521b1b7, 06514e8567), through the whole API in this process.
//
// What must hold:
//   - delete of an archived event: 400 "The event is archived and cannot be
//     deleted. Unarchive it first.", nothing deleted
//   - add without a StateId: the active run state's Id (0 without one); a
//     StateId sent is kept
//   - EndTime of an event with neither EndDateTime nor Length is its
//     StartDateTime, not NOW()
//   - view: fileExists and fileSize 0 when the video file is missing
//   - index unpaged: nextPage false; ordered by Event.Id asc without a sort,
//     paged too, with that order in the pagination block
//   - limit and page that aren't positive integers: 400
//   - GroupId with an operator (GroupId >:1, GroupId IN:1,2, ?GroupId[]=1): through
//     the Groups_Monitors join, values bound, each event once
//   - archive whose write changed no row and left no row with the new value: 500
//
// Run: tests/run.sh test_api_event_parity.php

require_once __DIR__.'/support/api.php';

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
$event = array('Id' => 5, 'MonitorId' => 1, 'StorageId' => 1, 'Name' => 'Event 5', 'StartDateTime' => '2026-01-01 10:00:00',
  'EndDateTime' => '2026-01-01 10:00:10', 'Length' => '10.00', 'Archived' => 0, 'DefaultVideo' => 'missing.mp4',
  'Scheme' => 'Medium', 'MaxScore' => 0, 'MaxScoreFrameId' => 1, 'StateId' => 1);
$storage = array('Id' => 1, 'Name' => 'Default', 'Path' => sys_get_temp_dir(), 'Scheme' => 'Medium', 'ServerId' => null);
$archivedValue = 0;  // what SELECT Archived answers after the UPDATE
$updated = 1;        // rows the archive UPDATE changed
$activeState = array(array('Id' => 3));
$db = new FakeDb();
$db->table('Events', array('Id' => 'bigint(20) unsigned', 'MonitorId' => 'int(10) unsigned', 'StorageId' => 'smallint(5) unsigned',
    'Name' => 'varchar(64)', 'StartDateTime' => 'datetime', 'EndDateTime' => 'datetime', 'Length' => 'decimal(10,2)',
    'Archived' => 'tinyint(3) unsigned', 'DefaultVideo' => 'varchar(64)', 'Scheme' => "enum('Deep','Medium','Shallow')",
    'MaxScore' => 'smallint(5) unsigned', 'MaxScoreFrameId' => 'int(10) unsigned', 'StateId' => 'tinyint(3) unsigned'))
  ->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->table('Storage', array('Id' => 'smallint(5) unsigned', 'Name' => 'varchar(64)', 'Path' => 'varchar(64)',
    'Scheme' => "enum('Deep','Medium','Shallow')", 'ServerId' => 'int(10) unsigned'))
  ->table('Frames', array('EventId' => 'bigint(20) unsigned', 'FrameId' => 'int(10) unsigned', 'Type' => "enum('Normal','Bulk','Alarm')", 'Score' => 'smallint(5) unsigned'))
  ->table('Tags', array('Id' => 'bigint(20) unsigned', 'Name' => 'varchar(64)'))
  ->table('Events_Tags', array('TagId' => 'bigint(20) unsigned', 'EventId' => 'bigint(20) unsigned'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Events` WHERE `Id` = \?/', array(array('COUNT(*)' => 1)))
  ->on('/^SELECT COUNT\(\*\) FROM `Events` AS `Event`/', array(array('COUNT(*)' => 1)))
  ->on('/^SELECT COUNT\(DISTINCT/', array(array('COUNT(*)' => 1)))
  ->on('/FROM `States` WHERE `IsActive` = 1/', function () use (&$activeState) { return $activeState; })
  ->on('/^UPDATE `Events` SET `Archived`/', function () use (&$updated) { return array_fill(0, $updated, array('x' => 1)); })
  ->on('/^SELECT `Archived` FROM `Events`/', function () use (&$archivedValue) {
    return $archivedValue === null ? array() : array(array('Archived' => $archivedValue));
  })
  ->on('/FROM `Events` AS `Event`.*LEFT JOIN/', array(aliased(array($event), 'Event')[0]
    + aliased(array(array('Id' => 1, 'Name' => 'front')), 'Monitor')[0] + aliased(array($storage), 'Storage')[0]))
  ->on('/FROM `Events` AS `Event`/', function () use (&$event) { return aliased(array($event), 'Event'); })
  ->on('/FROM `Events` WHERE `Id`\s*=\s*\?/', function () use (&$event) { return array($event); })
  ->on('/FROM `Storage` WHERE/', array($storage))
  ->on('/FROM `Monitors`/', array(array('Id' => 1, 'Name' => 'front', 'Deleted' => 0, 'ServerId' => null)))
  ->on('/FROM `Groups` AS `Group`/', array())
  ->on('/^SELECT \(SELECT/', array(array('Next' => null, 'Prev' => null, 'NextOfMonitor' => null, 'PrevOfMonitor' => null,
      'MaxScoreFrameId' => null, 'AlarmFrameId' => null)))
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);
$db->insertId = 9;

function statement($pattern) {
  global $db;
  foreach ($db->queries as $q) if (preg_match($pattern, $q[0])) return $q;
  return null;
}
function errorOf(array $a) {
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : null);
}
$listing = '/^SELECT (?!COUNT).*FROM `Events` AS `Event`/';

echo "delete\n";
$event['Archived'] = 1;
$db->queries = array();
$a = errorOf(answered(api('DELETE', 'events/5.json', 'admin')));
check('an archived event: 400', $a, array(400, 'The event is archived and cannot be deleted. Unarchive it first.'));
check('nothing deleted', statement('/^DELETE/'), null);
$event['Archived'] = 0;

echo "add\n";
$db->queries = array();
answered(api('POST', 'events.json', 'admin', array('Event' => array('MonitorId' => 1, 'Name' => 'n'))));
$insert = statement('/^INSERT INTO `Events`/');
check('no StateId: the active state\'s', array(strpos($insert[0], '`StateId`') !== false, in_array(3, $insert[1])), array(true, true));
$activeState = array();
$db->queries = array();
answered(api('POST', 'events.json', 'admin', array('Event' => array('MonitorId' => 1, 'Name' => 'n'))));
$insert = statement('/^INSERT INTO `Events`/');
check('no active state: 0', array_slice($insert[1], -1), array(0));
$db->queries = array();
answered(api('POST', 'events.json', 'admin', array('Event' => array('MonitorId' => 1, 'Name' => 'n', 'StateId' => 7))));
$insert = statement('/^INSERT INTO `Events`/');
check('a StateId sent is kept', array(in_array(7, $insert[1]), statement('/FROM `States`/')), array(true, null));

echo "EndTime\n";
$db->queries = array();
answered(api('GET', 'events.json', 'admin'));
$q = statement($listing);
check('an event with neither EndDateTime nor Length ends at its StartDateTime',
  preg_match('/ELSE Event\.StartDateTime END\) AS `Event__EndTime`/', $q[0]), 1);

echo "view\n";
$a = answered(api('GET', 'events/5.json', 'admin'));
check('video missing: fileExists 0, fileSize 0', array($a[0], $a[1]['event']['Event']['fileExists'], $a[1]['event']['Event']['fileSize']),
  array(200, 0, 0));

echo "index order and paging\n";
$a = answered(api('GET', 'events.json', 'admin'));
check('unpaged: nextPage false', $a[1]['pagination']['nextPage'], false);
$db->queries = array();
answered(api('GET', 'events.json', 'admin'));
check('unpaged: by Event.Id asc', strstr(statement($listing)[0], 'ORDER BY'), 'ORDER BY `Event`.`Id` ASC');
$db->queries = array();
$a = answered(api('GET', 'events.json?limit=10', 'admin'));
check('paged: by Event.Id asc, the order in the block', array(strpos(statement($listing)[0], 'ORDER BY `Event`.`Id` ASC LIMIT') !== false,
  $a[1]['pagination']['order']), array(true, array('Event.Id' => 'asc')));
$db->queries = array();
answered(api('GET', 'events.json?sort=Name&direction=desc', 'admin'));
check('a sort is kept', strstr(statement($listing)[0], 'ORDER BY'), 'ORDER BY `Event`.`Name` DESC');
foreach (array('limit=0', 'limit=abc', 'limit=-1', 'limit=1.5', 'limit=', 'page=0', 'page=x', 'page[]=1') as $q) {
  $key = strtok($q, '=[');
  check("?$q: 400", errorOf(answered(api('GET', "events.json?$q", 'admin'))), array(400, "$key must be a positive integer"));
}

echo "GroupId\n";
foreach (array('events/index/GroupId%20%3E:1.json' => array('`Groups_Monitors`.`GroupId` > ?', array('1')),
    'events/index/GroupId%20IN:1,2.json' => array('`Groups_Monitors`.`GroupId` IN (?, ?)', array('1', '2')),
    'events.json?GroupId[]=4' => array('`Groups_Monitors`.`GroupId` IN (?)', array('4')),
    'events/index/GroupId:3.json' => array('`Groups_Monitors`.`GroupId` = ?', array('3'))) as $uri => $want) {
  $db->queries = array();
  $status = answered(api('GET', $uri, 'admin'))[0];
  $q = statement($listing);
  check("$uri: joined, bound, one row per event", array($status, strpos($q[0], 'INNER JOIN `Groups_Monitors`') !== false,
    strpos($q[0], $want[0]) !== false, array_slice($q[1], 0, count($want[1])), strpos($q[0], 'GROUP BY `Event`.`Id`') !== false),
    array(200, true, true, $want[1], true));
}
check('GroupId LIKE: still a filter, bound', answered(api('GET', 'events/index/GroupId%20LIKE:1.json', 'admin'))[0], 200);

echo "archive\n";
$updated = 1;
check('a write that changed the row: archived', answered(api('POST', 'events/archive/5.json', 'admin')), array(200, array('archived' => 1)));
$updated = 0;
$archivedValue = 1;
check('no row changed, the row already archived (a concurrent toggle): archived',
  answered(api('POST', 'events/archive/5.json', 'admin')), array(200, array('archived' => 1)));
$archivedValue = null;
check('no row changed and none left: 500', answered(api('POST', 'events/archive/5.json', 'admin'))[0], 500);

done();
