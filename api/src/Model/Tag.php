<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** An event tag (Tags), linked to events through Events_Tags. */
class Tag extends Model {
  const TABLE = 'Tags';
  const ALIAS = 'Tag';

  protected $habtm = array(
    'Event' => array('model' => Event::class, 'joinTable' => 'Events_Tags', 'foreignKey' => 'TagId',
      'associationForeignKey' => 'EventId', 'with' => 'EventsTag'),
  );
  protected $validate = array(
    'Name' => array(
      // An add needs one (master 8a107cfef, #8472).
      'notBlank' => array('rule' => 'notBlank', 'required' => true, 'message' => 'A tag needs a name'),
      'unique' => array('rule' => 'uniqueIgnoringCase', 'message' => 'A tag with that name already exists'),
    ),
    'Id' => array(array('rule' => 'numeric')),
  );

  /**
   * No other tag has the name in any case (Tags.Name is utf8mb4_bin, so isUnique
   * would tell Car from car); a tag keeps its own name (master d57c35e514).
   */
  protected function uniqueIgnoringCase($name) {
    $stored = $this->storedRow();
    if ($this->id !== null and isset($stored['Name']) and $stored['Name'] === $name) return true;
    return \ZM\Api\Db\Db::value('SELECT COUNT(*) FROM `Tags` WHERE LOWER(`Name`) = LOWER(?) AND `Id` != ?',
      array($name, $this->id !== null ? $this->id : 0)) == 0;
  }
}
