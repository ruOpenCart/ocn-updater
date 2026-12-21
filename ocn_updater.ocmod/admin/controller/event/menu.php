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

		$system = $ocn = false;
		$shortcut = $item;
		$shortcut['id'] = 'menu-ocn_updater';
		// OpenCart restores the active branch by exact href. Keep the two entry points distinct.
		$shortcut['href'] .= '#ocn';
		$shortcut['name'] = '<i class="fa-solid fa-rotate float-end ms-2 lh-base" aria-hidden="true"></i>' . $item['name'];
		foreach ($data['menus'] ?? [] as $key => $section) {
			if (($section['id'] ?? '') === 'menu-ocn') {
				$ocn = true;
				if (!in_array($shortcut['href'], array_column($section['children'], 'href'), true)) {
					// Run after sidebar filtering so this shortcut is available in both menu layouts.
					array_unshift($data['menus'][$key]['children'], $shortcut);
				}
			}
			if (($section['id'] ?? '') !== 'menu-system') {
				continue;
			}
			$system = true;
			if (!in_array($item['href'], array_column($section['children'], 'href'), true)) {
				$data['menus'][$key]['children'][] = $item;
			}
		}

		// OpenCart omits System when this user has no other items in that section.
		if (!$system) $data['menus'][] = [
			'id' => 'menu-system',
			'icon' => 'fas fa-cog',
			'name' => $this->language->get('text_system'),
			'href' => '',
			'children' => [$item]
		];
		if (!$ocn) $data['menus'][] = [
			'id' => 'menu-ocn',
			'icon' => 'fa-solid fa-layer-group',
			'name' => 'OCN',
			'href' => '',
			'children' => [$shortcut]
		];
	}
}
