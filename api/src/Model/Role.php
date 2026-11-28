<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/** A user role: a reusable permission template (User_Roles). */
class Role extends Model {
  const TABLE = 'User_Roles';
  const ALIAS = 'Role';

  protected $hasMany = array(
    'RoleGroupPermission' => array('model' => RoleGroupPermission::class, 'foreignKey' => 'RoleId', 'dependent' => true),
    'RoleMonitorPermission' => array('model' => RoleMonitorPermission::class, 'foreignKey' => 'RoleId', 'dependent' => true),
    // A role's members without their password hash, tokens' expiry or permissions (master d9e9ec159b).
    'User' => array('model' => User::class, 'foreignKey' => 'RoleId',
      'fields' => array('Id', 'Username', 'Name', 'Email', 'Phone', 'Language', 'Enabled', 'RoleId')),
  );
  // master 9ed6586f00, 9b80e9c086
  protected $validate = array(
    'Name' => array(
      'required' => array('rule' => 'notBlank', 'required' => true, 'message' => 'A role name is required'),
      'unique' => array('rule' => 'isUnique', 'message' => 'A role with that name already exists'),
    ),
  );
}
