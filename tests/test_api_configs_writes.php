<?php
// Tests /configs edit and delete (api/src/Controller/ConfigsController.php)
// through the whole API in this process, as ZoneMinder master's API answers
// them since 8df02cd79.
//
// What must hold:
//   - delete refuses a System or Readonly option with 403, as edit does
//     (master b56e314a3f); nothing is deleted
//   - edit refuses a ZM_AUTH_HASH_SECRET shorter than 32 characters, or the
//     shipped default, with 400, sent as Config[Value] or as a bare Value
//     (master 8f0c016ccf, eae9e851ba); nothing is written. A Name in the body
//     can't move the save to the secret's row (2206df17af). On 1.38 too: a
//     shorter secret is refused there as well (see Compat::authHashSecretValid())
//   - a long enough secret and other options save as before
//
// Run: tests/run.sh test_api_configs_writes.php

require_once __DIR__.'/support/api.php';

$users = array('sysedit' => userRow('sysedit', array('System' => 'Edit')));
$rows = array(
  'ZM_AUTH_HASH_SECRET' => array('Id' => 1, 'Name' => 'ZM_AUTH_HASH_SECRET', 'Value' => str_repeat('s', 40), 'Private' => 1, 'System' => 0, 'Readonly' => 0),
  'ZM_LANG_DEFAULT' => array('Id' => 2, 'Name' => 'ZM_LANG_DEFAULT', 'Value' => 'en_gb', 'Private' => 0, 'System' => 0, 'Readonly' => 0),
  'ZM_PATH_WEB' => array('Id' => 3, 'Name' => 'ZM_PATH_WEB', 'Value' => '/var/www', 'Private' => 0, 'System' => 1, 'Readonly' => 0),
  'ZM_DYN_DB_VERSION' => array('Id' => 4, 'Name' => 'ZM_DYN_DB_VERSION', 'Value' => '1.39.0', 'Private' => 0, 'System' => 0, 'Readonly' => 1),
);
// Config.Name compares as the database's collation does: case and trailing spaces ignored.
function cfgKey($name) { return strtoupper(rtrim((string)$name, ' ')); }
$db = new FakeDb();
$db->table('Config', array('Id' => 'smallint(5) unsigned', 'Name' => 'varchar(32)', 'Value' => 'text',
    'Private' => 'tinyint(3) unsigned', 'System' => 'tinyint(3) unsigned', 'Readonly' => 'tinyint(3) unsigned'))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `Config` WHERE `Name` = \?/', function ($sql, $p) use ($rows) {
    return array(array('COUNT(*)' => isset($rows[cfgKey($p[0])]) ? 1 : 0));
  })
  ->on('/^SELECT `Name` FROM `Config` WHERE `Name` = \?/', function ($sql, $p) use ($rows) {
    return isset($rows[cfgKey($p[0])]) ? array(array('Name' => $rows[cfgKey($p[0])]['Name'])) : array();
  })
  ->on('/^SELECT `Name` FROM `Config` WHERE `Id` = \?/', array())
  // The stored row the Value rule looks at (these options have no Type: not checked)
  ->on('/^SELECT \* FROM `Config` WHERE `Name` = \?/', function ($sql, $p) use ($rows) {
    return isset($rows[cfgKey($p[0])]) ? array($rows[cfgKey($p[0])]) : array();
  })
  ->on('/FROM `Config` AS `Config`/', function ($sql, $p) use ($rows) {
    if (!isset($rows[cfgKey($p[0])])) return array();
    $row = array();
    foreach ($rows[cfgKey($p[0])] as $k => $v) $row["Config.$k"] = $v;
    return array($row);
  })
  ->on('/^(UPDATE|DELETE|INSERT)/', array());
apiBoot($db);
$GLOBALS['zm_config'] = array();

function writes(FakeDb $db) {
  return array_values(array_map(function ($q) { return array($q[0], $q[1]); },
    array_filter($db->queries, function ($q) { return preg_match('/^(UPDATE|DELETE|INSERT)/', $q[0]); })));
}

function failure($a) {
  return array($a[0], isset($a[1]['data']['exception']['message']) ? $a[1]['data']['exception']['message'] : null);
}

echo "delete\n";
$db->queries = array();
check('a System option: 403', failure(answered(api('DELETE', 'configs/delete/ZM_PATH_WEB.json', 'sysedit'))),
  array(403, 'Cannot delete a system Config entry'));
check('nothing deleted', writes($db), array());
$db->queries = array();
check('a Readonly option: 403', failure(answered(api('DELETE', 'configs/delete/ZM_DYN_DB_VERSION.json', 'sysedit'))),
  array(403, 'Cannot delete a readonly Config entry'));
check('nothing deleted', writes($db), array());
$db->queries = array();
check('another option: 200', answered(api('DELETE', 'configs/delete/ZM_LANG_DEFAULT.json', 'sysedit'))[0], 200);
check('deleted', writes($db), array(array('DELETE FROM `Config` WHERE `Name` = ?', array('ZM_LANG_DEFAULT'))));

echo "auth hash secret\n";
$tooShort = array(
  'Config[Value]' => array('Config' => array('Value' => 'short')),
  'bare Value' => array('Value' => 'short'),
  '31 characters' => array('Config' => array('Value' => str_repeat('x', 31))),
  'the shipped default' => array('Config' => array('Value' => '...Change me to something unique...')),
);
foreach ($tooShort as $what => $form) {
  $db->queries = array();
  $a = answered(api('PUT', 'configs/edit/ZM_AUTH_HASH_SECRET.json', 'sysedit', $form));
  check("$what: 400", array($a[0], isset($a[1]['data']['exception']['message']) ? $a[1]['data']['exception']['message'] : null),
    array(400, 'ZM_AUTH_HASH_SECRET must be at least 32 characters long'));
  check("$what: nothing written", writes($db), array());
}
foreach (array('zm_auth_hash_secret', 'ZM_AUTH_HASH_SECRET%20') as $spelling) {
  $db->queries = array();
  $a = answered(api('PUT', "configs/edit/$spelling.json", 'sysedit', array('Config' => array('Value' => 'short'))));
  check("the secret spelt $spelling: 400", $a[0], 400);
  check("the secret spelt $spelling: nothing written", writes($db), array());
}
$db->queries = array();
check('a System option in lower case: 403', failure(answered(api('PUT', 'configs/edit/zm_path_web.json', 'sysedit',
  array('Config' => array('Value' => '/x'))))), array(403, 'Cannot edit a system Config entry. Must be changed in /etc/zm/zm.conf'));
check('nothing written', writes($db), array());
$db->queries = array();
$a = answered(apiJson('PUT', 'configs/edit/ZM_AUTH_HASH_SECRET.json', 'sysedit', '{"Value":"short"}'));
check('a bare Value in a JSON body: 400', $a[0], 400);
check('nothing written', writes($db), array());

$db->queries = array();
$a = answered(api('PUT', 'configs/edit/ZM_LANG_DEFAULT.json', 'sysedit',
  array('Config' => array('Name' => 'ZM_AUTH_HASH_SECRET', 'Value' => 'short'))));
check('a Name in the body saves to the URL\'s option, not the secret',
  writes($db), array(array('UPDATE `Config` SET `Value` = ? WHERE `Name` = ?', array('short', 'ZM_LANG_DEFAULT'))));

$db->queries = array();
$long = str_repeat('k', 32);
check('32 characters: saved', answered(api('PUT', 'configs/edit/ZM_AUTH_HASH_SECRET.json', 'sysedit',
  array('Config' => array('Value' => $long))))[0], 200);
check('written', writes($db), array(array('UPDATE `Config` SET `Value` = ? WHERE `Name` = ?', array($long, 'ZM_AUTH_HASH_SECRET'))));

done();
