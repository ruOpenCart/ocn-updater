<?php
namespace Opencart\Admin\Controller\Extension\OcnUpdater\Event;

class Menu extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_updater/other/updater';

	public function index(string &$route, array &$data): void {
		$token = $this->session->data['user_token'] ?? '';
		if (!$token || !$this->config->get('other_updater_status') || !$this->user->hasPermission('access', self::ROUTE)) {
			return;
		}

		$this->load->language(self::ROUTE, 'ocn_updater');
		$item = [
			'id' => 'menu-ocn-updater',
			'name' => $this->language->get('ocn_updater_text_center'),
			'href' => $this->url->link(self::ROUTE, 'user_token=' . $token),
			'children' => []
		];

		foreach ($data['menus'] ?? [] as $key => $section) {
			if (($section['id'] ?? '') !== 'menu-system') {
				continue;
			}
			if (!in_array($item['href'], array_column($section['children'], 'href'), true)) {
				$data['menus'][$key]['children'][] = $item;
			}
			return;
		}

		// OpenCart omits System when this user has no other items in that section.
		$data['menus'][] = [
			'id' => 'menu-system',
			'icon' => 'fas fa-cog',
			'name' => $this->language->get('text_system'),
			'href' => '',
			'children' => [$item]
		];
	}
}
