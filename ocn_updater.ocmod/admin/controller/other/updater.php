<?php
namespace Opencart\Admin\Controller\Extension\OcnUpdater\Other;

class Updater extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_updater/other/updater';
	private const MENU = 'ocn_updater_system_menu';

	private function service(): \OcnUpdater\Updater {
		require_once DIR_EXTENSION . 'ocn_updater/system/library/updater.php';

		return new \OcnUpdater\Updater($this->db, $this->config->get('config_language_admin') === 'ru-ru');
	}

	private function authenticated(): bool {
		$token = $this->session->data['user_token'] ?? null;

		return $this->user->isLogged() && is_string($token) && $token !== ''
			&& $token === ($this->request->get['user_token'] ?? null);
	}

	private function canView(): bool {
		return $this->authenticated() && $this->config->get('other_updater_status')
			&& $this->user->hasPermission('access', self::ROUTE);
	}

	private function canModify(): bool {
		return $this->user->hasPermission('modify', self::ROUTE)
			&& $this->user->hasPermission('modify', 'marketplace/installer');
	}

	private function revision(array $report): string {
		// Compare the scope and state shown to the operator. Descriptive checks may include changing free space.
		return hash('sha256', serialize([
			$report['current'], $report['target'], $report['state'], $report['files'], $report['components'],
			$report['backup'], $report['can_apply'], $report['can_rollback'], array_column($report['checks'], 'ok')
		]));
	}

	public function index(): void {
		if (!$this->canView()) {
			$this->response->addHeader('HTTP/1.1 403 Forbidden');
			return;
		}

		$this->response->addHeader('Cache-Control: no-store');
		$this->load->language(self::ROUTE);
		$this->document->setTitle($this->language->get('heading_title'));
		$query = 'user_token=' . $this->session->data['user_token'];
		$data['home'] = $this->url->link('common/dashboard', $query);
		$data['refresh'] = $this->url->link(self::ROUTE, $query);
		$data['modify'] = $this->canModify();
		$data['notice'] = $this->session->data['ocn_updater_notice'] ?? '';
		unset($this->session->data['ocn_updater_notice']);

		try {
			$report = $this->service()->inspect();
			$data['revision'] = $this->revision($report);
			$data['report'] = $report;
			foreach (['apply', 'rollback'] as $action) {
				if ($data['modify'] && $report['can_' . $action]) {
					$data['actions'][$action] = $this->url->link(self::ROUTE . '.' . $action, $query);
				}
			}
		} catch (\Throwable $e) {
			$data['inspection_failed'] = true;
		}

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	public function apply(): void {
		$this->change('apply');
	}

	public function rollback(): void {
		$this->change('rollback');
	}

	private function change(string $action): void {
		if (!$this->canView() || !$this->canModify()) {
			$this->response->addHeader('HTTP/1.1 403 Forbidden');
			return;
		}

		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
			$this->response->addHeader('HTTP/1.1 405 Method Not Allowed');
			$this->response->addHeader('Allow: POST');
			return;
		}

		$notice = 'error_confirm';
		if (($this->request->post['confirm'] ?? null) === '1') {
			try {
				$service = $this->service();
				$report = $service->inspect();
				$notice = 'error_changed';
				if ($report['can_' . $action] && $this->revision($report) === ($this->request->post['revision'] ?? null)) {
					$service->{$action}();
					$notice = 'success_' . $action;
				}
			} catch (\Throwable $e) {
				$notice = 'error_' . $action;
			}
		}

		$this->session->data['ocn_updater_notice'] = $notice;
		$this->response->redirect($this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token']), 303);
	}

	private function lifecycle(string $operation): bool {
		return $this->authenticated() && $this->user->hasPermission('modify', 'extension/other')
			&& ($this->request->get['route'] ?? '') === 'extension/other.' . $operation;
	}

	public function install(): void {
		if (!$this->lifecycle('install')) {
			return;
		}

		$this->service()->install();
		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode(self::MENU);
		$this->model_setting_event->addEvent([
			'code' => self::MENU,
			'description' => 'OCN: System > Update Center',
			'trigger' => 'admin/view/common/column_left/before',
			'action' => 'extension/ocn_updater/event/menu',
			'status' => 1,
			'sort_order' => 960
		]);
		$this->load->model('setting/setting');
		$this->model_setting_setting->editSetting('other_updater', ['other_updater_status' => '1']);
	}

	public function uninstall(): void {
		if (!$this->lifecycle('uninstall')) {
			return;
		}

		// Keep the recovery records and backups intact across a reinstall.
		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode(self::MENU);
		$this->load->model('setting/setting');
		$this->model_setting_setting->deleteSetting('other_updater');
		unset($this->session->data['ocn_updater_notice']);
	}
}
