<?php
// php tests/ui.php [path/to/upload]
declare(strict_types=1);

use Opencart\Admin\Controller\Extension\OcnUpdater\Event\Menu;
use Opencart\Admin\Controller\Extension\OcnUpdater\Other\Updater;
use Opencart\System\Engine\{Config, Registry};
use Opencart\System\Library\Language;

if (PHP_SAPI !== 'cli') exit;
define('VERSION', '4.1.0.4');
define('DIR_EXTENSION', __DIR__ . '/ui/');
define('DIR_APPLICATION', __DIR__ . '/ui/admin/');
define('DIR_STORAGE', __DIR__ . '/ui/storage/');
const DB_PREFIX = 'qa_', DB_USERNAME = '', DB_PASSWORD = '', DB_DATABASE = 'qa', DB_PORT = 3306, DB_HOSTNAME = 'localhost';
$root = rtrim($argv[1] ?? dirname(__DIR__, 3) . '/upload', '/\\') . '/';
$admin = dirname(__DIR__) . '/ocn_updater.ocmod/admin/';
require $root . 'system/storage/vendor/autoload.php';
foreach (['registry', 'controller', 'config'] as $name) {
	require $root . 'system/engine/' . $name . '.php';
}
require $root . 'system/library/language.php';
require $admin . 'controller/event/menu.php';
require $admin . 'controller/event/header.php';
require $admin . '../catalog/controller/cron/updater.php';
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
	$r->set('db', $db = new class extends stdClass {
		public bool $backup = false;
		public function query(string $sql): object {
			checkUI(str_contains($sql, 'qa_extension') && str_contains($sql, 'ocn_backup'), 'Backup registration');
			return (object)['num_rows' => (int)$this->backup];
		}
	});
	$db->calls = [];
	$db->fail = '';
	$db->report = [
		'current' => '4.1.0.4.RE1', 'target' => '4.1.0.4.RE2', 'state' => 'ready',
		'checks' => [['label' => 'PHP', 'ok' => true, 'detail' => '<script>']],
		'files' => ['<script>'], 'components' => [['code' => '<script>', 'version' => '1.0.0']],
		'can_apply' => true, 'can_rollback' => false, 'backup' => ''
	];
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
		public function getEventByCode($code) { return $this->rows[$code][0] ?? []; }
		public function deleteEventByCode($code) { unset($this->rows[$code]); }
	});
	$r->set('model_setting_setting', new class($config) {
		public function __construct(private Config $config) {}
		public function editSetting($group, $values) { $this->config->set('other_updater_status', $values['other_updater_status']); }
		public function deleteSetting($group) { $this->config->set('other_updater_status', '0'); }
	});
	$r->set('model_setting_cron', $crons = new class {
		public array $rows = [];
		public function addCron($code, $description, $cycle, $action, $status) { $this->rows[$code][] = [$cycle,$action,$status]; }
		public function deleteCronByCode($code) { unset($this->rows[$code]); }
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
	$controller = new class($r) extends Updater {
		protected function migrationDb(): object { return $this->db; }
	};
	$controller->install();
	checkUI(!$db->calls, 'Direct install must be ignored');
	$request->get['route'] = 'extension/other.install';
	$controller->install();
	$controller->install();
	checkUI(count($events->rows['ocn_updater_system_menu']) === 1, 'Unique menu event');
	checkUI(count($events->rows['ocn_updater_guard']) === 1, 'Unique uninstall guard');
	$oldGet=$request->get;
	$request->get=['route'=>'extension/other.uninstall','extension'=>'ocn_updater','code'=>'updater','user_token'=>$token];
	$guardArgs=[];
	$route = 'extension/other.uninstall';
	$controller->guardRemoval($route, $guardArgs);
	checkUI($route==='extension/other.uninstall','Ordinary uninstall');
	$db->fail='guard';
	$controller->guardRemoval($route, $guardArgs);
	checkUI($route==='extension/ocn_updater/other/updater.removalBlocked','Blocked before deleting registration');
	$controller->removalBlocked();
	checkUI(isset(json_decode($response->output,true)['error']),'Uninstall error response');
	$db->fail='';
	$request->get=$oldGet;
	$events->deleteEventByCode('ocn_updater_guard');
	$controller->index();
	checkUI(count($events->rows['ocn_updater_guard'])===1,'Register guard on first entry after self-update');
	checkUI(count($events->rows['ocn_updater_header']) === 1 && !$crons->rows, 'Header and opt-in cron');
	$header = new \Opencart\Admin\Controller\Extension\OcnUpdater\Event\Header($r);
	$html = '<li id="nav-notification">';
	$heading = 'common/header';
	$head = ['logged'=>true];
	$header->index($heading, $head, $html);
	checkUI(!str_contains($html, 'ocn-updater-alert'), 'No header badge without updates');
	$db->available = 3;
	$user->access = false;
	$header->index($heading, $head, $html);
	checkUI(!str_contains($html, 'ocn-updater-alert'), 'Header permission');
	$user->access = true;
	$header->index($heading, $head, $html);
	$header->index($heading, $head, $html);
	checkUI(substr_count($html, 'ocn-updater-alert') === 1 && str_contains($html, '#ocn-components') && str_contains($html, '>3<'), 'Header badge');
	$request->post = ['enabled'=>'1'];
	$user->denied = 'marketplace/installer';
	$controller->schedule();
	$user->denied = '';
	$request->get['user_token'] = 'bad';
	$response->status = 0;
	$controller->diagnostics();
	checkUI($response->status === 403, 'No report with an invalid token');
	$controller->schedule();
	checkUI(!$crons->rows && !isset($db->scheduled), 'Schedule ACL and token');
	$request->get['user_token'] = $token;
	$controller->schedule();
	$controller->schedule();
	checkUI($db->scheduled && $crons->rows['ocn_updater_daily'] === [['hour','extension/ocn_updater/cron/updater',true]], 'Unique cron');
	$cron = new \Opencart\Catalog\Controller\Extension\OcnUpdater\Cron\Updater($r);
	$cron->index();
	checkUI(!isset($db->daily), 'No direct checks');
	$cron->index(1, 'ocn_updater_daily', 'hour');
	checkUI($db->daily, 'Cron dispatch');
	$request->post = ['enabled'=>'0'];
	$controller->schedule();
	checkUI(!$db->scheduled && !$crons->rows, 'Disable schedule');
	$request->post = [];
	$db->calls = [];
	$nav = new Menu($r);
	$route = 'common/column_left';
	$data = ['menus' => []];
	$user->access = false;
	$nav->index($route, $data);
	if (!$user->access) {
		$response->status = 0;
		$controller->diagnostics();
		checkUI($response->status === 403, 'No report without access');
	}
	$controller->index();
	checkUI(!$data['menus'] && $response->status === 403, 'No sidebar or report without access');
	$user->access = true;
	$nav->index($route, $data);
	$nav->index($route, $data);
	checkUI($data['menus'][0]['id'] === 'menu-system' && count($data['menus'][0]['children']) === 1, 'System menu');
	checkUI($data['menus'][1]['id'] === 'menu-ocn' && count($data['menus'][1]['children']) === 1, 'Unique OCN shortcut');
	checkUI($data['menus'][1]['children'][0]['href'] === $data['menus'][0]['children'][0]['href'] . '#ocn', 'Same route, independent menu branches');
	$controller->index();
	checkUI($db->ru === ($locale === 'ru-ru') && $db->componentRu === $db->ru, 'Service language');
	checkUI(str_contains($response->output, 'data-ocn-notice') && str_contains($response->output,
		$locale === 'ru-ru' ? 'Вы используете это ПО на свой страх и риск.' : 'You use this software at your own risk.'), 'Localized Kit notice');
	checkUI(str_contains($response->output, 'updater.schedule') && str_contains($response->output, $language->get('package_error_interrupted')), 'Schedule and error log');
	checkUI(!$db->componentCalls && str_contains($response->output, 'OpenCart 4.1.0.4') && str_contains($response->output, 'id="ocn-component-refresh"'), 'Network checks are opt-in');
	checkUI(substr_count($response->output, 'data-action="preview"') === 3 && !str_contains($response->output, 'data-action="update"'), 'Preview first, including the updater, excluding RE and Backup');
	checkUI(str_contains($response->output, '&lt;slider&gt;') && !str_contains($response->output, 'example.invalid'), 'Escaped component and filtered URL');
	checkUI(str_contains($response->output, 'updater.apply&amp;user_token=') && !str_contains($response->output, '<script>'), 'Local form and escaped fields');
	$request->post = ['revision' => $load->values['revision']];
	$controller->apply();
	checkUI($session->data['ocn_updater_notice'] === 'error_confirm', 'Explicit confirmation');
	$request->post['confirm'] = '1';
	foreach (['marketplace/installer','extension/ocn_updater/other/updater'] as $denied) {
		$user->denied = $denied;
		$controller->index();
		checkUI(!str_contains($response->output, '<form'), 'Read only');
		foreach (['ocn-updater', 'ocn-kit'] as $repository) {
			checkUI(str_contains($response->output, 'href="https://github.com/ruOpenCart/' . $repository . '" target="_blank" rel="noopener noreferrer"'), 'Read-only GitHub link ' . $repository);
		}
		$versionTable = explode('</table>', explode('aria-labelledby="ocn-version-title">', $response->output, 2)[1] ?? '', 2)[0];
		$package = json_decode(file_get_contents($admin . '../install.json'), true, 16, JSON_THROW_ON_ERROR);
		$kit = json_decode(file_get_contents($admin . '../system/library/kit/kit.json'), true, 16, JSON_THROW_ON_ERROR);
		foreach ([$package['version'], $kit['version'], VERSION, PHP_VERSION, $language->get('status_tested'),
			$language->get('status_meets'), $language->get('text_bundled'), $language->get('pkg_available')] as $value) {
			checkUI(str_contains($versionTable, $value), 'Missing version or status ' . $value);
		}
		foreach (['https://opencart.name/projects/ocn/updater', 'https://opencart.name/projects/ocn/kit', 'https://opencart.name/',
			'https://www.php.net/manual/' . ($locale === 'ru-ru' ? 'ru' : 'en') . '/'] as $url) {
			checkUI(str_contains($versionTable, 'href="' . $url . '" target="_blank" rel="noopener noreferrer"'), 'Read-only documentation ' . $url);
		}
		checkUI(substr_count($versionTable, 'aria-label=') === 8 && substr_count($versionTable, 'data-bs-toggle="tooltip"') === 4, 'Version link labels and tooltips');
		checkUI(str_contains($response->output, 'data-bs-toggle="tooltip" title="' . ($locale === 'ru-ru' ? 'OCN Kit — встроенная' : 'OCN Kit is the built-in')), 'Localized Kit tooltip');
		$controller->apply();
		$controller->refresh();
		$controller->preview();
		checkUI(!$db->componentCalls && $response->status === 403, 'Insufficient permissions');
	}
	$user->denied = '';
	$request->server['REQUEST_METHOD'] = 'GET';
	$controller->apply();
	$controller->refresh();
	$controller->preview();
	checkUI(!$db->componentCalls && $response->status === 405, 'POST required');
	$request->server['REQUEST_METHOD'] = 'POST';
	unset($request->get['user_token']);
	$controller->apply();
	$controller->refresh();
	checkUI(!$db->componentCalls && $response->status === 403, 'Session token required');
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
	checkUI(!str_contains($response->output, 'ocn-backup-policy'), 'No backup dependency');
	$db->backup = true;
	$controller->index();
	checkUI(str_contains($response->output, 'ocn-backup-policy') && str_contains($response->output, $language->get('text_backup_policy')), 'Localized policy');
	$user->denied = 'extension/ocn_backup/permission/create';
	$controller->apply();
	checkUI(!$db->calls && $session->data['ocn_updater_notice'] === 'error_point', 'No backup permission');
	$user->denied = '';
	foreach (['prepare', 'revision', 'check', 'unverified', 'contract'] as $failure) {
		$db->fail = $failure;
		$controller->apply();
		if ($failure !== 'prepare') {
			checkUI(!$db->calls, 'No change before worker');
			$request->post['point_confirm'] = $session->data['ocn_updater_pending']['nonce'];
			$controller->apply();
		}
		checkUI(!$db->calls && $session->data['ocn_updater_notice'] === 'error_point', 'Blocked RE update: ' . $failure);
		$controller->index();
		checkUI(str_contains($response->output, $language->get('error_point')) && !str_contains($response->output, 'internal detail'), 'Redacted error');
		$request->post['revision'] = $load->values['revision'];
	}
	$db->fail = 'busy';
	$controller->apply();
	$controller->apply();
	$controller->progress();
	checkUI(!$db->calls && json_decode($response->output, true)['state'] === 'running' && !str_contains($response->output, 'point_confirm'), 'Busy worker, no premature nonce');
	$db->fail = '';
	$controller->apply();
	checkUI(!$db->calls, 'Initial POST replay cannot install');
	$controller->progress();
	$request->post['point_confirm'] = json_decode($response->output, true)['point_confirm'];
	$controller->index();
	checkUI(str_contains($response->output, 'ocn-backup-progress') && str_contains($response->output, $request->post['point_confirm']), 'Ready progress and new confirmation');
	$controller->apply();
	checkUI($response->status === 303 && $db->calls === ['apply'], 'Confirmed apply');
	$controller->index();
	checkUI(str_contains($response->output, 'ocn-backup-result') && str_contains($response->output, str_repeat('a', 32)), 'Verified recovery point');
	$db->backup = false;
	$db->report['can_apply'] = false;
	$db->report['can_rollback'] = true;
	$db->report['backup'] = '2026-12-20 12:34';
	$db->report['state'] = 'applied';
	$controller->index();
	checkUI(str_contains($response->output, 'updater.rollback&amp;user_token=') && !str_contains($response->output, 'updater.apply'), 'Rollback form');
	$events->rows['ocn_updater_guard'][0]['status']=0;
	$controller->index();
	checkUI(str_contains($response->output,'ocn_updater_guard') && str_contains($response->output, 'updater.rollback&amp;user_token='), 'Recovery is still visible if event has been disabled');
	$events->rows['ocn_updater_guard'][0]['status']=1;
	$request->post['revision'] = $load->values['revision'];
	$controller->apply();
	$controller->rollback();
	checkUI($db->calls === ['apply','rollback'], 'Only available operation runs');
	$priorReport = $db->report;
	$db->report = array_replace($priorReport, ['can_rollback'=>false, 'can_previous'=>true, 'from'=>'4.1.0.4.RE2',
		'current'=>'4.1.0.4.RE2', 'target'=>'4.1.0.4.RE3', 'previous'=>'4.1.0.4.RE1']);
	$controller->index();
	checkUI(str_contains($response->output, 'updater.rollbackPrevious&amp;user_token=')
		&& str_contains($response->output, '4.1.0.4.RE1') && str_contains($response->output, '4.1.0.4.RE3'), 'Two bridges');
	$controller->rollbackPrevious();
	checkUI(count($db->calls)===2, 'Expired RE revision rejected');
	$request->post['revision'] = $load->values['revision'];
	$controller->rollbackPrevious();
	checkUI(array_pop($db->calls)==='previous', 'Previous RE rollback');
	$db->report=$priorReport;
	$request->post = [];
	$controller->refresh();
	$request->server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
	$request->post = ['code' => 'ocn_slider'];
	$controller->refresh();
	checkUI(json_decode($response->output, true) === ['success' => true], 'Single refresh JSON');
	checkUI($db->componentCalls === [['refresh', ''], ['refresh', 'ocn_slider']], 'Only explicit requests');
	unset($request->server['HTTP_X_REQUESTED_WITH']);
	$db->componentCalls = [];
	$db->items['ocn_theme_ai_simple'] = ['code'=>'ocn_theme_ai_simple','can_update'=>true,
		'chain'=>['1.3.0','1.4.0']] + $db->items['ocn_slider'];
	$controller->index();
	checkUI(str_contains($response->output, '1.0.0 → 1.3.0 → 1.4.0'), 'Show every hop');
	$user->denied = 'marketplace/modification';
	$request->post = ['code'=>'ocn_theme_ai_simple','confirm'=>'1','revision'=>'initial'];
	$controller->update();
	checkUI(!$db->componentCalls, 'Theme change requires OCMOD permission');
	$user->denied = '';
	unset($db->items['ocn_theme_ai_simple']);
	$request->post = ['code'=>'ocn_slider'];
	$request->post['revision'] = 'stale';
	$controller->preview();
	$request->post['revision'] = 'initial';
	$request->post['confirm'] = '1';
	$controller->update();
	checkUI(!$db->componentCalls, 'Reject stale preview or update without preview');
	unset($request->post['confirm']);
	$controller->preview();
	checkUI($response->status === 303 && $db->componentCalls === [['preview', 'ocn_slider', 'initial']], 'Preview with revision only');
	$controller->index();
	checkUI(str_contains($response->output, '&lt;plan&gt;') && substr_count($response->output, 'data-action="update"') === 1, 'Show escaped plan and allow confirmation');
	$db->componentCalls = [];
	$request->post['revision'] = 'first';
	$controller->update();
	checkUI($session->data['ocn_updater_package_notice'] === 'error_confirm', 'Update confirmation');
	$request->post['confirm'] = '1';
	foreach (['re', 'ocn_updater', ['ocn_slider'], 'unknown', ''] as $bad) {
		$request->post['code'] = $bad;
		$controller->update();
	}
	$request->post['code'] = 'ocn_slider';
	$request->post['revision'] = 'old';
	$controller->update();
	checkUI(!$db->componentCalls, 'Reject forged codes and stale revision');
	$request->post['revision'] = 'first';
	$db->backup = true;
	$db->fail = 'check';
	$controller->update();
	$request->post['point_confirm'] = $session->data['ocn_updater_pending']['nonce'];
	$controller->update();
	checkUI(!$db->componentCalls && $session->data['ocn_updater_package_notice'] === 'package_error_point', 'Block component update');
	$db->backup = false;
	foreach (['network', 'missing', 'rate_limit', 'unverified', 'incompatible', 'conflict', 'busy', 'backup', 'changed', 'failed', 'recovery', 'schema', 'data', 'internal detail'] as $failure) {
		$db->fail = $failure;
		$controller->update();
		$controller->index();
		$key = 'package_error_' . ($failure === 'internal detail' ? 'failed' : $failure);
		checkUI($language->get($key) !== $key && str_contains($response->output, $language->get($key)), 'Safe localized warning: ' . $failure);
	}
	$db->fail = '';
	$db->backup = true;
	$controller->update();
	checkUI(!$db->componentCalls, 'Component queued');
	$request->post['point_confirm'] = $session->data['ocn_updater_pending']['nonce'];
	$controller->update();
	$controller->index();
	checkUI(str_contains($response->output, 'ocn-backup-result'), 'Component update with verified recovery point');
	checkUI(str_contains($response->output, 'data-action="restore"') && str_contains($response->output, '13:00 UTC'), 'Backup restore offered');
	$controller->restore();
	checkUI(count($db->componentCalls) === 1, 'No stale restore');
	$request->post['revision'] = 'second';
	$controller->restore();
	checkUI($db->componentCalls === [['update', 'ocn_slider', 'first'], ['restore', 'ocn_slider', 'second']], 'Only confirmed update and restore');
	checkUI(!isset($session->data['ocn_updater_point']), 'No new point during restore');
	$db->items['ocn_wall']['state'] = $db->items['ocn_slider']['state'] = 'available';
	$selected = [];
	foreach (['ocn_slider','ocn_wall'] as $code) {
		$selected[$code] = hash('sha256', $code);
		$db->items[$code]['revision'] = $selected[$code];
		$db->items[$code]['current'] = '1.0.0';
		$db->items[$code]['can_update'] = true;
	}
	$controller->index();
	checkUI(substr_count($response->output, 'form="ocn-plan"') === 2, 'Selectable rows');
	$request->post = ['action'=>'plan', 'selected'=>$selected];
	$controller->batch();
	$controller->index();
	checkUI(str_contains($response->output, 'name="action" value="start"'), 'Review queue');
	$plan = $session->data['ocn_batch'];
	$request->post = ['action'=>'start','revision'=>$plan['revision']];
	$controller->batch();
	checkUI($session->data['ocn_updater_package_notice'] === 'error_confirm', 'Require batch approval');
	$request->post['confirm'] = '1';
	$controller->batch();
	checkUI($session->data['ocn_updater_pending']['target'] === 'batch' && $session->data['ocn_batch']['status'] === 'planned', 'Shared point');
	$request->post['point_confirm'] = $session->data['ocn_updater_pending']['nonce'];
	$controller->batch();
	$controller->index();
	checkUI(str_contains($response->output, 'advance.js'), 'Advance after verification');
	foreach ([1,2] as $n) {
		$request->post = ['action'=>'step','revision'=>$plan['revision'],'step'=>$session->data['ocn_batch']['token']];
		$controller->batch();
		checkUI($session->data['ocn_batch']['done'] === $n, 'One update per request');
	}
	checkUI($session->data['ocn_batch']['status'] === 'done', 'End queue');
	$db->fail = 'listing';
	$controller->index();
	checkUI(!str_contains($response->output, 'ocn-component-refresh') && str_contains($response->output, 'updater.rollback'), 'Offline action independent of listing');
	$db->fail = 'inspect';
	$controller->index();
	checkUI(!str_contains($response->output, 'updater.rollback') && !str_contains($response->output, 'internal detail'), 'Inspection fails closed');
	$request->get['route'] = 'extension/other.uninstall';
	$request->post = ['enabled'=>'1'];
	$controller->schedule();
	$controller->uninstall();
	checkUI(!$db->scheduled && !$crons->rows, 'Remove scheduled task on uninstall');
	checkUI(!$events->rows && !$config->get('other_updater_status'), 'Uninstall');
	echo $locale . " UI checks passed\n";
}
