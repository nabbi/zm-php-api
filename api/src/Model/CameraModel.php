<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** A camera model (Models). */
class CameraModel extends Model {
  const TABLE = 'Models';
  const ALIAS = 'CameraModel';

  // The model's manufacturer, by ManufacturerId (master 9b80e9c086; before, the
  // manufacturer whose Id was the model's).
  protected $belongsTo = array(
    'Manufacturer' => array('model' => Manufacturer::class, 'foreignKey' => 'ManufacturerId'),
  );
  // master 48fb520cce, dbc664a6f4
  protected $validate = array(
    'Name' => array(
      'notBlank' => array('rule' => 'notBlank', 'required' => true, 'message' => 'Name is required'),
      'unique' => array('rule' => 'isUniquePerManufacturer', 'message' => 'That manufacturer already has a model with that name'),
    ),
    'ManufacturerId' => array(
      'unique' => array('rule' => 'isUniquePerManufacturer', 'message' => 'That manufacturer already has a model with that name'),
    ),
    'Id' => array(array('rule' => 'numeric')),
  );

  /** No other model of the manufacturer has the name; an edit's other half is the stored one. */
  protected function isUniquePerManufacturer($value, array $fields) {
    $name = $this->savedValue('Name', $fields);
    $manufacturerId = $this->savedValue('ManufacturerId', $fields);
    if ($manufacturerId === null or $manufacturerId === '' or $name === null) return true;
    $conditions = array('CameraModel.Name' => $name, 'CameraModel.ManufacturerId' => $manufacturerId);
    if ($this->id !== null) $conditions['CameraModel.Id !='] = $this->id;
    return $this->find('count', array('conditions' => $conditions)) === 0;
  }
}
