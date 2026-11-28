<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** A monitor group (Groups), its monitors linked through Groups_Monitors. */
class Group extends Model {
  const TABLE = 'Groups';
  const ALIAS = 'Group';

  protected $habtm = array(
    'Monitor' => array('model' => Monitor::class, 'joinTable' => 'Groups_Monitors', 'foreignKey' => 'GroupId',
      'associationForeignKey' => 'MonitorId', 'with' => 'GroupsMonitor'),
  );
  protected $validate = array(
    'Name' => array(array('rule' => 'notBlank', 'required' => true, 'message' => 'A group needs a name')),
    'Id' => array(array('rule' => 'numeric')),
    'ParentId' => array(array('rule' => 'parentExists', 'allowEmpty' => true, 'message' => 'ParentId does not match a group')),
  );

  /** A ParentId names an existing group (master 986fbee395); a list is no id. */
  protected function parentExists($value) {
    if (!is_scalar($value) or !ctype_digit((string)$value)) return false;
    return \ZM\Api\Db\Db::value('SELECT COUNT(*) FROM `Groups` WHERE `Id` = ?', array($value)) > 0;
  }
}
