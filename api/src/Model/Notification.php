<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** A push-notification registration of a client device (Notifications). */
class Notification extends Model {
  const TABLE = 'Notifications';
  const ALIAS = 'Notification';
  const DISPLAY_FIELD = 'Token';

  public $recursive = 1;

  protected $belongsTo = array(
    'User' => array('model' => User::class, 'foreignKey' => 'UserId'),
  );
  protected $validate = array(
    // master 79f9f593b8
    'Token' => array(
      'notBlank' => array('rule' => 'notBlank', 'message' => 'Token is required', 'required' => true),
      'maxLength' => array('rule' => array('maxLength', 512), 'message' => 'Token must be at most 512 characters'),
      'isUnique' => array('rule' => 'isUnique', 'message' => 'Token is already registered'),
    ),
    'Platform' => array('inList' => array('rule' => array('inList', array('android', 'ios', 'web')),
      'message' => 'Platform must be android, ios, or web', 'required' => true)),
    'Interval' => array('naturalNumber' => array('rule' => array('naturalNumber', true),
      'message' => 'Interval must be a non-negative integer', 'allowEmpty' => true)),
    'BadgeCount' => array('numeric' => array('rule' => 'numeric', 'message' => 'BadgeCount must be a number', 'allowEmpty' => true)),
    'PushState' => array('inList' => array('rule' => array('inList', array('enabled', 'disabled')),
      'message' => 'PushState must be enabled or disabled')),
  );
}
