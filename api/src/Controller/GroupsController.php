<?php
namespace ZM\Api\Controller;

use ZM\Api\Db\Db;
use ZM\Api\Http\BadRequestException;
use ZM\Api\Http\InternalErrorException;
use ZM\Api\Http\NotFoundException;
use ZM\Api\Http\Response;
use ZM\Api\Http\UnauthorizedException;
use ZM\Api\Model\Group;

/**
 * /groups: monitor groups and their members. Needs Groups=View; changes need
 * Groups=Edit. Membership decides per-monitor access, so changing a group's
 * members (or moving the group, or deleting it) also needs edit rights on every
 * monitor that moves. Monitors the user may not view are left out of member lists.
 *
 * Members are sent as Group[MonitorIds]=1,2,3, a bare MonitorIds, or
 * Monitor[]=1&Monitor[]=2. A group none of whose monitors the user may view is
 * hidden, as in the web UI (ZM\Group::canView(); master cd9fa3171f), and
 * deleted monitors are left out of member lists (42a2345a88).
 */
class GroupsController extends Controller {
  /** @var Group */
  private $model;

  public function __construct($request, $route) {
    parent::__construct($request, $route);
    $this->model = new Group();
  }

  public function beforeFilter() {
    parent::beforeFilter();
    $this->requirePermission('Groups', 'View');
    require_once __DIR__.'/../../../includes/Group.php';
  }

  /** Each group with its member monitors (all their columns). Name:value filters. */
  public function index() {
    $groups = $this->model->find('all', array(
      'conditions' => \ZM\Api\Filter::conditions($this->route->named, $this->model, array('bare' => array('MonitorId'))),
      'recursive' => 0,
      'contain' => array('Monitor' => true),
      'joins' => array(array('table' => 'Groups_Monitors', 'conditions' => '`Groups_Monitors`.`GroupId` = `Group`.`Id`')),
      'group' => 'Group.Id',
    ));
    return array('groups' => $this->filterMembers($this->viewableGroups($groups)));
  }

  /** groups/associations: each group with its members' Id and Name. */
  public function associations() {
    $groups = $this->model->find('all', array('recursive' => -1, 'contain' => array('Monitor' => array('Id', 'Name'))));
    return array('groups' => $this->filterMembers($this->viewableGroups($groups)));
  }

  public function view($id = null) {
    $this->requireExists($id);
    if (!$this->canViewGroup($id)) throw new NotFoundException('Invalid group');
    return array('group' => $this->model->find('first', array('conditions' => array('Group.Id' => $id), 'recursive' => -1)));
  }

  /** {"message": "Saved", "id": the new group's id}; 400 with the field errors. */
  public function add() {
    $this->requirePost();
    $this->requirePermission('Groups', 'Edit');
    $ids = $this->requestAssociatedIds('Group', 'MonitorIds', 'Monitor');
    if ($ids) $this->requireMembershipEdit($ids);
    $this->model->id = null;
    if (!$this->model->save($this->withMembers($this->request->data))) {
      \ZM\Error('Failed to save Group');
      return $this->saveFailed($this->model->validationErrors);
    }
    return $this->savedAnswer($this->model->id);
  }

  /** {"message": "Saved", "group": the group as stored}; 400 with the field errors. */
  public function edit($id = null) {
    $this->requireExists($id);
    $this->allowMethod('POST', 'PUT');
    $this->requirePermission('Groups', 'Edit');
    $group = new \ZM\Group($id);
    $moved = array();
    $newIds = $this->requestAssociatedIds('Group', 'MonitorIds', 'Monitor');
    if ($newIds !== null) {
      $oldIds = dbFetchAll('SELECT `MonitorId` FROM `Groups_Monitors` WHERE `GroupId`=?', 'MonitorId', array($id));
      $moved = array_merge(array_diff($oldIds, $newIds), array_diff($newIds, $oldIds));
    }
    $parentId = $this->requestField('Group', 'ParentId');
    // A parent loop makes ZoneMinder's group code recurse forever (master 3221599a3f).
    if ($this->ancestorsInclude($parentId, $id)) {
      throw new BadRequestException('A group cannot be placed under itself or one of its own groups');
    }
    // Moving the group moves every monitor of it and its children between ancestors.
    if ($parentId !== null and $parentId != $group->ParentId()) {
      $moved = array_merge($moved, $group->MonitorIds());
    }
    $this->requireMembershipEdit($moved);
    $saved = $this->model->save($this->withMembers($this->request->data), $id);
    $row = $this->model->find('first', array('conditions' => array('Group.Id' => $id), 'recursive' => -1));
    if ($saved === false) return $this->saveFailed($this->model->validationErrors, array('group' => $row));
    return array('message' => 'Saved', 'group' => $row);
  }

  /**
   * Deleting a group removes its monitors from it, which can lift a deny on
   * them. Its child groups move up to its parent, as in the web UI (the
   * Groups.ParentId key cascades, so a bare delete took them along; master
   * 2f0a107fd6); all or nothing. {"message": "Deleted"}, 500 if it failed.
   */
  public function delete($id = null) {
    $this->requireExists($id);
    $this->allowMethod('POST', 'DELETE');
    $this->requirePermission('Groups', 'Edit');
    $group = new \ZM\Group($id);
    $this->requireMembershipEdit($group->MonitorIds());
    $model = $this->model;
    $deleted = Db::transaction(function () use ($model, $id) {
      $parent = Db::value('SELECT `ParentId` FROM `Groups` WHERE `Id` = ?', array($id));
      Db::execute('UPDATE `Groups` SET `ParentId` = ? WHERE `ParentId` = ?', array($parent, $id));
      return $model->delete($id);
    });
    if (!$deleted) throw new InternalErrorException('The group could not be deleted.');
    return $this->deletedAnswer();
  }

  private function requireExists($id) {
    if (!$this->model->exists($id)) throw new NotFoundException('Invalid group');
  }

  /** Whether group $id is $parentId or one of its ancestors (a loop if it became its child). */
  private function ancestorsInclude($parentId, $id) {
    $seen = array();
    for ($ancestor = is_scalar($parentId) ? $parentId : null; $ancestor and !isset($seen[$ancestor]);
        $ancestor = Db::value('SELECT `ParentId` FROM `Groups` WHERE `Id` = ?', array($ancestor))) {
      if ($ancestor == $id) return true;
      $seen[$ancestor] = true;
    }
    return false;
  }

  /** As the web UI: a group none of whose monitors (its children's included) the user may view is hidden. */
  private function canViewGroup($id) {
    global $user;
    if (!$user) return true;
    $group = new \ZM\Group($id);
    return $group->canView($user);
  }

  private function viewableGroups(array $groups) {
    return array_values(array_filter($groups, function ($g) { return $this->canViewGroup($g['Group']['Id']); }));
  }


  private function requireMembershipEdit(array $monitorIds) {
    if (!\ZM\Group::canEditMembership(array_map('intval', $monitorIds))) {
      throw new UnauthorizedException('Insufficient Privileges');
    }
  }

  /**
   * The data with the member list as requestAssociatedIds() read it (the list the
   * membership check saw) as the Monitor link list, or none, and no group Id.
   * Whatever else the client sent as Monitor is dropped: {"Monitor": null} is no
   * list to the check, so it must not be one (an empty one) to the save.
   */
  private function withMembers(array $data) {
    $ids = $this->requestAssociatedIds('Group', 'MonitorIds', 'Monitor');
    if (isset($data['Group']) and is_array($data['Group'])) unset($data['Group']['MonitorIds'], $data['Group']['Id']);
    unset($data['MonitorIds'], $data['Id'], $data['Monitor']);
    if ($ids !== null) $data['Monitor'] = $ids;
    return $data;
  }

  /** Each group's Monitor list without deleted monitors and those the user may not view. */
  private function filterMembers(array $groups) {
    $condition = $this->viewableMonitorCondition('Monitor.Id');
    $allowed = count($condition) ? $condition['Monitor.Id'] : null;
    $deleted = array_flip(array_map('intval', array_column(Db::rows('SELECT `Id` FROM `Monitors` WHERE `Deleted` = 1'), 'Id')));
    foreach ($groups as &$group) {
      if (!isset($group['Monitor'])) continue;
      $group['Monitor'] = array_values(array_filter($group['Monitor'], function ($m) use ($allowed, $deleted) {
        return !isset($deleted[(int)$m['Id']]) and ($allowed === null or in_array($m['Id'], $allowed));
      }));
    }
    return $groups;
  }
}
