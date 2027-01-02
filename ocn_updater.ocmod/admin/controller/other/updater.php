<?php
namespace Opencart\Admin\Controller\Extension\OcnUpdater\Other;

class Updater extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_updater/other/updater';
	private const MENU = 'ocn_updater_system_menu';
	private const HEADER = 'ocn_updater_header';
	private const GUARD = 'ocn_updater_guard';
	private const CRON = 'ocn_updater_daily';

	private function activity(): \OcnUpdater\Activity {
		require_once DIR_EXTENSION . 'ocn_updater/system/library/activity.php';

		return new \OcnUpdater\Activity($this->db);
	}

	private function registerHeader(): void {
		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode(self::HEADER);
		$this->model_setting_event->addEvent([
			'code' => self::HEADER,
			'description' => 'OCN: Available updates',
			'trigger' => 'admin/view/common/header/after',
			'action' => 'extension/ocn_updater/event/header',
			'status' => 1,
			'sort_order' => 970
		]);
	}

	// A self-update copies files without invoking install(). Register the guard before
	// showing any RE actions and again before accepting an update from an older tab.
	private function registerGuard(): void {
		$this->load->model('setting/event');
		$existing = $this->model_setting_event->getEventByCode(self::GUARD);
		$trigger = 'admin/controller/extension/other.*/before';
		$action = self::ROUTE . '.guardRemoval';
		if ($existing) {
			if ($existing['trigger'] !== $trigger || $existing['action'] !== $action || !$existing['status']
				|| (int)$existing['sort_order'] !== 0) throw new \RuntimeException('conflict');
			return;
		}
		$this->model_setting_event->addEvent([
			'code'=>self::GUARD, 'description'=>'OCN: Protect active recovery points',
			'trigger'=>$trigger, 'action'=>$action, 'status'=>1, 'sort_order'=>0
		]);
	}

	// The stock extension/other controller deletes registration and settings before
	// invoking uninstall(). Stop that controller before the retention hook runs.
	public function guardRemoval(string &$route = '', array &$args = []): void {
		$code = $this->request->get['code'] ?? '';
		if (strcasecmp($route, 'extension/other.uninstall') !== 0 || !is_string($code)
			|| strcasecmp(trim(basename($code)), 'updater') !== 0) return;
		try {
			if (!$this->authenticated() || !$this->user->hasPermission('modify','extension/other')
				|| ($this->request->get['extension'] ?? '') !== 'ocn_updater') throw new \RuntimeException('conflict');
			$this->components()->assertRemovable(true);
		} catch (\Throwable) {
			$route = self::ROUTE . '.removalBlocked';
		}
	}

	public function removalBlocked(): void {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(['error'=>$this->language->get('error_removal')]));
	}

	// OpenCart registers session close and GC before controllers. On exit its
	// OPTIMIZE TABLE can implicitly commit an unfinished transaction. Never
	// share that connection with a package or core write, including on RE2.
	protected function migrationDb(): object {
		$config = $this->config;
		return new \Opencart\System\Library\DB(
			$config->get('db_engine'), $config->get('db_hostname'), $config->get('db_username'),
			$config->get('db_password'), $config->get('db_database'), $config->get('db_port'),
			$config->get('db_ssl_key'), $config->get('db_ssl_cert'), $config->get('db_ssl_ca')
		);
	}

	private function service(bool $write = false): \OcnUpdater\Updater {
		require_once DIR_EXTENSION . 'ocn_updater/system/library/updater.php';

		return new \OcnUpdater\Updater($write ? $this->migrationDb() : $this->db, $this->config->get('config_language_admin') === 'ru-ru');
	}

	private function components(bool $write = false): \OcnUpdater\Components {
		require_once DIR_EXTENSION . 'ocn_updater/system/library/components.php';

		return new \OcnUpdater\Components($write ? $this->migrationDb() : $this->db, $this->config->get('config_language_admin') === 'ru-ru');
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
			$report['backup'], $report['can_apply'], $report['can_rollback'], array_column($report['checks'], 'ok'),
			$report['from'] ?? '', $report['can_previous'] ?? false, $report['previous'] ?? ''
		]));
	}

	private function backupInstalled(): bool {
		return (bool)$this->db->query("SELECT 1 FROM `" . DB_PREFIX . "extension` WHERE `extension` = 'ocn_backup' AND `type` = 'module' AND `code` = 'backup' LIMIT 1")->num_rows;
	}

	private function canManageBackup(): bool {
		if (!$this->canModify()) return false;
		require_once DIR_EXTENSION . 'ocn_updater/system/library/backup_panel.php';
		foreach (\OcnUpdater\BackupPanel::ACCESS as $route) {
			if (!$this->user->hasPermission('access', $route)) return false;
		}
		foreach (\OcnUpdater\BackupPanel::MODIFY as $route) {
			if (!$this->user->hasPermission('modify', $route)) return false;
		}
		return true;
	}

	public function backupTask(): void {
		if (!$this->canPost()) {
			// OpenCart sends queued status headers only with a non-empty body.
			$this->response->setOutput('Request rejected');
			return;
		}
		if (!$this->canManageBackup() || !$this->backupInstalled()) {
			$this->response->addHeader('HTTP/1.1 403 Forbidden');
			$this->response->setOutput('Forbidden');
			return;
		}
		$post = $this->request->post;
		$notice = 'error_confirm';
		if (($post['confirm'] ?? '') === '1' && ($post['offline'] ?? '') === '1') {
			try {
				(new \OcnUpdater\BackupPanel($this->db))->request((int)$this->user->getId(), $post['operation'] ?? '', $post['revision'] ?? '');
				$notice = 'success_backup_queued';
			} catch (\Throwable $e) {
				$notice = 'package_error_changed';
			}
		}
		$this->session->data['ocn_updater_package_notice'] = $notice;
		$this->response->redirect($this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token']) . '#backup-task', 303);
	}

	private function backupService(string $revision): \OcnBackup\UpdatePoint {
		if (!$this->user->hasPermission('access', 'extension/ocn_backup/module/backup')
			|| !$this->user->hasPermission('modify', 'extension/ocn_backup/permission/create')) {
			throw new \RuntimeException('point');
		}

		require_once DIR_EXTENSION . 'ocn_backup/system/library/runtime.php';
		require_once DIR_EXTENSION . 'ocn_backup/system/library/update_point.php';

		$context = [
			'root' => dirname(DIR_APPLICATION), 'admin' => rtrim(DIR_APPLICATION, '/'),
			'storage' => rtrim(DIR_STORAGE, '/'), 'host' => DB_HOSTNAME, 'port' => DB_PORT,
			'database' => DB_DATABASE, 'prefix' => DB_PREFIX, 'core' => VERSION
		];
		$engine = \OcnBackup\Runtime::open($context['root'], DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
		return new \OcnBackup\UpdatePoint($engine, $revision, $context);
	}

	private function backupProgress(): array {
		$pending = $this->session->data['ocn_updater_pending'];
		try {
			$progress = $this->backupService($pending['revision'])->progress($pending['ticket']);
			if ($progress['state'] === 'ready') {
				$progress['point_confirm'] = $pending['nonce'];
				$progress['revision'] = $pending['revision'];
				$progress['target'] = $pending['target'];
			}
			return $progress;
		} catch (\Throwable) {
			return ['state' => 'failed'];
		}
	}

	public function progress(): void {
		if (!$this->canView() || !$this->canModify() || !$this->backupInstalled() || empty($this->session->data['ocn_updater_pending'])) {
			$this->response->addHeader('HTTP/1.1 403 Forbidden');
			return;
		}
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($this->backupProgress()));
	}

	private function protect(string $revision, callable $inspect, string $target = 're'): bool {
		unset($this->session->data['ocn_updater_point']);
		$mask = umask(0077);
		set_error_handler(static function (): never {
			throw new \RuntimeException('point');
		});
		try {
			$pending = $this->session->data['ocn_updater_pending'] ?? null;
			if (!$this->backupInstalled()) {
				if ($pending) throw new \RuntimeException('point');
				return true;
			}
			$point = $this->backupService($revision);
			if (!$pending || $pending['revision'] !== $revision || $pending['target'] !== $target) {
				$ticket = $point->queue();
				$nonce = bin2hex(random_bytes(32));
				$this->session->data['ocn_updater_pending'] = compact('revision', 'ticket', 'target', 'nonce');
				return false;
			}
			$state = $point->progress($pending['ticket'])['state'];
			if (in_array($state, ['queued','pending','running','verifying'], true)) return false;
			if ($state !== 'ready' || $inspect() !== $revision) throw new \RuntimeException('point');
			if (($this->request->post['point_confirm'] ?? null) !== $pending['nonce']) return false;
			$result = $point->consume($pending['ticket']);
			if (($result['contract'] ?? null) !== 1 || ($result['verified'] ?? null) !== true
				|| $result['revision'] !== $revision || !preg_match('/^[a-f0-9]{32}$/D', $result['id'])) {
				throw new \RuntimeException('point');
			}
			$this->session->data['ocn_updater_point'] = $result['id'];
			unset($this->session->data['ocn_updater_pending']);
			return true;
		} catch (\Throwable) {
			unset($this->session->data['ocn_updater_pending']);
			throw new \RuntimeException('point');
		} finally {
			restore_error_handler();
			umask($mask);
		}
	}

	public function diagnostics(): void {
		$this->response->addHeader('Cache-Control: private, no-store');
		if (!$this->canView()) {
			$this->response->addHeader('HTTP/1.1 403 Forbidden');
			return;
		}
		try {
			$root = DIR_EXTENSION . 'ocn_updater/';
			$meta = json_decode((string)@file_get_contents($root . 'install.json'), true);
			$kit = json_decode((string)@file_get_contents($root . 'system/library/kit/kit.json'), true);
			try {
				$checks = $this->service()->inspect()['diagnostics'];
			} catch (\Throwable) {
				$checks = [];
			}
			$report = $this->activity()->diagnostics([
				'opencart' => VERSION, 're' => defined('OCN_RE_VERSION') ? OCN_RE_VERSION : '',
				'php' => PHP_VERSION, 'updater' => $meta['version'] ?? '', 'kit' => $kit['version'] ?? ''
			], $checks);
			$json = json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
		} catch (\Throwable) {
			$this->response->addHeader('HTTP/1.1 503 Service Unavailable');
			return;
		}
		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->addHeader('X-Content-Type-Options: nosniff');
		$this->response->addHeader('Content-Disposition: attachment; filename="ocn-updater-' . gmdate('Ymd-His') . '.json"');
		$this->response->setOutput($json . "\n");
	}

	// CLI recovery and the web server do not share OPcache. Never replay a write.
	private function refreshRecoveredCore(): bool {
		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'GET'
			|| isset($this->request->get['ocn_reloaded']) || !defined('OCN_RE_VERSION')
			|| OCN_RE_VERSION !== '4.1.0.4.RE6' || !function_exists('opcache_invalidate')) {
			return false;
		}
		$file = DIR_SYSTEM . 'startup.php';
		$source = @file_get_contents($file);
		if (!$source || !str_contains($source, "define('OCN_RE_VERSION', '4.1.0.4.RE5');")) {
			return false;
		}
		$patch = require dirname(__DIR__, 3) . '/system/library/patch6.php';
		if (hash('sha256', $source) !== $patch['files']['system/startup.php']['from']) {
			return false;
		}
		foreach ($patch['files'] as $path => $item) {
			if (!str_ends_with($path, '.php')) continue;
			$target = str_starts_with($path, 'admin/') ? DIR_APPLICATION . substr($path, 6) : dirname(DIR_SYSTEM) . '/' . $path;
			if (is_file($target)) @opcache_invalidate($target, true);
		}
		return true;
	}

	public function index(): void {
		if (!$this->canView()) {
			$this->response->addHeader('HTTP/1.1 403 Forbidden');
			return;
		}

		if ($this->refreshRecoveredCore()) {
			$this->response->addHeader('Cache-Control: no-store');
			$this->response->redirect($this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token'] . '&ocn_reloaded=1'), 303);
			return;
		}
		$this->response->addHeader('Cache-Control: no-store');
		$this->load->language(self::ROUTE);
		$this->document->setTitle($this->language->get('heading_title'));
		$query = 'user_token=' . $this->session->data['user_token'];
		$root = dirname(__DIR__, 3);
		$package = json_decode((string)@file_get_contents($root . '/install.json'), true);
		$kit = json_decode((string)@file_get_contents($root . '/system/library/kit/kit.json'), true);
		$compat = $package['compatibility'] ?? [];
		$data['version_rows'] = [
			'updater' => ['name' => 'OCN Updater', 'version' => $package['version'] ?? '', 'repo' => 'ruOpenCart/ocn-updater', 'docs' => 'https://opencart.name/projects/ocn/updater'],
			'kit' => ['name' => 'OCN Kit', 'version' => $kit['version'] ?? '', 'repo' => 'ruOpenCart/ocn-kit', 'docs' => 'https://opencart.name/projects/ocn/kit'],
			'opencart' => ['name' => 'OpenCart', 'version' => VERSION, 'repo' => 'opencart/opencart', 'docs' => 'https://opencart.name/'],
			'php' => ['name' => 'PHP', 'version' => PHP_VERSION, 'repo' => 'php/php-src', 'docs' => 'https://www.php.net/manual/' . ($this->config->get('config_language_admin') === 'ru-ru' ? 'ru' : 'en') . '/']
		];
		foreach (['opencart' => VERSION, 'php' => PHP_VERSION] as $key => $version) {
			$minimum = $compat[$key . '_min'] ?? '';
			$tested = $compat[$key . '_tested'] ?? [];
			$data['version_rows'][$key]['min'] = $minimum;
			$data['version_rows'][$key]['tested'] = $tested;
			$data['version_rows'][$key]['status'] = !$minimum ? 'unknown' : (version_compare($version, $minimum, '<')
				? 'below' : (!$tested ? 'meets' : (in_array($version, $tested, true) ? 'tested' : 'untested')));
		}
		$data['home'] = $this->url->link('common/dashboard', $query);
		$data['refresh'] = $this->url->link(self::ROUTE, $query);
		$data['modify'] = $this->canModify();
		$data['notice'] = $this->session->data['ocn_updater_notice'] ?? '';
		unset($this->session->data['ocn_updater_notice']);
		$data['package_notice'] = $this->session->data['ocn_updater_package_notice'] ?? '';
		unset($this->session->data['ocn_updater_package_notice']);
		$data['backup_installed'] = $this->backupInstalled();
		if ($data['backup_installed'] && $this->user->hasPermission('access', 'extension/ocn_backup/module/backup')) {
			$data['backup_link'] = $this->url->link('extension/ocn_backup/module/backup', $query);
			try {
				if ($this->canManageBackup()) {
					$data['backup_task'] = (new \OcnUpdater\BackupPanel($this->db))->view();
					$data['backup_action'] = $this->url->link(self::ROUTE . '.backupTask', $query);
				}
			} catch (\Throwable $e) {
				$data['backup_task'] = ['state'=>'blocked'];
			}
		}
		if ($data['modify']) {
			$data['queue'] = $this->session->data['ocn_batch'] ?? [];
			$data['advance'] = !empty($this->session->data['ocn_batch_advance']);
		}
		unset($this->session->data['ocn_batch_advance']);
		if ($data['backup_installed'] && $data['modify'] && !empty($this->session->data['ocn_updater_pending'])) {
			$data['backup_progress'] = $this->backupProgress();
			$data['backup_poll'] = $this->url->link(self::ROUTE . '.progress', $query);
			$data['backup_target'] = $this->session->data['ocn_updater_pending']['target'];
		}
		$data['backup_point'] = $this->session->data['ocn_updater_point'] ?? '';
		unset($this->session->data['ocn_updater_point']);

		// Even a disabled or misconfigured protection hook must not hide emergency recovery.
		if ($data['modify']) {
			try {
				$this->registerGuard();
			} catch (\Throwable) {
				$data['guard_failed'] = true;
			}
		}
		try {
			$report = $this->service()->inspect();
			$data['revision'] = $this->revision($report);
			$data['report'] = $report;
			foreach (['apply'=>'apply', 'rollback'=>'rollback', 'previous'=>'rollbackPrevious'] as $action=>$method) {
				if ($action === 'apply' && !empty($data['guard_failed'])) continue;
				if ($data['modify'] && !empty($report['can_' . $action])) {
					$data['actions'][$action] = $this->url->link(self::ROUTE . '.' . $method, $query);
				}
			}
		} catch (\Throwable $e) {
			$data['inspection_failed'] = true;
		}

		try {
			$rows = $this->components()->listing();
			foreach ($rows as &$row) {
				if ($row['code'] === 'ocn_backup' && ($data['backup_task']['action'] ?? '') === 'install'
					&& $row['current'] === '1.6.0') {
					$row['state'] = 'available';
					$row['latest'] = '1.7.0';
					$row['url'] = '';
					$row['stale'] = false;
					$row['checked'] = '';
					$row['retry'] = '';
				}
				// Only link to release pages, never to arbitrary URLs returned in remote metadata.
				if (!preg_match('~^https://github\.com/ruOpenCart/[a-zA-Z0-9_-]+/releases/(?:tag/[a-zA-Z0-9_.+-]+|latest)$~D', $row['url'])) {
					$row['url'] = '';
				}
				if (in_array($row['code'], ['re', 'ocn_backup'], true) || !$this->canChangePackage($row['code'])) {
					$row['can_preview'] = $row['can_update'] = $row['can_restore'] = false;
				}
				if ($row['can_update'] && $row['code'] !== 'ocn_updater') {
					$data['selectable'] = true;
				}
				if ($row['code'] === 'ocn_updater') {
					$data['updater_release'] = $row;
				}
			}
			unset($row);
			$data['components'] = $rows;
			if ($data['modify']) {
				foreach (['refresh', 'variantsBeta', 'editorBeta', 'preview', 'update', 'restore', 'batch'] as $action) {
					$data['component_actions'][$action] = $this->url->link(self::ROUTE . '.' . $action, $query);
				}
			}
		} catch (\Throwable $e) {
			$data['components_failed'] = true;
		}

		$data['schedule_notice'] = $this->session->data['ocn_updater_schedule_notice'] ?? '';
		unset($this->session->data['ocn_updater_schedule_notice']);
		try {
			$activity = $this->activity();
			$activity->install();
			$data['schedule'] = $activity->settings();
			$data['history'] = $activity->history();
			$data['errors'] = $activity->history(true);
			$data['diagnostics'] = $this->url->link(self::ROUTE . '.diagnostics', $query);
			if ($data['modify']) {
				$data['schedule_action'] = $this->url->link(self::ROUTE . '.schedule', $query);
			}
		} catch (\Throwable) {
			$data['activity_failed'] = true;
		}

		$language = (string)$this->config->get('config_language_admin');
		$renderNotice = require $root . '/system/library/kit/notice.php';
		$data['ocn_notice'] = $renderNotice($language, $this->registry, self::ROUTE);
		$data['notice_archive'] = $renderNotice($language, null, '', true);
		$kit = 'extension/ocn_updater/kit/';
		$data['header'] = $this->load->controller('common/header') . $this->load->view($kit . 'ui_assets');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$data['heading_title'] = $this->language->get('text_center');
		$data['parents'] = [['text'=>$this->language->get('text_home'), 'href'=>$this->url->link('common/dashboard', $query, true)]];
		$data['dialogs'] = $this->confirmationDialogs($data);
		if (!empty($data['schedule_action'])) {
			$data['schedule_actions'] = $this->load->view($kit . 'ui_actions', [
				'actions'=>$this->load->view(self::ROUTE . '_submit', [
					'form'=>'ocn-schedule', 'label'=>$this->language->get('button_save_daily')
				])
			]);
		}
		$data['panel'] = $this->load->view(self::ROUTE, $data);
		$this->response->setOutput($this->load->view($kit . 'ui_page', $data));
	}

	public function noticePreference(): void {
		require_once dirname(__DIR__, 3) . '/system/library/kit/notice_preference.php';
		\Opencart\System\Library\Extension\OcnUpdater\Kit\NoticePreference::respond($this->registry, self::ROUTE);
	}

	private function confirmationDialogs(array &$data): string {
		$dialogs = '';
		$label = fn(string $key): string => $this->language->get($key);
		$progress = $data['backup_progress'] ?? [];
		$point = static fn(string $target, string $revision): string =>
			($progress['target'] ?? '') === $target && ($progress['revision'] ?? '') === $revision
				? ($progress['point_confirm'] ?? '') : '';
		foreach ($data['actions'] ?? [] as $action=>$url) {
			$apply = $action === 'apply';
			$report = $data['report'];
			$revision = $data['revision'];
			$target = $report[$apply ? 'target' : ($action === 'previous' ? 'previous' : 'from')] ?? '';
			$submit = !$apply ? 'button_rollback' : (!$data['backup_installed'] ? 'button_apply'
				: ($point('re', $revision) !== '' ? 'button_point_apply' : 'button_point_queue'));
			$title = $label($submit) . ' · ' . $target;
			$data['core_confirm_labels'][$action] = $title;
			$dialogs .= $this->confirmationDialog([
				'id'=>'ocn-re-' . $action, 'title'=>$title, 'context_label'=>$label('tab_re'), 'label'=>$title,
				'action'=>$url, 'revision'=>$revision, 'target'=>$apply ? 're' : '',
				'point'=>$apply ? $point('re', $revision) : '', 'acknowledge'=>$label($apply ? 'confirm_apply' : 'confirm_rollback'),
				'danger'=>!$apply
			]);
		}
		foreach ($data['components'] ?? [] as $row) {
			foreach (['update','restore'] as $action) {
				if (empty($data['component_actions'][$action]) || empty($row['can_' . $action])) continue;
				$update = $action === 'update';
				$code = $row['code'];
				$confirmed = $update ? $point($code, $row['revision']) : '';
				$dialogs .= $this->confirmationDialog([
					'id'=>'ocn-' . $action . '-' . $code, 'title'=>$label('button_' . $action),
					'context_label'=>$row['name'] . ' · ' . $row['current'] . ' → ' . $row[$update ? 'latest' : 'previous'],
					'action'=>$data['component_actions'][$action], 'revision'=>$row['revision'], 'kind'=>$action, 'code'=>$code,
					'target'=>$update ? $code : '', 'point'=>$confirmed, 'acknowledge'=>$label('confirm_' . $action),
					'description'=>$update ? '' : $label('text_restore_data'), 'danger'=>!$update,
					'label'=>$label($update && $data['backup_installed']
						? ($confirmed !== '' ? 'button_point_apply' : 'button_point_queue') : 'submit_' . $action)
				]);
			}
		}
		$queue = $data['queue'] ?? [];
		if (($queue['status'] ?? '') === 'planned' && !empty($data['component_actions']['batch'])) {
			$confirmed = $point('batch', $queue['revision']);
			$dialogs .= $this->confirmationDialog([
				'id'=>'ocn-batch-confirm', 'title'=>$label('button_begin'), 'context_label'=>$label('text_batch'),
				'label'=>$label(!$data['backup_installed'] ? 'button_begin' : ($confirmed !== '' ? 'button_point_apply' : 'button_point_queue')),
				'action'=>$data['component_actions']['batch'], 'step'=>'start', 'revision'=>$queue['revision'],
				'target'=>'batch', 'point'=>$confirmed, 'acknowledge'=>$label('confirm_batch'), 'danger'=>false
			]);
		}
		$backup = $data['backup_task'] ?? [];
		if (!empty($backup['action'])) {
			$operation = $backup['action'];
			$install = $operation === 'install';
			$title = $label('backup_btn_' . $operation);
			$dialogs .= $this->confirmationDialog([
				'id'=>'ocn-backup-confirm', 'title'=>$title, 'context_label'=>'OCN Backup', 'label'=>$title,
				'action'=>$data['backup_action'], 'revision'=>$backup['revision'], 'operation'=>$operation, 'danger'=>!$install,
				'tested'=>$install ? $label('backup_tested') . ' ' . $backup['tested'] . ' UTC' : '',
				'sha'=>$install ? $backup['sha'] : '', 'offline'=>$label('backup_offline'), 'acknowledge'=>$label('backup_risk')
			]);
		}
		return $dialogs;
	}

	private function confirmationDialog(array $form): string {
		$form['action'] = htmlspecialchars_decode($form['action'], ENT_QUOTES);
		return $this->load->view('extension/ocn_updater/kit/ui_dialog', [
			'id'=>$form['id'], 'title'=>$form['title'], 'context_label'=>$form['context_label'],
			'close_label'=>$this->language->get('button_dialog_close'), 'cancel_label'=>$this->language->get('button_dialog_cancel'),
			'body'=>$this->load->view(self::ROUTE . '_confirm', $form),
			'actions'=>$this->load->view(self::ROUTE . '_submit', [
				'form'=>$form['id'] . '-form', 'label'=>$form['label'], 'danger'=>$form['danger'], 'confirmation'=>true
			])
		]);
	}

	public function schedule(): void {
		if (!$this->canPost()) {
			return;
		}
		$choice = $this->request->post['enabled'] ?? null;
		$notice = 'error_schedule';
		if (in_array($choice, ['0', '1'], true)) {
			try {
				$activity = $this->activity();
				$activity->install();
				$this->registerHeader();
				$this->load->model('setting/cron');
				if ($choice === '0') {
					$activity->schedule(false);
				}
				$this->model_setting_cron->deleteCronByCode(self::CRON);
				if ($choice === '1') {
					// OpenCart may run slightly early. The service gates requests to one per day.
					$this->model_setting_cron->addCron(self::CRON, 'OCN: Daily GitHub release check', 'hour', 'extension/ocn_updater/cron/updater', true);
					$activity->schedule(true);
				}
				$notice = 'success_schedule';
			} catch (\Throwable) {
				$notice = 'error_schedule';
			}
		}
		$this->session->data['ocn_updater_schedule_notice'] = $notice;
		$this->response->redirect($this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token']) . '#ocn-activity', 303);
	}

	public function apply(): void {
		$this->change('apply');
	}

	public function rollback(): void {
		$this->change('rollback');
	}

	public function rollbackPrevious(): void {
		$this->change('previous');
	}

	private function canChangePackage(string $code): bool {
		return $code !== 'ocn_theme_ai_simple' || $this->user->hasPermission('modify', 'marketplace/modification');
	}

	private function canPost(): bool {
		if (!$this->canView() || !$this->canModify()) {
			$this->response->addHeader('HTTP/1.1 403 Forbidden');
			return false;
		}

		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
			$this->response->addHeader('HTTP/1.1 405 Method Not Allowed');
			$this->response->addHeader('Allow: POST');
			return false;
		}
		return true;
	}

	private function change(string $action): void {
		if (!$this->canPost()) {
			return;
		}

		$notice = 'error_confirm';
		if (($this->request->post['confirm'] ?? null) === '1') {
			try {
				$service = $this->service(true);
				if ($action === 'apply') $this->registerGuard();
				$report = $service->inspect();
				$notice = 'error_changed';
				if (!empty($report['can_' . $action]) && $this->revision($report) === ($this->request->post['revision'] ?? null)) {
					$notice = '';
					if ($action !== 'apply' || $this->protect($this->revision($report), fn() => $this->revision($service->inspect()))) {
						if ($action === 'previous') $service->rollbackPrevious();
						else $service->{$action}();
						$notice = $action === 'apply' ? 'success_apply' : 'success_rollback';
					}
				}
			} catch (\Throwable $e) {
				$notice = $e->getMessage() === 'point' ? 'error_point' : ($action === 'apply' ? 'error_apply' : 'error_rollback');
			}
		}

		$this->session->data['ocn_updater_notice'] = $notice;
		$this->response->redirect($this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token']) . '#ocn-re', 303);
	}

	public function refresh(): void {
		$this->componentAction('refresh');
	}

	public function variantsBeta(): void {
		$this->componentAction('refresh', 'ocn_product_variants');
	}

	public function editorBeta(): void {
		$this->componentAction('refresh', 'ocn_product_editor');
	}

	public function preview(): void {
		$this->componentAction('preview');
	}

	public function update(): void {
		$this->componentAction('update');
	}

	public function restore(): void {
		$this->componentAction('restore');
	}

	public function batch(): void {
		if (!$this->canPost()) return;
		$post = $this->request->post;
		$session = &$this->session->data;
		$state = $session['ocn_batch'] ?? [];
		$action = $post['action'] ?? '';
		$anchor = '#ocn-batch';
		unset($session['ocn_batch_advance']);
		try {
			require_once DIR_EXTENSION . 'ocn_updater/system/library/batch.php';
			$batch = new \OcnUpdater\Batch($this->components(true));
			if ($action !== 'cancel' && !$this->canChangePackage('ocn_theme_ai_simple')
				&& (isset($post['selected']['ocn_theme_ai_simple']) || in_array('ocn_theme_ai_simple', array_column($state['items'] ?? [], 'code'), true))) {
				throw new \RuntimeException('changed');
			}
			if ($action === 'plan' && !$state && is_array($post['selected'] ?? null)) {
				$state = $batch->plan($post['selected']);
				$state['backup_required'] = $this->backupInstalled();
			} elseif (!$state || ($post['revision'] ?? '') !== $state['revision']) {
				throw new \RuntimeException('changed');
			} elseif ($action === 'cancel') {
				if (($session['ocn_updater_pending']['target'] ?? '') === 'batch') unset($session['ocn_updater_pending']);
				$state = [];
				$anchor = '#ocn-components';
			} elseif ($action === 'start' && $state['status'] === 'planned') {
				if (($post['confirm'] ?? '') !== '1') throw new \RuntimeException('confirm');
				if ($state['backup_required'] !== $this->backupInstalled()) throw new \RuntimeException('changed');
				$revision = $batch->inspect($state);
				if ($this->protect($revision, fn() => $batch->inspect($state), 'batch')) {
					$state = $batch->start($state);
				} else {
					$anchor = '#ocn-backup-progress';
				}
			} elseif ($action === 'step' && is_string($post['step'] ?? null)) {
				$state = $batch->step($state, $post['step']);
			} else {
				throw new \RuntimeException('changed');
			}
			$session['ocn_batch'] = $state;
			$session['ocn_batch_advance'] = ($state['status'] ?? '') === 'running';
		} catch (\Throwable $e) {
			$session['ocn_updater_package_notice'] = match ($e->getMessage()) {
				'confirm' => 'error_confirm', 'point' => 'error_point', default => 'package_error_changed'
			};
			$anchor = '#ocn-components';
		}
		$this->response->redirect($this->url->link(self::ROUTE, 'user_token=' . $session['user_token']) . $anchor, 303);
	}

	private function componentAction(string $action, string $betaCode = ''): void {
		if (!$this->canPost()) {
			if ($betaCode || $action === 'restore') {
				// OpenCart sends queued headers only when the response has a body.
				$this->response->addHeader('Content-Type: text/plain; charset=UTF-8');
				$this->response->setOutput('Request rejected.');
			}
			return;
		}

		$code = $this->request->post['code'] ?? '';
		$batch = $action === 'refresh' && ($this->request->server['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
		$notice = 'package_error_changed';
		try {
			if (!is_string($code) || ($code === '' && $action !== 'refresh')) {
				throw new \RuntimeException('changed');
			}
			$service = $this->components($action !== 'refresh');
			if ($code !== '') {
				$rows = array_column($service->listing(), null, 'code');
				if (!isset($rows[$code]) || ($action !== 'refresh' && !$this->canChangePackage($code))) {
					throw new \RuntimeException('changed');
				}
			}

			if ($action === 'refresh') {
				if ($betaCode && ($code !== $betaCode || ($this->request->post['confirm'] ?? null) !== '1')) throw new \RuntimeException('changed');
				$service->refresh($code, false, $betaCode ? [
					'target'=>$this->request->post['target'] ?? null,
					'revision'=>$this->request->post['revision'] ?? null
				] : null);
				$notice = 'success_refresh';
			} elseif ($action !== 'preview' && ($this->request->post['confirm'] ?? null) !== '1') {
				$notice = 'error_confirm';
			} else {
				$row = $rows[$code];
				if (!in_array($code, ['re', 'ocn_backup'], true) && !empty($row['can_' . $action])
					&& $row['revision'] !== '' && $row['revision'] === ($this->request->post['revision'] ?? null)) {
					$notice = '';
					$approved = true;
					if ($action === 'update') {
						$approved = $this->protect($row['revision'], static function () use ($service, $code): string {
							$current = array_column($service->listing(), null, 'code')[$code] ?? [];
							return !empty($current['can_update']) ? $current['revision'] : '';
						}, $code);
					}
					if ($approved) {
						$service->{$action}($code, $row['revision']);
						$notice = 'success_' . $action;
					}
				}
			}
		} catch (\Throwable $e) {
			$error = $e instanceof \RuntimeException ? $e->getMessage() : '';
			$allowed = ['network', 'missing', 'forbidden', 'rate_limit', 'unverified', 'incompatible', 'conflict', 'busy', 'backup', 'point', 'changed', 'failed', 'recovery', 'schema', 'data', 'stock'];
			$notice = 'package_error_' . (in_array($error, $allowed, true) ? $error : 'failed');
		}

		if ($batch) {
			$this->load->language(self::ROUTE);
			$this->response->addHeader('Cache-Control: no-store');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($notice === 'success_refresh' ? ['success' => true] : ['error' => $this->language->get($notice)]));
			return;
		}

		$this->session->data['ocn_updater_package_notice'] = $notice;
		$anchor = match (true) {
			$action === 'refresh' && $betaCode === '' && ($this->request->post['view'] ?? '') === 'version' => '#ocn-version',
			!empty($this->session->data['ocn_updater_pending']) => '#ocn-backup-progress',
			default => '#ocn-components'
		};
		$this->response->redirect($this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token']) . $anchor, 303);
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
		$this->components()->install();
		$this->registerGuard();
		$this->activity()->install();
		$this->registerHeader();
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
		$this->components()->assertRemovable();
		$this->activity()->install();
		if ($this->activity()->settings()['enabled']) {
			$this->activity()->schedule(false);
		}
		$this->load->model('setting/cron');
		$this->model_setting_cron->deleteCronByCode(self::CRON);
		unset($this->session->data['ocn_updater_schedule_notice'], $this->session->data['ocn_batch'], $this->session->data['ocn_batch_advance']);
		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode(self::GUARD);
		$this->model_setting_event->deleteEventByCode(self::HEADER);
		$this->model_setting_event->deleteEventByCode(self::MENU);
		$this->load->model('setting/setting');
		$this->model_setting_setting->deleteSetting('other_updater');
		unset($this->session->data['ocn_updater_notice'], $this->session->data['ocn_updater_package_notice']);
	}
}
