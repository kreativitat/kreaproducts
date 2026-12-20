<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Luracast\Restler {
	class RestException extends \RuntimeException {
		public function __construct($code, $message = '') { parent::__construct($message, $code); }
	}
}

namespace {
	use Luracast\Restler\RestException;
	require_once __DIR__.'/../class/KreaProductsStockMovementReadService.class.php';
	define('MAIN_DB_PREFIX', 'test_');
	date_default_timezone_set('UTC');

	function getEntity($module) { return $GLOBALS['scopes'][$module]; }
	function isModEnabled($module) { return in_array($module, array('stock', 'kreaproducts', 'product'), true); }
	function getDolGlobalString($name, $default = '') {
		if ($name === 'MAIN_USE_ADVANCED_PERMS') { return $GLOBALS['advanced']; }
		return $name === 'KREAPRODUCTS_BUSINESS_TIMEZONE' ? 'Europe/Lisbon' : $default;
	}
	function dol_strlen($text) { return strlen($text); }

	class MovementActor {
		public $id = 15;
		public $socid = 0;
		public $admin = 0;
		public $denied = '';
		public function hasRight(...$keys) {
			$right = implode('.', $keys);
			return $this->denied !== $right && in_array($right, array('stock.lire', 'product.lire',
				'kreaproducts.stockmobile.read', 'product.product_advance.read_supplier_prices', 'user.user.lire'), true);
		}
	}

	class MovementDB {
		public $type = 'sqlite';
		public $fail = false;
		private $pdo;
		public function __construct() {
			$this->pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
			$this->pdo->exec(<<<'SQL'
CREATE TABLE test_user (rowid INTEGER, entity, login);
INSERT INTO test_user VALUES (4,0,'author'),(5,9,'hidden');
CREATE TABLE test_entrepot (rowid INTEGER, entity, ref);
INSERT INTO test_entrepot VALUES (12,8,'Central'),(13,8,'Armaz&eacute;m'),(14,9,'Shared'),(15,7,'Hidden');
CREATE TABLE test_product (rowid INTEGER, entity, ref, label, fk_product_type);
INSERT INTO test_product VALUES (21,1,'P','Shared',0),(22,7,'X','Hidden',0),(23,8,'L&amp;1','P&#227;o',0);
CREATE TABLE test_stock_mouvement (
 rowid INTEGER, fk_entrepot, fk_product, datem, value, price, type_mouvement, fk_user_author,
 label, inventorycode, origintype, fk_origin, batch, tms DEFAULT '2026-04-04 12:00:00'
);
INSERT INTO test_stock_mouvement
 (rowid,fk_entrepot,fk_product,datem,value,price,type_mouvement,fk_user_author,label,inventorycode,origintype,fk_origin,batch)
VALUES
 (1,12,21,'2026-03-28 23:59:59',2,3,3,4,'Order',NULL,'order_supplier',10,NULL),
 (2,12,21,'2026-03-29 00:00:00',-1,0,1,4,'Qb waste 10%_!\bin','QB',NULL,NULL,NULL),
 (3,12,23,'2026-03-29 00:00:00',4,0,0,5,'From CENTRAL','qb','',NULL,NULL),
 (4,13,23,'2026-03-29 12:00:00',-2,0,2,4,'Venda &quot;A&quot; &amp; B','QB-2','facture',40,NULL),
 (5,12,21,'2026-03-29 22:59:59',0.125,12.75,3,4,'Supplier''s delivery','A-15','invoice_supplier',50,'LOT'),
 (6,13,21,'2026-03-29 23:00:00',0,0,2,NULL,'Invent&aacute;rio','INV','inventory',60,NULL),
 (7,12,21,'2026-03-30 00:00:00',-3,0,2,4,'Consumption',NULL,'mo',70,NULL),
 (8,13,NULL,'2026-03-30 00:00:00',1,NULL,3,NULL,NULL,NULL,'reception',80,NULL),
 (9,14,21,'2026-03-30 00:00:00',-1,0,1,4,'QB','QB','',NULL,NULL),
 (10,15,21,'2026-03-30 00:00:00',-1,0,1,4,'QB','QB',NULL,NULL,NULL),
 (11,12,22,'2026-03-30 00:00:00',-1,0,1,4,'QB','QB',NULL,NULL,NULL),
 (12,12,99,'2026-03-30 00:00:00',-1,0,1,4,'QB','QB',NULL,NULL,NULL),
 (13,14,21,'2026-03-30 00:00:00',1,0,3,4,'Reversal',NULL,'kreaproducts_inventory_reversal',90,NULL);
PRAGMA query_only = ON;
SQL
			);
		}
		public function query($sql) {
			check(strpos($sql, 'SELECT ') === 0, 'Only SELECT is allowed');
			return $this->fail ? false : $this->pdo->query($sql);
		}
		public function free($result) { $result->closeCursor(); }
		public function plimit($limit, $offset = 0) { return ' LIMIT '.$limit.' OFFSET '.$offset; }
		public function fetch_object($result) { return $result->fetchObject(); }
		public function escape($text) { return str_replace("'", "''", $text); }
		public function idate($stamp) { return gmdate('Y-m-d H:i:s', $stamp); }
		public function jdate($date) { return strtotime($date); }
	}

	function service($denied = '', $entity = 8, $socid = 0) {
		$user = new MovementActor();
		$user->denied = $denied;
		$user->socid = $socid;
		$conf = (object) array('entity' => $entity, 'currency' => 'EUR');
		return new KreaProductsStockMovementReadService($GLOBALS['db'], $user, $conf);
	}
	function check($ok, $what) {
		if (!$ok) { throw new RuntimeException($what); }
	}
	function refused($codes, $fn) {
		try {
			$fn();
		} catch (RestException $e) {
			check(in_array($e->getCode(), (array) $codes, true), 'Unexpected refusal '.$e->getCode());
			return;
		}
		throw new RuntimeException('Expected refusal '.implode('/', (array) $codes));
	}
	function matching($api, $filters, $ids) {
		$result = $api->movements($filters);
		check(array_column($result['items'], 'id') === $ids && $result['total'] === count($ids)
			&& $result['has_more'] === false, 'Incorrect movements for '.json_encode($filters));
		return $result['items'];
	}

	$db = new MovementDB();
	$advanced = '1';
	$scopes = array('product' => '1,8', 'stock' => '8,9', 'user' => '0,8');
	foreach (array('stock.lire', 'product.lire', 'kreaproducts.stockmobile.read') as $right) {
		refused(403, function () use ($right) { service($right)->movements(array()); });
	}
	refused(403, function () { service('', 8, 5)->movements(array()); });
	$api = service();
	$all = $api->movements(array());
	check($all['entity_id'] === 8 && $all['limit'] === 50 && $all['page'] === 0 && $all['total'] === 8
		&& !$all['has_more'] && array_column($all['items'], 'id') === array(8,7,6,5,4,3,2,1), 'Defaults, ownership and tie order');
	check($all['items'][0]['product_id'] === null && $all['items'][0]['product_ref'] === null, 'Legacy null product');
	check($all['items'][0]['label'] === null && $all['items'][0]['product_label'] === null, 'Preserve null labels');
	$inventory = matching($api, array('label_contains' => 'Invent&aacute;rio'), array(6))[0];
	check($inventory['label'] === 'Inventário', 'Decode after literal matching');
	$other = matching(service('', 9), array('limit' => 100), array(13,9));
	check($other[0]['entity_id'] === 9 && $other[0]['origin_type'] === 'kreaproducts_inventory_reversal', 'Preserve non-filter origins');
	matching(service('', 7), array(), array());
	foreach (array(14, 15, 99) as $warehouse) {
		refused(array(403,404), function () use ($api, $warehouse) { $api->movements(array('warehouse_id' => $warehouse)); });
	}
	matching($api, array('warehouse_id' => '13'), array(8,6,4));
	matching($api, array('product_id' => 23), array(4,3));
	matching($api, array('direction' => 'in'), array(8,5,3,1));
	matching($api, array('direction' => 'out'), array(7,4,2));
	foreach (array(array(3), array(2), array(7,6,4), array(8,5,1)) as $type => $ids) {
		matching($api, array('movement_type' => (string) $type), $ids);
	}
	foreach (array('order_supplier' => 1, 'facture' => 4, 'inventory' => 6, 'mo' => 7, 'reception' => 8) as $origin => $id) {
		matching($api, array('origin_type' => $origin), array($id));
	}
	$supplier = array('origin_type' => 'invoice_supplier');
	$entry = matching($api, $supplier, array(5))[0];
	$expected = array(
		'id' => 5, 'entity_id' => 8, 'warehouse_id' => 12, 'warehouse_ref' => 'Central', 'warehouse_label' => 'Central',
		'product_id' => 21, 'product_ref' => 'P', 'product_label' => 'Shared', 'qty' => '0.125', 'price' => '12.75',
		'movement_type' => 3, 'moved_at' => '2026-03-29T23:59:59+01:00', 'created_at' => null,
		'label' => "Supplier's delivery", 'inventory_code' => 'A-15', 'origin_type' => 'invoice_supplier',
		'origin_id' => 50, 'batch' => 'LOT', 'author' => array('id' => 4, 'login' => 'author'),
	);
	$projected = $entry;
	ksort($projected);
	ksort($expected);
	check($projected === $expected, 'Supplier projection');
	$manual = matching($api, array('origin_type' => 'manual'), array(3,2));
	check($manual[0]['author'] === null && $manual[0]['origin_type'] === '' && $manual[1]['origin_type'] === null
		&& $manual[1]['origin_id'] === null, 'Hidden author and raw manual origins');
	matching($api, array('inventory_code' => 'QB'), array(2));
	matching($api, array('label_contains' => 'qb', 'origin_type' => 'manual', 'direction' => 'out'), array(2));
	matching($api, array('label_contains' => 'central'), array(3));
	foreach (array('%', '_', '!', '\\', '10%_!\\bin') as $literal) {
		matching($api, array('label_contains' => $literal), array(2));
	}
	matching($api, array('label_contains' => "supplier's"), array(5));

	// Lisbon switched to summer time on this 23-hour local day.
	$day = array('date_from' => '2026-03-29', 'date_to' => '2026-03-29');
	matching($api, $day, array(5,4,3,2));
	matching($api, array('date_to' => '2026-03-28'), array(1));
	matching($api, array('date_from' => '2026-03-30'), array(8,7,6));
	foreach (array(array(5,4,3), array(2), array()) as $page => $ids) {
		$result = $api->movements($day + array('page' => (string) $page, 'limit' => '3'));
		check($result['page'] === $page && $result['limit'] === 3 && $result['total'] === 4
			&& $result['has_more'] === ($page === 0) && array_column($result['items'], 'id') === $ids, 'Filtered pagination');
	}

	$priceRight = 'product.product_advance.read_supplier_prices';
	$redacted = $entry;
	$redacted['price'] = null;
	check(service($priceRight)->movements($supplier)['items'] === array($redacted), 'Price visibility');
	$redacted = $entry;
	$redacted['author'] = null;
	check(service('user.user.lire')->movements($supplier)['items'] === array($redacted), 'Author visibility');
	$advanced = '0';
	check(service($priceRight)->movements($supplier)['items'] === array($entry), 'Basic product read');

	foreach (array(
		array('entity_id' => 9), array('unknown' => 'x'), array('warehouse_id' => 0), array('product_id' => -1),
		array('product_id' => true), array('product_id' => '1.5'), array('movement_type' => 4), array('movement_type' => false),
		array('direction' => 'any'), array('origin_type' => 'supplier'), array('inventory_code' => ''), array('label_contains' => array()),
		array('product_id' => null), array('inventory_code' => null), array('label_contains' => '  '),
		array('inventory_code' => "Q\x00B"), array('label_contains' => "new\nline"),
		array('inventory_code' => str_repeat('Q', 129)), array('label_contains' => str_repeat('a', 256)),
		array('date_from' => '2026-02-29'), array('date_to' => '2026-1-01'), array('date_from' => '2026-01-02', 'date_to' => '2026-01-01'),
		array('page' => -1), array('limit' => 0), array('limit' => 101),
	) as $filters) {
		refused(400, function () use ($api, $filters) { $api->movements($filters); });
	}
	// Load the real route with the same dependency stubs as the other API suites.
	class DolibarrApi {}
	class DolibarrApiAccess { public static $user; }
	function dol_include_once($path) { require_once __DIR__.'/..'.substr($path, strlen('/kreaproducts')); }
	$source = file_get_contents(__DIR__.'/../class/api_kreaproducts.class.php');
	$start = strpos($source, "\nclass KreaProductsApi extends DolibarrApi");
	check($start !== false, 'API class boundary');
	eval(substr($source, $start));
	$conf = (object) array('entity' => 8, 'currency' => 'EUR');
	DolibarrApiAccess::$user = new MovementActor();
	$route = new KreaProductsApi();
	$method = new ReflectionMethod($route, 'getStockMovements');
	check(strpos($method->getDocComment(), '@url GET stock-movements') !== false, 'GET route');
	$_GET = array('date_from' => '2026-03-29', 'date_to' => '2026-03-29', 'warehouse_id' => '13', 'product_id' => '23');
	$filtered = $route->getStockMovements();
	check($filtered['total'] === 1 && array_column($filtered['items'], 'id') === array(4), 'Combined movement filters');
	$row = $filtered['items'][0];
	check($row['label'] === 'Venda "A" & B' && $row['product_label'] === 'Pão'
		&& $row['warehouse_label'] === 'Armazém', 'Decode movement, product and warehouse labels');
	check($row['warehouse_ref'] === 'Armaz&eacute;m' && $row['product_ref'] === 'L&amp;1', 'Keep raw references');
	$_GET = array('movement_type' => '0', 'limit' => '1');
	check($route->getStockMovements()['items'] === array($manual[0]), 'Native company and literal zero reach the service');
	foreach (array(array('entity_id' => '9'), array('limit' => '01'), array('warehouse_id' => array('12'))) as $query) {
		$_GET = $query;
		refused(400, function () use ($route) { $route->getStockMovements(); });
	}
	$_GET = array();
	DolibarrApiAccess::$user->denied = 'stock.lire';
	refused(403, function () use ($route) { $route->getStockMovements(); });

	$db->fail = true;
	refused(500, function () use ($api) { $api->movements(array()); });
	echo "PASS stock movement read API\n";
}
