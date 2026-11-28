<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** A storage area for events (Storage). */
class Storage extends Model {
  const TABLE = 'Storage';
  const ALIAS = 'Storage';

  protected $belongsTo = array(
    'Server' => array('model' => Server::class, 'foreignKey' => 'ServerId'),
  );
  protected $validate = array(
    'Id' => array(array('rule' => 'numeric')),
    // Required on add, not blank on edit (master e91f658118); only the characters
    // the web console keeps (989224a903).
    'Name' => array(
      'notBlank' => array('rule' => 'notBlank', 'required' => true, 'message' => 'Storage area Name is required'),
      'characters' => array('rule' => array('custom', '/^[\w\-\.\(\)\:\/ ]*$/uD'),
        'message' => 'Name may only hold letters, digits, space and - . ( ) : /'),
    ),
    'Path' => array(
      'notBlank' => array('rule' => 'notBlank', 'required' => true, 'message' => 'Storage area Path is required'),
      'characters' => array('rule' => array('custom', '/^[\w\-\.\(\)\:\/ ]*$/uD'),
        'message' => 'Path may only hold letters, digits, space and - . ( ) : /'),
    ),
  );
}
