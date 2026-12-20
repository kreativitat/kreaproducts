<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Luracast\Restler {
	class RestException extends \RuntimeException {
		public function __construct($code, $message) { parent::__construct($message, $code); }
	}
}

namespace {
	use Luracast\Restler\RestException;
	require_once __DIR__.'/../class/KreaProductsInventoryReadService.class.php';
	define('MAIN_DB_PREFIX', 'test_');
	date_default_timezone_set('UTC');
	function getEntity($module) { return array('product' => '1,8', 'stock' => '8,9', 'user' => '0,8')[$module]; }
	function isModEnabled($module) { return true; }
	function getDolGlobalString($name, $default = '') {
		if ($name === 'MAIN_USE_ADVANCED_PERMS') { return $GLOBALS['advanced'] ?? '1'; }
		return $name === 'KREAPRODUCTS_BUSINESS_TIMEZONE' ? 'Europe/Lisbon' : '1';
	}
	function getDolGlobalInt($name) { return $name === 'MAIN_FEATURES_LEVEL' ? 2 : 0; }
	function dol_strlen($text) { return strlen($text); }

	class InventoryActor {
		public $id = 15;
		public $denied = '';
		public $socid = 0;
		public function hasRight(...$keys) { return $this->denied !== implode('.', $keys); }
	}

	class InventoryLang {
		public function loadLangs($modules) {}
		public function transnoentitiesnoconv($name) { return $name; }
	}

	// Execute the real filters, joins and aggregates on disposable rows.
	class InventoryDB {
		public $pdo;
		public $legacy = true;
		public $fail = false;
		public function __construct() {
			$this->pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
			$this->pdo->exec(<<<'SQL'
CREATE TABLE test_inventory (rowid INTEGER, entity, ref, title, fk_warehouse, status, date_inventory, date_creation, date_validation, fk_user_creat);
INSERT INTO test_inventory VALUES
 (1,8,'KPS-1','One',12,2,'2026-07-01 23:00:00','2026-07-01 12:00:00',NULL,4),
 (2,9,'KPS-1','Other',12,2,'2026-07-01 23:00:00',NULL,NULL,4),
 (3,8,'KPS-3','Three',12,1,'2026-07-01 22:59:59',NULL,NULL,5),
 (4,8,'KPS-4','Hidden',13,2,NULL,NULL,NULL,5),
 (5,8,'(PROV5)','Draft',NULL,0,NULL,NULL,NULL,4);
CREATE TABLE test_user (rowid INTEGER, entity, login);
INSERT INTO test_user VALUES (4,0,'author'),(5,9,'invisible');
CREATE TABLE test_entrepot (rowid INTEGER, entity, ref);
INSERT INTO test_entrepot VALUES (12,9,'Shared'),(13,10,'Hidden');
CREATE TABLE test_product (rowid INTEGER, entity, ref, label, fk_product_type, pmp, cost_price, fk_unit);
INSERT INTO test_product VALUES (21,1,'P','Shared',0,20,7,2),(22,7,'X','Hidden',0,3,2,2),(23,8,'N','Unknown',0,0,NULL,NULL);
CREATE TABLE test_product_perentity (rowid INTEGER, entity, fk_product, pmp);
INSERT INTO test_product_perentity VALUES (1,8,21,3.5),(2,9,21,7);
CREATE TABLE test_c_units (rowid INTEGER, short_label, code);
INSERT INTO test_c_units VALUES (2,'kg','KG');
CREATE TABLE test_inventorydet (rowid INTEGER, entity, fk_inventory, fk_warehouse, fk_product, qty_stock, qty_view, pmp_expected, batch, tms);
INSERT INTO test_inventorydet VALUES
 (31,0,1,12,21,2,0,NULL,'A','2026-07-02 12:00:00'),
 (32,8,1,12,21,1,NULL,NULL,NULL,NULL),
 (33,8,1,12,21,2.25,2.25,NULL,NULL,NULL),
 (34,8,1,12,21,2,3,1.25,'B',NULL),
 (38,0,2,12,21,10,100,NULL,NULL,NULL),
 (39,0,3,12,23,2,3,NULL,NULL,NULL),
 (40,0,3,12,21,NULL,2,NULL,NULL,NULL);
SQL
			);
		}
		public function query($sql) {
			check(strpos($sql, 'SELECT ') === 0, 'Non-read statement');
			return $this->fail ? false : $this->pdo->query($sql);
		}
		public function DDLDescTable($name, $field) { return (object) array('present' => $this->legacy); }
		public function num_rows($result) { return (int) $result->present; }
		public function free($result) {}
		public function plimit($limit, $offset = 0) { return ' LIMIT '.$limit.' OFFSET '.$offset; }
		public function fetch_object($result) { return $result->fetchObject(); }
		public function escape($text) { return str_replace("'", "''", $text); }
		public function idate($stamp) { return gmdate('Y-m-d H:i:s', $stamp); }
		public function jdate($date) { return strtotime($date); }
	}

	function check($ok, $what) {
		if (!$ok) {
			throw new RuntimeException($what);
		}
	}
	function refused($code, $fn) {
		try {
			$fn();
		} catch (RestException $e) {
			check($e->getCode() === $code, 'Unexpected refusal '.$e->getCode());
			return;
		}
		throw new RuntimeException('Expected refusal '.$code);
	}
	function service($denied = '', $socid = 0) {
		$user = new InventoryActor();
		$user->denied = $denied;
		$user->socid = $socid;
		return new KreaProductsInventoryReadService($GLOBALS['db'], $user, (object) array('entity'=>8,'currency'=>'EUR'), new InventoryLang());
	}

	$db = new InventoryDB();
	$api = service();
	foreach (array('stock.lire','stock.inventory_advance.read','product.lire','kreaproducts.stockmobile.read','kreaproducts.inventory.expected') as $right) {
		refused(403, function () use ($right) { service($right); });
	}
	refused(403, function () { service('', 9); });
	$page = $api->inventories(null, null, null, null, 0, 1);
	check($page['total'] === 3 && $page['has_more'] && $page['items'][0]['id'] === 1, 'Scope or order');
	$one = $page['items'][0];
	check($one['created_by'] === array('id'=>4,'login'=>'author') && $one['submitted_by'] === null && $one['submitted_at'] === null, 'Actor projection');
	check($one['lines_total'] === 4 && $one['lines_counted'] === 3 && $one['lines_with_variance'] === 2, 'Count zero and ignore uncounted');
	check($one['total_variance_value'] === '-5.75', 'Signed value from company and saved PMP');
	check($one['status'] === 'recorded' && $one['status_code'] === 2 && $one['status_label'] === 'Closed', 'Status');
	$page = $api->inventories('12', 'recorded', '2026-07-02', '2026-07-02', '0', '100');
	check($page['items'] === array($one) && !$page['has_more'], 'Local midnight and warehouse filter');
	check($api->inventories(null, '0', null, null, 0, 50)['items'][0]['id'] === 5, 'Draft filter');
	check($api->inventories(null, 2, null, null, 1, 1)['items'] === array(), 'Empty page');
	$detail = $api->inventory(null, 'KPS-1', 0, 1, '1');
	$line = $detail['lines'][0];
	check($detail['lines_filtered_total'] === 2 && $detail['has_more'] && $detail['lines_total'] === 4, 'Whole header with filtered lines');
	check($line['line_id'] === 31 && $line['diff_qty'] === '-2' && $line['unit'] === 'kg' && $line['cost_source'] === 'current_pmp', 'Detail variance');
	check($line['updated_at'] === '2026-07-02T13:00:00+01:00' && $line['updated_by'] === null, 'Time and attribution');
	$detail = $api->inventory(1, null, 1, 1, 1);
	check(!$detail['has_more'] && $detail['lines'][0]['cost_source'] === 'expected_pmp', 'Filter before paging');
	$unknown = $api->inventory(3, null, 0, 50, 0);
	check($unknown['total_variance_value'] === null && $unknown['created_by'] === null && $unknown['lines'][1]['diff_qty'] === null, 'Missing price, user and theoretical stock');
	$hidden = service('product.product_advance.read_supplier_prices')->inventory(1, null, 0, 1, 0);
	check($hidden['total_variance_value'] === null && $hidden['lines'][0]['unit_cost'] === null
		&& $hidden['lines'][0]['diff_value'] === null && $hidden['lines'][0]['cost_source'] === null, 'Advanced supplier-price rights');
	$visible = service('stock.value_advance.read')->inventory(1, null, 0, 1, 0);
	check($visible['total_variance_value'] === '-5.75', 'Use the implemented native product price right');
	$advanced = '0';
	check(service('product.product_advance.read_supplier_prices')->inventory(1, null, 0, 1, 0)['total_variance_value'] === '-5.75', 'Basic product read');
	refused(403, function () { service('product.lire'); });
	$advanced = '1';
	check(service('user.user.lire')->inventory(1, null, 0, 1, 0)['created_by'] === null, 'User rights');
	foreach (array(2, 4) as $id) {
		refused(404, function () use ($api, $id) { $api->inventory($id, null, 0, 1, 0); });
	}
	foreach (array(array(1,'KPS-1',0,1,0),array(null,null,0,1,0),array(1,null,0,101,0),array(1,null,0,50,2)) as $args) {
		refused(400, function () use ($api, $args) { $api->inventory(...$args); });
	}
	foreach (array(array(null,'submitted',null,null,0,1),array(null,null,'2026-02-29',null,0,1),
		array(null,null,'2026-02-02','2026-02-01',0,1),array(null,null,null,null,-1,50),array(null,null,null,null,0,0)) as $args) {
		refused(400, function () use ($api, $args) { $api->inventories(...$args); });
	}
	check($one['all_lines_visible'] === true, 'All stored lines are visible');
	$db->pdo->exec("INSERT INTO test_inventorydet VALUES
 (35,9,1,12,21,10,100,NULL,NULL,NULL),
 (36,0,1,13,21,10,100,NULL,NULL,NULL),
 (37,0,1,12,22,10,100,NULL,NULL,NULL)");
	$partial = $api->inventory(1, null, 0, 100, 0);
	check(!$partial['all_lines_visible'] && $partial['total_variance_value'] === null, 'No partial monetary total');
	check(array_column($partial['lines'], 'line_id') === array(31,32,33,34) && $partial['lines_total'] === 4, 'Hidden company, warehouse and product lines');
	check($api->inventories(null, 2, null, null, 0, 50)['items'][0]['all_lines_visible'] === false, 'List flags partial access too');
	$db->pdo->exec("INSERT INTO test_inventory SELECT 42,8,ref,title,fk_warehouse,status,date_inventory,date_creation,date_validation,fk_user_creat FROM test_inventory WHERE rowid=1");
	refused(409, function () use ($api) { $api->inventory(null, 'KPS-1', 0, 1, 0); });
	$db->fail = true;
	refused(500, function () use ($api) { $api->inventories(null,null,null,null,0,1); });
	echo "PASS inventory read API\n";
}
