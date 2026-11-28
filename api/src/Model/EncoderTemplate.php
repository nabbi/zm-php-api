<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** Named encoder parameter presets, per encoder (EncoderTemplates). */
class EncoderTemplate extends Model {
  const TABLE = 'EncoderTemplates';
  const ALIAS = 'EncoderTemplate';

  // master 48fb520cce, 65b56bc90b, 9b80e9c086
  protected $validate = array(
    'Encoder' => array(
      'notBlank' => array('rule' => 'notBlank', 'message' => 'Encoder is required', 'required' => true),
      'unique' => array('rule' => 'isUniqueByEncoder', 'message' => 'A template with that name already exists for this encoder'),
    ),
    // Sent on add, empty or not (the column has no default).
    'Params' => array(
      'notBlank' => array('rule' => 'notBlank', 'message' => 'Params is required', 'required' => true, 'allowEmpty' => true),
    ),
    'Name' => array(
      'notBlank' => array('rule' => 'notBlank', 'message' => 'Name is required', 'required' => true),
      'unique' => array('rule' => 'isUniqueByEncoder', 'message' => 'A template with that name already exists for this encoder'),
    ),
  );

  /** No other template of the encoder has the name; an edit's other half is the stored one. */
  protected function isUniqueByEncoder($value, array $fields) {
    $encoder = $this->savedValue('Encoder', $fields);
    $name = $this->savedValue('Name', $fields);
    if (empty($encoder)) return true; // Encoder's own rule reports that
    if ($name === null or $name === '') return true;
    $conditions = array('EncoderTemplate.Encoder' => $encoder, 'EncoderTemplate.Name' => $name);
    if (!empty($this->id)) $conditions['EncoderTemplate.Id !='] = $this->id;
    return $this->find('count', array('conditions' => $conditions)) === 0;
  }
}
