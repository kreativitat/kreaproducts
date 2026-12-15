<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Explicit opt-in integration runner for the project's isolated synthetic ERP.
// Usage: php automatic_purchase_cost.php /path/to/temporary/custom-root
// It refuses production, uses native objects, and rolls back every fixture.
require '/var/www/html/master.inc.php';
if (getDolGlobalString('LOCAL_SYNTHETIC_TEST') !== '1'
    || getDolGlobalString('MAIN_DISABLE_ALL_MAILS') !== '1'
    || $dolibarr_main_db_name !== 'dolibarr_synthetic'
    || PHP_SAPI !== 'cli') {
    throw new RuntimeException('This runner requires the isolated synthetic test ERP');
}
$testRoot = realpath($argv[1] ?? '');
if (!$testRoot || strpos($testRoot, '/tmp/') !== 0
    || !is_file($testRoot.'/kreaproducts/class/KreaProductsAutomaticPurchaseCostService.class.php')) {
    throw new RuntimeException('Supply the temporary synthetic module root');
}
$conf->file->dol_document_root = array('main' => DOL_DOCUMENT_ROOT, 'synthetic' => $testRoot);
$conf->modules_parts['triggers'] = array('/kreaproducts/core/triggers');
$conf->global->KREAPRODUCTS_AUTO_SYNCH_BUY_PRICE = 1;
$conf->global->KREAPRODUCTS_AUTO_SYNC_SELL_PRICE_FROM_COST = 0;
$conf->global->KREAPRODUCTS_DISMANTLE_BOMTYPE = 1;
$conf->global->KREAPRODUCTS_STOCK_MOVEMENT_DATA = 0;
$conf->global->KREAPRODUCTS_DEBUG_LOG = 0;
$conf->entity = 1;
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.class.php';
require_once DOL_DOCUMENT_ROOT.'/bom/class/bom.class.php';

function nativeCheck($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
    echo 'PASS '.$message.PHP_EOL;
}
function nativeCountProducts()
{
    global $db;
    $r = $db->query('SELECT COUNT(*) AS n FROM '.MAIN_DB_PREFIX.'product');
    if (!$r) { throw new RuntimeException($db->lasterror()); }
    return (int) $db->fetch_object($r)->n;
}
function nativeCost($id)
{
    global $db;
    $p = new Product($db);
    nativeCheck($p->fetch($id) > 0, 'native product readback');
    return (float) $p->cost_price;
}
$user = new User($db);
nativeCheck($user->fetch('', 'testadmin') > 0 && $user->admin, 'synthetic administrator loaded');
$user->getrights();
$beforeCount = nativeCountProducts();
$db->begin();
try {
    $ids = array();
    foreach (array('CASE' => 16.955, 'CAN' => 0.60553571, 'RECIPE' => 99) as $name => $cost) {
        $p = new Product($db);
        $p->ref = 'AUTOCOST-SYNTHETIC-'.$name;
        $p->label = 'Synthetic automatic cost '.$name;
        $p->type = 0;
        $p->status = 1;
        $p->status_buy = 1;
        $p->entity = 1;
        $p->cost_price = $cost;
        $p->array_options = array('options_kreap_updatebuyprice' => 1, 'options_kreap_dismantle' => (int) ($name === 'CASE'));
        nativeCheck($p->create($user, 1) > 0, 'native synthetic '.$name.' created');
        $ids[$name] = $p->id;
    }
    $recipe = new Product($db);
    nativeCheck($recipe->fetch($ids['RECIPE']) > 0, 'recipe fetched');
    nativeCheck($recipe->add_sousproduit($ids['RECIPE'], $ids['CAN'], 2, 1, 1) > 0, 'native recipe linked');
    $bom = new BOM($db);
    $bom->ref = 'AUTOCOST-SYNTHETIC-BOM';
    $bom->label = 'Synthetic automatic disassembly';
    $bom->entity = 1;
    $bom->fk_product = $ids['CASE'];
    $bom->bomtype = 1;
    $bom->qty = 1;
    $bom->status = 0;
    nativeCheck($bom->create($user, 1) > 0, 'native synthetic disassembly BOM created');
    nativeCheck($bom->addLine($ids['CAN'], 28) > 0, 'native 28-can output created');
    nativeCheck($bom->validate($user, 1) > 0, 'native synthetic BOM validated');

    $r = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'societe WHERE fournisseur = 1 AND entity = 1 ORDER BY rowid LIMIT 1');
    $row = $r ? $db->fetch_object($r) : null;
    nativeCheck((bool) $row, 'existing synthetic supplier found');
    $supplier = new Fournisseur($db);
    nativeCheck($supplier->fetch($row->rowid) > 0, 'synthetic supplier loaded');
    $price = new ProductFournisseur($db);
    nativeCheck($price->fetch($ids['CASE']) > 0, 'native supplier product loaded');
    $priceId = $price->update_buyprice(1, 13.92, $user, 'HT', $supplier, 0, 'SYNTHETIC-CASE', 23);
    nativeCheck($priceId > 0, 'native purchase-price CREATE executes automatic trigger: '.$price->error);
    nativeCheck(abs(nativeCost($ids['CASE']) - 13.92) < 0.00000001, 'native CREATE synchronizes case cost');
    nativeCheck(abs(nativeCost($ids['CAN']) - 13.92 / 28) < 0.00000001, 'native CREATE synchronizes can cost');
    nativeCheck(abs(nativeCost($ids['RECIPE']) - 2 * 13.92 / 28) < 0.00000001, 'native CREATE synchronizes recipe cost');
    $price->product_fourn_price_id = $priceId;
    foreach (array(28, 7, 0) as $newPrice) {
        nativeCheck($price->update_buyprice(1, $newPrice, $user, 'HT', $supplier, 0, 'SYNTHETIC-CASE', 23) > 0,
            'native purchase-price MODIFY succeeds at '.$newPrice.': '.$price->error);
        nativeCheck(abs(nativeCost($ids['CAN']) - $newPrice / 28) < 0.00000001, 'native MODIFY automatically updates can cost');
        nativeCheck(abs(nativeCost($ids['RECIPE']) - 2 * $newPrice / 28) < 0.00000001, 'native MODIFY automatically updates recipe cost');
    }
    // Supplier costs are per native source unit. A disassembly BOM can consume
    // several (or a fraction of a) source unit to produce its stated outputs.
    foreach (array(array(2.04, 6, 28.64), array(7.5, 7.5, 25.896), array(0.72, 6, 16.08)) as $shape) {
        nativeCheck($bom->fetch($bom->id) > 0, 'native fractional-input BOM fetched');
        nativeCheck($bom->setDraft($user, 1) > 0, 'synthetic BOM returned to draft for editing');
        $bom->qty = $shape[0];
        nativeCheck($bom->update($user, 1) > 0, 'native input quantity saved');
        nativeCheck($bom->updateLine($bom->lines[0]->id, $shape[1]) > 0, 'native output quantity saved');
        nativeCheck($bom->validate($user, 1) > 0, 'synthetic fractional-input BOM validated');
        nativeCheck($price->update_buyprice(1, $shape[2], $user, 'HT', $supplier, 0, 'SYNTHETIC-CASE', 23) > 0,
            'native price event allocates a fractional-input BOM: '.$price->error);
        $expected = $shape[2] * $shape[0] / $shape[1];
        nativeCheck(abs(nativeCost($ids['CAN']) - $expected) < 0.00000001, 'native output cost includes consumed input units');
        nativeCheck(abs(nativeCost($ids['RECIPE']) - 2 * $expected) < 0.00000001, 'native recipe receives the normalized output cost');
    }
    // The trigger must reject an invalid net price and make the native mutator
    // roll back its complete enclosing transaction, including all test objects.
    nativeCheck($price->update_buyprice(1, 28, $user, 'HT', $supplier, 0, 'SYNTHETIC-CASE', 23, 0, 150) < 0,
        'native trigger failure rejects the supplier price');
} finally {
    $db->rollback();
}
nativeCheck(nativeCountProducts() === $beforeCount, 'every synthetic fixture rolled back; existing ERP records preserved');
