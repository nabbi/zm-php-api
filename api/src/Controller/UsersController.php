<?php
namespace ZM\Api\Controller;

use ZM\Api\Db\Db;
use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\InternalErrorException;
use ZM\Api\Http\UnauthorizedException;
use ZM\Api\Paginator;

/**
 * /users: user accounts. Needs System=View; changes need System=Edit. With
 * ZM_USER_SELF_EDIT on, a user may also view and edit their own account whatever
 * their System permission, but change only what the web UI lets them change
 * about themselves (SELF_EDITABLE, includes/actions/user.php), never their
 * permissions. Password hashes are never answered.
 *
 * The index is paged with users/index/page:N/limit:M: {"users": [...], "pagination": {...}}.
 */
class UsersController extends CrudController {
  const MODEL = \ZM\Api\Model\User::class;
  const PLURAL = 'users';
  const SINGULAR = 'user';
  const NOT_FOUND = 'Invalid user';
  const VIEW_PERMISSION = array('System', 'View');
  const EDIT_MESSAGE = 'Insufficient Privileges';
  const VIEW_RECURSIVE = 1;

  /** What a user may change on their own account: what the web UI allows. */
  const SELF_EDITABLE = array('Password', 'Language', 'HomeView');

  /** System=None lets a user reach only their own record, and only while self edit is on. */
  public function beforeFilter() {
    Controller::beforeFilter(); // authenticates: isSelf() needs the user
    if (!$this->isSelf()) {
      $this->requirePermission(self::VIEW_PERMISSION[0], self::VIEW_PERMISSION[1], self::VIEW_MESSAGE);
    }
  }

  public function index() {
    $paginator = new Paginator(array('recursive' => 0));
    list($rows, $paging) = $paginator->paginate($this->model, $this->route->named, $this->request->query);
    return array('users' => $rows, 'pagination' => $paging);
  }

  /**
   * {"message": "Saved", "id": <new id>}. Validation failures (no or duplicate
   * Username, no Password) answer 400 {"message": {field: [messages]}, "id": null}.
   */
  public function add() {
    if (!$this->request->is('POST')) throw new BadRequestException('POST required');
    $this->requireEdit();
    $this->model->id = null;
    $data = $this->withoutPrimaryKey($this->request->data);
    $this->requireLanguage($data);
    return $this->addAnswer($data);
  }

  /**
   * {"message": "Saved"}, or 400 with the field errors ("Error" for a self edit
   * with nothing it may change). An empty Password leaves the password as it is,
   * for an admin too, as in the web UI (master ab4b1741c5).
   */
  public function edit($id = null) {
    global $user;
    $self = ($user and $user->Id() == $id and ZM_USER_SELF_EDIT);
    if ($user and $user->System() != 'Edit' and !$self) {
      throw new UnauthorizedException('Insufficient Privileges');
    }
    $this->requireExists($id);
    $this->allowMethod('POST', 'PUT');
    $data = $this->withoutPrimaryKey($this->request->data);
    if ($user and $user->System() != 'Edit') {
      $data = array('User' => $this->selfEditable($data));
      if (!count($data['User'])) return $this->saveFailed(array(), array());
    } else {
      $data = self::withoutEmptyPassword($data);
    }
    $this->requireLanguage($data);
    return $this->editAnswer($data, $id);
  }

  /**
   * A user can't delete their own account. Their preferences go first
   * (User_Preferences has no cascade), in one transaction with the user, so a
   * failed delete keeps them (master fafb443170, ca30622be7); 500 if it failed.
   */
  public function delete($id = null) {
    global $user;
    if ($user and ($user->System() != 'Edit' or $user->Id() == $id)) {
      throw new UnauthorizedException('Insufficient Privileges');
    }
    $this->requireExists($id);
    $this->allowMethod('POST', 'DELETE');
    $model = $this->model;
    $deleted = Db::transaction(function () use ($model, $id) {
      Db::execute('DELETE FROM `User_Preferences` WHERE `UserId` = ?', array($id));
      return $model->delete($id);
    });
    if (!$deleted) throw new InternalErrorException('The user could not be deleted.');
    return array('message' => 'The user has been deleted.');
  }

  /** True for users/view or users/edit of the logged in user's own record while ZM_USER_SELF_EDIT is on. */
  private function isSelf() {
    global $user;
    if (!$user or !ZM_USER_SELF_EDIT) return false;
    if (!in_array(strtolower($this->route->action), array('view', 'edit'), true)) return false;
    return isset($this->route->pass[0]) and is_scalar($this->route->pass[0])
      and (string)$this->route->pass[0] === (string)$user->Id();
  }

  /**
   * The SELF_EDITABLE fields of a self edit, as the web UI takes them: an empty
   * Password leaves the password alone; requireLanguage() checks the Language.
   * @throws BadRequestException for a field that isn't a plain value
   */
  private function selfEditable(array $data) {
    $record = (isset($data['User']) and is_array($data['User'])) ? $data['User'] : $data;
    $fields = array_intersect_key($record, array_flip(self::SELF_EDITABLE));
    foreach ($fields as $name => $value) {
      if (!is_scalar($value)) throw new BadRequestException("Invalid $name");
    }
    if (isset($fields['Password']) and (string)$fields['Password'] === '') unset($fields['Password']);
    return $fields;
  }

  /** $data without a Password that is empty ('' or null): no password change. */
  private static function withoutEmptyPassword(array $data) {
    if (isset($data['User']) and is_array($data['User'])) {
      if (array_key_exists('Password', $data['User']) and self::emptyPassword($data['User']['Password'])) unset($data['User']['Password']);
    } else if (array_key_exists('Password', $data) and self::emptyPassword($data['Password'])) {
      unset($data['Password']);
    }
    return $data;
  }

  /** '' and null: no password; '0' is one. */
  private static function emptyPassword($value) {
    return $value === null or (is_string($value) and $value === '');
  }

  /**
   * A Language names a file the web UI includes: only a lang file's own name,
   * for an admin too (as the web UI's user save since master 5ff3e2710a).
   * @throws BadRequestException for any other non-empty Language
   */
  private function requireLanguage(array $data) {
    $record = (isset($data['User']) and is_array($data['User'])) ? $data['User'] : $data;
    if (!isset($record['Language'])) return;
    $language = $record['Language'];
    if (is_scalar($language) and (string)$language === '') return;
    if (!is_string($language) or !preg_match('/^[a-z0-9]{2,5}_[a-z0-9]{2,5}$/', $language)
        or !is_file(ZM_PATH_WEB.'/lang/'.$language.'.php')) {
      throw new BadRequestException('Invalid Language');
    }
  }
}
