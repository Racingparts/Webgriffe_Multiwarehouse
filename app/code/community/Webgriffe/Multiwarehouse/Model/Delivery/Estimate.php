<?php

class Webgriffe_Multiwarehouse_Model_Delivery_Estimate
{
    public function estimate(Mage_Catalog_Model_Product $product, float $qty, array $attributes = array(), array $bundle = array()): ?array
    {
        if (!is_finite($qty) || $qty <= 0 || $qty > 1000000 || !$this->available($product)) {
            return null;
        }
        if ($product->getTypeId() === 'bundle') {
            if (!$this->stockAllows($product, $qty, false)) {
                return null;
            }
            return Mage::getModel('wgmulti/delivery_bundle')->estimate($product, $qty, $bundle);
        }
        if ($product->getTypeId() === 'configurable') {
            $type = $product->getTypeInstance(true);
            $ids = $type->getUsedProductAttributeIds($product);
            if (!$ids || count($attributes) !== count($ids)) {
                return array('status' => 'choose_options');
            }
            foreach ($ids as $id) {
                if (!isset($attributes[$id]) || !is_scalar($attributes[$id]) || !ctype_digit((string)$attributes[$id]) || (int)$attributes[$id] <= 0) {
                    return array('status' => 'choose_options');
                }
            }
            $child = $type->getProductByAttributes($attributes, $product);
            if (!$child || !$child->getId()) {
                return null;
            }
            $product = Mage::getModel('catalog/product')->setStoreId($product->getStoreId())->load($child->getId());
            if (!$this->available($product)) {
                return null;
            }
        }
        if ($product->getTypeId() !== 'simple') {
            return null;
        }
        return $this->simpleEstimate($product, $qty, true);
    }

    /** Bundle callers validate each selection's purchase limits before aggregating stock. */
    public function estimateRequiredStock(Mage_Catalog_Model_Product $product, float $qty): ?array
    {
        if ($product->getTypeId() !== 'simple' || !is_finite($qty) || $qty <= 0 || $qty > 1000000 || !$this->available($product)) {
            return null;
        }
        return $this->simpleEstimate($product, $qty, false);
    }

    protected function simpleEstimate(Mage_Catalog_Model_Product $product, float $qty, bool $checkSaleLimits): ?array
    {
        if (!$this->stockAllows($product, $qty, true, $checkSaleLimits)) {
            return null;
        }
        $resource = Mage::getSingleton('core/resource');
        $db = $resource->getConnection('core_read');
        $rows = $db->fetchAll($db->select()->from(array('p' => $resource->getTableName('wgmulti/warehouse_product')), array('qty'))
            ->join(array('w' => $resource->getTableName('wgmulti/warehouse')), 'w.id = p.warehouse_id', array('delivery_days_min', 'delivery_days_max', 'delivery_batch_day', 'delivery_batch_cutoff'))
            ->where('p.product_id = ?', (int)$product->getId())->order(array('w.position ASC', 'w.id ASC', 'p.id ASC')));
        $calendar = Mage::getModel('wgmulti/delivery_calendar');
        $storeId = $product->getStoreId();
        $now = new DateTimeImmutable('now', new DateTimeZone(Mage::getStoreConfig('general/locale/timezone', $storeId)));
        $cutoff = trim((string)Mage::getStoreConfig('catalog/wgmulti_delivery/cutoff', $storeId));
        $excluded = $calendar->excludedDates((string)Mage::getStoreConfig('catalog/wgmulti_delivery/excluded_dates', $storeId));
        if ($rows) {
            $result = $this->allocateDates($rows, $qty, $now, $cutoff, $excluded);
            return $result === null ? null : array_merge(array('status' => 'estimate'), $result);
        }
        $interval = $calendar->interval($product->getDeliveryDaysMin(), $product->getDeliveryDaysMax());
        if ($interval === null) {
            return null;
        }
        $dates = $calendar->dates($interval, $now, $cutoff, $excluded);
        return array('status' => 'estimate', 'min_days' => $interval[0], 'max_days' => $interval[1],
            'min_date' => $dates[0], 'max_date' => $dates[1]);
    }

    protected function available(Mage_Catalog_Model_Product $product): bool
    {
        return $product->getId() && (int)$product->getStatus() === Mage_Catalog_Model_Product_Status::STATUS_ENABLED
            && in_array((int)Mage::app()->getStore($product->getStoreId())->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true)
            && $product->isSalable();
    }

    protected function stockAllows(Mage_Catalog_Model_Product $product, float $qty, bool $checkQuantity = true, bool $checkSaleLimits = true): bool
    {
        $stock = Mage::getModel('cataloginventory/stock_item')->loadByProduct($product);
        return $stock->getId() && ($stock->getIsQtyDecimal() || floor($qty) === $qty)
            && (!$checkSaleLimits || ($qty >= (float)$stock->getMinSaleQty()
                && ((float)$stock->getMaxSaleQty() <= 0 || $qty <= (float)$stock->getMaxSaleQty())
                && !$stock->checkQtyIncrements($qty)->getHasError()))
            && (!$stock->getManageStock() || ($stock->getIsInStock()
                && (!$checkQuantity || (float)$stock->getQty() - (float)$stock->getMinQty() + 0.00001 >= $qty)));
    }

    public function allocate(array $rows, float $qty): ?array
    {
        $allocated = $this->allocation($rows, $qty);
        if ($allocated === null) {
            return null;
        }
        $min = $max = 0;
        foreach ($allocated as $row) {
            $min = max($min, (int)$row['delivery_days_min']);
            $max = max($max, (int)$row['delivery_days_max']);
        }
        return array($min, $max);
    }

    public function allocateDates(array $rows, float $qty, DateTimeImmutable $now, string $cutoff, array $excluded): ?array
    {
        $allocated = $this->allocation($rows, $qty);
        if ($allocated === null) {
            return null;
        }
        $calendar = Mage::getModel('wgmulti/delivery_calendar');
        $minDate = $maxDate = '';
        $min = $max = 0;
        $weekly = false;
        foreach ($allocated as $row) {
            $interval = $calendar->interval($row['delivery_days_min'], $row['delivery_days_max']);
            $day = $row['delivery_batch_day'] ?? null;
            $time = $row['delivery_batch_cutoff'] ?? null;
            if ($day !== null && $day !== '') {
                $weekly = true;
                $dates = $calendar->weeklyDates($interval, $now, $day, $time, $excluded);
            } else {
                $dates = $calendar->dates($interval, $now, $cutoff, $excluded);
            }
            $minDate = max($minDate, $dates[0]);
            $maxDate = max($maxDate, $dates[1]);
            $min = max($min, $interval[0]);
            $max = max($max, $interval[1]);
        }
        if ($weekly) {
            list($min, $max) = $calendar->remainingDays(array($minDate, $maxDate), $now, $excluded);
        }
        return array('min_days' => $min, 'max_days' => $max, 'min_date' => $minDate, 'max_date' => $maxDate);
    }

    protected function allocation(array $rows, float $qty): ?array
    {
        if (!is_finite($qty) || $qty <= 0) {
            return null;
        }
        $allocated = array();
        $calendar = Mage::getModel('wgmulti/delivery_calendar');
        foreach ($rows as $row) {
            if ((float)$row['qty'] <= 0) {
                continue;
            }
            $interval = $calendar->interval($row['delivery_days_min'], $row['delivery_days_max']);
            if ($interval === null || !$calendar->validWeekly($row['delivery_batch_day'] ?? null, $row['delivery_batch_cutoff'] ?? null)) {
                return null;
            }
            $allocated[] = $row;
            $qty -= (float)$row['qty'];
            if ($qty <= 0.00001) {
                return $allocated;
            }
        }
        return null;
    }
}
