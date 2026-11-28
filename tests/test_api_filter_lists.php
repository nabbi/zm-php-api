<?php
// Tests filter and paging values that are lists, or that no SQL takes, through
// the whole API in this process: each is a 400 naming the problem, as
// ZoneMinder master's API answers since 8df02cd79 (66534da715, 8e709bb9d5,
// ab5f1bca2d, fa28222141, fabd8819ae), never SQL that MySQL refuses (a 500).
//
// What must hold:
//   - a list inside a filter's list (?Name[a][]=x): 400 "... nested array"
//   - IN:(1,2) is IN:1,2; IN with no value left (IN:, IN:()) is a 400
//   - IS / IS NOT with anything but NULL, TRUE, FALSE, UNKNOWN: 400
//   - a list with = is IN, with <> or != NOT IN, of any length (master 7b832e366)
//   - a list in sort or direction of a paged index (events, logs, users), named
//     or in the query string: 400 "<key> must be a single value"
//   - encoder_templates?Encoder[][]=x: 400 "Encoder must be a name or a list of names"
//
// Run: tests/run.sh test_api_filter_lists.php

require_once __DIR__.'/support/api.php';

$all = array();
foreach (array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Devices', 'Snapshots', 'System') as $a) $all[$a] = 'Edit';
$users = array('admin' => userRow('admin', $all));
$db = new FakeDb();
$db->table('Users', USERS_COLUMNS)
  ->table('Events', array('Id' => 'bigint(20) unsigned', 'MonitorId' => 'int(10) unsigned', 'Name' => 'varchar(64)',
    'StartDateTime' => 'datetime', 'EndDateTime' => 'datetime', 'Length' => 'decimal(10,2)'))
  ->table('Logs', array('Id' => 'int(10) unsigned', 'TimeKey' => 'decimal(16,6)', 'Message' => 'text'))
  ->table('EncoderTemplates', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Encoder' => 'varchar(64)'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\)/', array(array('COUNT(*)' => 0)))
  ->on('/./', array());
apiBoot($db);

function errorOf($method, $uri) {
  list($status, $body) = answered(api($method, $uri, 'admin'));
  return array($status, isset($body['data']['message']) ? $body['data']['message'] : null);
}
/** The parameters of the statement that read the events. */
function eventQuery($uri) {
  global $db;
  $db->queries = array();
  $status = answered(api('GET', $uri, 'admin'))[0];
  foreach ($db->queries as $q) {
    if (strpos($q[0], 'FROM `Events` AS `Event`') !== false and strpos($q[0], 'COUNT') === false) return array($status, $q[1]);
  }
  return array($status, null);
}

echo "nested lists\n";
check('events?Name[a][]=x: 400', errorOf('GET', 'events.json?Name[a][]=x'), array(400, 'Invalid value for Event.Name: nested array'));
check('events?Id[]=1&Id[x][]=2: 400', errorOf('GET', 'events.json?Id[]=1&Id[x][]=2'), array(400, 'Invalid value for Event.Id: nested array'));
check('encoder_templates?Encoder[][]=x: 400', errorOf('GET', 'encoder_templates.json?Encoder[][]=x'),
  array(400, 'Encoder must be a name or a list of names'));
check('encoder_templates?Encoder[]=a&Encoder[]=b: 200', answered(api('GET', 'encoder_templates.json?Encoder[]=a&Encoder[]=b', 'admin'))[0], 200);

echo "IN and IS\n";
list($status, $params) = eventQuery('events/index/Id%20IN:(1,%202).json');
check('IN:(1, 2) binds 1 and 2', array($status, array_slice((array)$params, 0, 2)), array(200, array('1', '2')));
check('IN: with no value: 400', errorOf('GET', 'events/index/Id%20IN:.json'), array(400, 'Invalid value for IN: '));
check('IN:(): 400', errorOf('GET', 'events/index/Id%20IN:().json'), array(400, 'Invalid value for IN: ()'));
check('IS:x: 400', errorOf('GET', 'events/index/Name%20IS:x.json'), array(400, 'Invalid value for IS: x'));
check('IS NOT:1: 400', errorOf('GET', 'events/index/Name%20IS%20NOT:1.json'), array(400, 'Invalid value for IS NOT: 1'));
check('IS NOT:NULL: 200', answered(api('GET', 'events/index/EndDateTime%20IS%20NOT:NULL.json', 'admin'))[0], 200);

echo "a list with = or <> (master 7b832e366, #8478)\n";
/** The WHERE of the statement that read the events. */
function eventWhere($uri) {
  global $db;
  $db->queries = array();
  $status = answered(api('GET', $uri, 'admin'))[0];
  foreach ($db->queries as $q) {
    if (strpos($q[0], 'FROM `Events` AS `Event`') !== false and strpos($q[0], 'COUNT') === false) {
      return array($status, preg_match('/WHERE (.*?)(?: ORDER| LIMIT|$)/s', $q[0], $m) ? $m[1] : $q[0]);
    }
  }
  return array($status, null);
}
foreach (array('=' => 'IN', '<>' => 'NOT IN', '!=' => 'NOT IN') as $op => $sql) {
  $key = 'Id'.rawurlencode(" $op").'[]';
  list($status, $where) = eventWhere("events/index/$key:1.json");
  check("Id $op with one value in a list: $sql (?)", array($status, strpos((string)$where, "`Event`.`Id` $sql (?)") !== false),
    array(200, true));
  list($status, $where) = eventWhere("events/index/$key:1/$key:2.json");
  check("Id $op with two values in a list: $sql (?, ?)", array($status, strpos((string)$where, "`Event`.`Id` $sql (?, ?)") !== false),
    array(200, true));
}

echo "sort and direction\n";
check('events?limit=5&sort[]=Id: 400', errorOf('GET', 'events.json?limit=5&sort[]=Id'), array(400, 'sort must be a single value'));
check('events?page=1&sort=Id&direction[]=desc: 400', errorOf('GET', 'events.json?page=1&sort=Id&direction[]=desc'),
  array(400, 'direction must be a single value'));
check('logs?sort[]=Id: 400', errorOf('GET', 'logs.json?sort[]=Id'), array(400, 'sort must be a single value'));
check('users?direction[]=asc (query, named paging): 400', errorOf('GET', 'users.json?direction[]=asc'),
  array(400, 'direction must be a single value'));
check('users/index/sort[]:Id (named): 400', errorOf('GET', 'users/index/sort[]:Id.json'), array(400, 'sort must be a single value'));
check('logs?sort=Id&direction=desc: 200', answered(api('GET', 'logs.json?sort=Id&direction=desc', 'admin'))[0], 200);

done();
