<?php

require_once __DIR__.'/Reviews/Normalizer.php';
require_once __DIR__.'/Reviews/Rows.php';
require_once __DIR__.'/Providers/Provider.php';
foreach (glob(__DIR__.'/Providers/*Provider.php') ?: [] as $file) if (basename($file) != 'Provider.php') require_once $file;
require_once __DIR__.'/Reviews/ProviderRegistry.php';

class FiCMSReviews {
	/** Source of reviews written by proven buyers; only purchase() creates them. */
	const PURCHASE = 'purchase';
	const PROVIDER_REFRESH_VERSION = 'provider_language_sync_202606201000';
	const PROVIDER_REFRESH_CUTOFF = '2026-06-20 10:00:00 Europe/Berlin';

	private $basePath = '';
	private $dataFile = '';
	private $integrationsFile = '';
	private $providersFile = '';
	private $defaultLanguage = 'de';
	private $installedLanguages = [];
	private $data = [];
	private $integrations = [];
	private $providers = [];
	private $normalizer;
	private $providerRegistry;
	private $rows;

	public function __construct($basePath = '', $defaultLanguage = '', $installedLanguages = []) {
		$this->basePath = rtrim((string) $basePath,'/');
		if ($this->basePath == '') $this->basePath = dirname(__DIR__);
		if (defined('PLUGINPATH') && is_dir(PLUGINPATH.'/fiCMS-reviews')) $this->basePath = PLUGINPATH.'/fiCMS-reviews';
		elseif (defined('PLUGINPATH') && is_dir(PLUGINPATH.'/'.basename($this->basePath))) $this->basePath = PLUGINPATH.'/'.basename($this->basePath);
		$this->dataFile = $this->basePath.'/data/reviews.json';
		$this->integrationsFile = $this->basePath.'/data/integrations.json';
		$this->providersFile = $this->basePath.'/data/providers.json';
		$this->defaultLanguage = trim((string) $defaultLanguage) !== '' ? trim((string) $defaultLanguage) : (string) ($GLOBALS['site']['default_language'] ?? ($_SESSION['language'] ?? 'de'));
		$this->installedLanguages = is_array($installedLanguages) ? array_values($installedLanguages) : [];
		if (empty($this->installedLanguages) && isset($GLOBALS['site']['installed_languages']) && is_array($GLOBALS['site']['installed_languages'])) $this->installedLanguages = array_values($GLOBALS['site']['installed_languages']);
		if (empty($this->installedLanguages)) $this->installedLanguages = [$this->defaultLanguage];
		$this->normalizer = new FiCMSReviewsNormalizer($this->defaultLanguage,$this->installedLanguages);
		$this->providerRegistry = new FiCMSReviewsProviderRegistry($this,$this->basePath);
		$this->rows = new FiCMSReviewsRows($this,$this->normalizer,$this->installedLanguages);
		$this->data = $this->load();
		$this->integrations = $this->loadIntegrations();
		$this->providers = $this->loadProviders();
	}

	public function dataFile() {
		return $this->dataFile;
	}

	public function integrationsFile() {
		return $this->integrationsFile;
	}

	public function providersFile() {
		return $this->providersFile;
	}

	public function all() {
		return $this->data['reviews'];
	}

	public function find($id) {
		$id = trim((string) $id);
		return $this->data['reviews'][$id] ?? $this->blank($id);
	}

	public function display($id, $language) {
		return $this->rows->row($id,$this->find($id),$language);
	}

	public function blank($id = 'new') {
		return ['id'=>$id,'author'=>'','source'=>'','rating'=>5,'text'=>[],'lid'=>['all'],'date'=>intval($_SERVER['now'] ?? time()),'published'=>($id == 'new' ? 1 : 0),'featured'=>0,'provider'=>'local','source_type'=>'local','external_id'=>'','external_url'=>'','external_updated'=>0,'imported'=>0,'read_only'=>0];
	}

	public function delete($id) {
		$id = trim((string) $id);
		if ($id == '' || !isset($this->data['reviews'][$id])) return false;
		unset($this->data['reviews'][$id]);
		$this->data['updated'] = intval($_SERVER['now'] ?? time());
		return $this->write();
	}

	public function setPublished($id, $published) {
		$id = trim((string) $id);
		if ($id == '' || !isset($this->data['reviews'][$id])) return false;
		$this->data['reviews'][$id] = $this->normalizeEntry($id,$this->data['reviews'][$id]);
		$this->data['reviews'][$id]['published'] = intval($published) == 1 ? 1 : 0;
		$this->data['reviews'][$id]['updated'] = intval($_SERVER['now'] ?? time());
		$this->data['updated'] = intval($_SERVER['now'] ?? time());
		return $this->write();
	}

	public function saveFromPost($id, $post) {
		$id = $this->validId($id) ? trim((string) $id) : $this->createId();
		if ($id == 'new') $id = $this->createId();
		$entry = $this->data['reviews'][$id] ?? ['id'=>$id,'created'=>intval($_SERVER['now'] ?? time())];
		$entry['id'] = $id;
		$entry['lid'] = $this->normalizer->languages($post['lid'] ?? ['all'],true);
		if (intval($entry['read_only'] ?? 0) != 1 || ($entry['provider'] ?? 'local') == 'local') {
			foreach (['author','source'] as $field) $entry[$field] = $this->normalizer->plainText($post[$field] ?? '');
			$entry['text'] = $this->normalizer->text($post['text'] ?? []);
			$entry['rating'] = max(1,min(5,intval($post['rating'] ?? 5)));
			$entry['date'] = intval($post['date'] ?? ($_SERVER['now'] ?? time()));
			$entry['provider'] = $this->reviewProvider($post['provider'] ?? 'local');
			$entry['source_type'] = $entry['provider'] == 'local' ? 'local' : 'manual';
			$entry['external_id'] = '';
			$entry['external_url'] = $this->normalizer->url($post['external_url'] ?? '');
			$entry['external_updated'] = 0;
			$entry['imported'] = 0;
			$entry['read_only'] = 0;
		}
		$entry['published'] = !empty($post['published']) ? 1 : 0;
		$entry['featured'] = !empty($post['featured']) ? 1 : 0;
		$entry['updated'] = intval($_SERVER['now'] ?? time());
		$this->data['reviews'][$id] = $this->normalizeEntry($id,$entry);
		$this->data['updated'] = intval($_SERVER['now'] ?? time());
		return ['result'=>$this->write(),'id'=>$id];
	}

	public function providers() {
		$definitions = $this->providerDefinitions();
		$providers = ['local'=>['name'=>'Local','value'=>'local']];
		foreach ($this->providers['providers'] as $provider) {
			if (empty($provider['active'])) continue;
			$providers[$provider['id']] = ['name'=>$provider['label'],'value'=>$provider['id']];
		}
		foreach ($this->data['reviews'] as $entry) {
			$entry = $this->normalizeEntry($entry['id'] ?? '',$entry);
			if ($entry['provider'] == '') continue;
			$providers[$entry['provider']] = ['name'=>$definitions[$entry['provider']]['name'] ?? ucfirst($entry['provider']),'value'=>$entry['provider']];
		}
		foreach ($this->integrations['integrations'] as $integration) {
			$integration = $this->normalizeIntegration($integration);
			if ($integration['provider'] == '') continue;
			$providers[$integration['provider']] = ['name'=>$definitions[$integration['provider']]['name'] ?? ucfirst($integration['provider']),'value'=>$integration['provider']];
		}
		return $providers;
	}

	public function providerDefinitions() {
		$definitions = $this->providerRegistry->definitions() + [self::PURCHASE=>['name'=>language__get($_SESSION['language'] ?? $this->defaultLanguage,'_reviews_verified'),'oauth'=>0,'sync'=>0]];
		foreach ($this->providers['providers'] as $provider) $definitions[$provider['id']] = array_merge($definitions[$provider['id']] ?? ['oauth'=>0,'sync'=>0],['name'=>$provider['label']]);
		return $definitions;
	}

	public function oauthIntegrationOptions($currentId = '') {
		$options = [];
		if (!class_exists('\oauth\OAuth') || !method_exists('\oauth\OAuth','accounts')) return $options;
		$definitions = $this->providerDefinitions();
		$used = [];
		$currentId = trim((string) $currentId);
		foreach ($this->integrations['integrations'] as $integration) {
			$integration = $this->normalizeIntegration($integration);
			if ($currentId != '' && $integration['id'] == $currentId) continue;
			if (empty($definitions[$integration['provider']]['oauth'])) continue;
			$used[$integration['provider'].'|'.$integration['account_ref']] = true;
		}
		foreach (\oauth\OAuth::accounts() as $account) {
			$provider = trim((string) ($account['provider'] ?? ''));
			$accountRef = trim((string) ($account['account_ref'] ?? 'default')) ?: 'default';
			if (($account['status'] ?? '') != 'active' || empty($definitions[$provider]['oauth']) || isset($used[$provider.'|'.$accountRef])) continue;
			$options[] = [
				'name'=>trim((string) (($account['provider_label'] ?? ucfirst($provider)).' / '.$accountRef)),
				'value'=>$provider.'|'.$accountRef
			];
		}
		return $options;
	}

	public function oauthIntegrationFromValue($value) {
		$parts = explode('|',trim((string) $value),2);
		$provider = preg_replace('/[^a-z0-9_-]/i','',trim((string) ($parts[0] ?? '')));
		$accountRef = preg_replace('/[^a-z0-9_.:-]/i','',trim((string) ($parts[1] ?? 'default'))) ?: 'default';
		if (!$this->provider($provider) || empty(($this->providerDefinitions()[$provider] ?? [])['oauth'])) return [];
		return ['provider'=>$provider,'account_ref'=>$accountRef,'value'=>$provider.'|'.$accountRef];
	}

	public function defaultLanguage() {
		return $this->defaultLanguage;
	}

	public function providerRequirements($provider, $integration = []) {
		$instance = $this->provider($provider);
		return $instance ? $instance->requirements($integration) : ['oauth'=>0,'sync'=>0,'config_error'=>'','connect'=>0,'location_choices'=>0,'oauth_accounts'=>0,'oauth_account_options'=>[],'form_fields'=>[],'form_values'=>[]];
	}

	private function provider($provider) {
		return $this->providerRegistry->instance($provider);
	}

	private function defaultProvider() {
		return $this->providerRegistry->defaultProvider();
	}

	public function getProviderLogo($provider = '') {
		$icon = $this->providerIcon($provider);
		return $icon != '' ? $icon : $this->providerRegistry->logo($provider);
	}

	public function providerIconJson($provider = '') {
		$provider = $this->validProvider($provider) ? trim((string) $provider) : '';
		$mjs = $provider != '' && isset($this->providers['providers'][$provider]) ? $this->providers['providers'][$provider]['mjs'] : [];
		return \ficms\Media::selection($mjs) ?: false;
	}

	public function providerDisplayText($provider, $text, $language) {
		$instance = $this->provider($provider);
		return $instance ? $instance->displayText($text,$language) : $text;
	}

	public function integrations() {
		return $this->integrations['integrations'];
	}

	public function providerSettings() {
		$settings = [];
		$definitions = $this->providerRegistry->definitions();
		foreach ($this->providers['providers'] as $id => $provider) {
			$provider['system'] = isset($definitions[$id]) ? 1 : 0;
			if ($provider['label'] == '') $provider['label'] = trim((string) ($definitions[$id]['name'] ?? ucfirst($id)));
			$settings[$id] = $provider;
		}
		ksort($settings);
		return $settings;
	}

	public function providerSetting($id = '') {
		$id = $this->validProvider($id) ? trim((string) $id) : '';
		if ($id == '' || $id == 'new') return $this->blankProvider('new');
		$settings = $this->providerSettings();
		return $settings[$id] ?? $this->blankProvider($id);
	}

	public function blankProvider($id = 'new') {
		return ['id'=>$id,'label'=>'','active'=>1,'mjs'=>[],'system'=>0];
	}

	public function saveProviderFromPost($id, $post) {
		$original = $this->validProvider($id) ? trim((string) $id) : '';
		$postedId = strtolower(trim((string) ($post['provider_id'] ?? '')));
		$saveId = $this->validProvider($postedId) ? $postedId : $original;
		if ($saveId == '' || $saveId == 'new') return ['result'=>false,'checkresult'=>'provider_id_missing'];
		$existing = $this->providers['providers'][$saveId] ?? $this->blankProvider($saveId);
		$definition = $this->providerRegistry->definitions()[$saveId] ?? [];
		$provider = [
			'id'=>$saveId,
			'label'=>$this->normalizer->plainText($post['provider_label'] ?? ($existing['label'] ?? '')),
			'active'=>!empty($post['provider_active']) ? 1 : 0,
			'mjs'=>$this->providerMediaMjs($post['mjs'] ?? ($existing['mjs'] ?? []))
		];
		if ($provider['label'] == '') $provider['label'] = trim((string) ($definition['name'] ?? ucfirst($saveId)));
		unset($this->providers['providers'][$original]);
		$this->providers['providers'][$saveId] = $this->normalizeProvider($saveId,array_merge($existing,$provider));
		$this->providers['updated'] = intval($_SERVER['now'] ?? time());
		return ['result'=>$this->writeProviders(),'id'=>$saveId];
	}

	public function saveProviderIconFromPost($provider, $post) {
		$provider = $this->validProvider($provider) ? trim((string) $provider) : '';
		if ($provider == '' || !array_key_exists('mjs',$post)) return true;
		$existing = $this->providers['providers'][$provider] ?? $this->blankProvider($provider);
		$existing['mjs'] = $this->providerMediaMjs($post['mjs'] ?? []);
		if (empty($existing['mjs']) && empty($existing['system']) && trim((string) ($existing['label'] ?? '')) == '') unset($this->providers['providers'][$provider]);
		else $this->providers['providers'][$provider] = $this->normalizeProvider($provider,$existing);
		$this->providers['updated'] = intval($_SERVER['now'] ?? time());
		return $this->writeProviders();
	}

	public function deleteProvider($id) {
		$id = $this->validProvider($id) ? trim((string) $id) : '';
		if ($id == '' || !isset($this->providers['providers'][$id])) return false;
		unset($this->providers['providers'][$id]);
		$this->providers['updated'] = intval($_SERVER['now'] ?? time());
		return $this->writeProviders();
	}

	public function providerReviewCount($provider) {
		$provider = $this->validProvider($provider) ? trim((string) $provider) : '';
		if ($provider == '') return 0;
		$count = 0;
		foreach ($this->data['reviews'] as $id => $entry) {
			$entry = $this->normalizeEntry($id,$entry);
			if ($entry['provider'] == $provider) $count++;
		}
		return $count;
	}

	public function integration($id = '') {
		$id = $this->validIntegrationId($id) ? trim((string) $id) : '';
		foreach ($this->integrations['integrations'] as $integration) if ($integration['id'] == $id) return $integration;
		return $this->blankIntegration($id == '' ? 'new' : $id);
	}

	public function blankIntegration($id = 'new') {
		return ['id'=>$id,'label'=>'','provider'=>$this->defaultProvider(),'active'=>1,'account_ref'=>'default','target'=>[],'config'=>[],'last_sync'=>0,'last_error'=>'','last_count'=>0,'last_imported'=>0,'last_updated'=>0];
	}

	public function saveIntegrationFromPost($id, $post) {
		$original = $this->validIntegrationId($id) ? trim((string) $id) : '';
		$manual = isset($post['integration_external_provider']) && in_array(strtolower(trim((string) $post['integration_external_provider'])),['','0','false','off','no'],true);
		$oauth = $manual ? [] : $this->oauthIntegrationFromValue($post['integration_oauth_account'] ?? '');
		if ($manual) {
			$provider = $this->validProvider($post['integration_provider'] ?? '') ? trim((string) $post['integration_provider']) : '';
			if ($provider == '' || $this->provider($provider)) {
				$provider = iconv('UTF-8','ASCII//TRANSLIT//IGNORE',strtolower(trim((string) ($post['integration_label'] ?? ''))));
				$provider = trim((string) preg_replace('/[^a-z0-9]+/','_',(string) $provider),'_');
				if ($provider == '' || $this->provider($provider)) $provider = 'source';
			}
		} else {
			$provider = $oauth['provider'] ?? ($this->provider($post['integration_provider'] ?? '') ? trim((string) $post['integration_provider']) : $this->defaultProvider());
		}
		$saveId = $this->validIntegrationId($post['integration_id'] ?? '') ? trim((string) $post['integration_id']) : $original;
		if ($saveId == '' || $saveId == 'new') $saveId = $this->createIntegrationId($provider);
		if ($manual && ($this->provider($provider) || $provider == 'source')) $provider = $saveId;
		$existing = $original != '' && $original != 'new' ? $this->integration($original) : $this->blankIntegration($saveId);
		$integration = array_merge($existing,[
			'id'=>$saveId,
			'label'=>trim((string) ($post['integration_label'] ?? '')) != '' ? trim((string) ($post['integration_label'] ?? '')) : ucfirst($provider),
			'provider'=>$provider,
			'active'=>($original == '' || $original == 'new') && !isset($post['integration_active']) ? 1 : (!empty($post['integration_active']) && !in_array(strtolower(trim((string) $post['integration_active'])),['0','false','off','no'],true) ? 1 : 0),
			'account_ref'=>$manual ? '' : ($oauth['account_ref'] ?? (trim((string) ($post['integration_account_ref'] ?? ($existing['account_ref'] ?? 'default'))) ?: 'default'))
		]);
		if (!$manual) $this->saveProviderIconFromPost($provider,$post);
		if ($this->provider($provider)) $integration = $this->provider($provider)->saveIntegration($integration,$post,$existing);
		foreach ($this->integrations['integrations'] as $key => $entry) {
			if ($entry['id'] != $original && $entry['id'] != $saveId) continue;
			array_splice($this->integrations['integrations'],$key,1);
			break;
		}
		$this->integrations['integrations'][] = $this->normalizeIntegration($integration);
		$this->integrations['updated'] = intval($_SERVER['now'] ?? time());
		return ['result'=>$this->writeIntegrations(),'id'=>$saveId];
	}

	public function deleteIntegration($id) {
		$id = trim((string) $id);
		foreach ($this->integrations['integrations'] as $key => $integration) {
			if ($integration['id'] != $id) continue;
			array_splice($this->integrations['integrations'],$key,1);
			$this->integrations['updated'] = intval($_SERVER['now'] ?? time());
			return $this->writeIntegrations();
		}
		return false;
	}

	public function connectIntegration($id) {
		$integration = $this->integration($id);
		$provider = $this->provider($integration['provider']);
		return $provider ? $provider->connect($integration) : ['result'=>false];
	}

	public function integrationStatus($id) {
		$integration = $this->integration($id);
		$provider = $this->provider($integration['provider']);
		if ($provider) $integration = $provider->status($integration);
		else {
			$integration['connected'] = 0;
			$integration['provider_available'] = 0;
			$integration['oauth_available'] = 0;
			$integration['ready'] = 0;
		}
		$integration['timer'] = $this->timer('reviews_sync_'.$integration['id']);
		return $integration;
	}

	public function previewIntegrationStatus($integration) {
		$integration = $this->normalizeIntegration($integration);
		$provider = $this->provider($integration['provider']);
		if ($provider) $integration = $provider->status($integration);
		else {
			$integration['connected'] = 0;
			$integration['provider_available'] = 0;
			$integration['oauth_available'] = 0;
			$integration['ready'] = 0;
		}
		$integration['timer'] = 0;
		return $integration;
	}

	public function providerLocationChoices($integration = []) {
		$integration = $this->normalizeIntegration($integration);
		$provider = $this->provider($integration['provider']);
		return $provider && method_exists($provider,'locationChoices') ? $provider->locationChoices($integration) : ['result'=>false,'items'=>[],'error'=>'provider_locations_unavailable'];
	}

	public function providerOAuthError($provider, $error) {
		$provider = $this->provider($provider);
		return $provider && method_exists($provider,'oauthError') ? $provider->oauthError($error) : false;
	}

	public function forceSyncIntegration($id) {
		$integration = $this->integration($id);
		$this->deleteTimer('reviews_sync_'.$integration['id']);
		return $this->syncIntegration($integration,true);
	}

	public function cron() {
		$result = ['result'=>true,'items'=>[]];
		foreach ($this->integrations['integrations'] as $integration) {
			if (intval($integration['active'] ?? 0) != 1) continue;
			$result['items'][$integration['id']] = $this->syncIntegration($integration,false);
		}
		return $result;
	}

	public function syncIntegration($integration = [], $force = false) {
		$integration = $this->normalizeIntegration($integration);
		$provider = $this->provider($integration['provider']);
		return $provider ? $provider->sync($integration,$force) : ['result'=>false,'skipped'=>1,'count'=>0,'imported'=>0,'updated'=>0,'error'=>'provider_unavailable'];
	}

	public function admin($filter, $language) {
		return $this->rows->admin($this->data['reviews'],$filter,$language);
	}

	public function widget($filter, $language) {
		return $this->rows->widget($this->data['reviews'],$filter,$language);
	}

	public function summaryRows($filter, $language) {
		return $this->rows->summaryRows($this->data['reviews'],$filter,$language);
	}

	public function summary($rows, $language) {
		return $this->rows->summary($rows,$language);
	}

	private function load() {
		$data = array_merge(['reviews'=>[],'updated'=>0,'ratings'=>$this->emptyRatings(),'provider_refresh'=>[]],\ficms\Files::readJson($this->dataFile));
		if (!isset($data['reviews']) || !is_array($data['reviews'])) $data['reviews'] = [];
		foreach ($data['reviews'] as $id => $entry) $data['reviews'][$id] = $this->normalizeEntry($id,$entry);
		if (!is_array($data['provider_refresh'] ?? null)) $data['provider_refresh'] = [];
		$data['ratings'] = $this->aggregateRatings($data['reviews']);
		return $data;
	}

	private function loadIntegrations() {
		$data = array_replace_recursive(['integrations'=>[],'updated'=>0],\ficms\Files::readJson($this->integrationsFile));
		if (isset($data['providers']['google']) && is_array($data['providers']['google'])) $data['integrations'][] = $this->legacyGoogleIntegration($data['providers']['google']);
		unset($data['providers']);
		if (!is_array($data['integrations'] ?? null)) $data['integrations'] = [];
		foreach ($data['integrations'] as $key => $integration) $data['integrations'][$key] = $this->normalizeIntegration($integration);
		return $data;
	}

	private function loadProviders() {
		$data = array_replace_recursive(['providers'=>[],'updated'=>0],\ficms\Files::readJson($this->providersFile));
		if (!is_array($data['providers'] ?? null)) $data['providers'] = [];
		foreach ($data['providers'] as $id => $provider) {
			$provider = $this->normalizeProvider(is_string($id) ? $id : '',$provider);
			unset($data['providers'][$id]);
			if ($provider['id'] != '') $data['providers'][$provider['id']] = $provider;
		}
		ksort($data['providers']);
		return $data;
	}

	public function write() {
		$this->data['ratings'] = $this->aggregateRatings($this->data['reviews']);
		return \ficms\Files::writeJson($this->dataFile,$this->data,false,true);
	}

	public function touchData() {
		$this->data['updated'] = intval($_SERVER['now'] ?? time());
	}

	private function writeIntegrations() {
		return \ficms\Files::writeJson($this->integrationsFile,$this->integrations,false,true);
	}

	private function writeProviders() {
		return \ficms\Files::writeJson($this->providersFile,$this->providers,false,true);
	}

	private function normalizeEntry($id, $entry) {
		return $this->normalizer->entry($id,$entry);
	}

	private function legacyGoogleIntegration($config) {
		$config = is_array($config) ? $config : [];
		return [
			'id'=>'google',
			'label'=>'Google',
			'provider'=>'google',
			'active'=>!empty($config['active']) ? 1 : 0,
			'account_ref'=>trim((string) ($config['account_ref'] ?? 'default')) !== '' ? trim((string) ($config['account_ref'] ?? 'default')) : 'default',
			'target'=>[
				'account_name'=>trim((string) ($config['account_name'] ?? '')),
				'location_name'=>trim((string) ($config['location_name'] ?? '')),
				'location_title'=>trim((string) ($config['location_title'] ?? ''))
			],
			'last_sync'=>intval($config['last_sync'] ?? 0),
			'last_error'=>trim((string) ($config['last_error'] ?? '')),
			'last_count'=>intval($config['last_count'] ?? 0),
			'last_imported'=>intval($config['last_imported'] ?? 0),
			'last_updated'=>intval($config['last_updated'] ?? 0)
		];
	}

	public function normalizeIntegration($integration) {
		if (!is_array($integration)) $integration = [];
		$provider = $this->validProvider($integration['provider'] ?? '') ? trim((string) $integration['provider']) : $this->defaultProvider();
		$id = $this->validIntegrationId($integration['id'] ?? '') ? trim((string) $integration['id']) : $provider;
		$target = is_array($integration['target'] ?? null) ? $integration['target'] : [];
		$config = is_array($integration['config'] ?? null) ? $integration['config'] : [];
		$normalizedConfig = [];
		foreach ($config as $key => $value) {
			$key = preg_replace('/[^a-z0-9_-]+/i','',trim((string) $key));
			if ($key == '' || is_array($value) || is_object($value)) continue;
			$normalizedConfig[$key] = trim((string) $value);
		}
		$normalized = [
			'id'=>$id,
			'label'=>trim((string) ($integration['label'] ?? '')) != '' ? trim((string) ($integration['label'] ?? '')) : ucfirst($provider),
			'provider'=>$provider,
			'active'=>!empty($integration['active']) ? 1 : 0,
			'account_ref'=>trim((string) ($integration['account_ref'] ?? 'default')) !== '' ? trim((string) ($integration['account_ref'] ?? 'default')) : 'default',
			'target'=>[
				'account_name'=>trim((string) ($target['account_name'] ?? '')),
				'location_name'=>trim((string) ($target['location_name'] ?? '')),
				'location_title'=>trim((string) ($target['location_title'] ?? '')),
				'page_id'=>trim((string) ($target['page_id'] ?? ''))
			],
			'config'=>$normalizedConfig,
			'last_sync'=>intval($integration['last_sync'] ?? 0),
			'last_error'=>trim((string) ($integration['last_error'] ?? '')),
			'last_count'=>intval($integration['last_count'] ?? 0),
			'last_imported'=>intval($integration['last_imported'] ?? 0),
			'last_updated'=>intval($integration['last_updated'] ?? 0)
		];
		$providerInstance = $this->provider($provider);
		return $providerInstance ? $providerInstance->normalizeIntegration($normalized) : $normalized;
	}

	private function normalizeProvider($id, $provider) {
		if (!is_array($provider)) $provider = [];
		$id = $this->validProvider($provider['id'] ?? '') ? trim((string) $provider['id']) : ($this->validProvider($id) ? trim((string) $id) : '');
		if ($id == 'new') $id = '';
		if ($id == '') return ['id'=>'','label'=>'','active'=>0,'mjs'=>[]];
		return [
			'id'=>$id,
			'label'=>$this->normalizer->plainText($provider['label'] ?? ucfirst($id)),
			'active'=>isset($provider['active']) ? (!empty($provider['active']) ? 1 : 0) : 1,
			'mjs'=>$this->providerMediaMjs($provider['mjs'] ?? [])
		];
	}

	private function providerMediaMjs($value) {
		$value = $this->decode($value);
		if (!is_array($value)) return [];
		$mjs = [];
		foreach ($value as $key => $entry) {
			$key = preg_replace('/[^a-z0-9_-]+/i','',trim((string) $key));
			if ($key == '' || !is_array($entry) || !is_array($entry['media'] ?? null)) continue;
			foreach ($entry['media'] as $media) {
				if (!is_array($media) || !isset($media['id']) || !is_numeric($media['id'])) continue;
				$mjs[$key]['media'][] = ['id'=>intval($media['id']),'options'=>is_array($media['options'] ?? null) ? $media['options'] : []];
			}
			if (isset($mjs[$key])) $mjs[$key]['options'] = is_array($entry['options'] ?? null) ? $entry['options'] : [];
		}
		return $mjs;
	}

	public function storeIntegration($integration) {
		$integration = $this->normalizeIntegration($integration);
		foreach ($this->integrations['integrations'] as $key => $entry) {
			if ($entry['id'] != $integration['id']) continue;
			$this->integrations['integrations'][$key] = $integration;
			$this->integrations['updated'] = intval($_SERVER['now'] ?? time());
			return $this->writeIntegrations();
		}
		$this->integrations['integrations'][] = $integration;
		$this->integrations['updated'] = intval($_SERVER['now'] ?? time());
		return $this->writeIntegrations();
	}

	public function importProviderReview($provider, $review, $id = '') {
		$provider = $this->validProvider($provider) ? trim((string) $provider) : 'provider';
		$externalId = trim((string) ($review['external_id'] ?? ''));
		$id = $this->validId($id) ? trim((string) $id) : $this->findProviderReview($provider,$externalId);
		$state = $id == '' ? 'imported' : 'updated';
		if ($id == '') $id = $this->createProviderId($provider,$externalId);

		$existing = $this->normalizeEntry($id,$this->data['reviews'][$id] ?? ['id'=>$id,'created'=>intval($_SERVER['now'] ?? time()),'published'=>1,'featured'=>0,'lid'=>[]]);
		$text = $existing['text'];
		foreach ($this->normalizer->text($review['text'] ?? []) as $language => $value) {
			if (trim((string) $value) == '') continue;
			$text[$language] = trim((string) $value);
		}
		$author = $this->normalizer->plainText($review['author'] ?? '');
		$entry = [
			'id'=>$id,
			'created'=>$existing['created'] ?? intval($_SERVER['now'] ?? time()),
			'author'=>$author != '' ? $author : $existing['author'],
			'source'=>$this->normalizer->plainText($review['source'] ?? $existing['source']),
			'rating'=>max(1,min(5,intval($review['rating'] ?? $existing['rating']))),
			'text'=>$text,
			'lid'=>$this->normalizer->reviewLanguages($review,$text),
			'date'=>intval($review['date'] ?? $existing['date']),
			'published'=>intval($existing['published'] ?? 1),
			'featured'=>intval($existing['featured'] ?? 0),
			'provider'=>$provider,
			'source_type'=>'provider',
			'external_id'=>$externalId,
			'external_url'=>$this->normalizer->url($review['external_url'] ?? ($existing['external_url'] ?? '')),
			'external_updated'=>intval($review['external_updated'] ?? $existing['external_updated']),
			'imported'=>1,
			'read_only'=>1,
			'updated'=>intval($_SERVER['now'] ?? time())
		];
		$this->data['reviews'][$id] = $this->normalizeEntry($id,$entry);
		return $state;
	}

	public function finishIntegrationSync($integration, $result) {
		$integration = $this->normalizeIntegration($integration);
		$integration['last_sync'] = intval($_SERVER['now'] ?? time());
		$integration['last_error'] = trim((string) ($result['error'] ?? ''));
		$integration['last_count'] = intval($result['count'] ?? 0);
		$integration['last_imported'] = intval($result['imported'] ?? 0);
		$integration['last_updated'] = intval($result['updated'] ?? 0);
		$this->storeIntegration($integration);
		return $result;
	}

	/**
	 * The one review of a proven purchase, handed in by the plugin that sold it and has checked the buyer.
	 * $reference identifies the purchase without naming it. It waits unpublished; its words and rating stay the buyer's.
	 */
	public static function purchase($reference, $review) {
		$reference = trim((string) $reference);
		if ($reference === '' || intval($review['rating'] ?? 0) < 1 || intval($review['rating']) > 5) throw new \InvalidArgumentException('review');
		$file = (new self())->dataFile();
		$result = \ficms\Files::locked($file.'.lock',static function() use ($reference,$review) {
			$reviews = new self();
			$id = $reviews->findProviderReview(self::PURCHASE,$reference);
			if ($id !== '') return ['id'=>$id,'created'=>false];
			$id = $reviews->createProviderId(self::PURCHASE,$reference);
			$reviews->data['reviews'][$id] = ['id'=>$id,'created'=>intval($_SERVER['now'] ?? time()),'published'=>0,'lid'=>[]];
			$reviews->importProviderReview(self::PURCHASE,['external_id'=>$reference,'date'=>intval($_SERVER['now'] ?? time())] + array_intersect_key($review,['author'=>1,'text'=>1,'rating'=>1]),$id);
			$reviews->touchData();
			if (!$reviews->write()) throw new \RuntimeException('review');
			return ['id'=>$id,'created'=>true];
		});
		if ($result['created']) self::announce(new self(),$result['id']);
		return $result;
	}

	/** The site owner decides about every new review, so it is never left unnoticed. A failed mail does not undo the review. */
	private static function announce($reviews, $id) {
		$language = $GLOBALS['site']['default_language'] ?? 'de';
		$owner = trim((string) ($GLOBALS['site']['email_default'] ?? ''));
		if ($owner === '') return;
		$row = $reviews->display($id,$language);
		$text = language__get_parsed($language,'_reviews_rating_label',['rating'=>$row['rating']]).($row['author'] !== '' ? ', '.$row['author'] : '');
		try { (new \mail\Mailer('default'))->send($owner,language__get($language,'_reviews_new_subject'),'<p><b>'.parser__escape_text($text).'</b></p>'.($row['text'] === '' ? '' : '<p>'.nl2br(parser__escape_text($row['text'])).'</p>').'<p>'.language__get($language,'_reviews_new_text').'</p>'); }
		catch (\Throwable) {}
	}

	public function findProviderReview($provider, $externalId) {
		if (trim((string) $externalId) == '') return '';
		foreach ($this->data['reviews'] as $id => $entry) {
			$entry = $this->normalizeEntry($id,$entry);
			if ($entry['provider'] == $provider && $entry['external_id'] == $externalId) return $id;
		}
		return '';
	}

	private function createProviderId($provider, $externalId) {
		$id = $provider.'_'.substr(sha1($externalId != '' ? $externalId : random_bytes(16)),0,16);
		return isset($this->data['reviews'][$id]) ? $id.'_'.bin2hex(random_bytes(2)) : $id;
	}

	public function syncLanguages() {
		$languages = array_values(array_unique(array_filter(array_map([$this,'normalizeSyncLanguage'],$this->installedLanguages))));
		return empty($languages) ? [$this->defaultLanguage] : $languages;
	}

	public function normalizeSyncLanguage($language) {
		return $this->normalizer->syncLanguage($language);
	}

	public function acceptLanguage($language) {
		$language = $this->normalizeSyncLanguage($language);
		return $language == $this->defaultLanguage ? $language : $language.','.$this->defaultLanguage.';q=0.7';
	}

	public function providerRefreshRequired($provider) {
		$provider = $this->validProvider($provider) ? trim((string) $provider) : '';
		return $provider != '' && trim((string) ($this->data['provider_refresh'][$provider] ?? '')) != self::PROVIDER_REFRESH_VERSION;
	}

	public function markProviderRefresh($provider) {
		$provider = $this->validProvider($provider) ? trim((string) $provider) : '';
		if ($provider == '') return;
		if (!is_array($this->data['provider_refresh'] ?? null)) $this->data['provider_refresh'] = [];
		$this->data['provider_refresh'][$provider] = self::PROVIDER_REFRESH_VERSION;
	}

	public function providerRefreshCutoff() {
		$time = strtotime(self::PROVIDER_REFRESH_CUTOFF);
		return $time === false ? 0 : intval($time);
	}

	public function removeImportedProviderReviews($provider, $cutoff) {
		$removed = 0;
		foreach ($this->data['reviews'] as $id => $entry) {
			$entry = $this->normalizeEntry($id,$entry);
			if ($entry['provider'] != $provider || intval($entry['imported']) != 1) continue;
			if ($this->entryImportTime($entry) >= intval($cutoff)) continue;
			unset($this->data['reviews'][$id]);
			$removed++;
		}
		if ($removed > 0) $this->data['updated'] = intval($_SERVER['now'] ?? time());
		return $removed;
	}

	private function entryImportTime($entry) {
		foreach (['updated','created','external_updated'] as $field) if (intval($entry[$field] ?? 0) > 0) return intval($entry[$field]);
		return 0;
	}

	private function emptyRatings() {
		return ['total'=>['count'=>0,'sum'=>0,'average'=>0],'providers'=>[]];
	}

	private function aggregateRatings($reviews) {
		$ratings = $this->emptyRatings();
		if (!is_array($reviews)) return $ratings;
		foreach ($reviews as $id => $entry) {
			$entry = $this->normalizeEntry($id,$entry);
			if (intval($entry['published']) != 1) continue;
			$rating = max(1,min(5,intval($entry['rating'])));
			$provider = $entry['provider'] != '' ? $entry['provider'] : 'local';
			if (!isset($ratings['providers'][$provider])) $ratings['providers'][$provider] = ['count'=>0,'sum'=>0,'average'=>0];
			$ratings['total']['count']++;
			$ratings['total']['sum'] += $rating;
			$ratings['providers'][$provider]['count']++;
			$ratings['providers'][$provider]['sum'] += $rating;
		}
		if ($ratings['total']['count'] > 0) $ratings['total']['average'] = round($ratings['total']['sum'] / $ratings['total']['count'],1);
		foreach ($ratings['providers'] as $provider => $rating) if ($rating['count'] > 0) $ratings['providers'][$provider]['average'] = round($rating['sum'] / $rating['count'],1);
		ksort($ratings['providers']);
		return $ratings;
	}

	private function timer($name) {
		$file = defined('CACHEPATH') ? CACHEPATH.'/timers/.'.$name : '';
		return ($file != '') ? intval(\ficms\Files::read($file)) : 0;
	}

	public function deleteTimer($name) {
		$file = defined('CACHEPATH') ? CACHEPATH.'/timers/.'.$name : '';
		return ($file != '') ? \ficms\Files::delete($file,false) : false;
	}

	private function validProvider($provider) {
		return FiCMSReviewsNormalizer::validProviderKey($provider);
	}

	private function reviewProvider($provider) {
		$provider = $this->validProvider($provider) ? trim((string) $provider) : 'local';
		if ($provider == 'local' || $provider == self::PURCHASE) return 'local';
		return isset($this->providerDefinitions()[$provider]) ? $provider : 'local';
	}

	private function providerIcon($provider) {
		$provider = $this->validProvider($provider) ? trim((string) $provider) : '';
		if ($provider == '' || !isset($this->providers['providers'][$provider])) return '';
		$icon = $this->providerIconJson($provider);
		return is_array($icon) ? trim((string) ($icon['src'] ?? '')) : '';
	}

	private function validIntegrationId($id) {
		return preg_match('/^[A-Za-z0-9_-]+$/',trim((string) $id));
	}

	private function createIntegrationId($provider) {
		$id = $this->validProvider($provider) ? trim((string) $provider) : 'integration';
		foreach ($this->integrations['integrations'] as $integration) if ($integration['id'] == $id) $id = '';
		if ($id != '') return $id;
		return 'integration_'.intval($_SERVER['now'] ?? time()).'_'.bin2hex(random_bytes(2));
	}

	private function createId() {
		return 'review_'.intval($_SERVER['now'] ?? time()).'_'.bin2hex(random_bytes(4));
	}

	private function validId($id) {
		$id = trim((string) $id);
		return $id !== '' && preg_match('/^[A-Za-z0-9_.-]+$/',$id);
	}

	public function decode($value) {
		return $this->normalizer->decode($value);
	}
}
