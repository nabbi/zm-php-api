<?php
// Tests the s3 credentials in a storage area's Url (api/src/Controller/
// StorageController.php, EventsController::view()) through the whole API in
// this process, as ZoneMinder master's API answers since 8df02cd79.
//
// What must hold:
//   - storage index and view, and the Storage of an event's view, answer the
//     Url without its userinfo (the s3 access key and secret) to a user
//     without System=Edit (master 0d9c9aed55); System=Edit sees it whole
//   - storage index refuses a filter on Url without System=Edit, with 400
//     "Unknown filter field", in any case or qualified (Storage.url), so the
//     secret can't be read a character at a time (master f1f2f6ef5e)
//
// Run: tests/run.sh test_api_storage.php

require_once __DIR__.'/support/api.php';

$users = array(
  'sysview' => userRow('sysview', array('System' => 'View', 'Monitors' => 'View', 'Events' => 'View')),
  'sysedit' => userRow('sysedit', array('System' => 'Edit', 'Monitors' => 'View', 'Events' => 'View')),
);
$url = 's3fs://AKIAKEY:SeCrEt@s3.example.com/bucket';
$hidden = 's3fs://s3.example.com/bucket';
$storage = array('Id' => 1, 'Name' => 's3', 'Path' => sys_get_temp_dir(), 'Url' => $url, 'Type' => 's3fs',
  'Scheme' => 'Medium', 'ServerId' => null, 'DoDelete' => 1, 'Enabled' => 1);
$prefixed = function ($alias, array $row) {
  $out = array();
  foreach ($row as $k => $v) $out["$alias.$k"] = $v;
  return $out;
};
$db = new FakeDb();
$db->table('Storage', array('Id' => 'smallint(5) unsigned', 'Name' => 'varchar(64)', 'Path' => 'varchar(64)',
    'Url' => 'varchar(255)', 'Type' => "enum('local','s3fs')", 'Scheme' => "enum('Deep','Medium','Shallow')",
    'ServerId' => 'int(10) unsigned', 'DoDelete' => 'tinyint(1)', 'Enabled' => 'tinyint(1)'))
  ->table('Events', array('Id' => 'bigint(20) unsigned', 'MonitorId' => 'int(10) unsigned', 'StorageId' => 'smallint(5) unsigned',
    'Name' => 'varchar(64)', 'StartDateTime' => 'datetime', 'EndDateTime' => 'datetime', 'Length' => 'decimal(10,2)',
    'DefaultVideo' => 'varchar(64)', 'Scheme' => "enum('Deep','Medium','Shallow')"))
  ->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->table('Servers', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->table('Frames', array('EventId' => 'bigint(20) unsigned', 'FrameId' => 'int(10) unsigned', 'Type' => "enum('Normal','Bulk','Alarm')", 'Score' => 'smallint(5) unsigned'))
  ->table('Tags', array('Id' => 'bigint(20) unsigned', 'Name' => 'varchar(64)'))
  ->table('Events_Tags', array('TagId' => 'bigint(20) unsigned', 'EventId' => 'bigint(20) unsigned', 'AssignedDate' => 'datetime', 'AssignedBy' => 'int(10) unsigned'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `(Storage|Events)` WHERE/', array(array('COUNT(*)' => 1)))
  ->on('/FROM `Storage` AS `Storage`/', array($prefixed('Storage', $storage)))
  ->on('/FROM `Storage` WHERE/', array($storage))
  ->on('/FROM `Events` AS `Event`.*LEFT JOIN/', array($prefixed('Event', array('Id' => 5, 'MonitorId' => 1, 'StorageId' => 1,
      'Name' => 'Event 5', 'StartDateTime' => '2026-01-01 10:00:00', 'EndDateTime' => '2026-01-01 10:00:10',
      'Length' => '10.00', 'DefaultVideo' => '', 'Scheme' => 'Medium'))
    + $prefixed('Monitor', array('Id' => 1, 'Name' => 'front')) + $prefixed('Storage', $storage)))
  ->on('/^SELECT \(SELECT/', array(array('Next' => null, 'Prev' => null, 'NextOfMonitor' => null, 'PrevOfMonitor' => null,
      'MaxScoreFrameId' => null, 'AlarmFrameId' => null)))
  ->on('/./', array());
apiBoot($db);

function failure($a) {
  return array($a[0], isset($a[1]['data']['exception']['message']) ? $a[1]['data']['exception']['message'] : null);
}

echo "Url\n";
$a = answered(api('GET', 'storage.json', 'sysview'));
check('index, System=View: without the key and secret', $a[1]['storage'][0]['Storage']['Url'], $hidden);
check('index: disk usage still answered', array_key_exists('DiskTotalSpace', $a[1]['storage'][0]['Storage']), true);
$a = answered(api('GET', 'storage.json', 'sysedit'));
check('index, System=Edit: whole', $a[1]['storage'][0]['Storage']['Url'], $url);
$a = answered(api('GET', 'storage/view/1.json', 'sysview'));
check('view, System=View: without the key and secret', array($a[0], $a[1]['storage']['Storage']['Url']), array(200, $hidden));
$a = answered(api('GET', 'storage/view/1.json', 'sysedit'));
check('view, System=Edit: whole', $a[1]['storage']['Storage']['Url'], $url);
$a = answered(api('GET', 'events/5.json', 'sysview'));
check('event view, System=View: its Storage without the key and secret',
  array($a[0], isset($a[1]['event']['Storage']['Url']) ? $a[1]['event']['Storage']['Url'] : null), array(200, $hidden));
$a = answered(api('GET', 'events/5.json', 'sysedit'));
check('event view, System=Edit: whole', isset($a[1]['event']['Storage']['Url']) ? $a[1]['event']['Storage']['Url'] : null, $url);

echo "filters on Url\n";
foreach (array('Url%20LIKE:s3fs%3A%2F%2FA%25', 'Url:x', 'url:x', 'Storage.URL:x') as $filter) {
  $db->queries = array();
  $a = answered(api('GET', "storage/index/$filter.json", 'sysview'));
  check("$filter, System=View: 400", $a[0], 400);
  check("$filter: nothing queried", count(array_filter($db->queries, function ($q) {
    return strpos($q[0], 'FROM `Storage` AS `Storage`') !== false; })), 0);
}
check('Url, System=Edit: filtered', answered(api('GET', 'storage/index/Url:x.json', 'sysedit'))[0], 200);
check('another field, System=View: filtered', answered(api('GET', 'storage/index/Name:s3.json', 'sysview'))[0], 200);

done();
