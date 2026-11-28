<?php
namespace ZM\Api\Controller;

use ZM\Api\Db\Db;
use ZM\Api\Http\HttpException;

/**
 * /manufacturers: camera manufacturers. Anyone may read; changes need
 * System=Edit. A manufacturer that monitors or presets use, itself or through
 * one of its models, isn't deleted: 409; otherwise its models go with it
 * (master dacc9725f5).
 */
class ManufacturersController extends CrudController {
  const MODEL = \ZM\Api\Model\Manufacturer::class;
  const PLURAL = 'manufacturers';
  const SINGULAR = 'manufacturer';
  const NOT_FOUND = 'Invalid manufacturer';
  const DELETE_FAILED = 'The manufacturer could not be deleted.';
  /** manufacturers/index/<Field>:<value> (master dacc9725f5) */
  const FILTERABLE = true;

  /** Monitors and MonitorPresets reference a manufacturer and its models by foreign key (deleted monitors too). */
  protected function refuseDeleteInUse($id) {
    $models = 'SELECT `Id` FROM `Models` WHERE `ManufacturerId` = ?';
    if (Db::value("SELECT COUNT(*) FROM `Monitors` WHERE `ManufacturerId` = ? OR `ModelId` IN ($models)", array($id, $id))
        + Db::value("SELECT COUNT(*) FROM `MonitorPresets` WHERE `ModelId` IN ($models)", array($id))) {
      throw new HttpException('The manufacturer is in use by monitors or presets.', 409);
    }
  }

  /** The manufacturer and its models, all or nothing. */
  protected function deleteRow($id) {
    $model = $this->model;
    return Db::transaction(function () use ($model, $id) {
      Db::execute('DELETE FROM `Models` WHERE `ManufacturerId` = ?', array($id));
      return $model->delete($id);
    });
  }
}
