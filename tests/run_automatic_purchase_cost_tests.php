<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Execute the real service against isolated lifecycle doubles; no ERP bootstrap.
const MAIN_DB_PREFIX = 'llx_';
function price2num($value, $mode = '') { return round((float) $value, 8); }
function getEntity($element) { return $GLOBALS['entityScopes'][$element] ?? '1,7'; }
function dol_syslog($message, $level = 0) {}
function setEventMessages($message, $details, $type) { $GLOBALS['warnings'][] = array($message, $type); }
function check($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
    echo 'PASS '.$message.PHP_EOL;
}
class User { public $id = 9; }
class Conf
{
    public $entity = 7;
    public $currency = 'EUR';
    public $global;
    public function __construct() { $this->global = (object) array('KREAPRODUCTS_AUTO_SYNCH_BUY_PRICE' => 1); }
}
class ExtraFields { public function __construct($db) {} }
class ProductUpdater
{
    public static function prepareProductCostUpdate($product) { $product->oldcopy = clone $product; }
}
class Product
{
    private $db;
    public $id;
    public $entity;
    public $cost_price;
    public $oldcopy;
    public $array_options = array();
    public $context = array('unrelated' => 'preserve');
    public $error = 'Injected native update error';
    public function __construct($db) { $this->db = $db; }
    public function fetch($id)
    {
        $this->id = $id;
        $this->entity = $this->db->product['entity'];
        $this->cost_price = $this->db->product['cost_price'];
        $this->db->fetches++;
        return $this->db->fetchFails ? -1 : 1;
    }
    public function fetch_optionals($id, $extrafields)
    {
        $this->array_options = $this->db->flags;
        return $this->db->optionalsFail ? -1 : 1;
    }
    public function update($id, $user)
    {
        $this->db->writes[] = array('id' => $id, 'cost' => $this->cost_price,
            'old' => $this->oldcopy->cost_price, 'context' => $this->context, 'user' => $user->id);
        if ($this->db->updateFails) { return -1; }
        $this->db->product['cost_price'] = $this->db->corruptReadback ? 123 : $this->cost_price;
        return 1;
    }
}
class PurchaseCostDb
{
    public $price;
    public $product = array('rowid' => 7605, 'entity' => 1, 'cost_price' => 16.955, 'label' => 'Current label', 'tms' => '2026-12-15 12:00:00');
    public $snapshotProduct = null;
    public $related = array('product_extrafields' => array(), 'product_perentity' => array(), 'product_lang' => array());
    public $snapshotRelated = array();
    public $fetches = 0;
    public $flags = array('options_kreap_updatebuyprice' => 1);
    public $queries = array();
    public $writes = array();
    public $fetchFails = false;
    public $optionalsFail = false;
    public $updateFails = false;
    public $corruptReadback = false;
    public $queryFails = false;
    public function __construct()
    {
        $this->price = array('rowid' => 612, 'fk_product' => 7605, 'entity' => 7,
            'quantity' => 1, 'unitprice' => '13.92', 'charges' => null, 'remise' => 0,
            'remise_percent' => 0, 'fk_supplier_price_expression' => null,
            'multicurrency_code' => 'EUR', 'multicurrency_tx' => 1);
    }
    public function query($sql)
    {
        $this->queries[] = $sql;
        if ($this->queryFails) { return false; }
        if (strpos($sql, 'llx_product_fournisseur_price') !== false) {
            check((bool) preg_match('/WHERE rowid = 612 AND fk_product = 7605 AND entity IN \([0-9,]+\) FOR UPDATE\z/', $sql),
                'only the exact bound supplier row is read with product and native supplier-price company scope');
            return new ArrayObject($this->price ? array((object) $this->price) : array());
        }
        if (strpos($sql, 'llx_product WHERE rowid = 7605') !== false) {
            if (strpos($sql, 'entity IN (1,7)') !== false && !in_array($this->product['entity'], array(1,7), true)) {
                return new ArrayObject();
            }
            $row = strpos($sql, 'FOR UPDATE') === false && $this->snapshotProduct !== null ? $this->snapshotProduct : $this->product;
            return new ArrayObject(array((object) $row));
        }
        foreach ($this->related as $table => $rows) {
            if (strpos($sql, 'llx_'.$table.' WHERE ') !== false) {
                check(strpos($sql, $table === 'product_extrafields' ? 'fk_object = 7605' : 'fk_product = 7605') !== false,
                    'related snapshot check is scoped to the product');
                if (strpos($sql, 'FOR UPDATE') === false && isset($this->snapshotRelated[$table])) {
                    $rows = $this->snapshotRelated[$table];
                }
                return new ArrayObject(array_map(function ($row) { return (object) $row; }, $rows));
            }
        }
        throw new RuntimeException('Unexpected query: '.$sql);
    }
    public function fetch_object($result)
    {
        $rows = $result->getArrayCopy();
        $row = array_shift($rows);
        $result->exchangeArray($rows);
        return $row;
    }
    public function free($result) {}
    public function lasterror() { return 'Injected read failure'; }
}
$langs = new class {
    public function load($file) {}
    public function trans($key, ...$args) { return $key.' '.implode(' ', $args); }
};
require_once (getenv('KREAPRODUCTS_TEST_ROOT') ?: __DIR__.'/..').'/class/KreaProductsAutomaticPurchaseCostService.class.php';

function runSync($db, $conf = null, $object = null)
{
    $conf = $conf ?: new Conf();
    $object = $object ?: (object) array('id' => 7605, 'product_fourn_price_id' => 612,
        'fourn_unitprice' => 0.10, 'cost_price' => 99, 'fourn_qty' => 28);
    return (new KreaProductsAutomaticPurchaseCostService($db))->syncFromSupplierPrice($object, new User(), $conf);
}
function rejects($db, $message)
{
    try { runSync($db); } catch (RuntimeException $error) {
        check(true, $message.' fails visibly: '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected failure: '.$message);
}

$db = new PurchaseCostDb();
check(runSync($db) === 7605 && $db->product['cost_price'] === 13.92, 'persisted exact-row HT cost replaces stale case cost');
check(round($db->product['cost_price'] / 28, 8) === 0.49714286, 'case cost is the correct base for 28 cans');
check($db->writes[0]['old'] === 16.955 && $db->writes[0]['context']['skip_kreawoo_realtime_sync'] === true
    && $db->writes[0]['context']['unrelated'] === 'preserve', 'native lifecycle has current oldcopy and preserves context');
check($db->product['entity'] === 1, 'visible shared catalogue product retains its owner');

$db = new PurchaseCostDb();
$db->price['entity'] = 1;
$db->product['entity'] = 7;
$entityScopes = array('productsupplierprice' => '1,7', 'productprice' => '7');
check(runSync($db) === 7605 && $db->product['cost_price'] === 13.92 && $db->price['entity'] === 1,
    'visible shared supplier-price owner differs from active company without changing row ownership');
check(strpos($db->queries[0], 'entity IN (1,7)') !== false,
    'native supplier-price sharing is used independently of selling-price sharing');
$db = new PurchaseCostDb();
$db->price['entity'] = 1;
$entityScopes = array('productsupplierprice' => '7', 'productprice' => '1,7');
rejects($db, 'supplier price invisible despite selling-price and product visibility');
check($db->writes === array() && $db->fetches === 0 && strpos($db->queries[0], 'entity IN (7)') !== false,
    'locked row company is independently rechecked before native product loading');
$entityScopes = array();
foreach (array('', ' ', '1,,7', '1,invalid', '0', '-1', '1 OR 1=1', '1,99999999999999999999999999') as $invalidScope) {
    $db = new PurchaseCostDb();
    $entityScopes = array('productsupplierprice' => $invalidScope);
    rejects($db, 'empty or invalid supplier-price sharing');
    check($db->queries === array() && $db->writes === array(), 'invalid sharing cannot enter a database query or mutation');
}
$entityScopes = array();

$db = new PurchaseCostDb();
$caller = (object) array('id' => 7605, 'product_fourn_price_id' => 612, 'cost_price' => 99);
check(runSync($db, null, $caller) === 7605 && $caller->cost_price === 13.92,
    'native purchase-price caller immediately displays the verified updated cost');
$caller->cost_price = 99;
check(runSync($db, null, $caller) === 7605 && $caller->cost_price === 13.92,
    'unchanged saved cost also refreshes the native caller display');

$db = new PurchaseCostDb();
$db->product['cost_price'] = 13.92;
check(runSync($db) === 7605 && $db->writes === array(), 'unchanged source cost still returns product to heal stale disassembly outputs');
$db = new PurchaseCostDb();
$conf = new Conf();
$conf->global->KREAPRODUCTS_AUTO_SYNCH_BUY_PRICE = 0;
check(runSync($db, $conf) === 0 && $db->queries === array(), 'global disabled policy prevents all reads and writes');
$db = new PurchaseCostDb();
$db->flags = array();
check(runSync($db) === 0 && $db->writes === array(), 'disabled per-product policy preserves explicit cost');
$db->flags = array('options_kreap_syncprice' => 1);
check(runSync($db) === 7605 && $db->product['cost_price'] === 13.92, 'legacy per-product policy remains supported');
$db = new PurchaseCostDb();
check(runSync($db, null, (object) array('id' => 7605)) === 0 && $db->queries === array(), 'missing bound supplier-price identity is not guessed');

$db = new PurchaseCostDb();
$db->price['remise_percent'] = 10;
check(runSync($db) === 7605 && $db->product['cost_price'] === 12.528, 'saved percentage discount produces net HT unit cost');
$db = new PurchaseCostDb();
$db->price['quantity'] = 28;
$db->price['unitprice'] = 0.49714286;
check(runSync($db) === 7605 && $db->product['cost_price'] === 0.49714286, 'persisted per-unit price is not divided by supplier quantity again');
foreach (array(array('unitprice' => 0), array('remise_percent' => 100)) as $values) {
    $db = new PurchaseCostDb();
    $db->price = array_merge($db->price, $values);
    check(runSync($db) === 7605 && $db->product['cost_price'] === 0.0, 'zero net cost is saved and propagated');
}
foreach (array('dynamic' => array('fk_supplier_price_expression' => 3), 'charges' => array('charges' => 0.20),
    'absolute discount' => array('remise' => 1), 'foreign currency' => array('multicurrency_code' => 'USD'),
    'exchange rate' => array('multicurrency_tx' => 1.1)) as $label => $values) {
    $db = new PurchaseCostDb();
    $db->price = array_merge($db->price, $values);
    $warnings = array();
    check(runSync($db) === 0 && $db->writes === array() && count($warnings) === 1
        && $warnings[0][1] === 'warnings', $label.' is skipped with visible manual-review warning');
}
foreach (array('different product sharing SKU' => array('fk_product' => 3655), 'foreign price entity' => array('entity' => 9),
    'nonpositive price owner' => array('entity' => 0),
    'invalid quantity' => array('quantity' => 0), 'negative price' => array('unitprice' => -1),
    'invalid price' => array('unitprice' => 'oops'), 'nonfinite price' => array('unitprice' => '1e999'),
    'excess discount' => array('remise_percent' => 101), 'negative discount' => array('remise_percent' => -1)) as $label => $values) {
    $db = new PurchaseCostDb();
    $db->price = array_merge($db->price, $values);
    rejects($db, $label);
    check($db->writes === array(), $label.' cannot alter any product');
}
$db = new PurchaseCostDb();
$db->price = null;
rejects($db, 'missing saved supplier row');
$db = new PurchaseCostDb();
$db->product['entity'] = 9;
rejects($db, 'out-of-scope product');
check($db->writes === array(), 'out-of-scope product cannot be written');
foreach (array('queryFails', 'fetchFails', 'optionalsFail', 'updateFails', 'corruptReadback') as $failure) {
    $db = new PurchaseCostDb();
    $db->$failure = true;
    rejects($db, $failure);
}

$db = new PurchaseCostDb();
$db->snapshotProduct = array_merge($db->product, array('label' => 'Stale label'));
rejects($db, 'stale product label with an unchanged second-resolution timestamp');
check($db->writes === array() && $db->fetches === 0 && $db->product['label'] === 'Current label',
    'full-row snapshot disagreement fails before native fetch or a concurrent label can be overwritten');
$db = new PurchaseCostDb();
$db->snapshotProduct = array_merge($db->product, array('cost_price' => 999));
rejects($db, 'stale product cost snapshot');
check($db->writes === array() && $db->fetches === 0, 'stale cost does not hydrate a partially stale native object');
foreach (array('product_extrafields', 'product_perentity', 'product_lang') as $table) {
    $db = new PurchaseCostDb();
    $conf = new Conf();
    $conf->global->MAIN_PRODUCT_PERENTITY_SHARED = 1;
    $conf->global->MAIN_MULTILANGS = 1;
    $db->related[$table] = array(array('rowid' => 1, 'value' => 'Current value', 'tms' => '2026-12-15 12:00:00'));
    $db->snapshotRelated[$table] = array(array('rowid' => 1, 'value' => 'Stale value', 'tms' => '2026-12-15 12:00:00'));
    try { runSync($db, $conf); throw new LogicException('Expected stale related-row failure'); }
    catch (RuntimeException $error) { check(strpos($error->getMessage(), 'changed during this transaction') !== false, $table.' stale snapshot rejected'); }
    check($db->writes === array() && $db->fetches === 0, $table.' mismatch fails before native fetch and related-row writes');
}
foreach (array('inserted' => false, 'deleted' => true) as $change => $snapshotHasRow) {
    $db = new PurchaseCostDb();
    $row = array(array('rowid' => 1, 'value' => 'Changed optional value'));
    $db->related['product_extrafields'] = $snapshotHasRow ? array() : $row;
    $db->snapshotRelated['product_extrafields'] = $snapshotHasRow ? $row : array();
    rejects($db, 'concurrently '.$change.' extrafield row');
    check($db->writes === array() && $db->fetches === 0, $change.' related row cannot be recreated or removed from a stale snapshot');
}
$db = new PurchaseCostDb();
$conf = new Conf();
$conf->global->MAIN_PRODUCT_PERENTITY_SHARED = 1;
$conf->global->MAIN_MULTILANGS = 1;
$db->related['product_lang'] = array(array('rowid' => 1, 'label' => 'English'), array('rowid' => 2, 'label' => 'Portuguese'));
$db->snapshotRelated['product_lang'] = array_reverse($db->related['product_lang']);
check(runSync($db, $conf) === 7605 && count($db->writes) === 1, 'equivalent current row sets in different database order permit native update');
