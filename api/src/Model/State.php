<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** A run state: a saved set of monitor functions (States). */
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

  /** At most what the TEXT column holds. */
  protected function definitionFits($value) {
    return mb_strlen((string)$value) <= 65535;
  }
}
