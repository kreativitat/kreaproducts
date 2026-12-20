<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Luracast\Restler\RestException;

/** Shared visibility and business dates for read-only stock reports. */
abstract class KreaProductsStockReadService
{
	protected $db;
	protected $entity;
	protected $timezone;
	protected $currency;
	protected $canReadCosts;
	protected $canReadUsers;
	protected $stockScope;
	protected $productScope;

	public function __construct($db, $user, $conf)
	{
		$advanced = getDolGlobalString('MAIN_USE_ADVANCED_PERMS');
		if (empty($user->id) || !empty($user->socid) || (int) $conf->entity < 1
			|| !isModEnabled('kreaproducts') || !isModEnabled('stock')
			|| !$user->hasRight('stock', 'lire') || !$user->hasRight('product', 'lire')
			|| !$user->hasRight('kreaproducts', 'stockmobile', 'read')) {
			throw new RestException(403, 'Stock reporting is not allowed');
		}
		$this->db = $db;
		$this->entity = (int) $conf->entity;
		$this->stockScope = $this->scope('stock');
		$this->productScope = $this->scope('product');
		$this->canReadUsers = !empty($user->admin) || $user->hasRight('user', 'user', 'lire');
		$this->currency = preg_match('/^[A-Z]{3}$/D', $conf->currency ?? '') ? $conf->currency : null;
		// Match the native stock and KreaProducts statistics views. Product read is already required above.
		$this->canReadCosts = $this->currency && (!$advanced || $user->hasRight('product', 'product_advance', 'read_supplier_prices'));
		try {
			$this->timezone = new DateTimeZone(getDolGlobalString('KREAPRODUCTS_BUSINESS_TIMEZONE', date_default_timezone_get()));
		} catch (Exception $exception) {
			throw new RestException(500, 'Invalid stock timezone');
		}
	}

	protected function scope($name)
	{
		$scope = (string) getEntity($name);
		if (!preg_match('/^[0-9]+(?:, *[0-9]+)*$/D', $scope)) {
			throw new RestException(403, 'Invalid stock scope');
		}
		return $scope;
	}

	protected function number($value, $min = 1, $max = 2147483647)
	{
		if ((!is_string($value) && !is_int($value)) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $value)
			|| (int) $value < $min || (int) $value > $max) {
			throw new RestException(400, 'Invalid stock identifier or page bounds');
		}
		return (int) $value;
	}

	protected function day($value)
	{
		if (!is_string($value) || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $value)
			|| !checkdate((int) substr($value, 5, 2), (int) substr($value, 8), (int) substr($value, 0, 4))) {
			throw new RestException(400, 'Expected a valid YYYY-MM-DD date');
		}
		return new DateTimeImmutable($value, $this->timezone);
	}

	protected function timestamp($value)
	{
		if (!$value || substr($value, 0, 10) === '0000-00-00') {
			return null;
		}
		return (new DateTimeImmutable('@'.$this->db->jdate($value)))->setTimezone($this->timezone)->format('c');
	}

	protected function rows($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RestException(500, 'Unable to read stock evidence');
		}
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = $row;
		}
		$this->db->free($result);
		return $rows;
	}

	protected function decimal($value)
	{
		return $value === null ? null : (string) $value;
	}
}
