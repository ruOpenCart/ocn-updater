<?php
namespace Opencart\Admin\Controller\Extension\OcnUpdater\Event;

class Header extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_updater/other/updater';

	public function index(string &$route, array &$data, string &$output): void {
		$token = $this->session->data['user_token'] ?? '';
		$marker = '<li id="nav-notification"';
		if (!$token || empty($data['logged']) || !$this->config->get('other_updater_status')
			|| !$this->user->hasPermission('access', self::ROUTE)
			|| !str_contains($output, $marker) || str_contains($output, 'id="ocn-updater-alert"')) {
			return;
		}

		try {
			require_once DIR_EXTENSION . 'ocn_updater/system/library/activity.php';
			$count = (new \OcnUpdater\Activity($this->db))->available();
			if ($count < 1) {
				return;
			}

			$this->load->language(self::ROUTE, 'ocn_updater');
			$title = htmlspecialchars(sprintf($this->language->get('ocn_updater_text_available_count'), $count), ENT_QUOTES);
			$link = $this->url->link(self::ROUTE, 'user_token=' . $token) . '#ocn-components';
			$notice = '<li id="ocn-updater-alert" class="nav-item d-flex align-items-center"><a class="nav-link position-relative px-3" href="' . $link .
				'" aria-label="' . $title . '" title="' . $title . '"><i class="fa-solid fa-cloud-arrow-down" aria-hidden="true"></i>' .
				'<span class="badge bg-danger position-absolute top-0 end-0" aria-hidden="true">' . $count . '</span></a></li>';
			$output = str_replace($marker, $notice . $marker, $output);
		} catch (\Throwable) {
			// A missing or unavailable update cache must never block the admin header.
		}
	}
}
