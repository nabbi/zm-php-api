<?php
namespace ZM\Api\Controller;

/**
 * /storage: storage areas, with their disk usage. Needs System=View; changes
 * need System=Edit. Reached as storage/<action>/... (storage/<id> is not routed).
 * An s3fs area's Url holds its access key and secret: without System=Edit they
 * are left out of it, and index doesn't filter on Url.
 */
class StorageController extends CrudController {
  const MODEL = \ZM\Api\Model\Storage::class;
  const PLURAL = 'storage';
  const SINGULAR = 'storage';
  const NOT_FOUND = 'Invalid storage area';
  const DELETE_FAILED = 'The storage area could not be deleted.';
  const VIEW_PERMISSION = array('System', 'View');
  const INDEX_RECURSIVE = -1;
  const FILTERABLE = true;

  /** Each area with DiskTotalSpace and DiskUsedSpace (bytes), its Url as storageWithoutSecrets() answers it. */
  protected function indexRows(array $rows) {
    require_once __DIR__.'/../../../includes/Storage.php';
    foreach ($rows as &$row) {
      $storage = new \ZM\Storage($row['Storage']);
      $row['Storage']['DiskTotalSpace'] = $storage->disk_total_space();
      $row['Storage']['DiskUsedSpace'] = $storage->disk_used_space();
      $row['Storage'] = $this->storageWithoutSecrets($row['Storage']);
    }
    return $rows;
  }

  protected function viewRow(array $row) {
    if (isset($row['Storage'])) $row['Storage'] = $this->storageWithoutSecrets($row['Storage']);
    return $row;
  }

  /** A filter on Url would read it a character at a time (master f1f2f6ef5e). */
  protected function filterOptions() {
    return $this->hasPermission('System', 'Edit') ? array() : array('hidden' => array('Url'));
  }
}
