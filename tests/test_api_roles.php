<?php
// Tests the members a role's view lists (api/src/Model/Role.php) through the
// whole API in this process, as ZoneMinder master's API answers since
// d9e9ec159b.
//
// What must hold:
//   - roles/view lists each member with Id, Username, Name, Email, Phone,
//     Language, Enabled and RoleId only: no Password, TokenMinExpiry,
//     permission columns or anything else is read
//
// Run: tests/run.sh test_api_roles.php

require_once __DIR__.'/support/api.php';

$users = array('sysview' => userRow('sysview', array('System' => 'View')));
$member = array_merge(userRow('member', array('System' => 'Edit')),
  array('RoleId' => 1, 'Password' => '$2y$10$hash', 'TokenMinExpiry' => 1700000000, 'Email' => 'm@example.com',
    'Phone' => '555', 'Language' => 'en_gb', 'HomeView' => 'console'));
$db = new FakeDb();
$db->table('Users', array_merge(USERS_COLUMNS, array('Email' => 'varchar(64)', 'Phone' => 'varchar(64)')))
  ->table('User_Roles', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Description' => 'text', 'System' => "enum('None','View','Edit')"))
  ->table('Role_Groups_Permissions', array('Id' => 'int(10) unsigned', 'RoleId' => 'int(10) unsigned', 'GroupId' => 'int(10) unsigned', 'Permission' => "enum('Inherit','None','View','Edit')"))
  ->table('Role_Monitors_Permissions', array('Id' => 'int(10) unsigned', 'RoleId' => 'int(10) unsigned', 'MonitorId' => 'int(10) unsigned', 'Permission' => "enum('Inherit','None','View','Edit')"))
  ->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `(Monitors|Groups)_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT COUNT\(\*\) FROM `User_Roles` WHERE/', array(array('COUNT(*)' => 1)))
  ->on('/FROM `User_Roles` AS `Role`/', array(array('Role.Id' => 1, 'Role.Name' => 'r', 'Role.Description' => '', 'Role.System' => 'View')))
  // The columns the query selects, as MySQL would answer them.
  ->on('/FROM `Users` AS `User`/', function ($sql, $p) use ($member) {
    preg_match_all('/`User`\.`(\w+)`/', strstr($sql, ' FROM ', true), $m);
    $row = array();
    foreach (array_unique($m[1]) as $c) $row["User.$c"] = isset($member[$c]) ? $member[$c] : null;
    return array($row);
  })
  ->on('/./', array());
apiBoot($db);

$a = answered(api('GET', 'roles/view/1.json', 'sysview'));
check('200', $a[0], 200);
$listed = isset($a[1]['role']['User'][0]) ? $a[1]['role']['User'][0] : array();
ksort($listed);
check('a member: only the listed fields', array_keys($listed),
  array('Email', 'Enabled', 'Id', 'Language', 'Name', 'Phone', 'RoleId', 'Username'));

done();
