<?php
namespace ZM\Api\Controller;

use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\Response;

/**
 * /encoder_templates: encoder parameter presets. Anyone may read; changes need
 * System=Edit. ?Encoder=<name> (or Encoder[]=) limits the list to those encoders;
 * encoder_templates/index/<Field>:<value> filters on any column. A save that fails
 * validation answers 422 {"message": "Error", "errors": {field: [messages]}}.
 */
class EncoderTemplatesController extends CrudController {
  const MODEL = \ZM\Api\Model\EncoderTemplate::class;
  const PLURAL = 'encoderTemplates';
  const SINGULAR = 'encoderTemplate';
  const NOT_FOUND = 'Invalid encoder template';
  /** 1.38: no EncoderTemplates table (master c4073c964), so no route (Router::route()). */
  const REQUIRES_TABLE = 'EncoderTemplates';
  const INDEX_RECURSIVE = -1;
  const VIEW_RECURSIVE = -1;

  public function index() {
    // encoder_templates/index/<Field>:<value> (master dacc9725f5), and ?Encoder=
    $conditions = \ZM\Api\Filter::conditions($this->route->named, $this->model);
    $encoder = $this->request->query('Encoder');
    if (!empty($encoder)) {
      // A name or a list of names (master fabd8819ae).
      foreach ((array)$encoder as $name) {
        if (is_array($name)) throw new BadRequestException('Encoder must be a name or a list of names');
      }
      // With a named Encoder filter too, both apply (master's ?Encoder= replaces it).
      $conditions[] = array('EncoderTemplate.Encoder' => $encoder);
    }
    return array(static::PLURAL => $this->model->find('all', array(
      'conditions' => $conditions,
      'order' => array('EncoderTemplate.Encoder' => 'ASC', 'EncoderTemplate.Name' => 'ASC'),
    )));
  }

  /** {"message": "Saved", "id": <new id>}; a failed save is master's 422 (invalid()). */
  public function add() {
    $this->requirePost();
    $this->requireEdit();
    $this->model->id = null;
    if (!$this->model->save($this->withoutPrimaryKey($this->request->data))) return $this->invalid();
    return $this->savedAnswer($this->model->id);
  }

  public function edit($id = null) {
    $this->requireEdit();
    $this->requireExists($id);
    $this->allowMethod('POST', 'PUT');
    if (!$this->model->save($this->withoutPrimaryKey($this->request->data), $id)) return $this->invalid();
    return array('message' => 'Saved');
  }

  /** {"message": "Deleted"}, or 500 {"message": "Error"} as on master. */
  public function delete($id = null) {
    $this->requireEdit();
    $this->requireExists($id);
    $this->allowMethod('POST', 'DELETE');
    if (!$this->model->delete($id)) return Response::data(array('message' => 'Error'), $this->request->format, 500);
    return $this->deletedAnswer();
  }

  /** 422 {"message": "Error", "errors": {field: [errors]}}, master's answer here (65b56bc90b). */
  private function invalid() {
    return Response::data(array('message' => 'Error', 'errors' => $this->model->validationErrors),
      $this->request->format, 422);
  }
}
