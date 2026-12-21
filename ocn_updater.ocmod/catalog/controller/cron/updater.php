<?php
namespace Opencart\Catalog\Controller\Extension\OcnUpdater\Cron;

class Updater extends \Opencart\System\Engine\Controller {
	public function index(int $cron_id = 0, string $code = '', string $cycle = '', string $date_added = '', string $date_modified = ''): void {
		if (!$cron_id || $code !== 'ocn_updater_daily' || $cycle !== 'hour' || !$this->config->get('other_updater_status')) {
			return;
		}

		try {
			require_once DIR_EXTENSION . 'ocn_updater/system/library/activity.php';
			(new \OcnUpdater\Activity($this->db))->daily();
		} catch (\Throwable) {
			// Do not interrupt unrelated tasks or log request details.
			$this->log->write('OCN Updater: scheduled check failed');
		}
	}
}
