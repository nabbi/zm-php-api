<?php
namespace ZM\Api\Controller;

use ZM\Api\Db\Db;
use ZM\Api\Http\HttpException;

/**
 * /camera_models: camera models. Reached only as camera_models/<action>/...;
 * the cameramodels resource name has never had a controller. A model that
 * monitors or presets use isn't deleted: 409 (master dacc9725f5).
 */
class CameraModelsController extends CrudController {
  const MODEL = \ZM\Api\Model\CameraModel::class;
  const PLURAL = 'models';
  const SINGULAR = 'model';
  const NOT_FOUND = 'Invalid model';
  const DELETE_FAILED = 'The model could not be deleted.';
  /**
   * camera_models/index/<Field>:<value>, also on the joined Manufacturer's
   * columns (Manufacturer.Name); a bare Id or Name is the model's (master
   * dacc9725f5, 007aff0529, ed7fa99931).
   */
  const FILTERABLE = true;

  protected function filterOptions() {
    return array('joined' => true);
  }

  /** Monitors and MonitorPresets reference a model by foreign key (deleted monitors too). */
  protected function refuseDeleteInUse($id) {
    if (Db::value('SELECT COUNT(*) FROM `Monitors` WHERE `ModelId` = ?', array($id))
        + Db::value('SELECT COUNT(*) FROM `MonitorPresets` WHERE `ModelId` = ?', array($id))) {
      throw new HttpException('The model is in use by monitors or presets.', 409);
    }
  }
}
