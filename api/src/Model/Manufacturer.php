<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** A camera manufacturer (Manufacturers). */
class Manufacturer extends Model {
  const TABLE = 'Manufacturers';
  const ALIAS = 'Manufacturer';

  protected $hasMany = array(
    'Model' => array('model' => CameraModel::class, 'foreignKey' => 'ManufacturerId'),
  );
  protected $validate = array(
    'Id' => array(array('rule' => 'numeric')),
    // master 8d1189246f, dbc664a6f4
    'Name' => array(
      'notBlank' => array('rule' => 'notBlank', 'required' => true, 'message' => 'Name is required'),
      'unique' => array('rule' => 'isUnique', 'message' => 'A manufacturer with that name already exists'),
    ),
  );
}
