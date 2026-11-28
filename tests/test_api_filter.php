<?php
// Tests ZM\Api\Filter::conditions() (api/src/Filter.php): named-argument
// filters checked against the tables a query reads.
//
// What must hold:
//   - a field is a column of the queried model or, for a query that joins them,
//     of its belongsTo/hasOne models; it is written Alias.Column, spelled as the
//     schema spells it, so MySQL never sees an unknown or ambiguous column
//   - a bare field the queried model has is its own; one that only a single
//     joined model has (Status, CaptureFPS on monitors) is that model's
//   - unknown fields, unknown or wrong aliases, ambiguous bare fields and
//     operators off the allow list are 400s naming them
//
// Run: tests/run.sh test_api_filter.php

require_once __DIR__.'/support/api.php';

$db = new FakeDb();
$db->table('Monitors', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'Type' => 'varchar(16)',
    'Enabled' => 'tinyint(1)', 'Deleted' => 'tinyint(1)', 'Capturing' => 'varchar(16)', 'ServerId' => 'int(10) unsigned'))
  ->table('Monitor_Status', array('MonitorId' => 'int(10) unsigned', 'Status' => 'varchar(16)',
    'CaptureFPS' => 'decimal(10,2)', 'AnalysisFPS' => 'decimal(10,2)'))
  ->table('Event_Summaries', array('MonitorId' => 'int(10) unsigned', 'TotalEvents' => 'int(10)'))
  ->table('Manufacturers', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)'))
  ->table('Models', array('Id' => 'int(10) unsigned', 'Name' => 'varchar(64)', 'ManufacturerId' => 'int(10) unsigned'))
  ->table('Frames', array('Id' => 'int(10) unsigned', 'EventId' => 'bigint(20) unsigned', 'Score' => 'smallint(5)'));
useDb($db);

$monitor = new \ZM\Api\Model\Monitor();
function run(array $named, array $options = array('joined' => true, 'bare' => array('GroupId'))) {
  global $monitor;
  try {
    return \ZM\Api\Filter::conditions($named, $monitor, $options);
  } catch (\ZM\Api\Http\HttpException $e) {
    return $e->getCode().' '.$e->getMessage();
  }
}

echo "the queried model\n";
check('bare column is qualified', run(array('Name' => 'hikvision-1')), array('Monitor.Name' => 'hikvision-1'));
check('operator is kept', run(array('Id >' => '0')), array('Monitor.Id >' => '0'));
check('LIKE is kept, as contains', run(array('Name LIKE' => 'hik')), array('Monitor.Name LIKE' => '%hik%'));
check('IN is kept', run(array('Id IN' => '1,2')), array(array('Monitor.Id IN' => array('1', '2'))));
check('IN:(1,2) in parentheses', run(array('Id IN' => '(1, 2)')), array(array('Monitor.Id IN' => array('1', '2'))));
check('IN drops blank terms', run(array('Id IN' => '1,,2,')), array(array('Monitor.Id IN' => array('1', '2'))));
check('IN with a list, blanks dropped', run(array('Id IN' => array(' 3 ', ''))), array(array('Monitor.Id IN' => array('3'))));
check('IN: with no value is a 400', run(array('Id IN' => '')), '400 Invalid value for IN: ');
check('IN:() is a 400', run(array('Id IN' => '()')), '400 Invalid value for IN: ()');
check('IN with an empty list is a 400', run(array('Id IN' => array(''))), '400 Invalid value for IN: array');
check('Monitor.Field is accepted', run(array('Monitor.Deleted' => '0')), array('Monitor.Deleted' => '0'));
check('column case follows the schema', run(array('enabled' => '1')), array('Monitor.Enabled' => '1'));
check('alias case follows the model', run(array('monitor.name' => 'x')), array('Monitor.Name' => 'x'));
check('its own Id wins over joined Ids', run(array('Id' => '1')), array('Monitor.Id' => '1'));
check('GroupId stays bare', run(array('GroupId' => '3')), array('GroupId' => '3'));
check('paging parameters are skipped', run(array('Deleted' => '0', 'limit' => '5', 'page' => '2')), array('Monitor.Deleted' => '0'));

echo "joined models\n";
check('a joined model column, qualified', run(array('Manufacturer.Name' => 'Acme')), array('Manufacturer.Name' => 'Acme'));
check('bare column of one joined table', run(array('Status' => 'Connected')), array('Monitor_Status.Status' => 'Connected'));
check('bare joined column with an operator', run(array('CaptureFPS >' => '0')), array('Monitor_Status.CaptureFPS >' => '0'));
check('bare joined column case follows the schema', run(array('analysisfps <' => '5')), array('Monitor_Status.AnalysisFPS <' => '5'));
check('bare joined column next to a Monitors column', run(array('Status' => 'Connected', 'Deleted' => '0')),
  array('Monitor_Status.Status' => 'Connected', 'Monitor.Deleted' => '0'));
check('bare column of two joined tables is a 400', run(array('MonitorId' => '1')), '400 Ambiguous filter field: MonitorId');
check('it can be qualified', run(array('Event_Summary.MonitorId' => '1')), array('Event_Summary.MonitorId' => '1'));
check('without joins, a joined column is unknown', run(array('Status' => 'x'), array()), '400 Unknown filter field: Status');
check('without joins, a joined alias is unknown', run(array('Manufacturer.Name' => 'x'), array()), '400 Unknown filter field: Manufacturer.Name');

echo "refused\n";
check('unknown column', run(array('NoSuchField' => '1')), '400 Unknown filter field: NoSuchField');
check('unknown model', run(array('Event.Id' => '1')), '400 Unknown filter field: Event.Id');
check('made-up alias', run(array('Foo.Id' => '1')), '400 Unknown filter field: Foo.Id');
check('column of the wrong model', run(array('Manufacturer.Type' => '1')), '400 Unknown filter field: Manufacturer.Type');
check('two-level alias', run(array('A.Monitor.Id' => '1')), '400 Unknown filter field: A.Monitor.Id');
check('groupid in another case is not the join', run(array('groupid' => '1')), '400 Unknown filter field: groupid');
check('operator allow list applies', run(array('Id OR' => '1')), '400 Invalid operator: OR');
// The operators master 8df02cd79 lists (66534da715 dropped AND, &&, &, ~, ^,
// DIV, -, %, MOD, +, SOUNDS LIKE: they always failed); every other one is a 400.
foreach (array('=', '/', '<=>', '>', '>=', '<<', '<', '<=', 'LIKE', '!=', '<>', 'NOT LIKE', 'NOT REGEXP', 'REGEXP', '>>', 'RLIKE') as $op) {
  check("operator $op is applied", run(array("Id $op" => '1')), array("Monitor.Id $op" => ($op === 'LIKE' ? '%1%' : '1')));
}
foreach (array('AND', '&&', '&', '~', '^', 'DIV', '-', '%', 'MOD', '+', 'SOUNDS LIKE', 'NOT IN', '|', '||', 'XOR', '*', 'NOT', '!') as $op) {
  check("operator $op is a 400", run(array("Id $op" => '1')), "400 Invalid operator: $op");
}
check('invalid characters rejected', run(array(';Id' => '1')), '400 Invalid argument before `:`: ;Id');
check('backtick rejected', run(array('Id`' => '1')), '400 Invalid operator: `');

echo "all-digit field names (refs GHSA-xqfr-6v9x-cvwc)\n";
// `0:1=1` in a URL is the named argument 0 => '1=1'. In CakePHP that integer key
// reached the conditions, where Cake rendered its value as raw SQL; here a
// field has to be a column, and no column is all digits.
check('0 => 1=1 is unknown', run(array('1=1')), '400 Unknown filter field: 0');
check('0 => a UNION', run(array(0 => '1=1 UNION SELECT Username, Password FROM Users-- ')), '400 Unknown filter field: 0');
check('an explicit integer key', run(array(7 => 'x')), '400 Unknown filter field: 7');
check('a multi-digit integer key', run(array(42 => 'x')), '400 Unknown filter field: 42');
check('a digit with an operator', run(array('0 >' => '1')), '400 Unknown filter field: 0');
check('an all-digit value on a real field is fine', run(array('Name' => '0')), array('Monitor.Name' => '0'));
// Db\Conditions renders an integer-keyed string as SQL; Filter only ever puts
// an array (an IN list) under an integer key.
$raw = array_filter(run(array('Id IN' => '1,2', 'Name' => 'x')), function ($v, $k) { return is_int($k) and !is_array($v); }, ARRAY_FILTER_USE_BOTH);
check('no integer key carries a string (raw SQL)', $raw, array());

echo "a model without joins\n";
$frame = new \ZM\Api\Model\Frame();
check('Frame column', \ZM\Api\Filter::conditions(array('EventId' => '7'), $frame), array('Frame.EventId' => '7'));
check('Frame.Score', \ZM\Api\Filter::conditions(array('Frame.Score >' => '5'), $frame), array('Frame.Score >' => '5'));
check('Event.Id on frames', thrown(function () use ($frame) { \ZM\Api\Filter::conditions(array('Event.Id' => '1'), $frame); }),
  'ZM\Api\Http\BadRequestException: Unknown filter field: Event.Id');

done();
