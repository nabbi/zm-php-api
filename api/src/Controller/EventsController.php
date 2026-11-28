<?php
//
// ZoneMinder API: /events - recorded events.
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//

namespace ZM\Api\Controller;

use ZM\Api\Db\Db;
use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\InternalErrorException;
use ZM\Api\Http\NotFoundException;
use ZM\Api\Http\UnauthorizedException;
use ZM\Api\Model\Event;
use ZM\Api\Paginator;

/**
 * /events: recorded events. Needs Events=View, and an event is visible only to
 * users who may view its monitor; changes, archiving too (archive(),
 * archiveBulk()), need Events=Edit and edit rights on the event.
 */
class EventsController extends Controller {
  /** Query parameters that are never event filters (besides paging): credentials, a cache-buster. */
  const QUERY_NOT_FILTERS = array('auth', 'user', 'pass', 'username', 'password', 'stateful', 'token', '_');

  /**
   * The pagination block of an unpaged index: what clients have always
   * received there, but nextPage false, as there is none (master 50b900cb57).
   */
  const UNPAGED = array('prevPage' => false, 'nextPage' => false, 'paramType' => 'named', 'pageCount' => 1,
    'options' => array(), 'page' => 1);

  /** @var Event */
  private $model;

  public function __construct($request, $route) {
    parent::__construct($request, $route);
    $this->model = new Event();
    require_once __DIR__.'/../../../includes/Event.php';
  }

  public function beforeFilter() {
    parent::beforeFilter();
    $this->requirePermission('Events', 'View');
  }

  /**
   * The events the user may view: {"events": [...], "pagination": {...}}.
   *
   * Filters are named arguments (events/index/MonitorId:3/StartDateTime >=:...),
   * or, without any, query parameters (events?MonitorId=3). Besides the columns:
   *  - DateTime <op>:<time> matches events running at that time: with >=/>, events
   *    that had not ended by then; with </<=, events that had started by then.
   *  - GroupId[ <operator>]:<id>, the events of a group's monitors (each event
   *    then lists Group; master 0c6521b1b7).
   *  - TagId:<ids>, Tag:<name> or Tags:<name>, the events carrying those tags.
   *  - StartTime/EndTime are the old names of StartDateTime/EndDateTime.
   *
   * Paged with ?limit=&page= (20 a page by default, at most 100), each a positive
   * integer (else a 400); without either, all matching events. ?sort=&direction=
   * order the list, by Event.Id ascending without a sort (master ab5f1bca2d).
   */
  public function index() {
    foreach (array('limit', 'page') as $key) {
      $value = $this->request->query($key);
      if ($value !== null and (!is_string($value) or !preg_match('/^[0-9]+$/', $value) or (int)$value <= 0)) {
        throw new BadRequestException("$key must be a positive integer");
      }
    }
    list($conditions, $tagField, $tagValue) = $this->indexConditions();
    $settings = array('paramType' => 'querystring', 'recursive' => -1, 'joins' => array());
    if (!$this->request->query('sort')) $settings['order'] = array('Event.Id' => 'asc');
    $groupFilter = self::referencesGroup($conditions);
    if ($groupFilter) {
      $settings['joins'][] = array('table' => 'Groups_Monitors', 'type' => 'INNER',
        'conditions' => '`Groups_Monitors`.`MonitorId` = `Event`.`MonitorId`');
      // An event of a monitor in several matching groups is one event, also
      // to the page count.
      $settings['group'] = 'Event.Id';
    }
    if ($tagValue !== null) {
      $settings['joins'][] = array('table' => 'Events_Tags', 'type' => 'INNER', 'conditions' => '`Events_Tags`.`EventId` = `Event`.`Id`');
      $settings['joins'][] = array('table' => 'Tags', 'type' => 'INNER', 'conditions' => '`Tags`.`Id` = `Events_Tags`.`TagId`');
      $conditions[] = ($tagField === 'Id')
        ? array('Tags.Id' => array_map('intval', is_array($tagValue) ? $tagValue : explode(',', $tagValue)))
        : array('Tags.Name' => $tagValue);
      $settings['group'] = 'Event.Id';
    }
    $settings['conditions'] = array($conditions, $this->viewableMonitorCondition('Event.MonitorId'));

    if ($this->request->query('limit') or $this->request->query('page')) {
      $paginator = new Paginator($settings);
      list($events, $paging) = $paginator->paginate($this->model, $this->route->named, $this->request->query);
    } else {
      $options = $settings;
      $order = $this->requestOrder();
      if ($order) $options['order'] = $order;
      unset($options['paramType']);
      $events = $this->model->find('all', $options);
      $paging = self::UNPAGED;
    }

    $seen = array();
    $out = array();
    foreach ($events as $row) {
      // The group join gives an event once per group of its monitor that matched.
      if (isset($seen[$row['Event']['Id']])) continue;
      $seen[$row['Event']['Id']] = true;
      $event = new \ZM\Event($row['Event']);
      if ($event->MaxScoreFrameId() == null) {
        $row['Event']['MaxScoreFrameId'] = $this->maxScoreFrameId($row['Event']);
      }
      $row['Event']['FileSystemPath'] = $event->Path();
      if ($groupFilter) $row['Group'] = $this->monitorGroups($row['Event']['MonitorId']);
      $out[] = $row;
    }
    return array('events' => $out, 'pagination' => $paging);
  }

  /**
   * One event with its monitor, storage, frames (not with ?noframes=true), groups
   * and tags, and: Next/Prev (the neighbouring events), NextOfMonitor/PrevOfMonitor
   * (of the same monitor), fileExists, fileSize, FileSystemPath, MaxScoreFrameId
   * and AlarmFrameId.
   */
  public function view($id = null) {
    if ($id === null or $id === '' or is_array($id)) throw new NotFoundException('Invalid event');
    $monitors = $this->viewableMonitorCondition('Event.MonitorId');
    $options = array('recursive' => 1, 'conditions' => array(array('Event.Id' => $id), $monitors));
    // ?noframes=true: the frames aren't read, only the tags.
    $noFrames = ($this->request->query('noframes') == 'true');
    if ($noFrames) $options['contain'] = array('Tag' => true);
    $event = $this->model->find('first', $options);
    if (!$event) {
      // No such event, or the user may not view its monitor.
      if (!$this->model->exists($id)) throw new NotFoundException('Invalid event');
      throw new UnauthorizedException('Insufficient Privileges');
    }
    $tags = $event['Tag'];
    unset($event['Tag']);
    $event['Group'] = $this->monitorGroups($event['Event']['MonitorId']);
    $event['Tag'] = $tags;
    if (isset($event['Storage'])) $event['Storage'] = $this->storageWithoutSecrets($event['Storage']);

    $e = &$event['Event'];
    $near = $this->neighbors($id, $monitors, $e['MonitorId']);
    list($e['Next'], $e['Prev']) = array($near['Next'], $near['Prev']);
    $object = new \ZM\Event($e);
    $e['fileExists'] = $this->fileExists($object, $e);
    $e['fileSize'] = $this->fileSize($object, $e);
    $e['FileSystemPath'] = $object->Path();
    list($e['NextOfMonitor'], $e['PrevOfMonitor']) = array($near['NextOfMonitor'], $near['PrevOfMonitor']);
    $e['MaxScoreFrameId'] = $near['MaxScoreFrameId'] === null ? null : (int)$near['MaxScoreFrameId'];
    $e['AlarmFrameId'] = $near['AlarmFrameId'] === null ? null : (int)$near['AlarmFrameId'];
    return array('event' => $event);
  }

  /**
   * Event[MonitorId] and the other columns; needs view rights on the monitor.
   * {"message": "Saved", "id"}, or 400 {"message": the errors by field, "id": null}.
   */
  public function add() {
    $this->requirePermission('Events', 'Edit', 'Insufficient privileges');
    $this->requirePost();
    $monitorId = $this->requestField('Event', 'MonitorId');
    if ($monitorId === null) throw new BadRequestException('MonitorId is required');
    $this->requireMonitorView($monitorId);
    $this->model->id = null;
    if (!$this->model->save($this->withoutId($this->request->data))) {
      return $this->saveFailed($this->model->validationErrors);
    }
    return $this->savedAnswer($this->model->id);
  }

  /**
   * {"message": "Saved"}, or 400 {"message": the errors by field}. Moving an
   * event to another monitor needs view rights on it.
   */
  public function edit($id = null) {
    $this->requirePermission('Events', 'Edit', 'Insufficient privileges');
    $event = $this->editable($id);
    $this->allowMethod('POST', 'PUT');
    $monitorId = $this->requestField('Event', 'MonitorId');
    if ($monitorId !== null and $monitorId != $event['MonitorId']) $this->requireMonitorView($monitorId);
    if (!$this->model->save($this->withoutId($this->request->data), $id)) {
      return $this->saveFailed($this->model->validationErrors, array());
    }
    return array('message' => 'Saved');
  }

  /**
   * Deletes the event with its frames and files, as the console does:
   * {"message": "Deleted"}; an archived event is a 400 (master 35b7d67921), 500
   * if the event is still there.
   */
  public function delete($id = null) {
    $this->requirePermission('Events', 'Edit', 'Insufficient privileges');
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid event');
    $this->allowMethod('POST', 'DELETE');
    $row = $this->editable($id);
    // ZM\Event::delete() refuses an archived event.
    if (!empty($row['Archived'])) {
      throw new BadRequestException('The event is archived and cannot be deleted. Unarchive it first.');
    }
    $event = \ZM\Event::find_one(array('Id' => $id));
    // 1.38's ZM\Event::delete() answers nothing: whether the row is gone tells.
    if (!$event or $event->delete() === false or $this->model->exists($id)) {
      throw new InternalErrorException('The event could not be deleted.');
    }
    return $this->deletedAnswer();
  }

  /**
   * events/archive/<id> (POST or PUT): toggle Archived: {"archived": 1 or 0}, a
   * 500 if the write failed.
   * Both ways need edit rights on the event: archiving changes the row and keeps
   * the event from being purged, which a viewer must not decide (as the web UI's
   * archive action, and ZoneMinder's fix for the same check in CakePHP).
   */
  public function archive($id = null) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid event');
    $this->allowMethod('POST', 'PUT');
    $row = $this->row($id);
    $event = new \ZM\Event($row);
    $archived = ($row['Archived'] == 0) ? 1 : 0;
    if (!$event->canEdit()) throw new UnauthorizedException('Insufficient Privileges');
    // No row changed and none holds the new value: the event is gone (master 06514e8567).
    if (!Db::execute('UPDATE `Events` SET `Archived` = ? WHERE `Id` = ?', array($archived, $id))
        and Db::value('SELECT `Archived` FROM `Events` WHERE `Id` = ?', array($id)) != $archived) {
      throw new InternalErrorException('Failed to update the event');
    }
    return array('archived' => $archived);
  }

  /**
   * events/archiveBulk (POST ids[] or Event[ids][], archived 0 or 1): sets
   * Archived on each listed event, so a mixed selection ends up all one way
   * (master 8e60f1f3a8). {"changed": [ids], "refused": [ids]}: an id that is not
   * a whole number, an event that does not exist, one the user may not edit, or
   * whose write failed is refused, and the others are still done.
   * Both ways need edit rights on each event, as archive() here; master lets a
   * viewer archive.
   */
  public function archiveBulk() {
    $this->allowMethod('POST');
    $data = $this->request->data;
    if (isset($data['ids'])) {
      $ids = $data['ids'];
    } else if (isset($data['Event']) and is_array($data['Event']) and isset($data['Event']['ids'])) {
      $ids = $data['Event']['ids'];
    } else {
      $ids = null;
    }
    if (!is_array($ids)) throw new BadRequestException('ids must be an array');
    $value = isset($data['archived']) ? $data['archived'] : null;
    if (!in_array($value, array('0', '1', 0, 1), true)) throw new BadRequestException('archived must be 0 or 1');
    $value = (int)$value;

    $changed = array();
    $refused = array();
    $seen = array();
    foreach ($ids as $id) {
      if (!is_int($id) and !(is_string($id) and ctype_digit($id))) {
        $refused[] = $id;
        continue;
      }
      $id = (int)$id;
      if (isset($seen[$id])) continue;
      $seen[$id] = true;
      $event = $id > 0 ? new \ZM\Event($id) : null;
      if (!$event or !$event->Id() or !$event->canEdit()) {
        $refused[] = $id;
        continue;
      }
      // No row changed and none holds the value: the event is gone (as archive()).
      if (!Db::execute('UPDATE `Events` SET `Archived` = ? WHERE `Id` = ?', array($value, $id))
          and Db::value('SELECT `Archived` FROM `Events` WHERE `Id` = ?', array($id)) != $value) {
        $refused[] = $id;
        continue;
      }
      $changed[] = $id;
    }
    return array('changed' => $changed, 'refused' => $refused);
  }

  /** The transforms the event view's Video page offers: none, grayscale. */
  const VIDEO_TRANSFORMS = array('', 'hue=s=0');

  /**
   * events/video/<id> (POST videoFormat, rate, scale[, transform, overwrite]):
   * renders the event to a video file with zmvideo.pl (ZM\Event::createVideo()),
   * as the event view's Video page does (master 9459d91fa0). {"video": the file}
   * Viewing the event is enough, as on that page.
   *  - videoFormat: one of ZM_FFMPEG_FORMATS
   *  - rate, scale: whole numbers over RATE_BASE / SCALE_BASE (100 is 1x) in
   *    zmvideo.pl's ranges, 25..10000 and 25..400; or scale WxH, each up to 7680
   *  - transform: none or hue=s=0, the Video page's choices (master takes any
   *    [\w=]*, which reaches ffmpeg's -vf)
   */
  public function video($id = null) {
    $this->allowMethod('POST');
    $event = ($id !== null and ctype_digit((string)$id)) ? new \ZM\Event($id) : null;
    if (!$event or !$event->Id()) throw new NotFoundException('Invalid event');
    if (!$event->canView()) throw new UnauthorizedException('Insufficient Privileges');
    if (!(defined('ZM_OPT_FFMPEG') and ZM_OPT_FFMPEG)) {
      throw new BadRequestException('Video generation is turned off (ZM_OPT_FFMPEG)');
    }
    $data = $this->request->data;
    $param = function ($name) use ($data) {
      return (isset($data[$name]) and is_scalar($data[$name])) ? trim((string)$data[$name]) : null;
    };
    $formats = array();
    foreach (preg_split('/\s+/', defined('ZM_FFMPEG_FORMATS') ? ZM_FFMPEG_FORMATS : '', -1, PREG_SPLIT_NO_EMPTY) as $f) {
      $formats[] = rtrim($f, '*');
    }
    $format = $param('videoFormat');
    if (!in_array($format, $formats, true) or !preg_match('/^\w+$/', $format)) {
      throw new BadRequestException('videoFormat must be one of: '.implode(', ', $formats));
    }
    $rate = $param('rate');
    if (!self::wholeNumberIn($rate, 25, 10000)) {
      throw new BadRequestException('rate must be a whole number from 25 to 10000');
    }
    $scale = $param('scale');
    if (!self::wholeNumberIn($scale, 25, 400) and !(preg_match('/^(\d{1,4})x(\d{1,4})$/', (string)$scale, $m)
        and self::wholeNumberIn($m[1], 1, 7680) and self::wholeNumberIn($m[2], 1, 7680))) {
      throw new BadRequestException('scale must be a whole number from 25 to 400, or WxH');
    }
    $transform = isset($data['transform']) ? $param('transform') : '';
    if (!in_array($transform, self::VIDEO_TRANSFORMS, true)) throw new BadRequestException('Invalid transform');

    $file = $event->createVideo($format, (int)$rate, $scale, $transform, !empty($data['overwrite']));
    if (!$file) throw new InternalErrorException('Video generation failed');
    return array('video' => $file);
  }

  /**
   * events/search/<Field>:<value>/...: {"results": [rows]}. A value
   * "interval <n> <unit>" means "within the last <n> <unit>s" (interval 1 day).
   */
  public function search() {
    $windows = array();
    $filters = array();
    foreach ($this->route->named as $field => $value) {
      if (!is_array($value) and preg_match('/^\s?interval\s?/i', $value)) {
        if (preg_match('/^[a-z0-9]+$/i', $field) !== 1 or !$this->model->hasField($field)) {
          throw new BadRequestException('Invalid field name: '.$field);
        }
        list($expr, $unit) = self::interval(preg_replace('/^\s?interval\s?/i', '', $value));
        $windows[] = Db::quoteName("Event.$field")." >= DATE_SUB(NOW(), INTERVAL $expr $unit)";
      } else {
        $filters[$field] = $value;
      }
    }
    $conditions = \ZM\Api\Filter::conditions($filters, $this->model);
    $conditions[] = $windows;
    $conditions[] = $this->viewableMonitorCondition('Event.MonitorId');
    return array('results' => $this->model->find('all', array('conditions' => $conditions, 'recursive' => -1)));
  }

  /**
   * events/consoleEvents/<interval>[/<filters>]: the number of events per monitor
   * that started within the interval (1 hour, 7 day, ...): {"results": {MonitorId: n}}.
   */
  public function consoleEvents($interval = null) {
    list($expr, $unit) = self::interval((string)$interval);
    $conditions = \ZM\Api\Filter::conditions($this->route->named, $this->model);
    $conditions[] = "`Event`.`StartDateTime` >= DATE_SUB(NOW(), INTERVAL $expr $unit)";
    $conditions[] = $this->viewableMonitorCondition('Event.MonitorId');
    $where = new \ZM\Api\Db\Conditions('Event', $this->model->columns());
    $sql = $where->sql($conditions);
    $results = array();
    foreach (Db::rows('SELECT `Event`.`MonitorId`, COUNT(*) AS `Count` FROM `Events` AS `Event`'
        .($sql !== '' ? " WHERE $sql" : '').' GROUP BY `Event`.`MonitorId`', $where->params) as $row) {
      $results[$row['MonitorId']] = $row['Count'];
    }
    return array('results' => $results);
  }

  // ------------------------------------------------------------------ helpers

  /**
   * The index's filter conditions and its tag filter: (conditions, 'Id'|'Name'|null, value).
   */
  private function indexConditions() {
    $named = $this->route->named;
    $fromQuery = !count($named);
    $params = $fromQuery ? $this->request->query : $named;
    $tagField = null;
    $tagValue = null;
    // Tags.Id:<id>[,<id>...] is how CakePHP's index filters by tag through the
    // Tags join too (zmNinjaNg sends it), so it means the same as TagId.
    foreach (array('Tags.Id' => 'Id', 'TagId' => 'Id', 'Tag' => 'Name', 'Tags' => 'Name') as $name => $field) {
      if (isset($params[$name])) {
        $tagField = $field;
        $tagValue = $params[$name];
        unset($params[$name]);
        break;
      }
    }
    foreach ($params as $k => $v) {
      if (strpos((string)$k, 'Tags.Id') === 0) {
        throw new BadRequestException('Tags.Id takes tag ids and no operator');
      }
    }
    // StartTime/EndTime were renamed StartDateTime/EndDateTime in 1.35.13.
    foreach ($params as $k => $v) {
      if (strpos($k, 'StartTime') !== false or strpos($k, 'EndTime') !== false) {
        unset($params[$k]);
        $params[str_replace(array('StartTime', 'EndTime'), array('StartDateTime', 'EndDateTime'), $k)] = $v;
      }
    }
    $options = array('bare' => array('DateTime', 'GroupId'));
    if ($fromQuery) {
      // Like CakePHP, the query string filters when there are no named
      // arguments, and a parameter that is no filter field is a 400: a filter
      // the client meant (a mangled ?StartTime%20%3E=...) is never silently
      // dropped. Credentials and a cache-busting _= are not filters.
      $params = array_diff_key($params, array_flip(self::QUERY_NOT_FILTERS));
    }
    $conditions = \ZM\Api\Filter::conditions($params, $this->model, $options);
    // GroupId, with any filter operator, is Groups_Monitors.GroupId through the
    // join index() adds; DateTime is rewritten below for comparisons. Anything
    // else would reach MySQL as an unknown column.
    $qualified = array();
    foreach ($conditions as $k => $v) {
      if (is_string($k) and preg_match('/^GroupId\b/', $k)) {
        $qualified['Groups_Monitors.'.$k] = $v;
      } else if (is_int($k) and is_array($v) and is_string(key($v)) and preg_match('/^GroupId\b/', key($v))) {
        $qualified[] = array('Groups_Monitors.'.key($v) => current($v));
      } else {
        $qualified[$k] = $v;
      }
    }
    $conditions = $qualified;
    foreach ($conditions as $k => $v) {
      $key = is_int($k) ? (is_array($v) ? (string)key($v) : '') : $k;
      if (preg_match('/^DateTime\b(.*)$/', $key, $m)
          and (is_int($k) or !in_array(trim($m[1]), array('', '=', '!=', '<>', '<', '<=', '>', '>='), true))) {
        throw new BadRequestException('DateTime takes one value and a comparison');
      }
    }

    // DateTime is "the event was running then", so a window over it is an overlap
    // test. An open event's end is StartDateTime + Length (zmc keeps Length
    // current), or now if it has neither.
    $end = '(CASE WHEN Event.EndDateTime IS NOT NULL THEN Event.EndDateTime'
      .' WHEN Event.Length > 0 THEN DATE_ADD(Event.StartDateTime, INTERVAL FLOOR(Event.Length) SECOND) ELSE NOW() END)';
    foreach ($conditions as $k => $v) {
      if (!is_string($k) or strpos($k, 'DateTime') !== 0) continue;
      unset($conditions[$k]);
      $op = trim(substr($k, strlen('DateTime')));
      if ($op == '<' or $op == '<=') {
        $conditions[] = array("Event.StartDateTime $op" => $v);
      } else if ($op == '>' or $op == '>=') {
        $conditions[] = "$end $op ".Db::connection()->quote($v);
      } else {
        $conditions[] = array('OR' => array(array("Event.StartDateTime $op" => $v), array("Event.EndDateTime $op" => $v)));
      }
    }
    return array($conditions, $tagField, $tagValue);
  }

  /** Whether a condition (at any depth) is on Groups_Monitors.GroupId. */
  private static function referencesGroup(array $conditions) {
    foreach ($conditions as $k => $v) {
      if (is_string($k) and preg_match('/^Groups_Monitors\.GroupId(\s|$)/', $k)) return true;
      if (is_array($v) and self::referencesGroup($v)) return true;
    }
    return false;
  }

  /** ORDER BY from ?sort=&direction=, when sort names a column or computed field. */
  private function requestOrder() {
    $sort = $this->request->query('sort');
    if (!$sort or !is_string($sort)) return null;
    $direction = $this->request->query('direction');
    $direction = (is_string($direction) and strtolower($direction) == 'desc') ? 'desc' : 'asc';
    $field = (strpos($sort, '.') !== false) ? substr($sort, strpos($sort, '.') + 1) : $sort;
    if ($this->model->hasField($field)) return array("Event.$field" => $direction);
    if ($this->model->hasVirtualField($field)) return array($field => $direction);
    return null;
  }

  /** The groups of a monitor, each with its Groups_Monitors row (GroupsMonitor). */
  private function monitorGroups($monitorId) {
    $groups = array();
    foreach (Db::select('SELECT `Group`.*, `GroupsMonitor`.* FROM `Groups` AS `Group`'
        .' JOIN `Groups_Monitors` AS `GroupsMonitor` ON (`GroupsMonitor`.`GroupId` = `Group`.`Id`)'
        .' WHERE `GroupsMonitor`.`MonitorId` = ?', array($monitorId)) as $r) {
      $groups[] = $r['Group'] + array('GroupsMonitor' => $r['GroupsMonitor']);
    }
    return $groups;
  }

  /**
   * In one statement, each a subquery of its own: Next and Prev (the
   * neighbouring event Ids among the events matching $conditions),
   * NextOfMonitor and PrevOfMonitor (among monitor $monitorId's events), 0 for
   * none; MaxScoreFrameId (the frame with the highest score, the first of
   * equals) and AlarmFrameId (an alarm frame), null for none.
   */
  private function neighbors($id, array $conditions, $monitorId) {
    $params = array();
    $near = array();
    foreach (array('Next' => $conditions, 'Prev' => $conditions,
        'NextOfMonitor' => array('Event.MonitorId' => $monitorId), 'PrevOfMonitor' => array('Event.MonitorId' => $monitorId)) as $name => $c) {
      $where = new \ZM\Api\Db\Conditions('Event', $this->model->columns());
      $sql = $where->sql($c);
      $extra = ($sql !== '') ? " AND ($sql)" : '';
      $next = (strpos($name, 'Next') === 0);
      $near[] = '(SELECT `Event`.`Id` FROM `Events` AS `Event` WHERE `Event`.`Id` '.($next ? '>' : '<')." ?$extra"
        .' ORDER BY `Event`.`Id` '.($next ? 'ASC' : 'DESC').' LIMIT 1) AS '.Db::quoteName($name);
      $params = array_merge($params, array($id), $where->params);
    }
    $near[] = '(SELECT `FrameId` FROM `Frames` WHERE `EventId` = ? ORDER BY `Score` DESC, `FrameId` ASC LIMIT 1) AS `MaxScoreFrameId`';
    $near[] = "(SELECT `FrameId` FROM `Frames` WHERE `EventId` = ? AND `Type` = 'Alarm' LIMIT 1) AS `AlarmFrameId`";
    $params[] = $id;
    $params[] = $id;
    $row = Db::rows('SELECT '.implode(', ', $near), $params)[0];
    foreach (array('Next', 'Prev', 'NextOfMonitor', 'PrevOfMonitor') as $name) {
      if ($row[$name] === null) $row[$name] = 0;
    }
    return $row;
  }

  /**
   * 1 if the event's video file exists, 0 if it has none or it is missing
   * (master 8599c75703).
   * A recording event's video is incomplete.* until it closes and is renamed,
   * so a stale name is looked up again.
   */
  private function fileExists(\ZM\Event $object, array $e) {
    if (!$e['DefaultVideo']) return 0;
    if (file_exists($object->Path().'/'.basename($e['DefaultVideo']))) return 1;
    if (preg_match('/^incomplete\./', basename($e['DefaultVideo']))) {
      \ZM\Event::clear_cache();
      $fresh = \ZM\Event::find_one(array('Id' => $e['Id']));
      if ($fresh and $fresh->DefaultVideo() and $fresh->DefaultVideo() != $e['DefaultVideo']
          and file_exists($fresh->Path().'/'.$fresh->DefaultVideo())) {
        return 1;
      }
    }
    \ZM\Warning('File does not exist at '.$object->Path().'/'.$e['DefaultVideo']);
    return 0;
  }

  /** The size of the event's video file in bytes, 0 if it has none or it is missing (master 8599c75703). */
  private function fileSize(\ZM\Event $object, array $e) {
    if (!$e['DefaultVideo']) return 0;
    $path = $object->Path().'/'.basename((string)$e['DefaultVideo']);
    return file_exists($path) ? filesize($path) : 0;
  }

  /**
   * For an event whose MaxScoreFrameId isn't stored: the FrameId of its highest
   * scoring frame, the first of equals, as view gives it (master c9de8488d5).
   */
  private function maxScoreFrameId(array $e) {
    $frameId = Db::value('SELECT `FrameId` FROM `Frames` WHERE `EventId` = ? ORDER BY `Score` DESC, `FrameId` ASC LIMIT 1',
      array($e['Id']));
    return $frameId === null ? null : (int)$frameId;
  }

  private function row($id) {
    $row = $this->model->find('first', array('conditions' => array('Event.Id' => $id), 'recursive' => -1));
    return $row['Event'];
  }

  /** The event's row, if it exists and the user may edit it. */
  private function editable($id) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid event');
    $row = $this->row($id);
    $event = new \ZM\Event($row);
    if (!$event->canEdit()) throw new UnauthorizedException('Insufficient Privileges');
    return $row;
  }


  /**
   * (expression, unit) of a MySQL interval: "1 hour", "1-1 YEAR_MONTH", "1.5 SECOND".
   * @throws BadRequestException otherwise
   */
  private static function interval($interval) {
    if (preg_match('/^(?P<expr>[ \-.:0-9]+)\s+(?P<unit>[_a-z]+)$/i', trim($interval), $m) !== 1) {
      throw new BadRequestException('Invalid interval: '.$interval);
    }
    $units = array('MICROSECOND', 'SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK', 'MONTH', 'QUARTER', 'YEAR',
      'SECOND_MICROSECOND', 'MINUTE_MICROSECOND', 'MINUTE_SECOND', 'HOUR_MICROSECOND', 'HOUR_SECOND',
      'HOUR_MINUTE', 'DAY_MICROSECOND', 'DAY_SECOND', 'DAY_MINUTE', 'DAY_HOUR', 'YEAR_MONTH');
    $unit = strtoupper(trim($m['unit']));
    if (!in_array($unit, $units, true)) throw new BadRequestException('Invalid interval: '.$interval);
    return array("'".trim($m['expr'])."'", $unit);
  }

  /** Whether $value is a string of digits for a number from $min to $max. */
  private static function wholeNumberIn($value, $min, $max) {
    return is_string($value) and ctype_digit($value) and strlen($value) < 10 and (int)$value >= $min and (int)$value <= $max;
  }

  private function withoutId(array $data) {
    if (isset($data['Event']) and is_array($data['Event'])) unset($data['Event']['Id']);
    unset($data['Id']);
    return $data;
  }
}
