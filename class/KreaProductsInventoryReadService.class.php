<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Luracast\Restler\RestException;

/**
 * Read stored inventory counts. The mobile getter can normalize references on
 * open documents, so it must never be invoked by the reporting endpoints.
 */
class KreaProductsInventoryReadService
{
	private const STATES = array(0 => 'draft', 1 => 'validated', 2 => 'recorded', 9 => 'canceled');
	private const LABELS = array(0 => 'Draft', 1 => 'Validated', 2 => 'Closed', 9 => 'Canceled');

	private $db;
	private $entity;
	private $langs;
	private $timezone;
	private $currency;
	private $canReadCosts;
	private $canReadUsers;
	private $stockScope;
	private $productScope;
	private $lineEntity = null;

	public function __construct($db, $user, $conf, $langs)
	{
		$advanced = getDolGlobalString('MAIN_USE_ADVANCED_PERMS');
		if (empty($user->id) || !empty($user->socid) || (int) $conf->entity < 1
			|| !isModEnabled('kreaproducts') || !isModEnabled('stock')
			|| !$user->hasRight('stock', 'lire') || !$user->hasRight('product', 'lire')
			|| !$user->hasRight('kreaproducts', 'stockmobile', 'read')
			|| !$user->hasRight('kreaproducts', 'inventory', 'expected')
			|| ($advanced && !$user->hasRight('stock', 'inventory_advance', 'read'))) {
			throw new RestException(403, 'Inventory analysis is not allowed');
		}
		$this->db = $db;
		$this->entity = (int) $conf->entity;
		$this->langs = $langs;
		$this->langs->loadLangs(array('main', 'stocks'));
		$this->stockScope = $this->scope('stock');
		$this->productScope = $this->scope('product');
		$this->canReadUsers = !empty($user->admin) || $user->hasRight('user', 'user', 'lire');
		$this->currency = preg_match('/^[A-Z]{3}$/D', $conf->currency ?? '') ? $conf->currency : null;
		// Match the native stock and KreaProducts statistics views. Product read is already required above.
		$this->canReadCosts = $this->currency && (!$advanced || $user->hasRight('product', 'product_advance', 'read_supplier_prices'));
		try {
			$this->timezone = new DateTimeZone(getDolGlobalString('KREAPRODUCTS_BUSINESS_TIMEZONE', date_default_timezone_get()));
		} catch (Exception $exception) {
			throw new RestException(500, 'Invalid inventory timezone');
		}
	}

	private function scope($name)
	{
		$scope = (string) getEntity($name);
		if (!preg_match('/^[0-9]+(?:, *[0-9]+)*$/D', $scope)) {
			throw new RestException(403, 'Invalid inventory scope');
		}
		return $scope;
	}

	private function number($value, $min = 1, $max = 2147483647)
	{
		if ((!is_string($value) && !is_int($value)) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $value)
			|| (int) $value < $min || (int) $value > $max) {
			throw new RestException(400, 'Invalid inventory identifier or page bounds');
		}
		return (int) $value;
	}

	private function day($value)
	{
		if (!is_string($value) || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $value)
			|| !checkdate((int) substr($value, 5, 2), (int) substr($value, 8), (int) substr($value, 0, 4))) {
			throw new RestException(400, 'Expected a valid YYYY-MM-DD date');
		}
		return new DateTimeImmutable($value, $this->timezone);
	}

	private function timestamp($value)
	{
		if (!$value || substr($value, 0, 10) === '0000-00-00') {
			return null;
		}
		return (new DateTimeImmutable('@'.$this->db->jdate($value)))->setTimezone($this->timezone)->format('c');
	}

	private function rows($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RestException(500, 'Unable to read inventory evidence');
		}
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = $row;
		}
		$this->db->free($result);
		return $rows;
	}

	private function headerScope()
	{
		return ' FROM '.MAIN_DB_PREFIX.'inventory i'
			.' LEFT JOIN '.MAIN_DB_PREFIX.'entrepot w ON w.rowid=i.fk_warehouse AND w.entity IN ('.$this->stockScope.')'
			.' WHERE i.entity='.$this->entity.' AND (i.fk_warehouse IS NULL OR i.fk_warehouse=0 OR w.rowid IS NOT NULL)';
	}

	public function inventories($warehouse, $status, $from, $to, $page, $limit)
	{
		$page = $this->number($page, 0);
		$limit = $this->number($limit, 1, 100);
		$sql = $this->headerScope();
		if ($warehouse !== null) {
			$sql .= ' AND i.fk_warehouse='.$this->number($warehouse);
		}
		if ($status !== null) {
			$code = array_search($status, self::STATES, true);
			if ($code === false) {
				$code = $this->number($status, 0, 9);
				if (!isset(self::STATES[$code])) {
					throw new RestException(400, 'Unknown inventory status');
				}
			}
			$sql .= ' AND i.status='.$code;
		}
		if ($from !== null) {
			$sql .= " AND i.date_inventory >= '".$this->db->idate($this->day($from)->getTimestamp())."'";
		}
		if ($to !== null) {
			$end = $this->day($to)->setTime(23, 59, 59);
			$sql .= " AND i.date_inventory <= '".$this->db->idate($end->getTimestamp())."'";
		}
		if ($from !== null && $to !== null && $from > $to) {
			throw new RestException(400, 'Reversed inventory date range');
		}

		$total = (int) $this->rows('SELECT COUNT(*) AS n'.$sql)[0]->n;
		$headers = $this->headers($sql.' ORDER BY i.date_inventory DESC, i.rowid DESC'.$this->db->plimit($limit, $page * $limit));
		return array(
			'entity_id' => $this->entity, 'items' => $headers, 'limit' => $limit, 'page' => $page,
			'total' => $total, 'has_more' => ($page + 1) * $limit < $total,
		);
	}

	public function inventory($id, $ref, $page, $limit, $onlyVariances)
	{
		$page = $this->number($page, 0);
		$limit = $this->number($limit, 1, 100);
		if (($id === null) === ($ref === null)) {
			throw new RestException(400, 'Supply either inventory_id or ref');
		}
		if (!in_array($onlyVariances, array(0, 1, '0', '1'), true)) {
			throw new RestException(400, 'Expected only_variances to be 0 or 1');
		}
		$sql = $this->headerScope();
		if ($id !== null) {
			$sql .= ' AND i.rowid='.$this->number($id);
		} else {
			if (!is_string($ref) || trim($ref) === '' || dol_strlen($ref) > 64 || preg_match('/[\x00-\x1f\x7f]/', $ref)) {
				throw new RestException(400, 'Invalid inventory reference');
			}
			$sql .= " AND i.ref='".$this->db->escape($ref)."'";
		}
		$headers = $this->headers($sql.$this->db->plimit(2));
		if (count($headers) > 1) {
			throw new RestException(409, 'Ambiguous inventory reference');
		}
		if (!$headers || ($ref !== null && $headers[0]['ref'] !== $ref)) {
			throw new RestException(404, 'Inventory not found');
		}
		$result = $headers[0];
		$total = $onlyVariances ? $result['lines_with_variance'] : $result['lines_total'];
		$sql = 'SELECT l.*, ROUND(l.diff_qty*l.unit_cost,8) AS diff_value FROM ('.$this->lineQuery(array($result['id']), true).') l';
		if ($onlyVariances) {
			$sql .= ' WHERE l.diff_qty <> 0';
		}
		$sql .= ' ORDER BY l.line_id'.$this->db->plimit($limit, $page * $limit);
		$lines = array();
		foreach ($this->rows($sql) as $row) {
			$lines[] = array(
				'entity_id' => (int) $row->entity, 'inventory_id' => (int) $row->fk_inventory,
				'line_id' => (int) $row->line_id, 'product_id' => (int) $row->fk_product,
				'product_ref' => $row->product_ref, 'product_label' => $row->product_label,
				'warehouse_id' => (int) $row->fk_warehouse, 'unit' => $row->unit, 'batch' => $row->batch,
				'theoretical_qty' => $this->decimal($row->theoretical_qty), 'counted_qty' => $this->decimal($row->counted_qty),
				'diff_qty' => $this->decimal($row->diff_qty), 'unit_cost' => $this->decimal($row->unit_cost),
				'cost_source' => $row->cost_source, 'diff_value' => $this->decimal($row->diff_value),
				'note' => null, 'updated_by' => null, 'updated_at' => $this->timestamp($row->tms),
			);
		}
		return $result + array(
			'lines' => $lines, 'lines_page' => $page, 'lines_limit' => $limit, 'only_variances' => (bool) $onlyVariances,
			'lines_filtered_total' => $total, 'has_more' => ($page + 1) * $limit < $total,
		);
	}

	private function decimal($value)
	{
		return $value === null ? null : (string) $value;
	}

	/** Aggregate only the current page of inventory IDs, independently of line pagination. */
	private function headers($scope)
	{
		$actor = $this->canReadUsers
			? '(SELECT u.login FROM '.MAIN_DB_PREFIX.'user u WHERE u.rowid=i.fk_user_creat AND u.entity IN ('.$this->scope('user').'))'
			: 'NULL';
		$sql = 'SELECT i.rowid, i.entity, i.ref, i.title, i.status, i.date_inventory, i.date_creation, i.date_validation,'
			.' i.fk_warehouse, w.ref AS warehouse_ref, i.fk_user_creat, '.$actor.' AS creator_login,'
			.' (SELECT COUNT(*) FROM '.MAIN_DB_PREFIX.'inventorydet d WHERE d.fk_inventory=i.rowid) AS stored_lines'.$scope;
		$headers = $this->rows($sql);
		if (!$headers) {
			return array();
		}
		$query = $this->lineQuery(array_map('intval', array_column($headers, 'rowid')), false);
		$sql = 'SELECT fk_inventory, COUNT(*) AS n, COUNT(counted_qty) AS counted,'
			.' SUM(CASE WHEN diff_qty<>0 THEN 1 ELSE 0 END) AS differences,'
			.' SUM(CASE WHEN counted_qty IS NOT NULL AND (diff_qty IS NULL OR (diff_qty<>0 AND unit_cost IS NULL)) THEN 1 ELSE 0 END) AS missing,'
			.' SUM(CASE WHEN diff_qty<>0 THEN ROUND(diff_qty*unit_cost,8) ELSE 0 END) AS amount'
			.' FROM ('.$query.') counts GROUP BY fk_inventory';
		$stats = array_column($this->rows($sql), null, 'fk_inventory');
		$items = array();
		foreach ($headers as $row) {
			$stat = $stats[$row->rowid] ?? null;
			// A historical product or warehouse can leave the visible catalog after a count.
			// Never present the remaining subtotal as a complete inventory valuation.
			$complete = (int) $row->stored_lines === (int) ($stat->n ?? 0);
			$code = (int) $row->status;
			if (!isset(self::STATES[$code])) {
				throw new RestException(500, 'Unknown saved inventory status');
			}
			$items[] = array(
				'id' => (int) $row->rowid, 'entity_id' => (int) $row->entity, 'ref' => (string) $row->ref, 'title' => $row->title,
				'warehouse_id' => $row->fk_warehouse ? (int) $row->fk_warehouse : null,
				'warehouse_ref' => $row->warehouse_ref, 'warehouse_label' => $row->warehouse_ref,
				'status' => self::STATES[$code], 'status_code' => $code, 'status_label' => $this->langs->transnoentitiesnoconv(self::LABELS[$code]),
				'inventory_date' => $this->timestamp($row->date_inventory), 'created_at' => $this->timestamp($row->date_creation),
				'validated_at' => $this->timestamp($row->date_validation), 'submitted_at' => null, 'submitted_by' => null,
				'created_by' => $row->creator_login === null ? null : array('id' => (int) $row->fk_user_creat, 'login' => $row->creator_login),
				'lines_total' => (int) ($stat->n ?? 0), 'lines_counted' => (int) ($stat->counted ?? 0),
				'lines_with_variance' => (int) ($stat->differences ?? 0), 'all_lines_visible' => $complete,
				'total_variance_value' => $complete && $this->canReadCosts && !empty($stat->counted) && !$stat->missing ? $this->decimal($stat->amount) : null,
				'currency' => $this->currency,
			);
		}
		return $items;
	}

	/** Use identical visibility, decimal arithmetic and valuation in both projections. */
	private function lineQuery(array $ids, $detail)
	{
		// Native InventoryLine inherits its company. Some installations also have a legacy column (0 = unset).
		if ($this->lineEntity === null) {
			$fields = $this->db->DDLDescTable(MAIN_DB_PREFIX.'inventorydet', 'entity');
			if (!$fields) {
				throw new RestException(500, 'Cannot verify inventory line schema');
			}
			$this->lineEntity = $this->db->num_rows($fields) > 0;
			$this->db->free($fields);
		}
		$join = '';
		$pmp = 'p.pmp';
		if ($this->canReadCosts && getDolGlobalString('MULTICOMPANY_PRODUCT_SHARING_ENABLED')
			&& getDolGlobalString('MULTICOMPANY_PMP_PER_ENTITY_ENABLED')) {
			$join = ' LEFT JOIN '.MAIN_DB_PREFIX.'product_perentity pe ON pe.fk_product=p.rowid AND pe.entity=i.entity';
			$pmp = '(CASE WHEN pe.rowid IS NULL THEN p.pmp ELSE pe.pmp END)';
		}
		$cost = $source = 'NULL';
		if ($this->canReadCosts) {
			$cost = 'CASE WHEN d.pmp_expected>0 THEN d.pmp_expected WHEN '.$pmp.'>0 THEN '.$pmp.' WHEN p.cost_price>0 THEN p.cost_price END';
			$source = "CASE WHEN d.pmp_expected>0 THEN 'expected_pmp' WHEN ".$pmp.">0 THEN 'current_pmp' WHEN p.cost_price>0 THEN 'current_cost' END";
		}
		$expected = 'CAST(d.qty_stock AS DECIMAL(30,8))';
		$counted = 'CAST(d.qty_view AS DECIMAL(30,8))';
		$sql = 'SELECT d.fk_inventory, '.$counted.' AS counted_qty, '.$counted.'-'.$expected.' AS diff_qty,'
			.' CAST('.$cost.' AS DECIMAL(24,8)) AS unit_cost';
		if ($detail) {
			$sql .= ', i.entity, d.rowid AS line_id, d.fk_product, d.fk_warehouse, d.batch, d.tms,'
				.' p.ref AS product_ref, p.label AS product_label, COALESCE(NULLIF(u.short_label,\'\'),u.code) AS unit,'
				.' '.$expected.' AS theoretical_qty, '.$source.' AS cost_source';
			$join .= ' LEFT JOIN '.MAIN_DB_PREFIX.'c_units u ON u.rowid=p.fk_unit';
		}
		return $sql.' FROM '.MAIN_DB_PREFIX.'inventorydet d'
			.' INNER JOIN '.MAIN_DB_PREFIX.'inventory i ON i.rowid=d.fk_inventory AND i.entity='.$this->entity
			.' INNER JOIN '.MAIN_DB_PREFIX.'entrepot w ON w.rowid=d.fk_warehouse AND w.entity IN ('.$this->stockScope.')'
			.' LEFT JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid=d.fk_product'.$join
			.' WHERE d.fk_inventory IN ('.implode(',', $ids).')'
			.(getDolGlobalInt('INVENTORY_INCLUDE_SUB_WAREHOUSE') ? '' : ' AND (i.fk_warehouse IS NULL OR i.fk_warehouse=0 OR i.fk_warehouse=d.fk_warehouse)')
			.' AND (p.rowid IS NULL OR (p.entity IN ('.$this->productScope.') AND p.fk_product_type=0))'
			.($this->lineEntity ? ' AND (d.entity IS NULL OR d.entity=0 OR d.entity=i.entity)' : '');
	}
}
