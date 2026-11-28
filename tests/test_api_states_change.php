<?php
// Tests states/change (api/src/Controller/StatesController.php) without a
// state, through the whole API in this process, as ZoneMinder master's API
// answers since 8df02cd79 (42837b5593).
//
// What must hold:
//   - states/change with no state (states/change.json, states/change/.json):
//     400 "A state name is required", zmpkg.pl not run
//   - states/change/0: a state name (only '' is none), passed on
//
// Run: tests/run.sh test_api_states_change.php

// zmpkg.pl is nowhere: states/change/0 runs nothing real.
define('ZM_PATH_BIN', sys_get_temp_dir().'/zm-php-api-no-such-bin');
require_once __DIR__.'/support/api.php';

$users = array('admin' => userRow('admin', array('System' => 'Edit')));
$db = new FakeDb();
$db->table('States', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Definition' => 'text', 'IsActive' => 'tinyint(3) unsigned'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/./', array());
apiBoot($db);

function errorOf(array $a) {
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1]);
}

check('POST states/change.json: 400', errorOf(answered(api('POST', 'states/change.json', 'admin'))),
  array(400, 'A state name is required'));
check('POST states/change/.json: 400', errorOf(answered(api('POST', 'states/change/.json', 'admin'))),
  array(400, 'A state name is required'));
$a = answered(api('POST', 'states/change/0.json', 'admin'));
check('POST states/change/0.json: run (a name)', array($a[0], array_keys((array)$a[1])), array(200, array('blah')));

done();
