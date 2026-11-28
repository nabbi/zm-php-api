<?php
namespace ZM\Api\Controller;

/**
 * /zone_presets: zone templates, shared by all monitors. Anyone may read; changes
 * are system configuration and need System=Edit. Reached as
 * zone_presets/<action>/... (the zonepresets resource name has no controller).
 */
class ZonePresetsController extends CrudController {
  const MODEL = \ZM\Api\Model\ZonePreset::class;
  const PLURAL = 'zonePresets';
  const SINGULAR = 'zonePreset';
  const NOT_FOUND = 'Invalid zone preset';
  const DELETE_FAILED = 'The zone preset could not be deleted.';
  const EDIT_MESSAGE = 'Insufficient Privileges';
  const INDEX_RECURSIVE = 1;
  const VIEW_RECURSIVE = 1;
  /** zone_presets/index/<Field>:<value> (master 33b4c40368) */
  const FILTERABLE = true;

  /** Everything but index and view is a change, checked before anything else. */
  public function beforeFilter() {
    parent::beforeFilter();
    if (!in_array($this->route->action, array('index', 'view'), true)) $this->requireEdit();
  }

  /** {"message": "Saved"}; a request that isn't a POST or PUT is a 400, as on master. */
  public function edit($id = null) {
    $this->requireEdit();
    $this->requireExists($id);
    $this->requirePostOrPut();
    return $this->editAnswer($this->withoutPrimaryKey($this->request->data), $id);
  }
}
