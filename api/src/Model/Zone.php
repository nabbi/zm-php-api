<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Db;
use ZM\Api\Db\Model;

/** A motion detection zone of a monitor (Zones). */
class Zone extends Model {
  const TABLE = 'Zones';
  const ALIAS = 'Zone';

  // beforeSave() measures them from Coords (master 65730848d).
  protected $serverSetColumns = array('NumCoords', 'Area');

  protected $belongsTo = array(
    'Monitor' => array('model' => Monitor::class, 'foreignKey' => 'MonitorId'),
  );
  protected $validate = array(
    'MonitorId' => array('rule' => 'checkMonitorId', 'message' => 'Zones must have a valid MonitorId'),
    // The column has no default (master d0531a5072); 3+ points (462409ce1a).
    'Coords' => array(
      'required' => array('rule' => 'notBlank', 'required' => true, 'message' => 'Zone Coords must be specified for creation'),
      'format' => array('rule' => 'validCoords', 'message' => 'Zone Coords must be at least 3 points written x,y x,y x,y'),
    ),
    'Name' => array('required' => array('rule' => 'notBlank', 'message' => 'Zone Name must be specified for creation')),
  );

  /** The threshold columns, in pixels or (with Percent Coords) percent of the zone. */
  const THRESHOLDS = array('MinAlarmPixels', 'MaxAlarmPixels', 'MinFilterPixels', 'MaxFilterPixels', 'MinBlobPixels', 'MaxBlobPixels');

  /** At least 3 points written x,y x,y x,y. */
  protected function validCoords($value) {
    if ($value === null or $value === '') return true;
    $number = '-?\d+(?:\.\d+)?';
    return (bool)preg_match('/^\s*'.$number.','.$number.'(?:\s+'.$number.','.$number.'){2,}\s*$/', (string)$value);
  }

  /**
   * As master's Zone::beforeSave() (462409ce1a, e0e2eb1ff7, 33b4c40368, bdfabb22ff),
   * the web editor's (includes/actions/zone.php) way:
   *  - zmc reads coordinates with a decimal point as percentages and the rest as
   *    pixels, whatever Units says, so a Percent zone's Coords are written with
   *    decimals; an edit without Units goes by the stored Units;
   *  - NumCoords and Area follow Coords;
   *  - a threshold over 100 sent for a Percent zone is a pixel count: it is stored
   *    as a percentage of the zone's pixels (the monitor's Width x Height), at most
   *    100; an edit without Coords is measured on the stored Coords and Area.
   */
  protected function beforeSave(array $fields, $update) {
    $coordsSent = (isset($fields['Coords']) and is_string($fields['Coords']) and $this->validCoords($fields['Coords']));
    if ($coordsSent and strpos($fields['Coords'], '.') === false
        and ($update ? $this->savedValue('Units', $fields) : (isset($fields['Units']) ? $fields['Units'] : 'Percent')) == 'Percent') {
      $fields['Coords'] = preg_replace_callback('/-?\d+/', function ($m) { return $m[0].'.00'; }, $fields['Coords']);
    }
    if ($coordsSent and preg_match_all('/(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/', $fields['Coords'], $m, PREG_SET_ORDER) >= 3) {
      $n = count($m);
      $sum = 0.0;
      for ($i = 0; $i < $n; $i++) {
        $next = $m[($i + 1) % $n];
        $sum += (float)$m[$i][1] * (float)$next[2] - (float)$next[1] * (float)$m[$i][2];
      }
      $fields['NumCoords'] = $n;
      $fields['Area'] = round(abs($sum) / 2.0);
    }
    $pixelCounts = array_filter(self::THRESHOLDS, function ($f) use ($fields) {
      return isset($fields[$f]) and is_numeric($fields[$f]) and floatval($fields[$f]) > 100;
    });
    if (count($pixelCounts)) {
      if (isset($fields['Coords'])) {
        $coords = $fields['Coords'];
        $area = isset($fields['Area']) ? $fields['Area'] : 0;
      } else {
        $coords = $this->savedValue('Coords', $fields);
        $area = $this->savedValue('Area', $fields);
      }
      $monitorId = $this->savedValue('MonitorId', $fields);
      if (is_string($coords) and strpos($coords, '.') !== false and $area > 0 and is_scalar($monitorId)) {
        $rows = Db::rows('SELECT `Width`, `Height` FROM `Monitors` WHERE `Id` = ?', array($monitorId));
        if (count($rows) and !empty($rows[0]['Width']) and !empty($rows[0]['Height'])) {
          $pixels = $area / 10000.0 * $rows[0]['Width'] * $rows[0]['Height'];
          foreach ($pixelCounts as $f) $fields[$f] = min(100, round(floatval($fields[$f]) / $pixels * 100, 2));
        }
      }
    }
    return $fields;
  }

  /** The MonitorId names an existing monitor. */
  public function checkMonitorId($monitorId) {
    return Db::value('SELECT COUNT(*) FROM `Monitors` WHERE `Id` = ?', array($monitorId)) > 0;
  }
}
