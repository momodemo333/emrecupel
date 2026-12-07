<?php
/* Labels of an imported scale are plain text: no markup may survive the
 * import, the reading of an already stored label, or the description of a fee
 * line. */

use PHPUnit\Framework\TestCase;

/**
 * @covers EmrecupelCatalog
 * @covers EmrecupelFeePolicy
 */
class LabelSanitizingTest extends TestCase
{
	const HEADER = 'code;parent_code;use_type;fee_type;label_fr;label_nl;label_en;amount_ht;amount_ttc;date_start;date_end;source';

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function labels(): array
	{
		return array(
			'plain' => array('Boilers > 50 cm', 'Boilers > 50 cm'),
			'lower than' => array('Petits appareils < 50 cm', 'Petits appareils < 50 cm'),
			'accents' => array("Écrans d'une surface > 100 cm²", "Écrans d'une surface > 100 cm²"),
			'ampersand' => array('Audio & vidéo', 'Audio & vidéo'),
			'img' => array('Frigo <img src=x onerror=alert(1)>', 'Frigo'),
			'span' => array('<span onmouseover="alert(1)">Frigo</span>', 'Frigo'),
			'script' => array('Frigo<script>alert(1)</script>', 'Frigoalert(1)'),
			'link' => array('<a href="javascript:alert(1)">Frigo</a>', 'Frigo'),
			'entities' => array('Frigo &lt;img src=x onerror=alert(1)&gt;', 'Frigo'),
			'double entities' => array('Frigo &amp;lt;img src=x onerror=alert(1)&amp;gt;', 'Frigo'),
			'numeric entities' => array('Frigo &#60;img src=x onerror=alert(1)&#62;', 'Frigo'),
			'unclosed' => array('Frigo <img src=x onerror=alert(1)', 'Frigo'),
			'control chars' => array("Fri\x00go\x1b ok", 'Frigo ok'),
			'newlines' => array("Frigo\r\n  combiné", 'Frigo combiné'),
		);
	}

	/**
	 * @dataProvider labels
	 * @param string $in       Raw label
	 * @param string $expected Clean label
	 * @return void
	 */
	public function testCleanLabel(string $in, string $expected): void
	{
		$out = EmrecupelCatalog::cleanLabel($in);
		$this->assertSame($expected, $out);
		$this->assertSame($out, EmrecupelCatalog::cleanLabel($out), 'idempotent');
	}

	/**
	 * @dataProvider labels
	 * @param string $in Raw label
	 * @return void
	 */
	public function testCleanLabelNeverLeavesATag(string $in): void
	{
		$out = EmrecupelCatalog::cleanLabel($in);
		$this->assertDoesNotMatchRegularExpression('/<[a-zA-Z\/!?]/', $out);
		$this->assertDoesNotMatchRegularExpression('/&(#\d+|#x[0-9a-f]+|[a-z]+);/i', $out);
	}

	/**
	 * @return void
	 */
	public function testParseScaleCsvStripsMarkupFromLabelsAndSource(): void
	{
		$csv = self::HEADER . "\n"
			. '1.1;1;household;allin;Frigo <img src=x onerror=alert(1)>;<span onmouseover="alert(2)">Koelkast</span>;Fridge<script>x</script>;10.7438;13.0000;2027-01-01;;Recupel <b>2027</b>' . "\n";
		$parsed = EmrecupelCatalog::parseScaleCsv($csv);
		$this->assertSame(array(), $parsed['errors']);
		$this->assertCount(1, $parsed['rows']);
		$row = $parsed['rows'][0];
		$this->assertSame('Frigo', $row['label_fr']);
		$this->assertSame('Koelkast', $row['label_nl']);
		$this->assertSame('Fridgex', $row['label_en']);
		$this->assertSame('Recupel 2027', $row['source']);
	}

	/**
	 * A row whose only label was markup is a row without label.
	 *
	 * @return void
	 */
	public function testParseScaleCsvLabelMadeOfMarkupOnlyIsEmpty(): void
	{
		$csv = self::HEADER . "\n" . '9.9;9;household;allin;<img src=x onerror=alert(1)>;;;1;1.21;2027-01-01;;x' . "\n";
		$parsed = EmrecupelCatalog::parseScaleCsv($csv);
		$this->assertSame('', $parsed['rows'][0]['label_fr']);
	}

	/**
	 * The bundled scales are unchanged by the cleaning.
	 *
	 * @return void
	 */
	public function testBundledScalesAreUntouched(): void
	{
		foreach (array('2026', '2027') as $year) {
			$content = (string) file_get_contents(dirname(__DIR__, 2) . '/data/recupel-scale-' . $year . '.csv');
			$lines = preg_split('/\r\n|\r|\n/', $content);
			$header = null;
			foreach ($lines as $line) {
				if (trim($line) === '' || $line[0] === '#') {
					continue;
				}
				$cols = str_getcsv($line, ';', '"', '\\');
				if ($header === null) {
					$header = $cols;
					continue;
				}
				foreach (array('label_fr', 'label_nl', 'label_en', 'source') as $name) {
					$idx = array_search($name, $header, true);
					$raw = trim((string) ($cols[$idx] ?? ''));
					$this->assertSame($raw, EmrecupelCatalog::cleanLabel($raw), $year . ' ' . $cols[0] . ' ' . $name);
				}
			}
		}
	}

	/**
	 * The description of a fee line is plain text whatever the label.
	 *
	 * @return void
	 */
	public function testBuildDescriptionStripsMarkupOfTheLabel(): void
	{
		$desc = EmrecupelFeePolicy::buildDescription('Recupel {CODE} – {LABEL} ({AMOUNT})', '1.1', 'Frigo <img src=x onerror=alert(1)>', '10,74');
		$this->assertSame('Recupel 1.1 – Frigo (10,74)', $desc);
		$desc = EmrecupelFeePolicy::buildDescription('Recupel {CODE} – {LABEL}', '4.1.4', 'Boilers > 50 cm');
		$this->assertSame('Recupel 4.1.4 – Boilers > 50 cm', $desc);
	}
}
