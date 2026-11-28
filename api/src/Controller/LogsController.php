<?php
namespace ZM\Api\Controller;

use ZM\Api\Paginator;

/**
 * /logs: ZoneMinder's log. Needs System=View; writing needs System=Edit (adding
 * also works for anyone when ZM_LOG_INJECT is on). Entries are addressed by
 * TimeKey: logs/view/<TimeKey>.
 *
 * The index is paged with ?page=&limit= (100 by default), oldest first unless
 * ?sort=&direction= say otherwise: {"logs": [...], "pagination": {...}}; named
 * arguments filter it (logs/index/Component:zmc).
 */
class LogsController extends CrudController {
  const MODEL = \ZM\Api\Model\Log::class;
  const PLURAL = 'logs';
  const SINGULAR = 'log';
  const NOT_FOUND = 'Invalid log';
  const DELETE_FAILED = 'The log could not be deleted.';
  const VIEW_PERMISSION = array('System', 'View');
  const VIEW_RECURSIVE = 1;

  public function index() {
    $settings = array('limit' => 100, 'order' => array('Log.TimeKey' => 'asc'), 'paramType' => 'querystring', 'recursive' => -1);
    // logs/index/<Field>:<value> (master 7c466cee05)
    if (count($this->route->named)) $settings['conditions'] = \ZM\Api\Filter::conditions($this->route->named, $this->model);
    $paginator = new Paginator($settings);
    list($rows, $paging) = $paginator->paginate($this->model, $this->route->named, $this->request->query);
    return array('logs' => $rows, 'pagination' => $paging);
  }

  /** Without a TimeKey, the entry is stamped now. {"message": "Saved", "id"}. */
  public function add() {
    global $user;
    if ($user and $user->System() != 'Edit' and !ZM_LOG_INJECT) {
      throw new \ZM\Api\Http\UnauthorizedException('Insufficient privileges');
    }
    $this->requirePost();
    $data = $this->request->data;
    $record = (isset($data['Log']) and is_array($data['Log'])) ? $data['Log'] : $data;
    unset($record['Id']);
    if (!isset($record['TimeKey']) or $record['TimeKey'] === '') $record['TimeKey'] = sprintf('%.6f', microtime(true));
    $this->model->id = null;
    return $this->addAnswer(array('Log' => $record));
  }

  public function edit($id = null) {
    $this->requireEdit();
    $this->requireExists($id);
    $this->requirePostOrPut();
    return $this->editAnswer($this->withoutPrimaryKey($this->request->data), $id);
  }
}
