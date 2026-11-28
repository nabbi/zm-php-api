<?php
namespace ZM\Api\Controller;

use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\InternalErrorException;
use ZM\Api\Http\NotFoundException;
use ZM\Api\Model\Snapshot;

/**
 * /snapshots: named sets of events. Needs Snapshots=View; changes need
 * Snapshots=Edit, and a snapshot can only include events the user may view.
 * Events on monitors the user may not view are left out of every answer.
 * Events are added with Snapshot[EventIds]=1,2 or Event[]=1&Event[]=2.
 */
class SnapshotsController extends Controller {
  /** @var Snapshot */
  private $model;

  public function __construct($request, $route) {
    parent::__construct($request, $route);
    $this->model = new Snapshot();
  }

  public function beforeFilter() {
    parent::beforeFilter();
    $this->requirePermission('Snapshots', 'View');
  }

  /** Each snapshot with its events (all their fields). Name:value filters. */
  public function index() {
    $snapshots = $this->model->find('all', array(
      'conditions' => \ZM\Api\Filter::conditions($this->route->named, $this->model),
      'recursive' => 1,
    ));
    return array('snapshots' => array_map(array($this, 'filterContainedEvents'), $snapshots));
  }

  /** snapshots/associations: each snapshot with its events' Id, Name and MonitorId. */
  public function associations() {
    $snapshots = $this->model->find('all', array('recursive' => -1,
      'contain' => array('Event' => array('Id', 'Name', 'MonitorId'))));
    return array('snapshots' => array_map(array($this, 'filterContainedEvents'), $snapshots));
  }

  public function view($id = null) {
    $this->requireExists($id);
    $snapshot = $this->model->find('first', array('conditions' => array('Snapshot.Id' => $id), 'recursive' => 1));
    return array('snapshot' => $this->filterContainedEvents($snapshot));
  }

  /**
   * {"message": "Saved", "id"}, or 400 {"message": the errors by field, "id": null}.
   * With MonitorIds (Snapshot[MonitorIds] or bare; a list or comma separated),
   * a snapshot of those monitors, as the web snapshot action takes one (master
   * c0e12c3ba2): an alarm forced on each, the events they record linked and
   * archived. Each monitor must exist and be editable by the user.
   */
  public function add() {
    $this->requirePost();
    $this->requirePermission('Snapshots', 'Edit');
    $monitorIds = $this->requestField('Snapshot', 'MonitorIds');
    if ($monitorIds !== null) return $this->addFromMonitors($monitorIds);
    $eventIds = $this->requestAssociatedIds('Snapshot', 'EventIds', 'Event');
    if ($eventIds) $this->requireEventsView($eventIds);
    if (!$this->model->save($this->withEvents($this->request->data, $eventIds))) {
      \ZM\Error('Failed to save Snapshot');
      return $this->saveFailed($this->model->validationErrors);
    }
    return $this->savedAnswer($this->model->id);
  }

  /** {"message": "Saved", "snapshot": the snapshot as stored}; 400 with the errors by field. */
  public function edit($id = null) {
    $this->requireExists($id);
    $this->allowMethod('POST', 'PUT');
    $this->requirePermission('Snapshots', 'Edit');
    $eventIds = $this->requestAssociatedIds('Snapshot', 'EventIds', 'Event');
    if ($eventIds !== null) $this->requireEventLinkChanges('Snapshots_Events', 'SnapshotId', $id, $eventIds);
    $saved = $this->model->save($this->withEvents($this->request->data, $eventIds), $id);
    $row = $this->model->find('first', array('conditions' => array('Snapshot.Id' => $id), 'recursive' => -1));
    if ($saved === false) return $this->saveFailed($this->model->validationErrors, array('snapshot' => $row));
    return array('message' => 'Saved', 'snapshot' => $row);
  }

  public function delete($id = null) {
    $this->requireExists($id);
    $this->allowMethod('POST', 'DELETE');
    $this->requirePermission('Snapshots', 'Edit');
    if (!$this->model->delete($id)) throw new InternalErrorException('The snapshot could not be deleted.');
    return $this->deletedAnswer();
  }

  /**
   * A snapshot of the monitors $monitorIds by ZoneMinder's
   * create_snapshot_from_monitors(), once every id is a monitor the user may
   * edit (that function skips the others; here they refuse the request).
   * 400 {"message": "Error", "id": null} when it made none (master answers that
   * with a 200).
   */
  private function addFromMonitors($monitorIds) {
    // 1.38: no includes/SnapshotCreate.php; its API had no MonitorIds.
    if (!\ZM\Api\Compat::snapshotsFromMonitors()) throw new NotFoundException('Snapshots from monitors are not supported by this ZoneMinder');
    if (is_string($monitorIds)) $monitorIds = (trim($monitorIds) === '') ? array() : explode(',', $monitorIds);
    if (!is_array($monitorIds)) $monitorIds = array($monitorIds);
    if (!count($monitorIds)) throw new BadRequestException('MonitorIds is required');
    $ids = array();
    foreach ($monitorIds as $id) {
      if (!(is_int($id) or (is_string($id) and ctype_digit(trim($id)))) or (int)$id <= 0) {
        throw new BadRequestException('MonitorIds must be monitor ids');
      }
      $ids[] = (int)$id;
    }
    $ids = array_values(array_unique($ids));
    foreach ($ids as $id) $this->requireMonitorEdit($id);
    $snapshotId = \ZM\create_snapshot_from_monitors($ids);
    if (!$snapshotId) {
      \ZM\Error('Failed to create Snapshot from monitors');
      return $this->saveFailed(array());
    }
    return $this->savedAnswer($snapshotId);
  }

  private function requireExists($id) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid snapshot');
  }


  private function withEvents(array $data, $eventIds) {
    $snapshot = (isset($data['Snapshot']) and is_array($data['Snapshot'])) ? $data['Snapshot'] : array_filter($data, 'is_scalar');
    unset($snapshot['EventIds'], $snapshot['Id']);
    $out = array('Snapshot' => $snapshot);
    if ($eventIds !== null) $out['Event'] = $eventIds;
    return $out;
  }
}
