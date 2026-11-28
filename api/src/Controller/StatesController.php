<?php
namespace ZM\Api\Controller;

use ZM\Api\Http\BadRequestException;

/**
 * /states: run states, and switching ZoneMinder between them. Needs System=View;
 * changes (and states/change) need System=Edit.
 */
class StatesController extends CrudController {
  const MODEL = \ZM\Api\Model\State::class;
  const PLURAL = 'states';
  const SINGULAR = 'state';
  const NOT_FOUND = 'Invalid state';
  const DELETE_FAILED = 'The state could not be deleted.';
  const VIEW_PERMISSION = array('System', 'View');
  const VIEW_RECURSIVE = -1;
  /** states/index/<Field>:<value> (master 42837b5593) */
  const FILTERABLE = true;

  /** CrudController's edit; the state is looked up before the permission check. */
  public function edit($id = null) {
    $this->requireExists($id);
    $this->requireEdit();
    $this->allowMethod('POST', 'PUT');
    return $this->editAnswer($this->withoutPrimaryKey($this->request->data), $id);
  }

  /**
   * states/change/<command>: run zmpkg.pl <command>: start, stop, restart, or the
   * name of a state to switch to. Answers {"blah": <zmpkg.pl's last line>}; without
   * one, 400 "A state name is required" (master 42837b5593).
   */
  public function change($command = null) {
    $this->requireEdit();
    \ZM\Api\Auth::requireExplicitForGet($this->request);
    if ($command === null or is_array($command) or (string)$command === '') {
      throw new BadRequestException('A state name is required');
    }
    return array('blah' => exec(ZM_PATH_BIN.'/zmpkg.pl '.escapeshellarg((string)$command)));
  }
}
