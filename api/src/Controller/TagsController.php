<?php
namespace ZM\Api\Controller;

use ZM\Api\Db\Db;
use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\InternalErrorException;
use ZM\Api\Http\NotFoundException;
use ZM\Api\Model\Tag;

/**
 * /tags: event tags. Needs Events=View; creating, changing and deleting tags
 * needs Events=Edit, and only events the user may view can be tagged.
 *
 * tags/index/Events.Id:<id>[,<id>...] lists the tags of those events, each with
 * the event it is on (Events_Tags.EventId), limited to the monitors the user may
 * view. Events are tagged with Tag[EventIds]=1,2 or Event[]=1&Event[]=2.
 * Each tag the index lists carries Events, the number of its events on monitors
 * the user may view (master a66cf0bfeb); the list of tags itself is not limited.
 *
 * tags/assign and tags/unassign (POST TagId, EventIds) add one tag to, or remove
 * it from, many events (master 6b9f89c1fc): Events=Edit and edit rights on every
 * event, so on its monitor too.
 */
class TagsController extends Controller {
  /** @var Tag */
  private $model;

  public function __construct($request, $route) {
    parent::__construct($request, $route);
    $this->model = new Tag();
  }

  public function beforeFilter() {
    parent::beforeFilter();
    $this->requirePermission('Events', 'View');
  }

  public function index() {
    // Events.Id is the joined Events table below, not a column of Tags.
    $conditions = \ZM\Api\Filter::conditions($this->route->named, $this->model, array('bare' => array('Events.Id')));
    // Only Events.Id:<id>[,<id>...]: other forms would name Events without the
    // join below (a SQL error).
    foreach ($conditions as $k => $v) {
      $key = is_int($k) ? (is_array($v) ? (string)key($v) : '') : $k;
      if (strpos($key, 'Events.Id') === 0 and ($key !== 'Events.Id' or is_int($k))) {
        throw new \ZM\Api\Http\BadRequestException('Events.Id takes event ids and no operator');
      }
    }
    $options = array('conditions' => &$conditions, 'recursive' => -1);
    if (isset($conditions['Events.Id'])) {
      if (!is_array($conditions['Events.Id']) and strpos($conditions['Events.Id'], ',') !== false) {
        $conditions['Events.Id'] = array_map('intval', explode(',', $conditions['Events.Id']));
      }
      $options['fields'] = array_merge(array_map(function ($c) { return "Tag.$c"; }, $this->model->columns()),
        array('Events_Tags.EventId'));
      $options['joins'] = array(
        array('table' => 'Events_Tags', 'type' => 'INNER', 'conditions' => '`Events_Tags`.`TagId` = `Tag`.`Id`'),
        array('table' => 'Events', 'type' => 'INNER', 'conditions' => '`Events`.`Id` = `Events_Tags`.`EventId`'),
      );
      // Which tags are on which events is per-monitor data.
      $monitors = $this->viewableMonitorCondition('Events.MonitorId');
      if (count($monitors)) $conditions[] = $monitors;
    }
    $tags = $this->model->find('all', $options);
    $counts = count($tags) ? $this->visibleEventCounts() : array();
    foreach ($tags as &$tag) {
      $tag['Tag']['Events'] = isset($counts[$tag['Tag']['Id']]) ? $counts[$tag['Tag']['Id']] : 0;
    }
    return array('tags' => $tags);
  }

  /** Tag id => the number of its events on monitors the user may view, from one grouped query. */
  private function visibleEventCounts() {
    $sql = 'SELECT `Events_Tags`.`TagId`, COUNT(`Events`.`Id`) AS `Events` FROM `Events_Tags`'
      .' INNER JOIN `Events` ON `Events`.`Id` = `Events_Tags`.`EventId`';
    $params = array();
    $monitors = $this->viewableMonitorCondition('MonitorId');
    if (count($monitors)) {
      $params = array_values(array_map('intval', $monitors['MonitorId']));
      $sql .= ' WHERE `Events`.`MonitorId` IN ('.implode(', ', array_fill(0, count($params), '?')).')';
    }
    $counts = array();
    foreach (\ZM\Api\Db\Db::rows($sql.' GROUP BY `Events_Tags`.`TagId`', $params) as $row) {
      $counts[$row['TagId']] = (int)$row['Events'];
    }
    return $counts;
  }

  /** tags/associations: each tag with the events it is on (Id, Name) that the user may view. */
  public function associations() {
    $tags = $this->model->find('all', array('recursive' => -1, 'contain' => array('Event' => array('Id', 'Name', 'MonitorId'))));
    foreach ($tags as &$tag) {
      $tag = $this->filterContainedEvents($tag);
      foreach ($tag['Event'] as &$event) unset($event['MonitorId']);
    }
    return array('tags' => $tags);
  }

  public function view($id = null) {
    $this->requireExists($id);
    return array('tag' => $this->model->find('first', array('conditions' => array('Tag.Id' => $id), 'recursive' => -1)));
  }

  /** {"message": "Saved", "id"}, or 400 {"message": the errors by field, "id": null}. */
  public function add() {
    $this->requirePost();
    $this->requirePermission('Events', 'Edit');
    $eventIds = $this->requestAssociatedIds('Tag', 'EventIds', 'Event');
    if ($eventIds) $this->requireEventsView($eventIds);
    $data = $this->withEvents($this->request->data, $eventIds);
    global $user;
    if ($user and !isset($data['Tag']['CreatedBy'])) $data['Tag']['CreatedBy'] = $user->Id();
    $this->model->linkValues['Event'] = array('AssignedBy' => $user ? $user->Id() : null);
    if (!$this->model->save($data)) {
      \ZM\Error('Failed to save Tag');
      return $this->saveFailed($this->model->validationErrors);
    }
    return $this->savedAnswer($this->model->id);
  }

  /** {"message": "Saved", "tag": the tag as stored}; 400 with the errors by field. */
  public function edit($id = null) {
    $this->requireExists($id);
    $this->allowMethod('POST', 'PUT');
    $this->requirePermission('Events', 'Edit');
    $eventIds = $this->requestAssociatedIds('Tag', 'EventIds', 'Event');
    if ($eventIds !== null) $this->requireEventLinkChanges('Events_Tags', 'TagId', $id, $eventIds);
    global $user;
    $this->model->linkValues['Event'] = array('AssignedBy' => $user ? $user->Id() : null);
    $saved = $this->model->save($this->withEvents($this->request->data, $eventIds), $id);
    $row = $this->model->find('first', array('conditions' => array('Tag.Id' => $id), 'recursive' => -1));
    if ($saved === false) return $this->saveFailed($this->model->validationErrors, array('tag' => $row));
    return array('message' => 'Saved', 'tag' => $row);
  }

  public function delete($id = null) {
    $this->requireExists($id);
    $this->allowMethod('POST', 'DELETE');
    $this->requirePermission('Events', 'Edit');
    if (!$this->model->delete($id)) throw new InternalErrorException('The tag could not be deleted.');
    return $this->deletedAnswer();
  }

  /**
   * Adds tag TagId to each event in EventIds (Tag[...] or bare; a list or comma
   * separated), as web/ajax/event.php addtag does: INSERT IGNORE, so a tag the
   * event has is no error, and the tag's LastAssignedDate. {"message": "Saved"}
   */
  public function assign() {
    list($tagId, $eventIds) = $this->tagEventRequest();
    if (!$this->model->exists($tagId)) throw new NotFoundException('Invalid tag');
    global $user;
    $assignedBy = $user ? (int)$user->Id() : null;
    Db::transaction(function () use ($tagId, $eventIds, $assignedBy) {
      foreach ($eventIds as $eventId) {
        Db::execute('INSERT IGNORE INTO `Events_Tags` (`TagId`, `EventId`, `AssignedBy`) VALUES (?, ?, ?)',
          array($tagId, $eventId, $assignedBy));
      }
      Db::execute('UPDATE `Tags` SET `LastAssignedDate` = NOW() WHERE `Id` = ?', array($tagId));
    });
    return array('message' => 'Saved');
  }

  /**
   * Removes tag TagId from each event in EventIds, as web/ajax/event.php
   * removetag does, but keeps the tag when no event has it any more, as master's
   * API does. {"message": "Deleted"}
   */
  public function unassign() {
    list($tagId, $eventIds) = $this->tagEventRequest();
    Db::transaction(function () use ($tagId, $eventIds) {
      foreach ($eventIds as $eventId) {
        Db::execute('DELETE FROM `Events_Tags` WHERE `TagId` = ? AND `EventId` = ?', array($tagId, $eventId));
      }
    });
    return array('message' => 'Deleted');
  }

  /**
   * The tag id and the distinct event ids of an assign or unassign, once the
   * request is a POST by a user with Events=Edit who may edit every event.
   * @throws BadRequestException|UnauthorizedException|NotFoundException
   */
  private function tagEventRequest() {
    $this->requirePost();
    $this->requirePermission('Events', 'Edit');
    $tagId = $this->requestField('Tag', 'TagId');
    if (!is_scalar($tagId) or !ctype_digit((string)$tagId) or (int)$tagId <= 0) {
      throw new BadRequestException('TagId is required');
    }
    $eventIds = $this->requestField('Tag', 'EventIds');
    if (is_string($eventIds)) $eventIds = explode(',', $eventIds);
    if (is_int($eventIds)) $eventIds = array($eventIds);
    if (!is_array($eventIds) or !count($eventIds)) throw new BadRequestException('EventIds is required');
    $ids = array();
    foreach ($eventIds as $eventId) {
      if (!is_scalar($eventId) or !ctype_digit(trim((string)$eventId)) or (int)$eventId <= 0) {
        throw new BadRequestException('EventIds must be event ids');
      }
      $ids[] = (int)$eventId;
    }
    $ids = array_values(array_unique($ids));
    $this->requireEventsEdit($ids);
    return array((int)$tagId, $ids);
  }

  private function requireExists($id) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid tag');
  }


  /** The data as Tag fields plus the Event link list, without a tag Id. */
  private function withEvents(array $data, $eventIds) {
    $tag = (isset($data['Tag']) and is_array($data['Tag'])) ? $data['Tag'] : array_filter($data, 'is_scalar');
    unset($tag['EventIds'], $tag['Id']);
    $out = array('Tag' => $tag);
    if ($eventIds !== null) $out['Event'] = $eventIds;
    return $out;
  }
}
