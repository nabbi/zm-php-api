<?php
namespace ZM\Api\Controller;

use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\MethodNotAllowedException;
use ZM\Api\Http\Response;

/**
 * /controls: PTZ control definitions, read-only. They are edited under Options,
 * but a PTZ client builds its command from the monitor's control definition and
 * the web UI lets anyone who can control a monitor read it, so reading them
 * needs System=View or Control=View, as on master. The table holds only the
 * protocol and its capabilities; the camera's address is the monitor's.
 *
 * controls/command/<monitor id>, also monitors/<id>/control (POST): sends a PTZ
 * command to a controllable monitor, as web/ajax/control.php does (master
 * 2649b3cf4d). Needs Control=View and a monitor the user may view; saving a
 * preset (presetSet) needs Control=Edit.
 */
class ControlsController extends ReadController {
  const MODEL = \ZM\Api\Model\Control::class;
  const PLURAL = 'controls';
  const SINGULAR = 'control';
  const NOT_FOUND = 'Invalid control';
  const VIEW_RECURSIVE = -1;

  /** The request parameters web/ajax/control.php passes to buildControlCommand(). */
  const COMMAND_PARAMETERS = array('control', 'xge', 'yge', 'x', 'y', 'scale', 'preset', 'newLabel');
  /** Each numeric parameter's form; newLabel is stored as text, bound. */
  const NUMBER_PARAMETERS = array(
    'xge' => '/^-?\d{1,3}(\.\d{1,4})?$/', 'yge' => '/^-?\d{1,3}(\.\d{1,4})?$/',
    'x' => '/^\d{1,6}$/', 'y' => '/^\d{1,6}$/', 'scale' => '/^[1-9]\d{0,4}$/', 'preset' => '/^\d{1,4}$/',
  );
  /** The commands that carry a number in their name (presetGoto3), as buildControlCommand() reads them. */
  const NUMBERED_COMMANDS = array('presetGoto', 'audioPlay');
  /** The commands buildControlCommand() turns map coordinates into. */
  const MAP_COMMANDS = array('moveMap', 'movePseudoMap', 'moveConMap');

  public function beforeFilter() {
    parent::beforeFilter();
    if (strcasecmp($this->route->action, 'command') === 0) {
      // Driving a camera is Control, not System.
      $this->requirePermission('Control', 'View');
      return;
    }
    if (!$this->hasPermission('System', 'View')) $this->requirePermission('Control', 'View');
  }

  /**
   * Sends one PTZ command to monitor $id: {"message": "Success"}, or 400
   * {"message": "Failed"} when it couldn't be sent. The command and its
   * parameters come from the body (Control[...] or bare) or the query string;
   * the command must be one the monitor's control offers (Control::commands())
   * and ZoneMinder's buildControlCommand() builds it.
   */
  public function command($id = null) {
    if (!$this->request->is('POST')) throw new MethodNotAllowedException('Invalid method. Should be post');
    if ($id === null or !is_scalar($id) or !ctype_digit((string)$id)) throw new BadRequestException('Invalid monitor id');
    require_once __DIR__.'/../../../includes/functions.php';
    require_once __DIR__.'/../../../includes/control_functions.php';
    $monitor = $this->requireMonitorView((int)$id);
    if (!$monitor->Controllable()) throw new BadRequestException('Monitor is not controllable');

    $params = array();
    foreach (self::COMMAND_PARAMETERS as $name) {
      $value = $this->commandParameter($name);
      if ($value === null) continue;
      if (isset(self::NUMBER_PARAMETERS[$name]) and !preg_match(self::NUMBER_PARAMETERS[$name], $value)) {
        throw new BadRequestException("Invalid $name");
      }
      $params[$name] = $value;
    }
    $control = isset($params['control']) ? $params['control'] : '';
    if (!$this->commandIsSupported($monitor, $control, $params)) throw new BadRequestException('Invalid control command');
    // buildControlCommand() saves a preset only with Control=Edit, but 1.38's
    // still sends presetSet, which overwrites the preset stored on the camera.
    if ($control === 'presetSet') {
      $this->requirePermission('Control', 'Edit');
      if (!isset($params['preset'])) throw new BadRequestException('preset is required');
      if (!isset($params['newLabel'])) $params['newLabel'] = '';
    }
    // deScale() of the map coordinates reads scale; 100 is 1x.
    if (isset($params['x']) and !isset($params['scale'])) $params['scale'] = (string)SCALE_BASE;

    // 1.38: its sendControlCommand() would hand a monitor another server records
    // to that server's daemonControl, as a path; master's refuses it. Refused
    // here on both, with master's answer.
    if (defined('ZM_SERVER_ID') and $monitor->ServerId() != ZM_SERVER_ID) {
      return Response::data(array('message' => 'Failed'), $this->request->format, 400);
    }

    // buildControlCommand() reads the request itself: hand it these parameters
    // and nothing else, then put the request back.
    $request = $_REQUEST;
    $_REQUEST = $params;
    try {
      $command = buildControlCommand($monitor);
      if (!$command) throw new BadRequestException('No command received');
      $sent = $monitor->sendControlCommand($command);
    } finally {
      $_REQUEST = $request;
    }
    if (!$sent) return Response::data(array('message' => 'Failed'), $this->request->format, 400);
    return array('message' => 'Success');
  }

  /** A scalar parameter from the body (Control[name] or bare) or the query string, as a string, or null. */
  private function commandParameter($name) {
    foreach (array($this->request->data, $this->request->query) as $source) {
      if (!is_array($source)) continue;
      if (isset($source['Control']) and is_array($source['Control']) and isset($source['Control'][$name])
          and is_scalar($source['Control'][$name])) {
        return (string)$source['Control'][$name];
      }
      if (isset($source[$name]) and is_scalar($source[$name])) return (string)$source[$name];
    }
    return null;
  }

  /**
   * Whether the monitor's control offers $control: one of Control::commands()
   * (the buttons the web UI draws), presetGoto<n> or audioPlay<n> when it offers
   * those, or a map command with x and y on a control that moves.
   */
  private function commandIsSupported(\ZM\Monitor $monitor, $control, array $params) {
    if (!is_string($control) or !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $control)) return false;
    $commands = array_filter($monitor->Control()->commands(), function ($c) { return is_string($c) and $c !== ''; });
    if (in_array($control, self::MAP_COMMANDS, true)) {
      return isset($params['x'], $params['y']) and !empty($commands['MoveRoot']);
    }
    if (preg_match('/^([A-Za-z]+)\d+$/', $control, $m)) {
      return in_array($m[1], self::NUMBERED_COMMANDS, true) and in_array($m[1], $commands, true);
    }
    return in_array($control, $commands, true);
  }
}
