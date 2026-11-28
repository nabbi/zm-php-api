<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Db;
use ZM\Api\Db\Model;

/**
 * A run state: a saved set of monitor functions (States). A delete that leaves
 * no state active makes default active, as the console and zmpkg.pl fall back
 * to it (master 3de2512ea4).
 */
class State extends Model {
  const TABLE = 'States';
  const ALIAS = 'State';

  protected $validate = array(
    'Name' => array(
      'notBlank' => array('rule' => 'notBlank', 'message' => 'A state needs a name'),
      'isUnique' => array('rule' => 'isUnique', 'message' => 'A state with this name already exists'),
      // zmpkg.pl's commands (master 1d8abd49f4)
      'notReserved' => array('rule' => array('custom', '/^(?!(?:start|stop|restart|status|logrot|version)$)/'),
        'message' => 'A run state cannot be named start, stop, restart, status, logrot or version'),
    ),
    // The column has no default (master d0531a5072).
    'Definition' => array(
      'required' => array('rule' => 'definitionFits', 'required' => true, 'allowEmpty' => true,
        'message' => 'A state needs a Definition'),
    ),
  );

  public function delete($id) {
    $deleted = parent::delete($id);
    if ($deleted and !Db::value('SELECT COUNT(*) FROM `States` WHERE `IsActive` = 1')) {
      Db::execute('UPDATE `States` SET `IsActive` = 1 WHERE `Name` = ?', array('default'));
    }
    return $deleted;
  }

  /** At most what the TEXT column holds. */
  protected function definitionFits($value) {
    return mb_strlen((string)$value) <= 65535;
  }
}
