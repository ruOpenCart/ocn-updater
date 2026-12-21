<?php
// php tests/ui.php [path/to/upload]
declare(strict_types=1);

use Opencart\Admin\Controller\Extension\OcnUpdater\Event\Menu;
use Opencart\Admin\Controller\Extension\OcnUpdater\Other\Updater;
use Opencart\System\Engine\{Config, Registry};
use Opencart\System\Library\Language;

if (PHP_SAPI !== 'cli') exit;
define('DIR_EXTENSION', __DIR__ . '/ui/');
$root = rtrim($argv[1] ?? dirname(__DIR__, 3) . '/upload', '/\\') . '/';
$admin = dirname(__DIR__) . '/ocn_updater.ocmod/admin/';
require $root . 'system/storage/vendor/autoload.php';
foreach (['registry', 'controller', 'config'] as $name) {
	require $root . 'system/engine/' . $name . '.php';
}
require $root . 'system/library/language.php';
require $admin . 'controller/event/menu.php';
require $admin . 'controller/other/updater.php';

function checkUI(bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
}

foreach (['ru-ru', 'en-gb'] as $locale) {
	$r = new Registry();
	$r->set('config', $config = new Config());
	$config->set('config_language_admin', $locale);
	$r->set('language', $language = new Language($locale));
	$language->addPath($admin . 'language/');
	$language->addPath('extension/ocn_updater', $admin . 'language/');
	$language->set('text_system', 'System');
	$r->set('db', $db = (object)['calls' => [], 'fail' => '', 'report' => [
		'current' => '4.1.0.4.RE1', 'target' => '4.1.0.4.RE2', 'state' => 'ready',
		'checks' => [['label' => 'PHP', 'ok' => true, 'detail' => '<script>']],
		'files' => ['<script>'], 'components' => [['code' => '<script>', 'version' => '1.0.0']],
		'can_apply' => true, 'can_rollback' => false, 'backup' => ''
	]]);
	$token = bin2hex(random_bytes(16));
	$r->set('session', $session = (object)['data' => ['user_token' => $token]]);
	$r->set('request', $request = (object)['get' => ['user_token' => $token], 'post' => [], 'server' => ['REQUEST_METHOD' => 'POST']]);
	$r->set('user', $user = new class {
		public bool $access = true;
		public string $denied = '';
		public function hasPermission($kind, $route) { return $kind === 'access' ? $this->access : $this->denied !== $route; }
		public function isLogged() { return true; }
	});
	$r->set('url', new class {
		public function link($route, $args) { return 'index.php?route=' . $route . '&amp;' . $args; }
	});
	$r->set('document', new class {
		public function setTitle($title) {}
	});
	$r->set('response', $response = new class {
		public $output = '', $status = 0;
		public function setOutput($text) { $this->output = $text; }
		public function addHeader($value) { if (str_starts_with($value,'HTTP/')) $this->status = (int)explode(' ', $value)[1]; }
		public function redirect($url, $code) { $this->status = $code; }
	});
	$r->set('model_setting_event', $events = new class {
		public array $rows = [];
		public function addEvent($row) { $this->rows[$row['code']][] = $row; }
		public function deleteEventByCode($code) { unset($this->rows[$code]); }
	});
	$r->set('model_setting_setting', new class($config) {
		public function __construct(private Config $config) {}
		public function editSetting($group, $values) { $this->config->set('other_updater_status', $values['other_updater_status']); }
		public function deleteSetting($group) { $this->config->set('other_updater_status', '0'); }
	});
	$r->set('load', $load = new class($language, $admin) {
		public array $values;
		private Twig\Environment $twig;
		private array $labels;
		public function __construct(private Language $language, string $admin) {
			$this->twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($admin . 'view/template'), ['autoescape' => false]);
		}
		public function model($route) {}
		public function controller($route) { return ''; }
		public function language($route, $prefix = '') { $this->labels = $this->language->load($route, $prefix); }
		public function view($route, $data) {
			$this->values = $data;
			return $this->twig->render('other/updater.twig', $data + $this->labels);
		}
	});
	$controller = new Updater($r);
	$controller->install();
	checkUI(!$db->calls, 'Direct install must be ignored');
	$request->get['route'] = 'extension/other.install';
	$controller->install();
	$controller->install();
	checkUI(count($events->rows['ocn_updater_system_menu']) === 1, 'Unique menu event');
	$db->calls = [];
	$nav = new Menu($r);
	$route = 'common/column_left';
	$data = ['menus' => []];
	$user->access = false;
	$nav->index($route, $data);
	$controller->index();
	checkUI(!$data['menus'] && $response->status === 403, 'No sidebar or report without access');
	$user->access = true;
	$nav->index($route, $data);
	$nav->index($route, $data);
	checkUI($data['menus'][0]['id'] === 'menu-system' && count($data['menus'][0]['children']) === 1, 'System menu');
	checkUI($data['menus'][1]['id'] === 'menu-ocn' && count($data['menus'][1]['children']) === 1, 'Unique OCN shortcut');
	checkUI($data['menus'][1]['children'][0]['href'] === $data['menus'][0]['children'][0]['href'] . '#ocn', 'Same route, independent menu branches');
	$controller->index();
	checkUI($db->ru === ($locale === 'ru-ru'), 'Service language');
	checkUI(str_contains($response->output, 'updater.apply&amp;user_token=') && !str_contains($response->output, '<script>'), 'Local form and escaped fields');
	$request->post = ['revision' => $load->values['revision']];
	$controller->apply();
	checkUI($session->data['ocn_updater_notice'] === 'error_confirm', 'Explicit confirmation');
	$request->post['confirm'] = '1';
	foreach (['marketplace/installer','extension/ocn_updater/other/updater'] as $denied) {
		$user->denied = $denied;
		$controller->index();
		checkUI(!str_contains($response->output, '<form'), 'Read only');
		$controller->apply();
		checkUI($response->status === 403, 'Insufficient permissions');
	}
	$user->denied = '';
	$request->server['REQUEST_METHOD'] = 'GET';
	$controller->apply();
	checkUI($response->status === 405, 'POST required');
	$request->server['REQUEST_METHOD'] = 'POST';
	unset($request->get['user_token']);
	$controller->apply();
	checkUI($response->status === 403, 'Session token required');
	$request->get['user_token'] = $token;
	$db->report['files'][] = 'extra.php';
	$controller->apply();
	checkUI(!$db->calls && $session->data['ocn_updater_notice'] === 'error_changed', 'Reject changed scope');
	$controller->index();
	$request->post['revision'] = $load->values['revision'];
	$db->fail = 'apply';
	$controller->apply();
	checkUI($session->data['ocn_updater_notice'] === 'error_apply', 'No false success');
	$db->fail = '';
	$controller->apply();
	checkUI($response->status === 303 && $db->calls === ['apply'], 'Confirmed apply');
	$db->report['can_apply'] = false;
	$db->report['can_rollback'] = true;
	$db->report['backup'] = '2026-12-20 12:34';
	$db->report['state'] = 'applied';
	$controller->index();
	checkUI(str_contains($response->output, 'updater.rollback&amp;user_token=') && !str_contains($response->output, 'updater.apply'), 'Rollback form');
	$request->post['revision'] = $load->values['revision'];
	$controller->apply();
	$controller->rollback();
	checkUI($db->calls === ['apply','rollback'], 'Only available operation runs');
	$db->fail = 'inspect';
	$controller->index();
	checkUI(!str_contains($response->output, '<form') && !str_contains($response->output, 'internal detail'), 'Inspection fails closed');
	$request->get['route'] = 'extension/other.uninstall';
	$controller->uninstall();
	checkUI(!$events->rows && !$config->get('other_updater_status'), 'Uninstall');
	echo $locale . " UI checks passed\n";
}
