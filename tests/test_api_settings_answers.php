<?php
// Tests what configs, notifications and user_preference add, edit and delete
// answer (api/src/Controller/ConfigsController.php, NotificationsController.php,
// UserPreferenceController.php), through the whole API in this process, as
// ZoneMinder master's API answers since 8df02cd79 (89a9de0e92, ebb9b27400,
// d13098901f, 3ca2b3b89f, 93a7340519, 8924411e68).
//
// What must hold:
//   - configs edit: {"message": "Saved"}; a failed save 400 with the errors,
//     where the save's result was ignored; delete {"message": "Deleted"}
//   - notifications add and edit: a Notification that is not an object 400
//     "Notification must be an object"; a list for Token is a field error
//     (400), not a lookup by it
//   - user_preference add: only a POST (405, not 200 {"message": ""}); a failed
//     save 400 "Failure"; no Name 400 "UserId and Name are required", nothing
//     written (dacc9725f5; the UserId is always the caller's)
//   - user_preference edit: a UserPreference that is not an object 400
//     "UserPreference must be an object"; a failed save 400 with the errors,
//     not 200 "Error"; delete {"message": "Deleted"}, 500 when it fails
//
// Run: tests/run.sh test_api_settings_answers.php

require_once __DIR__.'/support/api.php';

$users = array('admin' => userRow('admin', array('System' => 'Edit')));
// $gone: preference 4 vanishes after the first look, as a delete racing another one.
$gone = false;
$looks = 0;
$db = new FakeDb();
$db->table('Config', array('Id' => 'smallint(5) unsigned', 'Name' => 'varchar(32)', 'Value' => 'varchar(8)',
    'Private' => 'tinyint(3) unsigned', 'System' => 'tinyint(3) unsigned', 'Readonly' => 'tinyint(3) unsigned'))
  ->table('Notifications', array('Id' => 'int(10) unsigned', 'UserId' => 'int(10) unsigned', 'Token' => 'varchar(255)',
    'Platform' => 'varchar(32)', 'CreatedOn' => 'datetime'))
  ->table('User_Preferences', array('Id' => 'int(10) unsigned', 'UserId' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Value' => 'varchar(8)'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Config` WHERE `Name` = \?/', function ($sql, $p) {
    return array(array('COUNT(*)' => $p[0] == 'ZM_X' ? 1 : 0));
  })
  ->on('/^SELECT `Name` FROM `Config` WHERE `Id` = \?/', array())
  ->on('/^SELECT `Name` FROM `Config` WHERE `Name` = \?/', function ($sql, $p) {
    return $p[0] === 'ZM_X' ? array(array('Name' => 'ZM_X')) : array();
  })
  ->on('/FROM `Config` AS `Config`/', array(array('Config.Id' => 9, 'Config.Name' => 'ZM_X', 'Config.Value' => 'a',
    'Config.Private' => 0, 'Config.System' => 0, 'Config.Readonly' => 0)))
  ->on('/^SELECT COUNT\(\*\) FROM `Notifications` WHERE `Id` = \?/', function ($sql, $p) {
    return array(array('COUNT(*)' => $p[0] == 3 ? 1 : 0));
  })
  ->on('/FROM `Notifications` AS `Notification`/', array(array('Notification.Id' => 3, 'Notification.UserId' => 1, 'Notification.Token' => 't')))
  ->on('/^SELECT COUNT\(\*\) FROM `User_Preferences` WHERE `Id` = \?/', function ($sql, $p) use (&$gone, &$looks) {
    $looks++;
    return array(array('COUNT(*)' => ($p[0] == 4 and !($gone and $looks > 1)) ? 1 : 0));
  })
  ->on('/FROM `User_Preferences` AS `UserPreference`/', array())
  ->on('/^SELECT COUNT/', array(array('COUNT(*)' => 0)))
  ->on('/^(DELETE|INSERT|UPDATE)/', array())
  ->on('/./', array());
apiBoot($db);
$GLOBALS['zm_config'] = array();
$db->insertId = 8;

function errorMessage(array $a) {
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1]);
}
function fieldErrors(array $a) {
  return is_array($a[1]['message'] ?? null) ? array_keys($a[1]['message']) : ($a[1]['message'] ?? null);
}
$long = str_repeat('x', 9);

echo "configs\n";
check('edit: Saved', answered(api('PUT', 'configs/edit/ZM_X.json', 'admin', array('Config' => array('Value' => 'b')))),
  array(200, array('message' => 'Saved')));
$a = answered(api('PUT', 'configs/edit/ZM_X.json', 'admin', array('Config' => array('Value' => $long))));
check('edit, a Value too long: 400 with the field errors', array($a[0], fieldErrors($a)), array(400, array('Value')));
check('delete: Deleted', answered(api('DELETE', 'configs/delete/ZM_X.json', 'admin')), array(200, array('message' => 'Deleted')));

echo "notifications\n";
foreach (array('add' => array('POST', 'notifications.json'), 'edit' => array('PUT', 'notifications/3.json')) as $action => $r) {
  check("$action, a Notification that is no object: 400", errorMessage(answered(api($r[0], $r[1], 'admin', array('Notification' => 'x')))),
    array(400, 'Notification must be an object'));
}
$db->queries = array();
$a = answered(apiJson('POST', 'notifications.json', 'admin', '{"Notification":{"Token":["a","b"],"Platform":"ios"}}'));
$lookups = count(array_filter($db->queries, function ($q) { return strpos($q[0], 'FROM `Notifications` AS') !== false; }));
check('add, a list for Token: 400 with the errors, no lookup by it',
  array($a[0], $a[1]['message'] ?? null, array_keys($a[1]['errors'] ?? array()), $lookups),
  array(400, 'Could not save notification', array('Token'), 0));

echo "user_preference\n";
check('add by GET: 405', errorMessage(answered(api('GET', 'user_preference/add.json', 'admin'))), array(405, 'Method Not Allowed'));
$db->queries = array();
$a = errorMessage(answered(api('POST', 'user_preference.json', 'admin', array('UserPreference' => array('Value' => 'v', 'UserId' => 3)))));
check('add without Name: 400, nothing looked up or written', array($a, count(array_filter($db->queries, function ($q) {
  return strpos($q[0], 'User_Preferences') !== false; }))), array(array(400, 'UserId and Name are required'), 0));
check('add, a Value too long: 400 Failure',
  answered(api('POST', 'user_preference.json', 'admin', array('UserPreference' => array('Name' => 'n', 'Value' => $long)))),
  array(400, array('message' => 'Failure')));
check('edit, a UserPreference that is no object: 400',
  errorMessage(answered(api('PUT', 'user_preference/4.json', 'admin', array('UserPreference' => 'x')))),
  array(400, 'UserPreference must be an object'));
check('edit: Saved', answered(api('PUT', 'user_preference/4.json', 'admin', array('UserPreference' => array('Value' => 'v')))),
  array(200, array('message' => 'Saved')));
$a = answered(api('PUT', 'user_preference/4.json', 'admin', array('UserPreference' => array('Value' => $long))));
check('edit, a Value too long: 400 with the field errors', array($a[0], fieldErrors($a)), array(400, array('Value')));
check('delete: Deleted', answered(api('DELETE', 'user_preference/4.json', 'admin')), array(200, array('message' => 'Deleted')));
$gone = true;
$looks = 0;
$a = answered(api('DELETE', 'user_preference/4.json', 'admin'));
$gone = false;
check('delete that fails: 500', errorMessage($a), array(500, 'An Internal Error Has Occurred.'));

done();
