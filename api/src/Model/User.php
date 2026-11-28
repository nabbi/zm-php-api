<?php
namespace ZM\Api\Model;

use ZM\Api\Db\Model;

/**
 * A user account (Users). The password hash is never read into answers, also
 * when users are listed under another record (a role's users); a password sent
 * in a save is stored bcrypt-hashed and revokes the user's tokens issued so far
 * (TokenMinExpiry); an update never stores an empty one. Rows read at
 * recursive >= 0 carry the user's Role (master a3d7091ca3). Saving or deleting one empties the TokenCache, so the
 * change applies to tokens in use at once.
 */
class User extends Model {
  const TABLE = 'Users';
  const ALIAS = 'User';

  // beforeSave() sets it on a password change (master 65730848d).
  protected $serverSetColumns = array('TokenMinExpiry');
  const DISPLAY_FIELD = 'Username';

  public $recursive = 1;

  protected $belongsTo = array(
    'Role' => array('model' => Role::class, 'foreignKey' => 'RoleId'),
  );
  protected $validate = array(
    'Username' => array(
      'required' => array('rule' => 'notEmpty', 'message' => 'A username is required', 'required' => true),
      'unique' => array('rule' => 'isUnique', 'message' => 'This username is already in use'),
    ),
    'Password' => array('required' => array('rule' => 'notEmpty', 'message' => 'A password is required', 'required' => true)),
  );

  protected function readColumns() {
    return array_values(array_diff($this->columns(), array('Password')));
  }

  /** A saved user (permissions, APIEnabled, TokenMinExpiry, ...) applies to tokens in use at once. */
  protected function afterSave($id, $created) {
    \ZM\Api\TokenCache::clear();
  }

  public function delete($id) {
    $deleted = parent::delete($id);
    \ZM\Api\TokenCache::clear();
    return $deleted;
  }

  protected function beforeSave(array $fields, $update) {
    // An empty Password is no password change, whoever sends it.
    if ($update and array_key_exists('Password', $fields) and ($fields['Password'] === null or $fields['Password'] === '')) {
      unset($fields['Password']);
    }
    if (isset($fields['Password']) and $fields['Password'] !== '') {
      $fields['Password'] = password_hash($fields['Password'], PASSWORD_BCRYPT);
      // A password change revokes the user's tokens: validateToken() refuses any
      // token issued before TokenMinExpiry, as the options page's revoke does.
      // Ported from ZoneMinder master (refs GHSA-5w6w-qp25-2qqh, #5455).
      $fields['TokenMinExpiry'] = time();
    }
    return $fields;
  }
}
