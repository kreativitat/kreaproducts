<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Synchronize an eligible product from the exact supplier price just saved. */
class KreaProductsAutomaticPurchaseCostService
{
    /** @var DoliDB Database connection; the native caller owns the transaction. */
    private $db;

    /** @param DoliDB $db Active native supplier-price transaction connection. */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * The caller suppresses recursive cost triggers during this method and then
     * propagates the returned product, including when its cost was unchanged.
     * Invoice validation must suppress this path and retain its net invoice cost.
     *
     * @param object $object Native ProductFournisseur with the saved bound row ID.
     * @param User $user Native lifecycle actor.
     * @param Conf $conf Active company and automatic cost policy.
     * @return int Product ID to propagate, or zero when disabled/not applicable.
     * @throws RuntimeException When identity, scope, values or persistence fail.
     */
    public function syncFromSupplierPrice($object, User $user, Conf $conf): int
    {
        if (empty($conf->global->KREAPRODUCTS_AUTO_SYNCH_BUY_PRICE)) {
            return 0;
        }
        $priceId = is_object($object) ? (int) ($object->product_fourn_price_id ?? 0) : 0;
        if ($priceId <= 0) {
            return 0;
        }
        $productId = (int) ($object->id ?? 0);
        if ($productId <= 0 || empty($user->id) || (int) $conf->entity <= 0) {
            throw new RuntimeException('Automatic purchase cost requires a product, company and user');
        }

        // Native supplier prices use their own sharing domain. Selling-price
        // sharing and REST write ownership are separate contracts.
        $priceEntities = array();
        foreach (explode(',', (string) getEntity('productsupplierprice')) as $entityValue) {
            $entityValue = trim($entityValue);
            if (!preg_match('/\A[1-9][0-9]*\z/', $entityValue)
                || (string) ((int) $entityValue) !== $entityValue) {
                throw new RuntimeException('Automatic purchase cost has an invalid or empty supplier-price company scope');
            }
            $priceEntities[(int) $entityValue] = (int) $entityValue;
        }
        $sql = 'SELECT rowid, entity, fk_product, quantity, unitprice, charges, remise_percent, remise,';
        $sql .= ' fk_supplier_price_expression, multicurrency_code, multicurrency_tx';
        $sql .= ' FROM '.MAIN_DB_PREFIX.'product_fournisseur_price WHERE rowid = '.$priceId;
        $sql .= ' AND fk_product = '.$productId.' AND entity IN ('.implode(',', $priceEntities).') FOR UPDATE';
        $row = $this->lockedRow($sql, 'supplier price '.$priceId);
        if ((int) $row->rowid !== $priceId || (int) $row->fk_product !== $productId
            || (int) $row->entity <= 0 || !isset($priceEntities[(int) $row->entity])) {
            throw new RuntimeException('Automatic purchase cost supplier-price identity or company mismatch');
        }

        $product = $this->fetchCurrentProduct($productId, $conf);
        if (empty($product->array_options['options_kreap_updatebuyprice'])
            && empty($product->array_options['options_kreap_syncprice'])) {
            return 0;
        }

        if (!empty($row->fk_supplier_price_expression)) {
            return $this->skip($priceId, 'KreapAutomaticPurchaseCostDynamic');
        }
        if ($this->number($row->charges, 'charges', true) != 0.0
            || $this->number($row->remise, 'absolute discount', true) != 0.0) {
            return $this->skip($priceId, 'KreapAutomaticPurchaseCostAncillary');
        }
        $currency = trim((string) ($row->multicurrency_code ?? ''));
        $rate = ($row->multicurrency_tx === null || $row->multicurrency_tx === '')
            ? 1.0 : $this->number($row->multicurrency_tx, 'currency rate');
        if (($currency !== '' && strcasecmp($currency, (string) $conf->currency) !== 0)
            || abs($rate - 1.0) > 0.00000001) {
            return $this->skip($priceId, 'KreapAutomaticPurchaseCostCurrency');
        }
        $quantity = $this->number($row->quantity, 'quantity');
        $unitPrice = $this->number($row->unitprice, 'unit price');
        $discount = $this->number($row->remise_percent, 'percentage discount', true);
        if ($quantity <= 0 || $unitPrice < 0 || $discount < 0 || $discount > 100) {
            throw new RuntimeException('Automatic purchase cost has an invalid quantity, price or percentage discount');
        }
        // Native supplier prices already store HT per product unit. A percentage
        // discount is separate, as in ProductFournisseur's minimum-price lookup.
        $cost = $this->number(price2num($unitPrice * (1 - $discount / 100), 'MU'), 'net unit cost');
        $currentCost = $product->cost_price;
        if (is_numeric($currentCost) && abs((float) $currentCost - $cost) < 0.00000001) {
            $object->cost_price = $cost;
            return $productId;
        }

        // The snapshot guard guarantees that the full native object is current.
        $product->cost_price = $currentCost;
        ProductUpdater::prepareProductCostUpdate($product);
        $product->cost_price = $cost;
        $product->context = (array) $product->context;
        $product->context['skip_kreawoo_realtime_sync'] = true;
        if ($product->update($productId, $user) <= 0) {
            throw new RuntimeException('Unable to save automatic purchase cost for product '.$productId.': '.$product->error);
        }
        $sql = 'SELECT rowid, entity, cost_price FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.$productId.' FOR UPDATE';
        $saved = $this->lockedRow($sql, 'saved product '.$productId);
        if ((int) $saved->entity !== (int) $product->entity || !is_numeric($saved->cost_price)
            || abs((float) $saved->cost_price - $cost) >= 0.00000001) {
            throw new RuntimeException('Automatic purchase cost readback failed for product '.$productId);
        }
        // The native purchase-price page renders this caller object after saving.
        $object->cost_price = $cost;
        return $productId;
    }

    /**
     * Load a current native product safely for a full native cost update.
     * This factory deliberately applies no purchase-sync policy: disassembly
     * outputs retain their existing allocation policy. The caller owns locks
     * and rollback through the surrounding native transaction.
     *
     * @param int $productId Product visible to the active company.
     * @param Conf $conf Active company and native related-row settings.
     * @return Product Native object whose complete saved state is current.
     * @throws RuntimeException When scope, snapshot or native loading fails.
     */
    public function fetchCurrentProduct(int $productId, Conf $conf): Product
    {
        if ($productId <= 0 || (int) $conf->entity <= 0) {
            throw new RuntimeException('Automatic purchase cost requires a valid product and company');
        }
        $entities = array_map('intval', array_filter(array_map('trim', explode(',', getEntity('product'))), 'strlen'));
        if (empty($entities)) {
            throw new RuntimeException('Automatic purchase cost has no visible product scope');
        }
        $sql = 'SELECT * FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.$productId;
        $sql .= ' AND entity IN ('.implode(',', $entities).') FOR UPDATE';
        $lockedProduct = $this->lockedRow($sql, 'visible product '.$productId);
        if ((int) $lockedProduct->rowid !== $productId || !in_array((int) $lockedProduct->entity, $entities, true)) {
            throw new RuntimeException('Automatic purchase cost product is outside the visible company scope');
        }
        // Product::fetch() has no current-read option, while Product::update()
        // rewrites its other fields and related rows. An existing RR snapshot
        // must agree with the current locked values before that lifecycle runs.
        $sql = 'SELECT * FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.$productId;
        $this->assertCurrentSnapshot($sql, array($lockedProduct), 'product '.$productId);
        $sql = 'SELECT * FROM '.MAIN_DB_PREFIX.'product_extrafields WHERE fk_object = '.$productId;
        $this->assertCurrentSnapshot($sql, null, 'product extrafields '.$productId);
        if (!empty($conf->global->MAIN_PRODUCT_PERENTITY_SHARED)) {
            $sql = 'SELECT * FROM '.MAIN_DB_PREFIX.'product_perentity WHERE fk_product = '.$productId;
            $sql .= ' AND entity = '.((int) $conf->entity);
            $this->assertCurrentSnapshot($sql, null, 'product company settings '.$productId);
        }
        if (!empty($conf->global->MAIN_MULTILANGS)) {
            $sql = 'SELECT * FROM '.MAIN_DB_PREFIX.'product_lang WHERE fk_product = '.$productId;
            $this->assertCurrentSnapshot($sql, null, 'product translations '.$productId);
        }
        $product = new Product($this->db);
        if ($product->fetch($productId) <= 0 || (int) $product->entity !== (int) $lockedProduct->entity) {
            throw new RuntimeException('Unable to load automatic purchase cost product '.$productId);
        }
        if ($product->fetch_optionals($productId, new ExtraFields($this->db)) < 0) {
            throw new RuntimeException('Unable to load automatic purchase cost policy for product '.$productId);
        }
        return $product;
    }

    /**
     * Fail before a broad native update can restore another transaction's old
     * values. Full rows catch same-second changes that timestamp checks miss.
     *
     * @param string $sql Static table and integer-bound owner SELECT.
     * @param array<object>|null $current Already locked rows, or null to lock now.
     * @param string $label Non-sensitive error context.
     * @return void
     */
    private function assertCurrentSnapshot($sql, $current, $label): void
    {
        if ($current === null) {
            $current = $this->rows($sql.' FOR UPDATE');
        }
        $snapshot = $this->rows($sql);
        if ($this->canonicalRows($current) !== $this->canonicalRows($snapshot)) {
            throw new RuntimeException('Automatic purchase cost '.$label.' changed during this transaction; retry the price update');
        }
    }

    /** @param string $sql Owner-scoped SELECT. @return array<object> */
    private function rows($sql): array
    {
        $result = $this->db->query($sql);
        if (!$result) {
            throw new RuntimeException('Unable to verify automatic purchase cost snapshot: '.$this->db->lasterror());
        }
        $rows = array();
        while ($row = $this->db->fetch_object($result)) {
            $rows[] = $row;
        }
        $this->db->free($result);
        return $rows;
    }

    /** @param array<object> $rows Database rows in any return order. @return array<string> */
    private function canonicalRows(array $rows): array
    {
        $values = array();
        foreach ($rows as $row) {
            $fields = (array) $row;
            ksort($fields);
            $values[] = serialize($fields);
        }
        sort($values, SORT_STRING);
        return $values;
    }

    /** @param string $sql Current locking read. @param string $label Error context. @return object */
    private function lockedRow($sql, $label)
    {
        $result = $this->db->query($sql);
        if (!$result) {
            throw new RuntimeException('Unable to lock automatic purchase cost '.$label.': '.$this->db->lasterror());
        }
        $row = $this->db->fetch_object($result);
        $this->db->free($result);
        if (!$row) {
            throw new RuntimeException('Automatic purchase cost '.$label.' was not found or is outside scope');
        }
        return $row;
    }

    /** @param mixed $value Saved decimal. @param string $field Error context. @param bool $blankIsZero Allow native empty optional decimals. @return float */
    private function number($value, $field, $blankIsZero = false): float
    {
        if ($blankIsZero && ($value === null || $value === '')) {
            return 0.0;
        }
        if (!is_numeric($value) || !is_finite((float) $value)) {
            throw new RuntimeException('Automatic purchase cost has an invalid '.$field);
        }
        return (float) $value;
    }

    /** @param int $priceId Saved supplier price. @param string $reason Translation key. @return int */
    private function skip($priceId, $reason): int
    {
        global $langs;
        $langs->load('kreaproducts@kreaproducts');
        $message = $langs->trans('KreapAutomaticPurchaseCostSkipped', $priceId, $langs->trans($reason));
        dol_syslog(__METHOD__.' '.$message, LOG_WARNING);
        setEventMessages($message, null, 'warnings');
        return 0;
    }
}
