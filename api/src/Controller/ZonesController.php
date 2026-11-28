<?php
namespace ZM\Api\Controller;

use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\InternalErrorException;
use ZM\Api\Http\NotFoundException;
use ZM\Api\Http\Response;
use ZM\Api\Http\UnauthorizedException;
use ZM\Api\Model\Zone;

/**
 * /zones: motion detection zones. Needs Monitors=View, and each zone is visible
 * only with its monitor; changes need Monitors=Edit and edit rights on the
 * monitor (and on the monitor a zone is moved to).
 */
class ZonesController extends Controller {
  /** @var Zone */
  private $model;

  public function __construct($request, $route) {
    parent::__construct($request, $route);
    $this->model = new Zone();
    require_once __DIR__.'/../../../includes/Monitor.php';
  }

  public function beforeFilter() {
    parent::beforeFilter();
    $this->requirePermission('Monitors', 'View');
  }

  /** The zones of the monitors the user may view; zones/index/<Field>:<value> filters them (master 33b4c40368). */
  public function index() {
    $conditions = \ZM\Api\Filter::conditions($this->route->named, $this->model);
    global $user;
    if ($user and $user->unviewableMonitorIds()) {
      $conditions[] = array('Zone.MonitorId' => $user->viewableMonitorIds());
    }
    $options = array('recursive' => -1, 'conditions' => $conditions);
    return array('zones' => $this->model->find('all', $options));
  }

  /** zones/forMonitor/<monitor id>; 404 for a deleted monitor (master a6a3a0bb1c). */
  public function forMonitor($id = null) {
    $this->requireLiveMonitor($id);
    $this->requireMonitorView($id);
    return array('zones' => $this->model->find('all', array('conditions' => array('MonitorId' => $id), 'recursive' => -1)));
  }

  public function view($id = null) {
    $zone = $this->model->find('first', array('conditions' => array('Zone.Id' => $id), 'recursive' => -1));
    if (!$zone) throw new NotFoundException('Invalid zone');
    $monitor = new \ZM\Monitor($zone['Zone']['MonitorId']);
    if (!$monitor->canView()) throw new UnauthorizedException('Insufficient Privileges');
    return array('zone' => $zone);
  }

  /**
   * {"message": "Saved", "zone": the saved zone}; the monitor's zmc restarts to take
   * it on, unless it is a WebSite or deleted (master 43cc08e198, 0b2eea0e72).
   * A failed save is a 400 {"message": the errors by field, "zone": false}.
   */
  public function add() {
    if (!$this->request->is('POST')) throw new BadRequestException('Invalid method. Should be post');
    $this->requirePermission('Monitors', 'Edit');
    $monitorId = $this->requestMonitorId();
    if ($monitorId === null) throw new BadRequestException('MonitorId is required');
    $this->requireMonitorEdit($monitorId);
    $this->requireLiveMonitor($monitorId);
    $zone = $this->model->save($this->withoutId($this->request->data));
    if (!$zone) {
      return Response::data(array('message' => $this->model->validationErrors ? $this->model->validationErrors : 'Error: ',
        'zone' => false), $this->request->format, 400);
    }
    $this->zmcControl($zone['Zone']['MonitorId'], 'restart');
    return array('message' => 'Saved', 'zone' => $zone);
  }

  /**
   * {"message": "The zone has been saved."}; the monitor's zmc reloads its zones,
   * and so does the zmc of the monitor the zone moved to (master a6a0cb33f4,
   * 0b2eea0e72). A failed save is a 400 {"message": "Error", "errors": {field:
   * [errors]}}, a request that isn't a POST or PUT a 400.
   */
  public function edit($id = null) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid zone');
    $this->requirePostOrPut();
    $this->requirePermission('Monitors', 'Edit');
    $oldMonitorId = $this->zoneMonitorId($id);
    $this->requireMonitorEdit($oldMonitorId);
    $monitorId = $this->requestMonitorId();
    if ($monitorId !== null) $this->requireMonitorEdit($monitorId);
    if ($this->model->save($this->withoutId($this->request->data), $id)) {
      $this->zmcControl($oldMonitorId, 'reload');
      if ($monitorId !== null and $monitorId != $oldMonitorId) $this->zmcControl($monitorId, 'reload');
      return array('message' => 'The zone has been saved.');
    }
    // master: "Error " and a print_r() of the errors; kept as data here (docs/compatibility.md).
    return Response::data(array('message' => 'Error', 'errors' => $this->model->validationErrors), $this->request->format, 400);
  }

  /** {"message": "Deleted"}; the monitor's zmc restarts without the zone (master a6a0cb33f4, 0b2eea0e72). */
  public function delete($id = null) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid zone');
    $this->allowMethod('POST', 'DELETE');
    $this->requirePermission('Monitors', 'Edit');
    $monitorId = $this->zoneMonitorId($id);
    $this->requireMonitorEdit($monitorId);
    if (!$this->model->delete($id)) throw new InternalErrorException('The zone could not be deleted.');
    $this->zmcControl($monitorId, 'restart');
    return $this->deletedAnswer();
  }


  /**
   * The request's MonitorId, or null. A list or object would be checked as a
   * made-up monitor's row and saved as the zone's MonitorId (master 73f02ce2e1).
   * @throws BadRequestException unless it is a plain value
   */
  private function requestMonitorId() {
    $monitorId = $this->requestField('Zone', 'MonitorId');
    if ($monitorId !== null and !is_scalar($monitorId)) throw new BadRequestException('MonitorId must be a number');
    return $monitorId;
  }

  /**
   * zmc <mode> for monitor $monitorId through ZM\Monitor (on its own server in a
   * multi-server setup); nothing for a WebSite, which has no zmc, or a deleted
   * monitor (master 43cc08e198, 0b2eea0e72).
   */
  private function zmcControl($monitorId, $mode) {
    $monitor = new \ZM\Monitor($monitorId);
    if ($monitor->Id() and $monitor->Type() != 'WebSite' and !$monitor->Deleted()) $monitor->zmcControl($mode);
  }

  /** @throws NotFoundException for no such monitor or a deleted one (master a6a3a0bb1c) */
  private function requireLiveMonitor($id) {
    $monitor = new \ZM\Monitor($id);
    if (!$monitor->Id() or $monitor->Deleted()) throw new NotFoundException('Invalid monitor');
  }

  private function zoneMonitorId($id) {
    $zone = $this->model->find('first', array('conditions' => array('Zone.Id' => $id), 'recursive' => -1));
    return $zone['Zone']['MonitorId'];
  }

  /** The data without the zone's Id, so a request can't name another zone. */
  private function withoutId(array $data) {
    if (isset($data['Zone']) and is_array($data['Zone'])) unset($data['Zone']['Id']);
    unset($data['Id']);
    return $data;
  }
}
