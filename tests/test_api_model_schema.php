<?php
// Tests ZM\Api\Db\Model::validates() against the table's columns (SHOW COLUMNS),
// as ZoneMinder master's AppModel::beforeValidate() checks them since 8df02cd79:
// a value the column can't hold is a field error (a 400), not a MySQL error (a
// 500) or a value stored as something else.
//
// What must hold:
//   - numbers: is_numeric, and within the range of TINYINT/SMALLINT/MEDIUMINT/
//     INT (signed or unsigned); an unsigned BIGINT is not negative; DECIMAL(M,D)
//     fits its digits (master 66619319d9, 4bc6d139f8, 6405574071)
//   - DATE/DATETIME/TIMESTAMP: a real date, hours 0-23, minutes and seconds
//     0-59 (66619319d9, 296c6c6af6)
//   - ENUM: one of its values, in any case (66619319d9)
//   - CHAR(n)/VARCHAR(n): at most n characters (b5fa1aa4b3)
//   - a list or object for a column is refused, before the model's own rules,
//     which then never see it (b1251a623a, df27d2da28, 7ad36d0b30, c50701129b)
//   - '' for a NOT NULL number, date or enum column is refused (927cc342c3);
//     for a NULL-able one it stores NULL, for a text column ''
//   - null or an empty list for a NOT NULL column is refused, but for the key and
//     a column the model's beforeSave() fills ($serverSetColumns) (master
//     65730848d, #8496); what beforeSave() leaves null in a NOT NULL column is
//     refused too, and a NOT NULL timestamp takes no null (stricter than master,
//     which leaves those to MySQL)
//   - valid values save as before; TINYINT(1) takes any boolean spelling
//
// Run: tests/run.sh test_api_model_schema.php

require_once __DIR__.'/support/api.php';

use ZM\Api\Db\Db;

class Thing extends \ZM\Api\Db\Model {
  const TABLE = 'Things';
  const ALIAS = 'Thing';
  const PRIMARY_KEY = 'Id';
  protected $validate = array(
    'Name' => array(array('rule' => 'shortName', 'message' => 'Name is too long')),
    'Notes' => array(array('rule' => array('custom', '/^[^<]*$/'), 'message' => 'Notes take no markup')),
  );
  public function shortName($value) {
    return strlen($value) < 100; // a TypeError for a list
  }
}

$notNull = function ($type, $default = null) { return array('Type' => $type, 'Null' => 'NO', 'Default' => $default); };
$db = new FakeDb();
$db->table('Things', array(
    'Id' => $notNull('int(10) unsigned'),
    'Name' => 'varchar(5)',
    'Code' => $notNull('char(2)', ''),
    'Notes' => 'text',
    'Width' => $notNull('int(10) unsigned', '0'),
    'Offset' => 'int(11)',
    'Small' => 'smallint(6)',
    'Tiny' => 'tinyint(3) unsigned',
    'Hue' => 'mediumint(7)',
    'Big' => 'bigint(20) unsigned',
    'Signed' => 'bigint(20)',
    'Latitude' => 'decimal(10,8)',
    'MaxFPS' => 'decimal(5,2) unsigned',
    'Ratio' => $notNull('float', '0.4'),
    'Start' => 'datetime',
    'Day' => $notNull('date', '2026-01-01'),
    'Stamp' => 'timestamp(3)',
    'Method' => $notNull("enum('Local','Remote','It''s')", 'Local'),
    'Kind' => "enum('A','B')",
    'Enabled' => $notNull('tinyint(1)', '1'),
    'Exif' => $notNull('tinyint(1) unsigned', '0'),
    'Triggers' => $notNull("set('X10')", ''),
    'Body' => $notNull('text'),
    'Seen' => $notNull('timestamp', 'current_timestamp()'),
  ))
  ->on('/^SELECT COUNT\(\*\) FROM `Things`/', function () use (&$exists) { return array(array('COUNT(*)' => $exists ? 1 : 0)); })
  ->on('/./', array());
$exists = false;
Db::$connection = $db;

/** [errors, the statements sent but SHOW COLUMNS] of saving $fields as a new Thing. */
function saving(array $fields) {
  global $db;
  $db->queries = array();
  $m = new Thing();
  $thrown = thrown(function () use ($m, $fields, &$saved) { $saved = $m->save(array('Thing' => $fields)); });
  if ($thrown !== 'no exception') return $thrown;
  $sent = array();
  foreach ($db->queries as $q) if (strpos($q[0], 'SHOW COLUMNS') !== 0) $sent[] = $q;
  return array($saved === false ? $m->validationErrors : 'saved', $sent);
}
function errors(array $fields) {
  $r = saving($fields);
  return is_array($r) ? $r[0] : $r;
}
function refused($label, array $fields, array $want) {
  $r = saving($fields);
  check("$label: refused", is_array($r) ? $r[0] : $r, $want);
  check("$label: nothing written", is_array($r) ? $r[1] : $r, array());
}
function accepted($label, array $fields) {
  check("$label: saved", errors($fields), 'saved');
}

echo "whole numbers\n";
refused('Width abc', array('Width' => 'abc'), array('Width' => array('Width must be a number')));
refused('Width -1 (unsigned)', array('Width' => -1), array('Width' => array('Width must be between 0 and 4294967295')));
refused('Width 4294967296', array('Width' => '4294967296'), array('Width' => array('Width must be between 0 and 4294967295')));
accepted('Width 4294967295', array('Width' => '4294967295'));
accepted('Width 640 (a number)', array('Width' => 640));
accepted('Width false', array('Width' => false));
refused('Offset 2147483648', array('Offset' => '2147483648'), array('Offset' => array('Offset must be between -2147483648 and 2147483647')));
accepted('Offset -2147483648', array('Offset' => '-2147483648'));
refused('Small 40000', array('Small' => 40000), array('Small' => array('Small must be between -32768 and 32767')));
refused('Tiny 256', array('Tiny' => '256'), array('Tiny' => array('Tiny must be between 0 and 255')));
accepted('Tiny 255', array('Tiny' => '255'));
refused('Hue 8388608 (mediumint)', array('Hue' => 8388608), array('Hue' => array('Hue must be between -8388608 and 8388607')));
accepted('Hue -1', array('Hue' => '-1'));
refused('Big -1 (unsigned bigint)', array('Big' => '-1'), array('Big' => array('Big must not be negative')));
accepted('Big 18446744073709551615', array('Big' => '18446744073709551615'));
accepted('Signed -5', array('Signed' => '-5'));
refused('Signed x', array('Signed' => 'x'), array('Signed' => array('Signed must be a number')));

echo "decimals and floats\n";
refused('Latitude 100 (decimal(10,8))', array('Latitude' => '100'),
  array('Latitude' => array('Latitude must be between -99.99999999 and 99.99999999')));
accepted('Latitude -45.123456789 (rounds)', array('Latitude' => '-45.123456789'));
refused('MaxFPS -1 (unsigned)', array('MaxFPS' => '-1'), array('MaxFPS' => array('MaxFPS must not be negative')));
refused('MaxFPS 999.996 (rounds to 1000.00)', array('MaxFPS' => '999.996'),
  array('MaxFPS' => array('MaxFPS must be between 0 and 999.99')));
accepted('MaxFPS 999.99', array('MaxFPS' => '999.99'));
refused('Ratio fast', array('Ratio' => 'fast'), array('Ratio' => array('Ratio must be a number')));
accepted('Ratio 0.25', array('Ratio' => 0.25));

echo "dates\n";
$dateError = function ($f) { return array($f => array($f.' must be a date like 2026-01-31 13:45:00')); };
refused('Start 2026-02-30', array('Start' => '2026-02-30 10:00:00'), $dateError('Start'));
refused('Start hour 24', array('Start' => '2026-01-31 24:00:00'), $dateError('Start'));
refused('Start minute 60', array('Start' => '2026-01-31 13:60'), $dateError('Start'));
refused('Start second 60', array('Start' => '2026-01-31 13:45:60'), $dateError('Start'));
refused('Start tomorrow', array('Start' => 'tomorrow'), $dateError('Start'));
accepted('Start 2026-01-31 13:45:00', array('Start' => '2026-01-31 13:45:00'));
accepted('Start 2026-01-31T13:45', array('Start' => '2026-01-31T13:45'));
refused('Day 2026-13-01', array('Day' => '2026-13-01'), $dateError('Day'));
accepted('Day 2024-02-29', array('Day' => '2024-02-29'));
accepted('Stamp with milliseconds (timestamp(3))', array('Stamp' => '2026-01-31 13:45:00.123'));
refused('Stamp 2026-01-31 13:45:00.x', array('Stamp' => '2026-01-31 13:45:00.x'), $dateError('Stamp'));

echo "enums\n";
refused('Method Other', array('Method' => 'Other'), array('Method' => array("Method must be one of: Local, Remote, It's")));
accepted('Method remote (any case)', array('Method' => 'remote'));
accepted("Method It's", array('Method' => "It's"));

echo "strings\n";
refused('Name of 6 characters', array('Name' => 'abcdef'), array('Name' => array('Name must be at most 5 characters')));
accepted('Name of 5 characters, 10 bytes', array('Name' => 'ééééé'));
refused('Code of 3 (char(2))', array('Code' => 'abc'), array('Code' => array('Code must be at most 2 characters')));
accepted('Notes of any length (text)', array('Notes' => str_repeat('x', 1000)));
refused('both the column and the model rule', array('Name' => str_repeat('x', 100)),
  array('Name' => array('Name must be at most 5 characters', 'Name is too long')));

echo "lists and objects\n";
foreach (array('Name', 'Notes', 'Width', 'Start', 'Method', 'Enabled') as $f) {
  refused("$f as a list", array($f => array('a', 'b')), array($f => array("$f must be a single value")));
  refused("$f as an object", array($f => array('a' => 'b')), array($f => array("$f must be a single value")));
  refused("$f as a nested list", array($f => array(array(1))), array($f => array("$f must be a single value")));
}
refused('a list and another field\'s error', array('Name' => array('x'), 'Width' => 'abc'),
  array('Name' => array('Name must be a single value'), 'Width' => array('Width must be a number')));

echo "empty values\n";
refused("Width '' (NOT NULL int)", array('Width' => ''), array('Width' => array('Width must not be empty')));
refused("Ratio '' (NOT NULL float)", array('Ratio' => ''), array('Ratio' => array('Ratio must not be empty')));
refused("Day '' (NOT NULL date)", array('Day' => ''), array('Day' => array('Day must not be empty')));
refused("Method '' (NOT NULL enum)", array('Method' => ''), array('Method' => array('Method must not be empty')));
refused('Width as an empty list (NOT NULL int)', array('Width' => array()), array('Width' => array('Width must not be empty')));
$r = saving(array('Id' => '', 'Offset' => '', 'Kind' => '', 'Start' => '', 'Code' => '', 'Enabled' => '', 'Exif' => '',
  'Triggers' => ''));
check("'' for the key, NULL-able columns, a NOT NULL char, booleans and a set: saved", $r[0], 'saved');
check('... as NULL, NULL, NULL, NULL, \'\', 0, 0 and \'\'', $r[1][0][1], array(null, null, null, null, '', 0, 0, ''));

echo "null (master 65730848d, #8496)\n";
foreach (array('Width', 'Method', 'Enabled', 'Body', 'Seen') as $f) {
  refused("$f null (NOT NULL)", array($f => null), array($f => array("$f must not be empty")));
  refused("$f as an empty list (NOT NULL)", array($f => array()), array($f => array("$f must not be empty")));
}
$r = saving(array('Id' => null, 'Offset' => null, 'Start' => null, 'Name' => null, 'Kind' => array()));
check('null for the key and NULL-able columns: saved', $r[0], 'saved');
check('... as NULL', $r[1][0][1], array(null, null, null, null, null));
refused('only the null NOT NULL field is flagged', array('Method' => null, 'Width' => 5, 'Offset' => null),
  array('Method' => array('Method must not be empty')));

class Measured extends Thing {
  protected $serverSetColumns = array('Width');
  public $fill = true;
  protected function beforeSave(array $fields, $update) {
    if ($this->fill and array_key_exists('Width', $fields) and $fields['Width'] === null) $fields['Width'] = 640;
    return $fields;
  }
}
function measuring(array $fields, $fill) {
  global $db;
  $db->queries = array();
  $m = new Measured();
  $m->fill = $fill;
  $saved = $m->save(array('Thing' => $fields));
  $sent = array();
  foreach ($db->queries as $q) if (strpos($q[0], 'SHOW COLUMNS') !== 0) $sent[] = $q;
  return array($saved === false ? $m->validationErrors : 'saved', $sent);
}
$r = measuring(array('Width' => null), true);
check('Width null where beforeSave() fills it: saved with its value', array($r[0], $r[1][0][1]), array('saved', array(640)));
$r = measuring(array('Width' => null), false);
check('Width null that beforeSave() leaves null: refused, nothing written', $r,
  array(array('Width' => array('Width must not be empty')), array()));
$r = measuring(array('Method' => null), true);
check('Method null on that model: still refused', $r[0], array('Method' => array('Method must not be empty')));

echo "valid values\n";
foreach (array(true, false, '1', '0', 'on', 1, 0) as $v) accepted('Enabled '.var_export($v, true), array('Enabled' => $v));
$r = saving(array('Exif' => 'on'));
check("Exif 'on' (tinyint(1) unsigned, a boolean too): stored as 1", array($r[0], $r[1][0][1]), array('saved', array(1)));
$r = saving(array('Name' => 'front', 'Width' => '640', 'Start' => '2026-01-31 13:45:00', 'Method' => 'Remote', 'Latitude' => '44.9'));
check('a valid row: one INSERT', array($r[0], count($r[1]), $r[1][0][1]),
  array('saved', 1, array('front', '640', '2026-01-31 13:45:00', 'Remote', '44.9')));

echo "an update checks only the fields sent\n";
$exists = true;
$m = new Thing();
check('Width abc on update: refused', array($m->save(array('Thing' => array('Width' => 'abc')), 3), $m->validationErrors),
  array(false, array('Width' => array('Width must be a number'))));
$m = new Thing();
check('Name only on update: saved', $m->save(array('Thing' => array('Name' => 'side')), 3), array('Thing' => array('Name' => 'side')));

echo "the models' own rules never see a list (master df27d2da28, 7ad36d0b30, c50701129b)\n";
$db->table('Frames', array('EventId' => 'bigint(20) unsigned', 'FrameId' => 'int(10) unsigned',
    'Type' => $notNull("enum('Normal','Bulk','Alarm')", 'Normal'), 'TimeStamp' => 'timestamp', 'Delta' => 'decimal(8,2)',
    'Score' => 'smallint(5) unsigned'))
  ->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'ServerId' => 'int(10) unsigned',
    'StorageId' => 'smallint(5) unsigned', 'Type' => "enum('Local','Remote','File','Ffmpeg')", 'Device' => 'tinytext'))
  ->table('States', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Definition' => 'text', 'IsActive' => 'tinyint(3) unsigned'));
$frame = new \ZM\Api\Model\Frame();
$r = thrown(function () use ($frame, &$ok) {
  $ok = $frame->validates(array('EventId' => 1, 'FrameId' => 2, 'Type' => array(array('Alarm'))), false);
});
check('Frame Type nested: no exception', $r, 'no exception');
check('Frame Type nested: a field error', array($ok, $frame->validationErrors), array(false, array('Type' => array('Type must be a single value'))));
$frame = new \ZM\Api\Model\Frame();
check('Frame Type Sideways: one of', array($frame->validates(array('EventId' => 1, 'FrameId' => 2, 'Type' => 'Sideways'), false),
  $frame->validationErrors), array(false, array('Type' => array('Type must be one of: Normal, Bulk, Alarm'))));
foreach (array('ServerId', 'StorageId') as $f) {
  $monitor = new \ZM\Api\Model\Monitor();
  check("Monitor $f as a list: a field error", array($monitor->save(array('Monitor' => array('Name' => 'm', $f => array(1, 2)))),
    $monitor->validationErrors), array(false, array($f => array("$f must be a single value"))));
}
$monitor = new \ZM\Api\Model\Monitor();
check('Monitor Device as a list (Local): a field error', array($monitor->save(array('Monitor' => array('Name' => 'm', 'Type' => 'Local',
  'Device' => array('/dev/video0')))), $monitor->validationErrors), array(false, array('Device' => array('Device must be a single value'))));
$state = new \ZM\Api\Model\State();
$r = thrown(function () use ($state, &$ok) { $ok = $state->save(array('State' => array('Name' => array('a' => array('b')), 'Definition' => ''))); });
check('State Name nested: no exception', $r, 'no exception');
check('State Name nested: a field error', $state->validationErrors, array('Name' => array('Name must be a single value')));

done();
