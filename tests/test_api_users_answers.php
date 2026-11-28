<?php
// Tests what users add, edit and delete answer (api/src/Controller/
// UsersController.php), through the whole API in this process, as ZoneMinder
// master's API answers since 8df02cd79 (8160b49135, ab4b1741c5, d6bea57590,
// fafb443170, ca30622be7).
//
// What must hold, user 5 existing:
//   - add: {"message": "Saved", "id": <new id>}; a failed save 400
//     {"message": {field: [errors]} or "Error", "id": null}; a GET 400 "POST required"
//   - edit: {"message": "Saved"}; a failed save 400; a GET is refused (405), not
//     answered {"message": null}; a self edit with nothing it may change 400 "Error"
//   - delete: the user's preferences go first (User_Preferences has no
//     cascade), then the user, in one transaction: {"message": "The user has
//     been deleted."}; when the user delete fails, a 500 and the preferences
//     stay (rolled back)
//
// Run: tests/run.sh test_api_users_answers.php

define('ZM_USER_SELF_EDIT', true);
require_once __DIR__.'/support/api.php';

$users = array(
  'admin' => userRow('admin', array('System' => 'Edit')),
  'self' => userRow('self', array('Monitors' => 'View')),
);
$byId = array(5 => userRow('five'));
foreach ($users as $u) $byId[$u['Id']] = $u;
$selfId = $users['self']['Id'];
// $gone: user 5 vanishes after the first look, as a delete racing another one.
$gone = false;
$looks = 0;

$db = new FakeDb();
$db->table('Users', USERS_COLUMNS)
  ->table('User_Preferences', array('Id' => 'int(10) unsigned', 'UserId' => 'int(10) unsigned',
    'Name' => 'varchar(64)', 'Value' => 'text'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Users` WHERE `Id` = \?/', function ($sql, $p) use ($byId, &$gone, &$looks) {
    $looks++;
    return array(array('COUNT(*)' => (isset($byId[$p[0]]) and !($gone and $looks > 1)) ? 1 : 0));
  })
  ->on('/^SELECT COUNT/', array(array('COUNT(*)' => 0)))
  ->on('/./', array());
apiBoot($db);
$db->insertId = 9;

function writes(FakeDb $db) {
  return array_values(array_map(function ($q) { return $q[0]; }, array_filter($db->queries,
    function ($q) { return preg_match('/^(UPDATE|INSERT|DELETE|BEGIN|COMMIT|ROLLBACK)/', $q[0]); })));
}
function errorMessage(array $a) {
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1]);
}

echo "add\n";
check('add: Saved and the new id',
  answered(api('POST', 'users/add.json', 'admin', array('User' => array('Username' => 'new', 'Password' => 'pw')))),
  array(200, array('message' => 'Saved', 'id' => 9)));
$a = answered(api('POST', 'users/add.json', 'admin', array('User' => array('Username' => 'new'))));
check('add without a Password: 400 with the field errors and a null id',
  array($a[0], is_array($a[1]['message'] ?? null) ? array_keys($a[1]['message']) : null, array_key_exists('id', (array)$a[1]) ? $a[1]['id'] : 'no id'),
  array(400, array('Password'), null));
check('add by GET: 400 POST required', errorMessage(answered(api('GET', 'users/add.json', 'admin'))),
  array(400, 'POST required'));

echo "edit\n";
check('edit: Saved', answered(api('PUT', 'users/5.json', 'admin', array('User' => array('Name' => 'x')))),
  array(200, array('message' => 'Saved')));
$a = answered(api('PUT', 'users/5.json', 'admin', array('User' => array('Username' => ''))));
check('edit to an empty Username: 400 with the field errors',
  array($a[0], is_array($a[1]['message'] ?? null) ? array_keys($a[1]['message']) : null), array(400, array('Username')));
check('edit by GET: 405', errorMessage(answered(api('GET', 'users/edit/5.json', 'admin'))), array(405, 'Method Not Allowed'));
check('self edit with nothing it may change: 400 Error',
  answered(api('PUT', "users/edit/$selfId.json", 'self', array('User' => array('Name' => 'x')))),
  array(400, array('message' => 'Error')));

echo "delete\n";
$db->queries = array();
check('delete: answered', answered(api('DELETE', 'users/5.json', 'admin')),
  array(200, array('message' => 'The user has been deleted.')));
check('delete: preferences, then the user, in one transaction', writes($db), array('BEGIN',
  'DELETE FROM `User_Preferences` WHERE `UserId` = ?', 'DELETE FROM `Users` WHERE `Id` = ?', 'COMMIT'));
$gone = true;
$looks = 0;
$db->queries = array();
$a = answered(api('DELETE', 'users/5.json', 'admin'));
$gone = false;
check('a delete that fails: 500', errorMessage($a), array(500, 'An Internal Error Has Occurred.'));
check('a delete that fails: the preferences delete is rolled back', writes($db),
  array('BEGIN', 'DELETE FROM `User_Preferences` WHERE `UserId` = ?', 'ROLLBACK'));

done();
