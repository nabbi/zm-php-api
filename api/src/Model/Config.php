<?php
namespace ZM\Api\Model;

use ZM\Api\Compat;
use ZM\Api\Db\Model;

/**
 * An option of Options (Config), addressed by its Name (ZM_WEB_EVENTS_PER_PAGE).
 * The value in effect can differ from the row's: zm.conf and conf.d override it,
 * see ConfigsController.
 */
class Config extends Model {
  const TABLE = 'Config';
  const ALIAS = 'Config';
  const PRIMARY_KEY = 'Name';
  const DISPLAY_FIELD = 'Value';

  public $recursive = 1;

  protected $validate = array(
    'Value' => array('validForType' => array('rule' => 'validForType')),
  );

  /**
   * A changed Value fits the option's Type, as the Options page requires (master
   * 917d34437b); the stored value is not checked again.
   * 1.38: the same rule, see Compat::configValueIsValid().
   */
  protected function validForType($value) {
    $row = $this->storedRow();
    if (!$row or !isset($row['Type']) or (string)$value === (string)$row['Value']) return true;
    if (!Compat::configValueIsValid((string)$value, $row['Type'], isset($row['DefaultValue']) ? (string)$row['DefaultValue'] : '')) {
      return $row['Name'].' must be a valid '.$row['Type'];
    }
    return true;
  }
}
