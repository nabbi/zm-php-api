<?php
namespace ZM\Api\Controller;

use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\InternalErrorException;

/**
 * /roles: user roles. Needs System=View; changes need System=Edit. A role's view
 * lists its group and monitor permissions and its users.
 */
class RolesController extends CrudController {
  const MODEL = \ZM\Api\Model\Role::class;
  const PLURAL = 'roles';
  const SINGULAR = 'role';
  const NOT_FOUND = 'Invalid role';
  const DELETE_FAILED = 'The role could not be deleted.';
  const VIEW_PERMISSION = array('System', 'View');
  const EDIT_MESSAGE = 'Insufficient Privileges';
  const VIEW_RECURSIVE = 1;

  /** {"message": "Saved", "id"}; a request that isn't a POST is a 400 "POST required", as on master. */
  public function add() {
    if (!$this->request->is('POST')) throw new BadRequestException('POST required');
    $this->requireEdit();
    $this->model->id = null;
    return $this->addAnswer($this->withoutPrimaryKey($this->request->data));
  }

  /** {"message": "The role has been deleted."} (master's words), 500 when it fails. */
  public function delete($id = null) {
    $this->requireEdit();
    $this->requireExists($id);
    $this->allowMethod('POST', 'DELETE');
    if (!$this->model->delete($id)) throw new InternalErrorException(static::DELETE_FAILED);
    return array('message' => 'The role has been deleted.');
  }
}
