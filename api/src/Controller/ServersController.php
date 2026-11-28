<?php
namespace ZM\Api\Controller;

use ZM\Api\Compat;
use ZM\Api\Db\Db;
use ZM\Api\Http\BadRequestException;

/**
 * /servers: the servers of a multi-server install. Anyone may read; changes need
 * System=Edit. A server that monitors, storage areas or cron jobs still use
 * isn't deleted: they hold its Id without a foreign key (master 122cc6893f).
 */
class ServersController extends CrudController {
  const MODEL = \ZM\Api\Model\Server::class;
  const PLURAL = 'servers';
  const SINGULAR = 'server';
  const NOT_FOUND = 'Invalid server';
  const DELETE_FAILED = 'The server could not be deleted.';
  /** servers/index/<Field>:<value> (master 42837b5593) */
  const FILTERABLE = true;

  /** 400 "The server is still used by 3 monitors, 1 storage area", as ZM\Server::InUseSummary() words it. */
  protected function refuseDeleteInUse($id) {
    $counts = array(
      'monitor' => Db::value('SELECT COUNT(*) FROM `Monitors` WHERE `Deleted` = 0 AND `ServerId` = ?', array($id)),
      'storage area' => Db::value('SELECT COUNT(*) FROM `Storage` WHERE `ServerId` = ?', array($id)),
    );
    // 1.38: no CronJobs table.
    if (Compat::hasTable('CronJobs')) {
      $counts['cron job'] = Db::value('SELECT COUNT(*) FROM `CronJobs` WHERE `ServerId` = ?', array($id));
    }
    $parts = array();
    foreach ($counts as $noun => $n) {
      if ($n) $parts[] = $n.' '.$noun.($n == 1 ? '' : 's');
    }
    if (count($parts)) throw new BadRequestException('The server is still used by '.implode(', ', $parts));
  }
}
