<?php
// Tests the models' own validation rules (api/src/Model/*.php $validate, run
// by ZM\Api\Db\Model::validates()) and the values they write, as ZoneMinder
// master's models check them since 8df02cd79.
//
// What must hold, per model (an edit is a save of an existing row; the rows
// below are what the tables hold):
//   - as CakePHP's: a field's rules stop at its first failure unless one says
//     'last' => false; allowEmpty skips the field's later rules for an empty
//     value; a method rule takes arguments and may answer its message;
//     maxLength, naturalNumber (no trailing newline)
//   - Role: Name required on add, unique (9ed6586f00, 9b80e9c086)
//   - Server: Name required on add, not blank on edit (3ca22ce72b)
//   - Manufacturer: Name required on add, unique (8d1189246f, dbc664a6f4)
//   - CameraModel: Name required on add; (Name, ManufacturerId) unique, an edit
//     sending one of them checked with the stored other; joined to its
//     Manufacturer by ManufacturerId (48fb520cce, dbc664a6f4, 9b80e9c086)
//   - EncoderTemplate: Encoder, Name, Params required on add; (Encoder, Name)
//     unique, checked with the stored row on edit (48fb520cce, 65b56bc90b, 9b80e9c086)
//   - Storage: Name and Path required on add, not blank on edit, only
//     letters, digits, space and - . ( ) : / (e91f658118, 989224a903)
//   - Monitor: Name not blank, only the characters the web UI keeps (no
//     trailing newline); Width/Height > 0; ServerId/StorageId (0 = none),
//     ManufacturerId/ModelId name rows; an Ffmpeg Path has a protocol, unless
//     unchanged; Device and Path checked against the stored Type when the edit
//     sends none (7ed5e0be24, f7e16bdaa7, 5ceb737be9, 23b5a538f0, fe1c0c12e5)
//   - Tag: Name unique ignoring case; a tag keeps its own name (d57c35e514); an add
//     needs a Name, blank or left out (#8472)
//   - State: reserved names refused, Definition required on add (1d8abd49f4, d0531a5072)
//   - Zone: Coords required on add, 3+ x,y points; a Percent zone's Coords
//     written with decimals (the stored Units on an edit without Units);
//     NumCoords and Area follow Coords; pixel thresholds over 100 become a
//     percentage of the zone (d0531a5072, 462409ce1a, e0e2eb1ff7, 33b4c40368, bdfabb22ff)
//   - Config: a changed Value valid for the option's Type, on 1.38 too (917d34437b)
//   - Notification: Token and Platform required on add, Token unique, at most
//     512 characters; Interval a natural number, BadgeCount a number (79f9f593b8)
//   - Log: TimeKey, Component, Level, Code, Message required on add (7c466cee05)
//
// Run: tests/run.sh test_api_model_rules.php

require_once __DIR__.'/support/api.php';

use ZM\Api\Db\Db;
use ZM\Api\Model;

$nn = function ($type, $default = null) { return array('Type' => $type, 'Null' => 'NO', 'Default' => $default); };
$db = new FakeDb();
$db->table('User_Roles', array('Id' => $nn('int(10) unsigned'), 'Name' => $nn('varchar(64)', '')))
  ->table('Servers', array('Id' => $nn('int(10) unsigned'), 'Name' => $nn('varchar(64)', ''), 'Hostname' => 'text'))
  ->table('Manufacturers', array('Id' => $nn('int(10) unsigned'), 'Name' => $nn('varchar(64)')))
  ->table('Models', array('Id' => $nn('int(10) unsigned'), 'Name' => $nn('varchar(64)'), 'ManufacturerId' => 'int(10)'))
  ->table('EncoderTemplates', array('Id' => $nn('int(10) unsigned'), 'Encoder' => $nn('varchar(32)'),
    'Name' => $nn('varchar(64)'), 'Params' => $nn('text')))
  ->table('Storage', array('Id' => $nn('smallint(5) unsigned'), 'Path' => $nn('varchar(64)', ''), 'Name' => $nn('varchar(64)', '')))
  ->table('Monitors', array('Id' => $nn('int(10) unsigned'), 'Name' => $nn('varchar(64)', ''),
    'Type' => $nn("enum('Local','Remote','File','Ffmpeg','Libvlc','cURL','WebSite','NVSocket','VNC')", 'Local'),
    'Device' => $nn('tinytext', ''), 'Path' => 'varchar(255)', 'Width' => $nn('smallint(5) unsigned', '0'),
    'Height' => $nn('smallint(5) unsigned', '0'), 'ServerId' => 'int(10) unsigned', 'StorageId' => $nn('smallint(5) unsigned', '0'),
    'ManufacturerId' => 'int(10) unsigned', 'ModelId' => 'int(10) unsigned'))
  ->table('Tags', array('Id' => $nn('bigint(20) unsigned'), 'Name' => $nn('varchar(64)', ''), 'CreatedBy' => 'int(10) unsigned'))
  ->table('States', array('Id' => $nn('int(10) unsigned'), 'Name' => $nn('varchar(64)', ''), 'Definition' => $nn('text')))
  ->table('Zones', array('Id' => $nn('int(10) unsigned'), 'MonitorId' => $nn('int(10) unsigned', '0'), 'Name' => $nn('varchar(64)', ''),
    'Units' => $nn("enum('Pixels','Percent')", 'Percent'), 'NumCoords' => $nn('tinyint(3) unsigned', '0'), 'Coords' => $nn('text'),
    'Area' => $nn('int(10) unsigned', '0'), 'MinAlarmPixels' => 'decimal(10,2) unsigned', 'MaxAlarmPixels' => 'decimal(10,2) unsigned',
    'MinFilterPixels' => 'decimal(10,2) unsigned', 'MaxFilterPixels' => 'decimal(10,2) unsigned',
    'MinBlobPixels' => 'decimal(10,2) unsigned', 'MaxBlobPixels' => 'decimal(10,2) unsigned'))
  ->table('Config', array('Id' => $nn('smallint(5) unsigned', '0'), 'Name' => $nn('varchar(32)', ''), 'Value' => $nn('text'),
    'Type' => $nn('tinytext'), 'DefaultValue' => 'text'))
  ->table('Notifications', array('Id' => $nn('int(10) unsigned'), 'UserId' => 'int(10) unsigned', 'Token' => $nn('varchar(512)'),
    'Platform' => $nn("enum('android','ios','web')"), 'Interval' => $nn('int(10) unsigned', '0'),
    'PushState' => $nn("enum('enabled','disabled')", 'enabled'), 'BadgeCount' => $nn('int(11)', '0')))
  ->table('Logs', array('Id' => $nn('int(10) unsigned'), 'TimeKey' => $nn('decimal(16,6)'), 'Component' => $nn('varchar(32)'),
    'Level' => $nn('tinyint(3)'), 'Code' => $nn('char(3)'), 'Message' => $nn('text')));

// The rows the tables hold, by table and primary key.
$store = array(
  'User_Roles' => array(1 => array('Id' => 1, 'Name' => 'viewer')),
  'Servers' => array(1 => array('Id' => 1, 'Name' => 'one')),
  'Manufacturers' => array(1 => array('Id' => 1, 'Name' => 'Acme'), 2 => array('Id' => 2, 'Name' => 'Bolt')),
  'Models' => array(1 => array('Id' => 1, 'Name' => 'X1', 'ManufacturerId' => 1), 2 => array('Id' => 2, 'Name' => 'X2', 'ManufacturerId' => 2),
    3 => array('Id' => 3, 'Name' => 'X1', 'ManufacturerId' => 2)),
  'EncoderTemplates' => array(1 => array('Id' => 1, 'Encoder' => 'libx264', 'Name' => 'fast', 'Params' => ''),
    2 => array('Id' => 2, 'Encoder' => 'libx265', 'Name' => 'fast', 'Params' => '')),
  'Storage' => array(1 => array('Id' => 1, 'Name' => 'Default', 'Path' => '/var/cache/zoneminder/events')),
  'Monitors' => array(
    1 => array('Id' => 1, 'Name' => 'cam', 'Type' => 'Local', 'Device' => '/dev/video0', 'Path' => '', 'Width' => 640, 'Height' => 480),
    2 => array('Id' => 2, 'Name' => 'net', 'Type' => 'Ffmpeg', 'Device' => '', 'Path' => 'legacy', 'Width' => 1000, 'Height' => 1000)),
  'Tags' => array(1 => array('Id' => 1, 'Name' => 'Car'), 2 => array('Id' => 2, 'Name' => 'car')),
  'States' => array(1 => array('Id' => 1, 'Name' => 'default', 'Definition' => '')),
  'Zones' => array(
    1 => array('Id' => 1, 'MonitorId' => 2, 'Name' => 'z', 'Units' => 'Percent', 'Coords' => '0.00,0.00 50.00,0.00 50.00,50.00 0.00,50.00', 'Area' => 2500.0),
    2 => array('Id' => 2, 'MonitorId' => 2, 'Name' => 'p', 'Units' => 'Pixels', 'Coords' => '0,0 10,0 10,10', 'Area' => 50.0)),
  'Config' => array('ZM_INT' => array('Id' => 1, 'Name' => 'ZM_INT', 'Value' => '5', 'Type' => 'integer', 'DefaultValue' => '5'),
    'ZM_HEX' => array('Id' => 2, 'Name' => 'ZM_HEX', 'Value' => 'zz', 'Type' => 'hexadecimal', 'DefaultValue' => ''),
    'ZM_TEXT' => array('Id' => 3, 'Name' => 'ZM_TEXT', 'Value' => 'a', 'Type' => 'string', 'DefaultValue' => 'a')),
  'Notifications' => array(1 => array('Id' => 1, 'Token' => 'tok', 'Platform' => 'ios'), 2 => array('Id' => 2, 'Token' => 'other', 'Platform' => 'ios')),
  'Logs' => array(),
);
$keys = array('Config' => 'Name');

/** The stored rows where each `Field` (=|!=) ? (LOWER() on both sides: without case) holds. */
function matching($table, $sql, array $params) {
  global $store;
  preg_match_all('/(LOWER\()?`(?:\w+`\.`)?(\w+)`\)? (=|!=) (?:LOWER\()?\?/', $sql, $m, PREG_SET_ORDER);
  $out = array();
  foreach ($store[$table] as $row) {
    $ok = true;
    foreach ($m as $i => $c) {
      $have = isset($row[$c[2]]) ? (string)$row[$c[2]] : null;
      $want = $params[$i] === null ? null : (string)$params[$i];
      $same = $c[1] ? (strtolower((string)$have) === strtolower((string)$want)) : ($have === $want);
      if (($c[3] == '=') !== $same) $ok = false;
    }
    if ($ok) $out[] = $row;
  }
  return $out;
}
$db->on('/^SELECT COUNT\(\*\) FROM `(\w+)`/', function ($sql, $p) {
    preg_match('/^SELECT COUNT\(\*\) FROM `(\w+)`/', $sql, $t);
    return array(array('COUNT(*)' => count(matching($t[1], $sql, $p))));
  })
  ->on('/^SELECT (\*|`[\w`, ]+`) FROM `(\w+)` WHERE `\w+` = \?$/', function ($sql, $p) {
    preg_match('/^SELECT (\*|`[\w`, ]+`) FROM `(\w+)`/', $sql, $t);
    $rows = matching($t[2], $sql, $p);
    if ($t[1] == '*' or !$rows) return $rows;
    preg_match_all('/`(\w+)`/', $t[1], $c);
    return array(array_intersect_key($rows[0] + array_fill_keys($c[1], null), array_flip($c[1])));
  })
  ->on('/^(INSERT|UPDATE)/', array())
  ->on('/./', array());
useDb($db);

/** What saving $fields as a new row (or as row $id) writes, column => value; else the field errors. */
function saving($class, array $fields, $id = null) {
  global $db;
  $db->queries = array();
  $m = new $class();
  if ($m->save(array($class::ALIAS => $fields), $id) === false) return $m->validationErrors;
  foreach ($db->queries as $q) {
    if (!preg_match('/^(INSERT INTO|UPDATE) `\w+` (?:\(|SET )(.*?)(?:\) VALUES| WHERE)/', $q[0], $s)) continue;
    preg_match_all('/`(\w+)`/', $s[2], $c);
    return array_combine($c[1], array_slice($q[1], 0, count($c[1])));
  }
  return 'nothing written';
}
/** The field errors of that save, or 'saved'. */
function errors($class, array $fields, $id = null) {
  $m = new $class();
  return $m->save(array($class::ALIAS => $fields), $id) === false ? $m->validationErrors : 'saved';
}

echo "rules\n";
/** Rules as CakePHP runs them, on User_Roles' Name. */
class Ruled extends \ZM\Api\Db\Model {
  const TABLE = 'User_Roles';
  const ALIAS = 'Ruled';
  public $rules = array();
  public function save(array $data, $id = null) {
    $this->validate = $this->rules;
    return parent::save($data, $id);
  }
  protected function startsWith($value, array $fields, $prefix) {
    return strpos($value, $prefix) === 0 ? true : "Name must start with $prefix";
  }
}
function ruled(array $rules, $name) {
  $m = new Ruled();
  $m->rules = array('Name' => $rules);
  return $m->save(array('Ruled' => array('Name' => $name))) === false ? $m->validationErrors : 'saved';
}
$a = array('rule' => array('custom', '/^a/'), 'message' => 'no a');
$b = array('rule' => array('custom', '/b$/'), 'message' => 'no b');
check('a field\'s rules stop at its first failure', ruled(array($a, $b), 'x'), array('Name' => array('no a')));
check('unless that rule says last => false', ruled(array(array('last' => false) + $a, $b), 'x'), array('Name' => array('no a', 'no b')));
check('allowEmpty, empty: the field\'s later rules skipped',
  ruled(array(array('allowEmpty' => true) + $a, array('rule' => 'notBlank', 'message' => 'blank')), ''), 'saved');
check('allowEmpty false, empty: a failure', ruled(array(array('rule' => 'numeric', 'allowEmpty' => false, 'message' => 'empty')), ''),
  array('Name' => array('empty')));
check('a method rule with arguments, answering its message', ruled(array(array('rule' => array('startsWith', 'z'))), 'x'),
  array('Name' => array('Name must start with z')));
check('maxLength', array(ruled(array(array('rule' => array('maxLength', 3), 'message' => 'long')), 'abcd'),
  ruled(array(array('rule' => array('maxLength', 3))), 'äöü')), array(array('Name' => array('long')), 'saved'));
$natural = function ($zero, $v) { return ruled(array(array('rule' => array('naturalNumber', $zero), 'message' => 'no')), $v); };
check('naturalNumber', array($natural(true, '0'), $natural(false, '0'), $natural(true, '12'), $natural(true, "1\n"), $natural(true, '01')),
  array('saved', array('Name' => array('no')), 'saved', array('Name' => array('no')), array('Name' => array('no'))));

echo "Role\n";
check('add without Name', errors(Model\Role::class, array()), array('Name' => array('A role name is required')));
check('add, a Name taken', errors(Model\Role::class, array('Name' => 'viewer')), array('Name' => array('A role with that name already exists')));
check('edit keeping its Name', errors(Model\Role::class, array('Name' => 'viewer'), 1), 'saved');
check('add', errors(Model\Role::class, array('Name' => 'new')), 'saved');

echo "Server\n";
check('add without Name', errors(Model\Server::class, array('Hostname' => 'h')), array('Name' => array('Server Name is required')));
check('edit, a blank Name', errors(Model\Server::class, array('Name' => ''), 1), array('Name' => array('Server Name is required')));
check('edit without Name', errors(Model\Server::class, array('Hostname' => 'h'), 1), 'saved');

echo "Manufacturer\n";
check('add without Name', errors(Model\Manufacturer::class, array()), array('Name' => array('Name is required')));
check('add, a Name taken', errors(Model\Manufacturer::class, array('Name' => 'Acme')),
  array('Name' => array('A manufacturer with that name already exists')));
check('edit keeping its Name', errors(Model\Manufacturer::class, array('Name' => 'Acme'), 1), 'saved');

echo "CameraModel\n";
$taken = 'That manufacturer already has a model with that name';
check('add without Name', errors(Model\CameraModel::class, array('ManufacturerId' => 1)), array('Name' => array('Name is required')));
check('add, a Name the manufacturer has', errors(Model\CameraModel::class, array('Name' => 'X1', 'ManufacturerId' => 1)),
  array('Name' => array($taken), 'ManufacturerId' => array($taken)));
check('add, a Name another manufacturer has', errors(Model\CameraModel::class, array('Name' => 'X2', 'ManufacturerId' => 1)), 'saved');
check('edit, Name only: taken under its stored ManufacturerId', errors(Model\CameraModel::class, array('Name' => 'X1'), 2),
  array('Name' => array($taken)));
check('edit, Name only: free under its stored ManufacturerId', errors(Model\CameraModel::class, array('Name' => 'X2'), 1), 'saved');
check('edit, ManufacturerId only: its stored Name is free there', errors(Model\CameraModel::class, array('ManufacturerId' => 1), 2), 'saved');
check('edit, ManufacturerId only: its stored Name is taken there', errors(Model\CameraModel::class, array('ManufacturerId' => 1), 3),
  array('ManufacturerId' => array($taken)));
check('edit 1 to Name X2 under manufacturer 2', errors(Model\CameraModel::class, array('Name' => 'X2', 'ManufacturerId' => 2), 1),
  array('Name' => array($taken), 'ManufacturerId' => array($taken)));
check('edit keeping its Name and ManufacturerId', errors(Model\CameraModel::class, array('Name' => 'X1', 'ManufacturerId' => 1), 1), 'saved');
$db->queries = array();
(new Model\CameraModel())->find('first', array('conditions' => array('CameraModel.Id' => 2), 'recursive' => 0));
check('joined to the Manufacturer of its ManufacturerId (not of its own Id)', count(array_filter($db->queries, function ($q) {
  return strpos($q[0], 'LEFT JOIN `Manufacturers` AS `Manufacturer` ON (`CameraModel`.`ManufacturerId` = `Manufacturer`.`Id`)') !== false;
})), 1);

echo "EncoderTemplate\n";
check('add without Encoder, Name, Params', errors(Model\EncoderTemplate::class, array()),
  array('Encoder' => array('Encoder is required'), 'Params' => array('Params is required'), 'Name' => array('Name is required')));
check('add, empty Params', errors(Model\EncoderTemplate::class, array('Encoder' => 'libx264', 'Name' => 'slow', 'Params' => '')), 'saved');
$dup = 'A template with that name already exists for this encoder';
check('add, a Name the encoder has', errors(Model\EncoderTemplate::class, array('Encoder' => 'libx264', 'Name' => 'fast', 'Params' => '')),
  array('Encoder' => array($dup), 'Name' => array($dup)));
check('edit 2, Encoder only, to the encoder whose template has its Name', errors(Model\EncoderTemplate::class, array('Encoder' => 'libx264'), 2),
  array('Encoder' => array($dup)));
check('edit 1, Name only: its own encoder, its own name', errors(Model\EncoderTemplate::class, array('Name' => 'fast'), 1), 'saved');

echo "Storage\n";
check('add without Name and Path', errors(Model\Storage::class, array()),
  array('Name' => array('Storage area Name is required'), 'Path' => array('Storage area Path is required')));
check('edit, a blank Path', errors(Model\Storage::class, array('Path' => ' '), 1), array('Path' => array('Storage area Path is required')));
check('add, a Name the console strips', errors(Model\Storage::class, array('Name' => 'a<b>', 'Path' => '/x')),
  array('Name' => array('Name may only hold letters, digits, space and - . ( ) : /')));
check('add, a Path with a newline', errors(Model\Storage::class, array('Name' => 'a', 'Path' => "/x\n")),
  array('Path' => array('Path may only hold letters, digits, space and - . ( ) : /')));
check('add', errors(Model\Storage::class, array('Name' => 'Big disk (2)', 'Path' => '/mnt/big-disk_2/events')), 'saved');

echo "Monitor\n";
check('add, a blank Name: the first failing rule only', errors(Model\Monitor::class, array('Name' => ' ')),
  array('Name' => array('Monitor Name must be specified for creation')));
$chars = 'Monitor Name may only contain letters, numbers, spaces and - . ( ) : /';
check('edit, a blank Name', errors(Model\Monitor::class, array('Name' => ''), 1), array('Name' => array('Monitor Name must not be blank')));
check('edit, a Name with markup', errors(Model\Monitor::class, array('Name' => 'a<b>'), 1), array('Name' => array($chars)));
check('edit, a Name ending in a newline', errors(Model\Monitor::class, array('Name' => "cam\n"), 1), array('Name' => array($chars)));
check('edit, a Name with an en dash', errors(Model\Monitor::class, array('Name' => 'Garage – Nord'), 1), array('Name' => array($chars)));
check('edit, a Name in other scripts', errors(Model\Monitor::class, array('Name' => 'Garäge 2 (Nord): 前门'), 1), 'saved');
check('edit, Width 0 and Height 0', errors(Model\Monitor::class, array('Width' => 0, 'Height' => '0'), 1),
  array('Width' => array('Width must be greater than 0'), 'Height' => array('Height must be greater than 0')));
check('edit, unknown ServerId and StorageId', errors(Model\Monitor::class, array('ServerId' => 9, 'StorageId' => 9), 1),
  array('ServerId' => array('ServerId does not match a server'), 'StorageId' => array('StorageId does not match a storage area')));
check('edit, ServerId and StorageId 0 (none)', errors(Model\Monitor::class, array('ServerId' => 0, 'StorageId' => 0), 1), 'saved');
check('edit, known ServerId and StorageId', errors(Model\Monitor::class, array('ServerId' => 1, 'StorageId' => 1), 1), 'saved');
check('edit, unknown ManufacturerId and ModelId', errors(Model\Monitor::class, array('ManufacturerId' => 9, 'ModelId' => 9), 1),
  array('ManufacturerId' => array('ManufacturerId does not match a manufacturer'), 'ModelId' => array('ModelId does not match a camera model')));
check('edit, ManufacturerId and ModelId empty or known', errors(Model\Monitor::class, array('ManufacturerId' => '', 'ModelId' => 2), 1), 'saved');
$proto = 'Source Path must start with a protocol such as rtsp://';
check('add Ffmpeg, a Path with no protocol', errors(Model\Monitor::class, array('Name' => 'n', 'Type' => 'Ffmpeg', 'Path' => 'cam.local/live')),
  array('Path' => array($proto)));
foreach (array('rtsp://cam/live', '/var/video.mp4', 'v4l2:/dev/video0') as $p) {
  check("add Ffmpeg, Path $p", errors(Model\Monitor::class, array('Name' => 'n', 'Type' => 'Ffmpeg', 'Path' => $p)), 'saved');
}
check('add Remote, a Path with no protocol', errors(Model\Monitor::class, array('Name' => 'n', 'Type' => 'Remote', 'Path' => 'x')), 'saved');
check('edit an Ffmpeg monitor, no Type sent, a Path with no protocol', errors(Model\Monitor::class, array('Path' => 'x'), 2), array('Path' => array($proto)));
check('edit an Ffmpeg monitor, its stored Path unchanged', errors(Model\Monitor::class, array('Path' => 'legacy'), 2), 'saved');
$dev = 'Invalid device path. Must be a valid /dev/ path (e.g. /dev/video0).';
check('edit a Local monitor, no Type sent, a Device that is no /dev/ path', errors(Model\Monitor::class, array('Device' => '$(reboot)'), 1),
  array('Device' => array($dev)));
check('edit a Local monitor to Ffmpeg with that Device', errors(Model\Monitor::class, array('Type' => 'Ffmpeg', 'Device' => 'rtsp://x'), 1), 'saved');
check('edit an Ffmpeg monitor, no Type sent, any Device', errors(Model\Monitor::class, array('Device' => 'rtsp://x'), 2), 'saved');

echo "Tag\n";
$tagDup = 'A tag with that name already exists';
check('add, a Name in another case', errors(Model\Tag::class, array('Name' => 'CAR')), array('Name' => array($tagDup)));
check('add', errors(Model\Tag::class, array('Name' => 'Bus')), 'saved');
$tagName = 'A tag needs a name';
check('add without a Name (master 8a107cfef, #8472)', errors(Model\Tag::class, array('CreatedBy' => 1)), array('Name' => array($tagName)));
check('add with a blank Name', errors(Model\Tag::class, array('Name' => '')), array('Name' => array($tagName)));
check('edit without a Name', errors(Model\Tag::class, array('CreatedBy' => 1), 1), 'saved');
check('edit keeping its own Name, though another differs only in case', errors(Model\Tag::class, array('Name' => 'Car'), 1), 'saved');
check('edit to another case of another tag', errors(Model\Tag::class, array('Name' => 'cAR'), 1), array('Name' => array($tagDup)));

echo "State\n";
foreach (array('start', 'stop', 'restart', 'status', 'logrot', 'version') as $n) {
  check("add, Name $n", errors(Model\State::class, array('Name' => $n, 'Definition' => '')),
    array('Name' => array('A run state cannot be named start, stop, restart, status, logrot or version')));
}
check('add, Name started', errors(Model\State::class, array('Name' => 'started', 'Definition' => '')), 'saved');
check('add without Definition', errors(Model\State::class, array('Name' => 'night')), array('Definition' => array('A state needs a Definition')));
check('edit without Definition', errors(Model\State::class, array('Name' => 'night'), 1), 'saved');

echo "Zone\n";
$square = '0,0 50,0 50,50 0,50';
check('add without Coords', errors(Model\Zone::class, array('MonitorId' => 2, 'Name' => 'z')),
  array('Coords' => array('Zone Coords must be specified for creation')));
foreach (array('0,0 1,1', '0,0 1,1 x,2', '0,0;1,1;2,2', '0,0 1,1 2,2,') as $c) {
  check('add, Coords '.json_encode($c), errors(Model\Zone::class, array('MonitorId' => 2, 'Name' => 'z', 'Coords' => $c)),
    array('Coords' => array('Zone Coords must be at least 3 points written x,y x,y x,y')));
}
check('add Percent (the default): Coords written with decimals, NumCoords and Area set',
  saving(Model\Zone::class, array('MonitorId' => 2, 'Name' => 'z', 'Coords' => $square)),
  array('MonitorId' => 2, 'Name' => 'z', 'Coords' => '0.00,0.00 50.00,0.00 50.00,50.00 0.00,50.00', 'NumCoords' => 4, 'Area' => 2500.0));
check('add Pixels: Coords as sent',
  saving(Model\Zone::class, array('MonitorId' => 2, 'Name' => 'z', 'Units' => 'Pixels', 'Coords' => '0,0 10,0 10,10')),
  array('MonitorId' => 2, 'Name' => 'z', 'Units' => 'Pixels', 'Coords' => '0,0 10,0 10,10', 'NumCoords' => 3, 'Area' => 50.0));
check('edit a Percent zone, Coords only: written with decimals',
  saving(Model\Zone::class, array('Coords' => '0,0 10,0 10,10'), 1),
  array('Coords' => '0.00,0.00 10.00,0.00 10.00,10.00', 'NumCoords' => 3, 'Area' => 50.0));
check('edit a Pixels zone, Coords only: as sent',
  saving(Model\Zone::class, array('Coords' => '0,0 20,0 20,20'), 2), array('Coords' => '0,0 20,0 20,20', 'NumCoords' => 3, 'Area' => 200.0));
// Zone 1 is 2500/10000 of monitor 2's 1000x1000: 250000 pixels.
check('edit a Percent zone, a pixel threshold over 100: a percentage of the stored zone',
  saving(Model\Zone::class, array('MinAlarmPixels' => 25000, 'MaxAlarmPixels' => 50), 1), array('MinAlarmPixels' => 10.0, 'MaxAlarmPixels' => 50));
check('add Percent, thresholds over 100 measured on the new Coords',
  saving(Model\Zone::class, array('MonitorId' => 2, 'Name' => 'z', 'Coords' => $square, 'MinBlobPixels' => 2500000)),
  array('MonitorId' => 2, 'Name' => 'z', 'Coords' => '0.00,0.00 50.00,0.00 50.00,50.00 0.00,50.00', 'MinBlobPixels' => 100, 'NumCoords' => 4, 'Area' => 2500.0));
check('edit a Pixels zone, a threshold over 100: kept', saving(Model\Zone::class, array('MinAlarmPixels' => 400), 2), array('MinAlarmPixels' => 400));

echo "Config\n";
check('a Value not an integer', errors(Model\Config::class, array('Value' => '5x'), 'ZM_INT'), array('Value' => array('ZM_INT must be a valid integer')));
check('an integer', errors(Model\Config::class, array('Value' => '-12'), 'ZM_INT'), 'saved');
check('empty, the default not empty', errors(Model\Config::class, array('Value' => ''), 'ZM_INT'), array('Value' => array('ZM_INT must be a valid integer')));
check('empty, the default empty', errors(Model\Config::class, array('Value' => ''), 'ZM_HEX'), 'saved');
check('the stored invalid Value, unchanged', errors(Model\Config::class, array('Value' => 'zz'), 'ZM_HEX'), 'saved');
check('not hexadecimal', errors(Model\Config::class, array('Value' => 'zy'), 'ZM_HEX'), array('Value' => array('ZM_HEX must be a valid hexadecimal')));
check('hexadecimal', errors(Model\Config::class, array('Value' => '0x1F'), 'ZM_HEX'), 'saved');
check('a string option takes anything', errors(Model\Config::class, array('Value' => 'x y'), 'ZM_TEXT'), 'saved');

echo "Notification\n";
check('add without Token and Platform', errors(Model\Notification::class, array('UserId' => 1)),
  array('Token' => array('Token is required'), 'Platform' => array('Platform must be android, ios, or web')));
check('add, a Token registered', errors(Model\Notification::class, array('Token' => 'tok', 'Platform' => 'ios')),
  array('Token' => array('Token is already registered')));
check('edit 2 to the Token of 1', errors(Model\Notification::class, array('Token' => 'tok'), 2), array('Token' => array('Token is already registered')));
check('edit 1 keeping its Token', errors(Model\Notification::class, array('Token' => 'tok'), 1), 'saved');
// -1 and 'x' also fail the column checks (unsigned, a number); the model's message follows them.
$e = errors(Model\Notification::class, array('Interval' => '-1', 'BadgeCount' => 'x'), 1);
check('Interval -1, BadgeCount x', array(in_array('Interval must be a non-negative integer', $e['Interval'] ?? array(), true),
  in_array('BadgeCount must be a number', $e['BadgeCount'] ?? array(), true)), array(true, true));
check('Interval 1.5', errors(Model\Notification::class, array('Interval' => '1.5'), 1), array('Interval' => array('Interval must be a non-negative integer')));
check('Interval 0, BadgeCount 3', errors(Model\Notification::class, array('Interval' => '0', 'BadgeCount' => '3'), 1), 'saved');

echo "Log\n";
check('add with a Message only', array_keys((array)errors(Model\Log::class, array('Message' => 'm'))),
  array('TimeKey', 'Component', 'Level', 'Code'));
check('add', errors(Model\Log::class, array('TimeKey' => '1700000000.5', 'Component' => 'web', 'Level' => 0, 'Code' => 'INF',
  'Message' => 'm')), 'saved');

done();
