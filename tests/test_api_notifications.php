<?php
// Tests re-registering a push token with /notifications add
// (api/src/Controller/NotificationsController.php) through the whole API in
// this process, as ZoneMinder master's API answers since 2928ab506a.
//
// What must hold, for token "tok" registered by user "owner":
//   - an admin re-registering it without a UserId keeps "owner" as its owner
//     (it used to move to the admin)
//   - an admin naming a UserId moves it there
//   - the owner re-registering it keeps it; another user is refused (401)
//   - a new token belongs to the user registering it
//
// Run: tests/run.sh test_api_notifications.php

require_once __DIR__.'/support/api.php';

$users = array(
  'owner' => userRow('owner', array('Monitors' => 'View')),
  'other' => userRow('other', array('Monitors' => 'View')),
  'admin' => userRow('admin', array('System' => 'Edit')),
);
$ownerId = $users['owner']['Id'];
$adminId = $users['admin']['Id'];
$db = new FakeDb();
$db->table('Notifications', array('Id' => 'int(10) unsigned', 'UserId' => 'int(10) unsigned', 'Token' => 'varchar(512)',
    'Platform' => 'varchar(32)', 'CreatedOn' => 'datetime'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Notifications` WHERE `Id` = \?/', function ($sql, $p) {
    return array(array('COUNT(*)' => $p[0] == 4 ? 1 : 0));
  })
  ->on('/FROM `Notifications` AS `Notification`/', function ($sql, $p) use ($ownerId) {
    return in_array('tok', $p, true) || in_array(4, $p) || in_array('4', $p, true)
      ? array(array('Notification.Id' => 4, 'Notification.UserId' => $ownerId, 'Notification.Token' => 'tok',
        'Notification.Platform' => 'android', 'Notification.CreatedOn' => '2026-01-01 00:00:00'))
      : array();
  })
  ->on('/^(UPDATE|INSERT INTO) `Notifications`/', array())
  ->on('/./', array());
apiBoot($db);

/** The columns and values of the first write. */
function written(FakeDb $db) {
  foreach ($db->queries as $q) {
    if (!preg_match('/^(INSERT INTO|UPDATE) `Notifications`/', $q[0])) continue;
    preg_match_all('/`(\w+)`/', $q[0], $m);
    $columns = array_values(array_diff($m[1], array('Notifications', 'Id')));
    return array(strtok($q[0], ' '), array_combine($columns, array_slice($q[1], 0, count($columns))));
  }
  return null;
}

$db->queries = array();
$a = answered(api('POST', 'notifications.json', 'admin', array('Notification' => array('Token' => 'tok', 'Platform' => 'ios'))));
check('admin, no UserId: 200', $a[0], 200);
check('the token keeps its owner', written($db), array('UPDATE', array('Token' => 'tok', 'Platform' => 'ios')));

$db->queries = array();
answered(api('POST', 'notifications.json', 'admin', array('Notification' => array('Token' => 'tok', 'UserId' => $adminId))));
check('admin naming a UserId: moved there', written($db), array('UPDATE', array('Token' => 'tok', 'UserId' => $adminId)));

$db->queries = array();
answered(api('POST', 'notifications.json', 'owner', array('Notification' => array('Token' => 'tok', 'Platform' => 'ios'))));
$w = written($db);
check('the owner: kept', isset($w[1]['UserId']) ? $w[1]['UserId'] : $ownerId, $ownerId);

$db->queries = array();
$a = answered(api('POST', 'notifications.json', 'other', array('Notification' => array('Token' => 'tok', 'UserId' => $users['other']['Id']))));
check('another user: 401, nothing written', array($a[0], written($db)), array(401, null));

$db->queries = array();
answered(api('POST', 'notifications.json', 'other', array('Notification' => array('Token' => 'new', 'Platform' => 'ios', 'UserId' => $ownerId))));
$w = written($db);
check('a new token: the registering user\'s', array($w[0], $w[1]['UserId']), array('INSERT', $users['other']['Id']));

done();
