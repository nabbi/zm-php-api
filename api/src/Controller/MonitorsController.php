<?php
namespace ZM\Api\Controller;

use ZM\Api\Compat;
use ZM\Api\Db\Db;
use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\InternalErrorException;
use ZM\Api\Http\NotFoundException;
use ZM\Api\Http\Response;
use ZM\Api\Http\UnauthorizedException;
use ZM\Api\Model\Monitor;

/**
 * /monitors: monitors, and their daemons and alarms.
 *
 * Each monitor is visible only to users who may view it (Monitors permission and
 * the per-monitor and group ACLs); changes need edit rights on it. Creating
 * needs System=Edit or Monitors=Create, deleting System=Edit. Deleting
 * soft-deletes, as the console does: the row stays with Deleted=1, events kept.
 */
class MonitorsController extends Controller {
  /** Daemons and commands monitors/daemonControl accepts. */
  const DAEMONS = array('zmc', 'zma', 'zmfilter.pl', 'zmaudit.pl', 'zmtrigger.pl', 'zmwatch.pl', 'zmupdate.pl',
    'zmtrack.pl', 'zmcontrol.pl', 'zmstats.pl', 'zmeventnotification.pl');
  const COMMANDS = array('start', 'stop', 'restart', 'reload', 'status', 'check', 'logrot');

  /** @var Monitor */
  private $model;

  public function __construct($request, $route) {
    parent::__construct($request, $route);
    $this->model = new Monitor();
    require_once __DIR__.'/../../../includes/Monitor.php';
  }

  /**
   * The monitors the user may view, each with Manufacturer, CameraModel,
   * Monitor_Status and Event_Summary. Name:value filters, including
   * GroupId:<id> for the members of a group, as named arguments or, without
   * any, query parameters (monitors.json?Enabled=1; master 764ecbdf0d).
   * Deleted monitors are left out unless a filter names Deleted (master
   * 42a2345a88). sort=<Monitors column>&direction=asc|desc order the list,
   * named or in the query string; any other sort or direction is a 400
   * (master 33b4c40368).
   */
  public function index() {
    $params = $this->filterParams();
    $conditions = \ZM\Api\Filter::conditions($params, $this->model, array('joined' => true, 'bare' => array('GroupId')));
    if (!$this->filtersOnDeleted($params)) $conditions[] = array('Monitor.Deleted' => 0);
    $options = array('conditions' => $conditions, 'recursive' => 0);
    $order = $this->indexOrder();
    if ($order) $options['order'] = $order;
    if ($this->filtersOnGroup($conditions)) {
      $options['joins'] = array(array('table' => 'Groups_Monitors',
        'conditions' => '`Groups_Monitors`.`MonitorId` = `Monitor`.`Id`'));
    }
    $allowed = array();
    $seen = array();
    foreach ($this->model->find('all', $options) as $m) {
      // A monitor in several of the groups filtered on comes once per group.
      if (isset($seen[$m['Monitor']['Id']])) continue;
      $seen[$m['Monitor']['Id']] = true;
      $monitor = new \ZM\Monitor($m['Monitor']);
      if ($monitor->canView()) $allowed[] = $m;
    }
    return array('monitors' => $allowed);
  }

  public function view($id = null) {
    // No row is no such monitor (the exists() check, in the same statement).
    $row = ($id === null or $id === '' or is_array($id)) ? array()
      : $this->model->find('first', array('conditions' => array('Monitor.Id' => $id), 'recursive' => 0));
    if (!$row) throw new NotFoundException('Invalid monitor');
    $monitor = new \ZM\Monitor($row['Monitor']);
    if (!$monitor->canView()) throw new UnauthorizedException('Insufficient Privileges');
    if ($monitor->JanusEnabled()) $row['Monitor']['Janus_Pin'] = $monitor->Janus_Pin();
    return array('monitor' => $row);
  }

  /**
   * {"message": "Saved", "id"}, or 400 {"message": the validation errors by field, "id": null}.
   * The new monitor gets the "All" zone (master d949f57f6f), and unless it doesn't
   * capture, is a WebSite or is deleted, its zmc starts through ZM\Monitor, on the
   * monitor's own server in a multi-server setup (master 22ab6b65e5), and so does
   * its zmtrack.pl if it tracks motion (master 0eb2ac139f).
   */
  public function add() {
    $this->requirePost();
    global $user;
    if ($user and $user->System() != 'Edit' and $user->Monitors() != 'Create') {
      throw new UnauthorizedException('Insufficient privileges');
    }
    // A new monitor's command fields start empty, so any value is a change.
    if (count((new \ZM\Monitor())->commandFieldChangesNotAllowed($this->commandFields()))) {
      throw new UnauthorizedException('Setting the event commands requires System edit permission');
    }
    $this->model->id = null;
    if (!$this->model->save($this->withoutId($this->request->data))) {
      return $this->saveFailed($this->model->validationErrors);
    }
    $id = $this->model->id;
    // 1.38: zones are in pixels and its API added none (Compat::zonesArePercent()).
    if (Compat::zonesArePercent()) $this->addAllZone($id);
    $saved = new \ZM\Monitor($this->fullRow($id));
    if ($saved->Capturing() != 'None' and $saved->Type() != 'WebSite' and !$saved->Deleted()) {
      $saved->zmcControl('start');
      // 1.38: no ZM\Monitor::zmtrackControl(); its API left zmtrack.pl alone.
      if (Compat::monitorControlsZmtrack()) $saved->zmtrackControl('start');
    }
    return $this->savedAnswer($id);
  }

  /**
   * {"message": "Saved"}. The daemons restart as the console's save restarts them
   * (includes/actions/monitor.php): zmc and, for a controllable monitor, the
   * control server zmcontrol.pl, which otherwise keeps the ControlAddress,
   * ControlDevice and Control it read when it started. Stopped with the old row,
   * started with the saved one unless the monitor doesn't capture, is a WebSite
   * or is deleted, with zmtrack.pl if it tracks motion (master 0eb2ac139f).
   * ZM\Monitor sends the commands to the monitor's own server in a multi-server
   * setup. (ZoneMinder 25dba3267 for CakePHP.) A new Width or Height moves the
   * zones as the console's save does (resizeZones(), master f04da0ea71). A failed save is a
   * 400 {"message": "Error", "errors": {field: [errors]}}; a request that isn't
   * a POST or PUT a 400.
   */
  public function edit($id = null) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid monitor');
    $old = $this->fullRow($id);
    $monitor = new \ZM\Monitor($old);
    if (!$monitor->canEdit()) throw new UnauthorizedException('Insufficient Privileges');
    if (count($monitor->commandFieldChangesNotAllowed($this->commandFields()))) {
      throw new UnauthorizedException('Changing the event commands requires System edit permission');
    }
    $this->requirePostOrPut();
    if (!$this->model->save($this->withoutId($this->request->data), $id)) {
      // master: "Error " and a print_r() of the errors; kept as data here (docs/compatibility.md).
      return Response::data(array('message' => 'Error', 'errors' => $this->model->validationErrors), $this->request->format, 400);
    }
    if ($monitor->Type() != 'WebSite') {
      $monitor->zmcControl('stop');
      if ($monitor->Controllable()) $monitor->sendControlCommand('stop');
    }
    $savedRow = $this->fullRow($id);
    // 1.38: zones are in pixels; its console rescales them, its API didn't (Compat::zonesArePercent()).
    if (Compat::zonesArePercent()) $this->resizeZones($id, $old, $savedRow);
    $saved = new \ZM\Monitor($savedRow);
    if ($saved->Capturing() != 'None' and $saved->Type() != 'WebSite' and !$saved->Deleted()) {
      $saved->zmcControl('start');
      if ($saved->Controllable()) $saved->sendControlCommand('start');
      // 1.38: no ZM\Monitor::zmtrackControl(); its API left zmtrack.pl alone.
      if (Compat::monitorControlsZmtrack()) $saved->zmtrackControl('start');
    }
    return array('message' => 'Saved');
  }

  /** Soft delete, as the console does: zmc and zmcontrol stop, Deleted=1, events stay. {"message": "Deleted"}, 500 if it failed. */
  public function delete($id = null) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid monitor');
    global $user;
    if ($user and $user->System() != 'Edit') throw new UnauthorizedException('Insufficient privileges');
    $this->allowMethod('POST', 'DELETE');
    $monitor = new \ZM\Monitor($id);
    // Already deleted: the row stays for an undelete, with its zones, but there is
    // nothing left to delete (master 2922c1bee3).
    if ($monitor->Deleted()) throw new NotFoundException('Invalid monitor');
    if (!$monitor->delete()) throw new InternalErrorException('The monitor could not be deleted.');
    return $this->deletedAnswer();
  }

  /** monitors/sourceTypes: the values of Monitors.Type. */
  public function sourceTypes() {
    $column = Db::rows("SHOW COLUMNS FROM `Monitors` LIKE 'Type'");
    preg_match('/^enum\((.*)\)$/', $column[0]['Type'], $m);
    return array('sourceTypes' => array_map(function ($v) { return trim($v, "'"); }, explode(',', $m[1])));
  }

  /**
   * monitors/alarm/id:<id>/command:<on|off|disable|status>: force, cancel or
   * disable an alarm, or report the alarm state, through zmu. status needs view
   * rights on the monitor, the rest edit rights. on takes an optional cause
   * (query or body), recorded on the event where zmu supports it.
   */
  public function alarm() {
    $id = $this->named('id');
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid monitor');
    // A deleted monitor has no alarms to change (master 99a6d95957).
    if ((new \ZM\Monitor($id))->Deleted()) throw new NotFoundException('Invalid monitor');
    $commands = array('on' => array('-a', '-v'), 'off' => array('-c', '-v'), 'disable' => array('-n', '-v'),
      'status' => array('-s', '')); // -v gives wrong output with -s
    $cmd = strtolower((string)$this->named('command'));
    if (!isset($commands[$cmd])) throw new BadRequestException('Invalid command');
    list($q, $verbose) = $commands[$cmd];
    // zmu only checks that the user can see the monitor, so changing alarm state is checked here.
    $monitor = new \ZM\Monitor($id);
    if (!(($cmd == 'status') ? $monitor->canView() : $monitor->canEdit())) {
      throw new UnauthorizedException('Insufficient Privileges');
    }
    if ($cmd != 'status') \ZM\Api\Auth::requireExplicitForGet($this->request);
    // A cause for the event in place of "Forced Web".
    // 1.38: zmu without --cause; the cause is dropped, as before.
    if ($cmd == 'on') {
      $cause = self::alarmCause($this->request->input('cause'));
      if ($cause !== '' && \ZM\Api\Compat::zmuTakesCause()) $q .= ' --cause '.escapeshellarg($cause);
    }
    $command = ZM_PATH_BIN.'/zmu'.($verbose ? " $verbose" : '').' -m'.escapeshellarg($id)." $q";
    $password = $this->request->input('pass') ?: $this->request->input('password'); // used only without a token secret
    $status = exec($command.\ZM\Api\Auth::zmuCredentials(is_string($password) ? $password : null), $output, $rc);
    // Logged without the credentials.
    \ZM\Debug("Command: $command output: ".implode(PHP_EOL, $output)." rc: $rc");
    if ($rc) return array('status' => 'false', 'code' => $rc, 'error' => implode(PHP_EOL, $output));
    // Since 1.36.16 zmu reports states one higher; clients expect the old numbers.
    if ($cmd == 'status') return array('status' => intval($status) - 1, 'output' => intval($output[0]) - 1);
    return array('status' => $status, 'output' => implode(PHP_EOL, $output));
  }

  /**
   * The cause given to alarm on, as zmu records it: letters, digits, spaces
   * and plain punctuation only, at most 31 bytes (the size of the shared
   * trigger_cause field), cut on a character boundary. The cause is stored as
   * the event's Cause and in its Notes, so it is kept to plain text: markup,
   * quotes, backslashes and control characters are dropped. '' when nothing
   * usable is left, which keeps the default "Forced Web". Same rule as ZoneMinder's
   * MonitorsController::alarmCause().
   */
  private static function alarmCause($cause) {
    if (!is_string($cause)) return '';
    // Fails (null) on invalid UTF-8
    $cause = preg_replace('/[^\p{L}\p{M}\p{N} _.,:;!?()\[\]\/+#@%=-]+/u', '', $cause);
    if ($cause === null) return '';
    $cause = trim(preg_replace('/ {2,}/', ' ', $cause));
    $cut = '';
    foreach (preg_split('//u', $cause, -1, PREG_SPLIT_NO_EMPTY) as $char) {
      if (strlen($cut) + strlen($char) > 31) break;
      $cut .= $char;
    }
    return rtrim($cut);
  }

  /**
   * monitors/daemonStatus/id:<id>/daemon:<name>: whether zmdc.pl reports the
   * daemon running for this monitor: {"status": bool, "statustext": zmdc's answer}.
   * Running is zmdc saying "running since" or "pending at"; no answer means zmdc
   * is down (master 27e0da25f4). A monitor on another server is not asked about
   * here: {"status": false, "statustext": "Monitor is assigned to a different
   * server"} (master 51c9a58479).
   */
  public function daemonStatus() {
    $id = $this->named('id');
    $daemon = $this->named('daemon');
    $this->monitorFor($id, false);
    if (preg_match('/^[a-z]+$/i', (string)$daemon) !== 1) throw new BadRequestException('Invalid command');
    $monitor = $this->daemonRow($id);
    if ($monitor['Capturing'] == 'None') {
      return array('status' => false, 'statustext' => 'Monitor capturing is set to None');
    }
    if (defined('ZM_SERVER_ID') and ($monitor['ServerId'] != ZM_SERVER_ID)) {
      return array('status' => false, 'statustext' => 'Monitor is assigned to a different server');
    }
    $args = ($monitor['Type'] == 'Local') ? '-d '.escapeshellarg($monitor['Device']) : '-m '.escapeshellarg($monitor['Id']);
    $command = escapeshellarg(ZM_PATH_BIN.'/zmdc.pl').' status '.escapeshellarg($daemon).' '.$args;
    $status = exec($command);
    \ZM\Debug("Command: $command output: $status");
    return array('status' => preg_match('/ (running since|pending at) /', $status) === 1, 'statustext' => $status);
  }

  /**
   * monitors/daemonControl/<id>/<command>[/<daemon>]: zmdc.pl <command> for the
   * monitor's zmc (or <daemon>). Needs edit rights on the monitor. {"status": "ok",
   * "statustext": zmdc's answer}, or {"status": "error", "statustext": why} when
   * the command did not run (Capturing None, another server) or zmdc.pl failed
   * (master af5821e04a).
   */
  public function daemonControl($id, $command, $daemon = null) {
    if ($daemon !== null and !in_array($daemon, self::DAEMONS, true)) throw new BadRequestException('Invalid daemon');
    if (!in_array($command, self::COMMANDS, true)) throw new BadRequestException('Invalid command');
    $this->monitorFor($id, true);
    if ($command != 'status' and $command != 'check') \ZM\Api\Auth::requireExplicitForGet($this->request);
    $text = Monitor::daemonControl($this->daemonRow($id), $command, $daemon, $error);
    if ($text === false) {
      if (!is_string($error) or $error === '') $error = 'Failed to '.$command.' '.($daemon ? $daemon : 'zmc');
      return array('status' => 'error', 'statustext' => $error);
    }
    return array('status' => 'ok', 'statustext' => $text);
  }

  // ------------------------------------------------------------------ helpers

  /**
   * @throws NotFoundException|UnauthorizedException unless monitor $id exists, isn't
   * deleted (master 99a6d95957) and the user may view (or edit) it
   */
  private function monitorFor($id, $forEdit) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid monitor');
    $row = $this->model->find('first', array('conditions' => array('Monitor.Id' => $id), 'recursive' => -1));
    if (!empty($row['Monitor']['Deleted'])) throw new NotFoundException('Invalid monitor');
    $monitor = new \ZM\Monitor($row['Monitor']);
    if ($forEdit ? !$monitor->canEdit() : !$monitor->canView()) throw new UnauthorizedException('Insufficient Privileges');
  }

  /** The monitor's whole Monitors row, read now (not from ZM\Monitor's object cache). */
  private function fullRow($id) {
    $row = $this->model->find('first', array('conditions' => array('Monitor.Id' => $id), 'recursive' => -1));
    return $row['Monitor'];
  }

  /**
   * A new monitor's "All" zone, the whole picture in percent, as master's API adds
   * it (d949f57f6f). The fractions go as strings: ZM_Object::set() logs an
   * "Unknown type" error for each float (and stores it all the same).
   */
  private function addAllZone($id) {
    require_once __DIR__.'/../../../includes/Zone.php';
    $zone = new \ZM\Zone();
    $saved = $zone->save(array('MonitorId' => $id, 'Name' => 'All', 'Units' => 'Percent',
      'Coords' => '0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00', 'Area' => 10000,
      'MinAlarmPixels' => '0.05', 'MaxAlarmPixels' => 75, 'MinFilterPixels' => '0.05', 'MaxFilterPixels' => 75,
      'MinBlobPixels' => '0.05'));
    if (!$saved) \ZM\Error("Error adding the All zone to monitor $id: ".$zone->get_last_error());
  }

  /**
   * Keep a monitor's zones on the same part of the picture when its Width or
   * Height change, as the console's save does (includes/actions/monitor.php):
   * swap x and y when the size is rotated, rescale the pixel thresholds of a zone
   * that is not in percent, and turn a legacy pixel zone (integer coordinates,
   * which zmc reads as pixels of the old size) into percent. Master f04da0ea71.
   */
  private function resizeZones($id, array $old, array $new) {
    $oldW = intval($old['Width']);
    $oldH = intval($old['Height']);
    $newW = intval($new['Width']);
    $newH = intval($new['Height']);
    if (($oldW == $newW and $oldH == $newH) or $oldW <= 0 or $oldH <= 0 or $newW <= 0 or $newH <= 0) return;
    require_once __DIR__.'/../../../includes/functions.php';
    require_once __DIR__.'/../../../includes/Zone.php';

    $fields = array('MinAlarmPixels', 'MaxAlarmPixels', 'MinFilterPixels', 'MaxFilterPixels', 'MinBlobPixels', 'MaxBlobPixels');
    $rotated = ($newW == $oldH and $newH == $oldW);
    $oldA = $oldW * $oldH;
    $newA = $newW * $newH;
    foreach (\ZM\Zone::find(array('MonitorId' => $id)) as $zone) {
      $row = array('Coords' => $zone->Coords(), 'Units' => $zone->Units());
      foreach ($fields as $field) $row[$field] = $zone->$field();
      $current = array_merge($row, array('Area' => $zone->Area()));
      $points = coordsToPoints($row['Coords']);
      if (!$points or count($points) < 3) continue;

      $changes = array();
      $legacyPixels = strpos($row['Coords'], '.') === false;
      if ($legacyPixels) {
        convertPixelPointsToPercent($points, $oldW, $oldH, true);
        convertZoneThresholdsToPercent($row, getPolyArea($points) / 10000.0 * $oldA, true);
        foreach ($fields as $field) $changes[$field] = $row[$field];
        $changes['Units'] = 'Percent';
      } else if (!$rotated and $row['Units'] != 'Percent') {
        foreach ($fields as $field) {
          if ($row[$field] === null) continue;
          $changes[$field] = intval(round(($row[$field] * $newA) / $oldA));
        }
      }
      if ($rotated) {
        foreach ($points as &$point) {
          $x = $point['x'];
          $point['x'] = $point['y'];
          $point['y'] = $x;
        }
        unset($point);
      }
      if ($legacyPixels or $rotated) {
        $changes['Coords'] = pointsToCoords($points);
        $changes['Area'] = getPolyArea($points);
      }
      $changes = array_diff_assoc($changes, $current);
      // Floats as strings, as addAllZone() gives them, so ZM_Object::set() logs no error.
      $changes = array_map(function ($v) { return is_float($v) ? (string)$v : $v; }, $changes);
      if (count($changes)) $zone->save($changes);
    }
  }

  /** The columns daemonControl() and the restart decision need. */
  private function daemonRow($id) {
    $fields = array('Id', 'Type', 'Capturing', 'Device', 'ServerId');
    $row = $this->model->find('first', array('fields' => $fields, 'conditions' => array('Monitor.Id' => $id), 'recursive' => -1));
    return $row['Monitor'];
  }

  /** Whether a named filter is on Deleted (Deleted:1, Monitor.Deleted >=:0, ...), as master tests it. */
  /**
   * index's filters: the named arguments, or without any, the query string
   * without credentials and transport keys, and without keys that can't be a
   * field (a client's _=<time> cache buster), as master.
   */
  private function filterParams() {
    if (count($this->route->named)) return $this->route->named;
    $params = $this->request->query;
    foreach (array('token', 'auth', 'user', 'pass', 'username', 'password', 'stateful', 'url', 'ext') as $key) unset($params[$key]);
    foreach (array_keys($params) as $key) {
      if (!preg_match('/^[A-Za-z]/', (string)$key)) unset($params[$key]);
    }
    return $params;
  }

  /**
   * index's ORDER BY from sort and direction (named, else the query string), or null.
   * @throws BadRequestException for a sort that is no Monitors column, a direction not asc or desc
   */
  private function indexOrder() {
    $named = $this->route->named;
    $sort = isset($named['sort']) ? $named['sort'] : $this->request->query('sort');
    if ($sort === null) return null;
    $direction = isset($named['direction']) ? $named['direction'] : $this->request->query('direction');
    if (!is_string($sort) or !in_array($sort, $this->model->columns(), true)) throw new BadRequestException('Unknown sort field');
    if ($direction === null) $direction = 'asc';
    if (!is_string($direction) or !in_array(strtolower($direction), array('asc', 'desc'), true)) {
      throw new BadRequestException('direction must be asc or desc');
    }
    return array('Monitor.'.$sort => strtolower($direction));
  }

  private function filtersOnDeleted(array $params) {
    foreach (array_keys($params) as $attribute) {
      if (preg_match('/^(Monitor\.)?Deleted\b/i', trim($attribute))) return true;
    }
    return false;
  }

  private function filtersOnGroup(array $conditions) {
    foreach ($conditions as $key => $value) {
      if (strpos((string)$key, 'GroupId') !== false) return true;
      if (is_array($value)) {
        foreach ($value as $subKey => $v) {
          if (strpos((string)$subKey, 'GroupId') !== false) return true;
        }
      }
    }
    return false;
  }

  /**
   * The EventStartCommand / EventEndCommand values the request supplies. zmc runs
   * them as the ZoneMinder user, so changing one needs System=Edit, not only edit
   * on the monitor (Monitor::commandFieldChangesNotAllowed(), GHSA-vcrj-35c6-g97c).
   */
  private function commandFields() {
    $data = $this->request->data;
    if (isset($data['Monitor']) and is_array($data['Monitor'])) $data = $data['Monitor'];
    return array_intersect_key($data, array_flip(\ZM\Monitor::$commandFields));
  }

  private function withoutId(array $data) {
    if (isset($data['Monitor']) and is_array($data['Monitor'])) unset($data['Monitor']['Id']);
    unset($data['Id']);
    return $data;
  }
}
