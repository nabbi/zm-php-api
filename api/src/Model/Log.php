<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/**
 * A log entry (Logs), addressed by Id as on master (7c466cee05); TimeKey is its
 * timestamp in seconds with a fraction.
 */
class Log extends Model {
  const TABLE = 'Logs';
  const ALIAS = 'Log';
  const PRIMARY_KEY = 'Id';

  public $recursive = 1;

  // The NOT NULL columns without a default (master 7c466cee05).
  protected $validate = array(
    'TimeKey' => array('rule' => 'numeric', 'required' => true),
    'Component' => array('rule' => 'notBlank', 'required' => true),
    'Level' => array('rule' => 'numeric', 'required' => true),
    'Code' => array('rule' => 'notBlank', 'required' => true),
    'Message' => array('rule' => 'notBlank', 'required' => true),
  );
}
