<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** A snapshot: a named set of events (Snapshots), linked through Snapshots_Events. */
class Snapshot extends Model {
  const TABLE = 'Snapshots';
  const ALIAS = 'Snapshot';

  // beforeSave() sets them from the session (master 65730848d).
  protected $serverSetColumns = array('CreatedBy', 'CreatedOn');

  protected $habtm = array(
    'Event' => array('model' => Event::class, 'joinTable' => 'Snapshots_Events', 'foreignKey' => 'SnapshotId',
      'associationForeignKey' => 'EventId', 'with' => 'SnapshotsEvent'),
  );
  protected $validate = array(
    'Id' => array(array('rule' => 'numeric')),
  );

  /**
   * Who took the snapshot and when, as the web UI records them: set on add from
   * the authenticated user and the time, never from the request, and kept on
   * edit (master 7348cc0318, 2609b71119).
   */
  protected function beforeSave(array $fields, $update) {
    unset($fields['CreatedBy'], $fields['CreatedOn']);
    if ($update) return $fields;
    global $user;
    if ($user and $this->hasField('CreatedBy')) $fields['CreatedBy'] = $user->Id();
    if ($this->hasField('CreatedOn')) $fields['CreatedOn'] = date('Y-m-d H:i:s');
    return $fields;
  }
}
