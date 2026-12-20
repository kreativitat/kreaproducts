<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Luracast\Restler\RestException;

require_once __DIR__.'/KreaProductsStockReadService.class.php';

/** Read native stock movements in the company that owns their warehouse. */
class KreaProductsStockMovementReadService extends KreaProductsStockReadService
{
	private const FILTERS = array(
		'warehouse_id', 'product_id', 'date_from', 'date_to', 'movement_type', 'origin_type',
		'inventory_code', 'label_contains', 'direction', 'page', 'limit',
	);
	private const ORIGINS = array('invoice_supplier', 'order_supplier', 'reception', 'facture', 'inventory', 'mo', 'manual');

	public function movements(array $filters)
	{
		if (array_diff(array_keys($filters), self::FILTERS) || in_array(null, $filters, true)) {
			throw new RestException(400, 'Unknown or empty stock movement filter');
		}
		$page = $this->number($filters['page'] ?? 0, 0);
		$limit = $this->number($filters['limit'] ?? 50, 1, 100);
		$where = $this->conditions($filters);
		$from = ' FROM '.MAIN_DB_PREFIX.'stock_mouvement sm'
			.' INNER JOIN '.MAIN_DB_PREFIX.'entrepot e ON e.rowid=sm.fk_entrepot'
			.' LEFT JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid=sm.fk_product';
		$total = (int) $this->rows('SELECT COUNT(*) AS n'.$from.$where)[0]->n;
		$price = $this->canReadCosts ? 'CAST(sm.price AS DECIMAL(24,8))' : 'NULL';
		$actor = 'NULL AS author_id, NULL AS author_login';
		if ($this->canReadUsers) {
			$from .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user u ON u.rowid=sm.fk_user_author AND u.entity IN ('.$this->scope('user').')';
			$actor = 'u.rowid AS author_id, u.login AS author_login';
		}
		$sql = 'SELECT sm.rowid, e.entity, sm.fk_entrepot, e.ref AS warehouse_ref, sm.fk_product,'
			.' p.ref AS product_ref, p.label AS product_label, CAST(sm.value AS DECIMAL(30,8)) AS qty,'
			.' '.$price.' AS price, sm.type_mouvement, sm.datem, sm.label, sm.inventorycode,'
			.' sm.origintype, sm.fk_origin, sm.batch, '.$actor.$from.$where
			.' ORDER BY sm.datem DESC, sm.rowid DESC'.$this->db->plimit($limit, $page * $limit);
		$items = array();
		foreach ($this->rows($sql) as $row) {
			$moved = $this->timestamp($row->datem);
			if ($moved === null || $row->qty === null || $row->type_mouvement === null) {
				throw new RestException(500, 'Incomplete stock movement');
			}
			$items[] = array(
				'id' => (int) $row->rowid, 'entity_id' => (int) $row->entity,
				'warehouse_id' => (int) $row->fk_entrepot, 'warehouse_ref' => $row->warehouse_ref,
				'warehouse_label' => $this->decodeLabel($row->warehouse_ref),
				'product_id' => $row->fk_product === null ? null : (int) $row->fk_product,
				'product_ref' => $row->product_ref, 'product_label' => $this->decodeLabel($row->product_label),
				'qty' => $this->decimal($row->qty), 'price' => $this->decimal($row->price),
				'movement_type' => (int) $row->type_mouvement, 'moved_at' => $moved,
				// Dolibarr 24.0.2 has only a mutable tms in addition to the movement date.
				'created_at' => null, 'label' => $this->decodeLabel($row->label), 'inventory_code' => $row->inventorycode,
				'origin_type' => $row->origintype, 'origin_id' => $row->fk_origin > 0 ? (int) $row->fk_origin : null,
				'batch' => $row->batch, 'author' => $row->author_id === null ? null : array(
					'id' => (int) $row->author_id, 'login' => $row->author_login,
				),
			);
		}
		return array(
			'entity_id' => $this->entity, 'items' => $items, 'page' => $page, 'limit' => $limit,
			'total' => $total, 'has_more' => ($page + 1) * $limit < $total,
		);
	}

	private function decodeLabel($value)
	{
		return $value === null ? null : html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private function conditions(array $filters)
	{
		$owner = 'e.entity='.$this->entity.' AND e.entity IN ('.$this->stockScope.')';
		$sql = ' WHERE '.$owner.' AND (sm.fk_product IS NULL OR p.entity IN ('.$this->productScope.'))';
		if (isset($filters['product_id'])) {
			$sql .= ' AND sm.fk_product='.$this->number($filters['product_id']);
		}
		if (isset($filters['movement_type'])) {
			$sql .= ' AND sm.type_mouvement='.$this->number($filters['movement_type'], 0, 3);
		}
		if (isset($filters['date_from'])) {
			$start = $this->day($filters['date_from']);
			$sql .= " AND sm.datem >= '".$this->db->idate($start->getTimestamp())."'";
		}
		if (isset($filters['date_to'])) {
			$end = $this->day($filters['date_to'])->setTime(23, 59, 59);
			if (isset($start) && $start > $end) {
				throw new RestException(400, 'Reversed stock movement date range');
			}
			$sql .= " AND sm.datem <= '".$this->db->idate($end->getTimestamp())."'";
		}
		if (isset($filters['direction'])) {
			if (!in_array($filters['direction'], array('in', 'out'), true)) {
				throw new RestException(400, 'Unknown stock movement direction');
			}
			$sql .= $filters['direction'] === 'in' ? ' AND sm.value > 0' : ' AND sm.value < 0';
		}
		if (isset($filters['origin_type'])) {
			$origin = $filters['origin_type'];
			if (!in_array($origin, self::ORIGINS, true)) {
				throw new RestException(400, 'Unknown stock movement origin');
			}
			$sql .= $origin === 'manual'
				? " AND (sm.origintype IS NULL OR sm.origintype=".$this->exact("''").')'
				: " AND sm.origintype=".$this->exact("'".$this->db->escape($origin)."'");
		}
		if (isset($filters['inventory_code'])) {
			$code = $this->text($filters['inventory_code'], 128);
			$sql .= ' AND sm.inventorycode='.$this->exact("'".$this->db->escape($code)."'");
		}
		if (isset($filters['label_contains'])) {
			$literal = strtr($this->text($filters['label_contains'], 255), array('!' => '!!', '%' => '!%', '_' => '!_'));
			$sql .= ' AND '.$this->exact('LOWER(sm.label)')." LIKE LOWER('%".$this->db->escape($literal)."%') ESCAPE '!'";
		}
		if (isset($filters['warehouse_id'])) {
			$warehouse = $this->number($filters['warehouse_id']);
			if (!$this->rows('SELECT e.rowid FROM '.MAIN_DB_PREFIX.'entrepot e WHERE '.$owner.' AND e.rowid='.$warehouse)) {
				throw new RestException(404, 'Warehouse not found');
			}
			$sql .= ' AND sm.fk_entrepot='.$warehouse;
		}
		return $sql;
	}

	/** Override case-, accent- and trailing-space-insensitive MySQL collations. */
	private function exact($expression)
	{
		return in_array($this->db->type, array('mysql', 'mysqli'), true) ? 'CAST('.$expression.' AS BINARY)' : $expression;
	}

	private function text($value, $max)
	{
		if (!is_string($value) || !preg_match('/\S/u', $value) || preg_match('/[\x00-\x1f\x7f]/', $value)
			|| dol_strlen($value) > $max) {
			throw new RestException(400, 'Invalid stock movement text filter');
		}
		return $value;
	}
}
