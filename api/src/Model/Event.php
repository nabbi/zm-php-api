<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/**
 * A recorded event (Events). Rows carry four computed fields: StartTimeSecs and
 * EndTimeSecs (Unix time), StartTime and EndTime (the legacy names; EndTime is
 * computed for an event that is still open: StartDateTime + Length, or
 * StartDateTime for one without either, an orphaned empty event; master
 * aac769dd54). A new event without a StateId gets the active run state's, as
 * zmc records it (master 9d7f95538f).
 */
class Event extends Model {
  const TABLE = 'Events';
  const ALIAS = 'Event';

  // beforeSave() picks the active state for a new event (master 65730848d).
  protected $serverSetColumns = array('StateId');

  protected $belongsTo = array(
    'Monitor' => array('model' => Monitor::class, 'foreignKey' => 'MonitorId'),
    'Storage' => array('model' => Storage::class, 'foreignKey' => 'StorageId'),
  );
  protected $hasMany = array(
    'Frame' => array('model' => Frame::class, 'foreignKey' => 'EventId', 'dependent' => true),
  );
  // An event's groups are its monitor's, so they are not an association of the
  // event's own key; EventsController adds them (Group).
  protected $habtm = array(
    'Tag' => array('model' => Tag::class, 'joinTable' => 'Events_Tags', 'foreignKey' => 'EventId',
      'associationForeignKey' => 'TagId', 'with' => 'EventsTag'),
  );
  protected $virtualFields = array(
    'StartTimeSecs' => 'UNIX_TIMESTAMP(Event.StartDateTime)',
    'EndTimeSecs' => 'CASE WHEN Event.EndDateTime IS NOT NULL THEN UNIX_TIMESTAMP(Event.EndDateTime)'
      .' WHEN Event.Length > 0 THEN UNIX_TIMESTAMP(Event.StartDateTime) + Event.Length'
      .' ELSE UNIX_TIMESTAMP(Event.StartDateTime) END',
    'StartTime' => 'Event.StartDateTime',
    'EndTime' => 'CASE WHEN Event.EndDateTime IS NOT NULL THEN Event.EndDateTime'
      .' WHEN Event.Length > 0 THEN DATE_ADD(Event.StartDateTime, INTERVAL FLOOR(Event.Length) SECOND)'
      .' ELSE Event.StartDateTime END',
  );
  protected $validate = array(
    'DefaultVideo' => array('rule' => array('custom', '/^(?!\.\.?$)[^\/\\\\\x00]+$/D'), 'allowEmpty' => true,
      'message' => 'DefaultVideo must be a filename without a path'),
  );

  /** Events.StateId has no default: MySQL refuses a new event without one. */
  protected function beforeSave(array $fields, $update) {
    if (!$update and !isset($fields['StateId']) and $this->hasField('StateId')) {
      $state = \ZM\Api\Db\Db::value('SELECT `Id` FROM `States` WHERE `IsActive` = 1 LIMIT 1');
      $fields['StateId'] = ($state === null) ? 0 : $state;
    }
    return $fields;
  }
}
