<?php
//
// ZoneMinder API: the add/edit/delete actions most resources share.
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//

namespace ZM\Api\Controller;

use ZM\Api\Http\InternalErrorException;

/**
 * ReadController plus the write actions, answering as master's controllers:
 *
 *   POST   <resource>                 add     {"message": "Saved", "id": <new id>}
 *   PUT    <resource>/<id>            edit    {"message": "Saved"}
 *   DELETE <resource>/<id>            delete  {"message": "Deleted"}
 *
 * A failed save is a 400 with the field errors (saveFailed()), a failed delete
 * a 500 (DELETE_FAILED); a row still in use may refuse the delete
 * (refuseDeleteInUse()). An add that isn't a POST is a 400, an edit that isn't
 * a POST or PUT a 405. Writes need EDIT_PERMISSION.
 */
abstract class CrudController extends ReadController {
  /** The 500's message when a delete fails: "The <noun> could not be deleted." */
  const DELETE_FAILED = '';

  public function add() {
    $this->requirePost();
    $this->requireEdit();
    $this->model->id = null;
    // save() takes the row from a primary key in the data: an Id in the body
    // would update that row instead of adding one (master's pinRequestId()).
    return $this->addAnswer($this->withoutPrimaryKey($this->request->data));
  }

  public function edit($id = null) {
    $this->requireEdit();
    $this->requireExists($id, static::NOT_FOUND_WRITE);
    $this->allowMethod('POST', 'PUT');
    return $this->editAnswer($this->withoutPrimaryKey($this->request->data), $id);
  }

  public function delete($id = null) {
    $this->requireEdit();
    $this->requireExists($id, static::NOT_FOUND_WRITE);
    $this->allowMethod('POST', 'DELETE');
    $this->refuseDeleteInUse($id);
    if (!$this->deleteRow($id)) throw new InternalErrorException(static::DELETE_FAILED);
    return $this->deletedAnswer();
  }

  /** delete(): throw when row $id may not be deleted, as something still uses it. */
  protected function refuseDeleteInUse($id) {
  }

  /** delete(): delete row $id; false if it failed. */
  protected function deleteRow($id) {
    return $this->model->delete($id);
  }

  /** Insert: {"message": "Saved", "id"}, or 400 {"message": errors or "Error", "id": null}. */
  protected function addAnswer(array $data) {
    if (!$this->model->save($data)) return $this->saveFailed($this->model->validationErrors);
    return $this->savedAnswer($this->model->id);
  }

  /** Update row $id: {"message": "Saved"}, or 400 {"message": errors or "Error"}. */
  protected function editAnswer(array $data, $id) {
    if (!$this->model->save($data, $id)) return $this->saveFailed($this->model->validationErrors, array());
    return array('message' => 'Saved');
  }
}
