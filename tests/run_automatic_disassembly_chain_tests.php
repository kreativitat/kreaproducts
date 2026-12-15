<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Reuse the native lifecycle/recipe doubles and their existing regression suite.
// All four cost classes below are real module code; no ERP connection is loaded.
require __DIR__.'/run_price_cascade_chain_tests.php';

function setEventMessages($message, $errors = null, $style = '') {}
function getDolGlobalInt($name) { return (int) ($GLOBALS['conf']->global->$name ?? 0); }

class AutomaticDisassemblyDb extends FakeDb
{
    public $supplierPrice;
    public $allocationFailure = false;
    public $staleOutputSnapshot = false;
    public $bomHeaderQuantity = 1;
    public $bomOutputQuantity = 28;
    public $exactOutputUnitCost = null;

    public function DDLInfoTable($table) { return array(array('source_stock_value')); }
    public function escape($value) { return addslashes($value); }

    public function query($sql)
    {
        if (strpos($sql, 'SELECT stock_plan.fk_product_output, movement.price') === 0) {
            check(strpos($sql, 'stock_plan.entity=8') !== false && strpos($sql, 'stock_plan.fk_bom=16') !== false
                && strpos($sql, 'stock_plan.fk_facture_fourn=50') !== false,
                'stock exact-output valuation remains bound to company, BOM and invoice');
            return new CascadeRows($this->exactOutputUnitCost === null ? array()
                : array((object) array('fk_product_output' => 101, 'price' => $this->exactOutputUnitCost)));
        }
        if (strpos($sql, 'product_fournisseur_price WHERE rowid = 600') !== false) {
            check(strpos($sql, 'FOR UPDATE') !== false, 'purchase event uses the exact current locked supplier row');
            return new CascadeRows(array((object) $this->supplierPrice));
        }
        if (strpos($sql, 'FROM llx_product WHERE rowid = ') !== false) {
            preg_match('/rowid = ([0-9]+)/', $sql, $match);
            $id = (int) $match[1];
            if (!isset(Product::$rows[$id]) || !in_array(Product::$rows[$id]['entity'] ?? 1, array(1,8), true)) {
                return new CascadeRows(array());
            }
            $row = (object) array('rowid' => $id, 'entity' => Product::$rows[$id]['entity'] ?? 1,
                'cost_price' => Product::$rows[$id]['cost'], 'label' => 'Current label');
            if ($id === 101 && $this->staleOutputSnapshot && strpos($sql, 'FOR UPDATE') === false) {
                $row->label = 'Stale label';
            }
            return new CascadeRows(array($row));
        }
        if (strpos($sql, 'SELECT * FROM llx_product_extrafields WHERE fk_object = ') === 0) {
            return new CascadeRows(array((object) array('kreap_updatebuyprice' => 1)));
        }
        if (strpos($sql, 'SELECT pe.kreap_dismantle') === 0) {
            preg_match('/fk_object = ([0-9]+)/', $sql, $match);
            return new CascadeRows(array((object) array('kreap_dismantle' => (int) ((int) $match[1] === 100))));
        }
        if (strpos($sql, 'SELECT p.rowid FROM llx_product as p') === 0) {
            checkScope($sql, array('p.entity IN (1,8)'));
            preg_match('/p.rowid = ([0-9]+)/', $sql, $match);
            $id = (int) $match[1];
            return new CascadeRows(in_array(Product::$rows[$id]['entity'] ?? 1, array(1,8), true)
                ? array((object) array('rowid' => $id)) : array());
        }
        if (strpos($sql, 'SELECT rowid FROM llx_bom_bom') === 0) {
            checkScope($sql, array('bomtype = 1', 'status = 1', 'entity IN (0,1,8)'));
            return $this->allocationFailure ? false : new CascadeRows(array((object) array('rowid' => 16)));
        }
        if (strpos($sql, 'SELECT rowid, fk_product, qty, bomtype, status') === 0) {
            return new CascadeRows(array((object) array('fk_product' => 100, 'qty' => $this->bomHeaderQuantity, 'bomtype' => 1, 'status' => 1)));
        }
        if (strpos($sql, 'SELECT COALESCE(bl.fk_product, cb.fk_product)') === 0) {
            return new CascadeRows(array((object) array('fk_product' => 101, 'qty' => $this->bomOutputQuantity)));
        }
        return parent::query($sql);
    }

    // Model the enclosing native supplier-price transaction: trigger failure must
    // undo the new supplier row, source, outputs and recipe writes together.
    public function saveSupplierPrice($unitPrice, $event = 'PRODUCT_BUYPRICE_MODIFY')
    {
        global $trigger, $user, $langs, $conf;
        $beforeProducts = Product::$rows;
        $beforePrice = $this->supplierPrice;
        $this->supplierPrice['unitprice'] = $unitPrice;
        $object = (object) array('id' => 100, 'product_fourn_price_id' => 600, 'fourn_unitprice' => 999);
        $result = $trigger->runTrigger($event, $object, $user, $langs, $conf);
        if ($result < 0) {
            Product::$rows = $beforeProducts;
            $this->supplierPrice = $beforePrice;
        }
        return $result;
    }
}

// Invoice price-row sync is doubled solely to fire the native nested event.
// The real invoice aggregator, allocator and recipe cascade remain under test.
class KreaProductsSupplierPriceSyncService
{
    public function syncFromValidatedSupplierInvoice($invoice, $db, $user, $conf)
    {
        $db->supplierPrice['unitprice'] = 999; // Must never become the product cost.
        $event = (object) array('id' => 100, 'product_fourn_price_id' => 600);
        check($GLOBALS['trigger']->runTrigger('PRODUCT_BUYPRICE_MODIFY', $event, $user, $GLOBALS['langs'], $conf) === 1,
            'invoice price-row event is deferred until the final net cost exists');
        return 1;
    }
}

$buildAutomaticDisassembly = function () {
    global $db, $trigger, $conf, $user;
    $db = new AutomaticDisassemblyDb();
    $db->supplierPrice = array('rowid' => 600, 'fk_product' => 100, 'entity' => 8,
        'quantity' => 1, 'unitprice' => 13.92, 'charges' => 0, 'remise_percent' => 0,
        'remise' => 0, 'fk_supplier_price_expression' => null, 'multicurrency_code' => 'EUR', 'multicurrency_tx' => 1);
    Product::$rows = array(
        100 => array('cost' => 16.955, 'price' => 0.0, 'entity' => 1),
        101 => array('cost' => 0.60553571, 'price' => 0.0, 'entity' => 1),
        102 => array('cost' => 99.0, 'price' => 0.0, 'entity' => 8),
        103 => array('cost' => 1.0, 'price' => 0.0, 'entity' => 8),
    );
    Product::$updates = 0;
    Product::$priceUpdates = 0;
    Product::$failId = 0;
    $user->denied = array();
    $conf->entity = 8;
    $conf->currency = 'EUR';
    $conf->bom->enabled = 1;
    $conf->global->KREAPRODUCTS_AUTO_SYNCH_BUY_PRICE = 1;
    $conf->global->KREAPRODUCTS_AUTO_SYNC_SUPPLIER_PRICE_FROM_PURCHASE = 1;
    $conf->global->KREAPRODUCTS_AUTO_SYNC_SELL_PRICE_FROM_COST = 1;
    $db->link(102, 101, 2);
    $db->link(102, 103, 1);
    $trigger = new InterfaceKreaProductsTriggers($db);
};

$buildAutomaticDisassembly();
foreach (array(13.92, 28.0, 7.0) as $newPrice) {
    check($db->saveSupplierPrice($newPrice) === 1, 'native purchase-price change succeeds: '.$newPrice);
    check(abs(Product::$rows[100]['cost'] - $newPrice) < 0.00000001, 'saved purchase price updates the case automatically');
    check(abs(Product::$rows[101]['cost'] - $newPrice / 28) < 0.00000001, 'case cost automatically allocates to all 28 cans');
    check(abs(Product::$rows[102]['cost'] - (2 * $newPrice / 28 + 1)) < 0.00000001,
        'can cost automatically reaches dependent recipes');
}

Product::$rows[101]['cost'] = 9;
check($db->saveSupplierPrice(7) === 1 && Product::$rows[101]['cost'] == 0.25,
    'saving an unchanged purchase price repairs stale output costs');
check($db->saveSupplierPrice(14, 'PRODUCT_BUYPRICE_CREATE') === 1 && Product::$rows[101]['cost'] == 0.5,
    'a newly created native supplier-price row also updates disassembly costs');
check($db->saveSupplierPrice(0) === 1 && Product::$rows[101]['cost'] == 0 && Product::$rows[102]['cost'] == 1,
    'zero purchase price clears output costs and recalculates dependent recipes');

foreach (array('allocationFailure', 'outputFailure', 'recipeFailure', 'foreignOutput', 'staleOutputSnapshot') as $failure) {
    $buildAutomaticDisassembly();
    if ($failure === 'allocationFailure') { $db->allocationFailure = true; }
    if ($failure === 'outputFailure') { Product::$failId = 101; }
    if ($failure === 'recipeFailure') { Product::$failId = 102; }
    if ($failure === 'foreignOutput') { Product::$rows[101]['entity'] = 22; }
    if ($failure === 'staleOutputSnapshot') { $db->staleOutputSnapshot = true; }
    $beforeProducts = Product::$rows;
    $beforePrice = $db->supplierPrice;
    check($db->saveSupplierPrice(28) === -1 && Product::$rows === $beforeProducts && $db->supplierPrice === $beforePrice,
        $failure.' rejects and rolls back the complete enclosing purchase-price operation');
}

$buildAutomaticDisassembly();
$invoice = (object) array('id' => 50, 'entity' => 8, 'type' => 0, 'lines' => array(
    (object) array('fk_product' => 100, 'qty' => 1, 'total_ht' => 12.528),
    (object) array('fk_product' => 100, 'qty' => 3, 'total_ht' => 37.584),
));
check($trigger->runTrigger('BILL_SUPPLIER_VALIDATE', $invoice, $user, $langs, $conf) === 1,
    'supplier invoice validation completes the automatic chain');
check(abs(Product::$rows[100]['cost'] - 12.528) < 0.00000001
    && abs(Product::$rows[101]['cost'] - 12.528 / 28) < 0.00000001,
    'weighted discounted invoice cost remains authoritative over transient supplier-row prices');
check(abs(Product::$rows[102]['price'] - Product::$rows[102]['cost'] * 1.5) < 0.00000001
    && abs(Product::$rows[101]['price'] - Product::$rows[101]['cost'] * 1.5) < 0.00000001,
    'deferred selling-price synchronization includes outputs and dependent recipes');
Product::$rows[101]['cost'] = 9;
check($trigger->runTrigger('BILL_SUPPLIER_VALIDATE', $invoice, $user, $langs, $conf) === 1
    && abs(Product::$rows[101]['cost'] - 12.528 / 28) < 0.00000001,
    'unchanged net invoice cost still repairs stale disassembly outputs');

$buildAutomaticDisassembly();
$conf->global->KREAPRODUCTS_AUTO_SYNCH_BUY_PRICE = 0;
$before = Product::$rows;
check($db->saveSupplierPrice(28) === 1 && Product::$rows === $before,
    'disabled automatic cost policy leaves source and disassembly costs untouched');

$buildAutomaticDisassembly();
$source = new Product($db);
$source->fetch(100);
ProductUpdater::prepareProductCostUpdate($source);
$source->cost_price = 28;
check($source->update(100, $user) === 1 && Product::$rows[101]['cost'] == 1 && Product::$rows[102]['cost'] == 3,
    'native product cost changes also recalculate disassembly outputs automatically');

// Native BOM header quantity denotes source units consumed, not package count.
foreach (array(
    array(2.04, 6, 28.64, 9.7376),
    array(7.5, 7.5, 25.896, 25.896),
    array(0.72, 6, 10.0, 1.2),
    array(1.0, 28, 13.92, 0.4971428571428571),
) as $quantityCase) {
    $buildAutomaticDisassembly();
    list($db->bomHeaderQuantity, $db->bomOutputQuantity, $sourceCost, $expectedUnitCost) = $quantityCase;
    check($db->saveSupplierPrice($sourceCost) === 1, 'native purchase cost supports BOM source quantity '.$db->bomHeaderQuantity);
    check(abs(Product::$rows[101]['cost'] - $expectedUnitCost) < 0.00000001,
        'output unit cost values '.$db->bomHeaderQuantity.' source units for '.$db->bomOutputQuantity.' output units');
    check(abs(Product::$rows[102]['cost'] - (2 * $expectedUnitCost + 1)) < 0.00000001,
        'header-normalized output cost propagates to consuming recipes');
}
foreach (array(0, -1, INF, NAN) as $invalidHeaderQuantity) {
    $buildAutomaticDisassembly();
    $db->bomHeaderQuantity = $invalidHeaderQuantity;
    $beforeProducts = Product::$rows;
    $beforePrice = $db->supplierPrice;
    check($db->saveSupplierPrice(28) === -1 && Product::$rows === $beforeProducts && $db->supplierPrice === $beforePrice,
        'invalid BOM source quantity rejects and rolls back source, output and recipe costs');
}
// The shared stock-execution helper keeps its explicit default package factor.
$buildAutomaticDisassembly();
$stockCostHelper = new ReflectionMethod('ProductDismantleController', 'updateProducedCostPrices');
$stockCostHelper->setAccessible(true);
$stockController = new ProductDismantleController($db);
$stockBom = array('qty' => 2.04, 'lines' => array((object) array('fk_product' => 101, 'qty' => 6)));
check($stockCostHelper->invoke($stockController, $stockBom, 28.64, $user, 16, 0, '') === true
    && abs(Product::$rows[101]['cost'] - 28.64 / 6) < 0.00000001,
    'existing stock-execution helper default keeps its per-package valuation');
$db->exactOutputUnitCost = 8.12345678;
$conf->dolizsynch = (object) array('enabled' => 1);
check($stockCostHelper->invoke($stockController, $stockBom, 28.64, $user, 16, 50, 'invoice_supplier') === true
    && abs(Product::$rows[101]['cost'] - 8.12345678) < 0.00000001,
    'audited exact stock cost retains authority over the shared helper package formula');
