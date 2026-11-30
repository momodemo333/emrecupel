<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 *
 * Version-check URL of the descriptor (E-dem telemetry protocol v1): anonymous
 * parameters only, never the host name, a path or the instance secret in clear.
 */

use PHPUnit\Framework\TestCase;

if (!defined('DOL_DOCUMENT_ROOT')) {
	// The descriptor includes core/modules/DolibarrModules.class.php: a stub stands in for it
	define('DOL_DOCUMENT_ROOT', dirname(__DIR__) . '/Fixtures/dolroot');
}
if (!defined('DOL_DATA_ROOT')) {
	define('DOL_DATA_ROOT', '/srv/clientdata/documents');
}
if (!defined('DOL_MAIN_URL_ROOT')) {
	define('DOL_MAIN_URL_ROOT', 'https://erp.client-company.example/dolibarr');
}
if (!defined('DOL_VERSION')) {
	define('DOL_VERSION', '23.0.2');
}
require_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';
require_once dirname(dirname(__DIR__)) . '/core/modules/modEmrecupel.class.php';

class VersionCheckUrlTest extends TestCase
{
	const BASE = 'https://www.e-dem.com/dolibarr/emrecupel/last_version.php';
	const SECRET = 'a1b2c3d4e5f6client-instance-secret';

	/** @var mixed */
	private $savedConf;
	/** @var mixed */
	private $savedProd;

	protected function setUp(): void
	{
		$this->savedConf = isset($GLOBALS['conf']) ? $GLOBALS['conf'] : null;
		$this->savedProd = isset($GLOBALS['dolibarr_main_prod']) ? $GLOBALS['dolibarr_main_prod'] : null;
	}

	protected function tearDown(): void
	{
		$GLOBALS['conf'] = $this->savedConf;
		$GLOBALS['dolibarr_main_prod'] = $this->savedProd;
	}

	/**
	 * @param string $secret instance_unique_id ('' = old installation)
	 * @param mixed  $prod   $dolibarr_main_prod
	 * @return string
	 */
	private function url($secret, $prod)
	{
		$conf = new stdClass();
		$conf->file = new stdClass();
		$conf->file->instance_unique_id = $secret;
		$GLOBALS['conf'] = $conf;
		$GLOBALS['dolibarr_main_prod'] = $prod;

		$r = new ReflectionClass('modEmrecupel');
		$mod = $r->newInstanceWithoutConstructor();
		$mod->version = '9.8.7';
		$m = $r->getMethod('edemVersionCheckUrl');
		$m->setAccessible(true);
		return $m->invoke($mod, self::BASE);
	}

	/**
	 * @param string $url URL
	 * @return array<string,string>
	 */
	private function params($url)
	{
		$this->assertStringStartsWith(self::BASE . '?', $url);
		parse_str((string) parse_url($url, PHP_URL_QUERY), $p);
		return $p;
	}

	public function testParametersOfAnInstallation()
	{
		$p = $this->params($this->url(self::SECRET, '1'));
		$this->assertSame(array('t', 'v', 'dv', 'php', 'iid', 'hid', 'src', 'env'), array_keys($p));
		$this->assertSame('1', $p['t']);
		$this->assertSame('9.8.7', $p['v']);
		$this->assertSame(DOL_VERSION, $p['dv']);
		$this->assertSame(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $p['php']);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $p['iid']);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $p['hid']);
		$this->assertNotSame($p['iid'], $p['hid']);
		$this->assertSame(substr(hash('sha256', 'edem-telemetry-v1|' . self::SECRET), 0, 32), $p['iid']);
		$this->assertSame('u', $p['src']);
		$this->assertSame('prod', $p['env']);
	}

	public function testNothingInClear()
	{
		foreach (array($this->url(self::SECRET, '1'), $this->url('', '1')) as $url) {
			foreach (array(self::SECRET, 'erp.client-company.example', 'client-company', '/dolibarr/emrecupel/last_version.php?', DOL_DOCUMENT_ROOT, DOL_DATA_ROOT, 'clientdata') as $clear) {
				$query = (string) parse_url($url, PHP_URL_QUERY);
				$this->assertStringNotContainsString($clear, $query);
				$this->assertStringNotContainsString(rawurlencode($clear), $query);
				$this->assertStringNotContainsString(urlencode($clear), $query);
			}
		}
	}

	public function testFallbackWithoutInstanceUniqueId()
	{
		$p = $this->params($this->url('', '0'));
		$this->assertSame('p', $p['src']);
		$this->assertSame('dev', $p['env']);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $p['iid']);
		$this->assertSame(substr(hash('sha256', 'edem-telemetry-v1|' . DOL_DOCUMENT_ROOT . '|' . DOL_DATA_ROOT), 0, 32), $p['iid']);
		$this->assertNotSame($this->params($this->url(self::SECRET, '0'))['iid'], $p['iid']);
	}

	public function testStableAcrossCalls()
	{
		$this->assertSame($this->url(self::SECRET, '1'), $this->url(self::SECRET, '1'));
	}

	public function testDescriptorUsesTheE_demVersionFile()
	{
		$src = file_get_contents(dirname(dirname(__DIR__)) . '/core/modules/modEmrecupel.class.php');
		$this->assertSame(1, preg_match_all('/\$this->url_last_version = \$this->edemVersionCheckUrl\(\'' . preg_quote(self::BASE, '/') . '\'\);/', $src));
		$this->assertStringNotContainsString('raw.githubusercontent.com', $src);
		$this->assertLessThan(strpos($src, '$this->url_last_version'), strpos($src, '$this->version ='));
	}
}
