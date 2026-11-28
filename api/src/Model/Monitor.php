<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/**
 * A monitor (Monitors). Its answers nest the joined status and event counts
 * (Monitor_Status, Event_Summary) and, deeper, its events, zones and groups.
 */
class Monitor extends Model {
  const TABLE = 'Monitors';
  const ALIAS = 'Monitor';

  protected $belongsTo = array(
    'Manufacturer' => array('model' => Manufacturer::class, 'foreignKey' => 'ManufacturerId'),
    'CameraModel' => array('model' => CameraModel::class, 'foreignKey' => 'ModelId'),
  );
  protected $hasOne = array(
    'Monitor_Status' => array('model' => MonitorStatus::class, 'foreignKey' => 'MonitorId'),
    'Event_Summary' => array('model' => EventSummary::class, 'foreignKey' => 'MonitorId'),
  );
  protected $hasMany = array(
    'Event' => array('model' => Event::class, 'foreignKey' => 'MonitorId'),
    'Zone' => array('model' => Zone::class, 'foreignKey' => 'MonitorId', 'dependent' => true),
  );
  protected $habtm = array(
    'Group' => array('model' => Group::class, 'joinTable' => 'Groups_Monitors', 'foreignKey' => 'MonitorId',
      'associationForeignKey' => 'GroupId', 'with' => 'GroupsMonitor'),
  );
  protected $validate = array(
    'Id' => array(array('rule' => 'numeric')),
    'Name' => array(
      'required' => array('rule' => 'notBlank', 'on' => 'create', 'required' => true,
        'message' => 'Monitor Name must be specified for creation'),
      // Not blank on edit either (master f7e16bdaa7); only the characters the web
      // UI keeps (7ed5e0be24; with D, not before a trailing newline either).
      'notBlank' => array('rule' => 'notBlank', 'message' => 'Monitor Name must not be blank'),
      'characters' => array('rule' => array('custom', '/^[\w\p{L}\p{M}\p{N}\-\.\(\)\:\/ ]+$/uD'),
        'message' => 'Monitor Name may only contain letters, numbers, spaces and - . ( ) : /'),
    ),
    // master f7e16bdaa7
    'Width' => array('rule' => 'positive', 'message' => 'Width must be greater than 0'),
    'Height' => array('rule' => 'positive', 'message' => 'Height must be greater than 0'),
    'ServerId' => array('rule' => array('rowExists', Server::class), 'message' => 'ServerId does not match a server'),
    'StorageId' => array('rule' => array('rowExists', Storage::class), 'message' => 'StorageId does not match a storage area'),
    // master 5ceb737be9
    'ManufacturerId' => array('rule' => array('refExists', Manufacturer::class),
      'message' => 'ManufacturerId does not match a manufacturer'),
    'ModelId' => array('rule' => array('refExists', CameraModel::class), 'message' => 'ModelId does not match a camera model'),
    'OutputCodec' => array('rule' => array('inList', array(0, 27, 173, 167, 226)),
      'message' => 'Invalid value. Should be one of these integer values: 0(auto), 27(h264), 173(h265/hvec), 167(vp9), 226(av1)'),
    'Device' => array('validPath' => array('rule' => 'validDevicePath', 'allowEmpty' => true,
      'message' => 'Invalid device path. Must be a valid /dev/ path (e.g. /dev/video0).')),
    // master 23b5a538f0
    'Path' => array('ffmpegProtocol' => array('rule' => 'validFfmpegPath', 'allowEmpty' => true,
      'message' => 'Source Path must start with a protocol such as rtsp://')),
  );

  /**
   * Run zmdc.pl <command> for a monitor's daemon (zmc unless $daemon names another)
   * and return its output. false when the command was not run, for a monitor that
   * doesn't capture (unless stopping) or that runs on another server, or when
   * zmdc.pl exited non-zero; $error then says why (master af5821e04a). zmdc.pl
   * prints its errors on stdout, so its exit status is what tells a failed start
   * from a successful one.
   *
   * @param array $monitor the monitor's row (Id, Type, Device, Capturing, ServerId)
   * @param string|null $error set to the reason when false is returned, else null
   * @return string|false
   */
  public static function daemonControl(array $monitor, $command, $daemon = null, &$error = null) {
    $error = null;
    if ($monitor['Capturing'] == 'None' and $command != 'stop') {
      \ZM\Warning("Calling daemonControl with command $command when Capturing == None");
      $error = 'Monitor capturing is set to None';
      return false;
    }
    if (defined('ZM_SERVER_ID') and ($monitor['ServerId'] != ZM_SERVER_ID)) {
      \ZM\Error('Calling daemonControl for Monitor assigned to different server. Our server id '
        .ZM_SERVER_ID.' != '.$monitor['ServerId']);
      $error = 'Monitor is assigned to a different server';
      return false;
    }
    $daemon = $daemon ? $daemon : 'zmc';
    if ($daemon == 'zmc' and $monitor['Type'] == 'Local') {
      $args = '-d '.escapeshellarg($monitor['Device']);
    } else if ($daemon == 'zmcontrol.pl') {
      $args = '--id '.escapeshellarg($monitor['Id']);
    } else {
      $args = '-m '.escapeshellarg($monitor['Id']);
    }
    $command = escapeshellarg(ZM_PATH_BIN.'/zmdc.pl').' '.escapeshellarg($command).' '.escapeshellarg($daemon).' '.$args;
    \ZM\Debug("Command $command");
    $output = array();
    $status = exec($command, $output, $rc);
    if ($rc != 0) {
      \ZM\Error("Command $command failed with status $rc: ".implode(PHP_EOL, $output));
      $error = trim(implode(PHP_EOL, $output));
      if ($error === '') $error = "zmdc.pl exited with status $rc";
      return false;
    }
    return $status.PHP_EOL;
  }

  /**
   * Device: only Local monitors pass it to a shell, so only for them must it be a
   * /dev/ path. Other types may hold legacy values (an RTSP URL) there. An edit
   * that sends no Type is checked against the stored one (master fe1c0c12e5).
   */
  protected function validDevicePath($value, array $fields) {
    if ($value === null or $value === '') return true;
    if ($this->savedValue('Type', $fields) !== 'Local') return true;
    return (bool)preg_match('#^/dev/[\w/.\-]+$#', $value);
  }

  /**
   * An Ffmpeg source Path names a protocol (rtsp://), an absolute path or v4l2:,
   * as the console requires: ffmpeg can't open anything else and zmc restarts in
   * a loop. A Path an edit leaves as stored is not refused (master 23b5a538f0).
   */
  protected function validFfmpegPath($value, array $fields) {
    if (!is_string($value) or $value === '') return true;
    if ($this->savedValue('Type', $fields) !== 'Ffmpeg') return true;
    $stored = $this->storedRow();
    if ($this->id !== null and isset($stored['Path']) and $value === (string)$stored['Path']) return true;
    return strpos($value, '://') !== false or substr($value, 0, 1) === '/' or stripos($value, 'v4l2:') === 0;
  }

  /** A number greater than 0. */
  protected function positive($value) {
    return is_numeric($value) and $value > 0;
  }

  /** ServerId, StorageId: a row of $class; empty and 0 mean none (any server, the default area). */
  protected function rowExists($value, array $fields, $class) {
    if ($value === null or $value === '' or (is_numeric($value) and $value == 0)) return true;
    return (new $class())->exists($value);
  }

  /** A foreign key: a row of $class, or empty for none; MySQL refuses any other (a 500). */
  protected function refExists($value, array $fields, $class) {
    if ($value === null or $value === '') return true;
    return (new $class())->exists($value);
  }
}
