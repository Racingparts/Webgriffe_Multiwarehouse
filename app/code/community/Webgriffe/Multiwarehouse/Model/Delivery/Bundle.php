<?php

class Webgriffe_Multiwarehouse_Model_Delivery_Bundle
{
    public function estimate(Mage_Catalog_Model_Product $product, float $qty, array $input): ?array
    {
        $request = array();
        foreach (array('bundle_option', 'bundle_option_qty', 'bundle_selection_qty', 'options') as $key) {
            $request[$key] = $input[$key] ?? array();
            if (!is_array($request[$key]) || count($request[$key]) > 100) {
                return null;
            }
        }
        if (strlen(json_encode($request, JSON_THROW_ON_ERROR)) > 65536) {
            return null;
        }
        foreach (array('bundle_option_qty', 'bundle_selection_qty') as $key) {
            foreach ($request[$key] as $id => $value) {
                if (!$this->validId($id) || !is_scalar($value) || !is_numeric($value)
                    || !is_finite((float)$value) || (float)$value <= 0 || (float)$value > 1000000) {
                    return null;
                }
            }
        }
        // Work only on request-local product state; never create a quote or run the file-upload queue.
        $product = clone $product;
        foreach ($product->getOptions() as $option) {
            if ($option->getType() === 'file') {
                return null;
            }
        }
        $type = $product->getTypeInstance(true);
        $type->setStoreFilter($product->getStoreId(), $product);
        $options = $type->getOptionsCollection($product);
        $choices = array();
        $owners = array();
        foreach ($request['bundle_option'] as $optionId => $values) {
            $option = $this->validId($optionId) ? $options->getItemById($optionId) : null;
            if (!$option) {
                return null;
            }
            $ids = is_array($values) ? $values : array($values);
            if (count($ids) > 100) {
                return null;
            }
            $selected = array();
            foreach ($ids as $id) {
                if ($id === '' || $id === '0' || $id === 0) {
                    continue;
                }
                if (!$this->validId($id) || isset($owners[(int)$id]) || count($owners) >= 100) {
                    return null;
                }
                $selected[] = (int)$id;
                $owners[(int)$id] = (int)$optionId;
            }
            if (!$option->isMultiSelection() && count($selected) > 1) {
                return null;
            }
            if ($selected) {
                $choices[(int)$optionId] = $option->isMultiSelection() ? $selected : $selected[0];
            }
        }
        foreach ($request['bundle_option_qty'] as $optionId => $value) {
            if (!$options->getItemById($optionId)) {
                return null;
            }
        }
        $missing = !$choices;
        foreach ($options as $option) {
            if ($option->getRequired() && !isset($choices[(int)$option->getId()])) {
                $missing = true;
            }
        }
        if ($missing) {
            return array('status' => 'choose_options');
        }
        $selections = $type->getSelectionsByIds(array_keys($owners), $product);
        if (count($selections) !== count($owners)) {
            return null;
        }
        foreach ($selections as $selection) {
            if ((int)$selection->getParentProductId() !== (int)$product->getId()
                || ($owners[(int)$selection->getSelectionId()] ?? null) !== (int)$selection->getOptionId()
                || $selection->getTypeId() !== 'simple' || !$selection->isSalable()) {
                return null;
            }
        }
        foreach ($request['options'] as $id => $values) {
            if (!$this->validId($id) || !$product->getOptionById($id)) {
                return null;
            }
            $values = is_array($values) ? $values : array($values);
            if (count($values) > 100) {
                return null;
            }
            foreach ($values as $value) {
                if (!is_scalar($value) || strlen((string)$value) > 4096) {
                    return null;
                }
            }
        }
        $request['bundle_option'] = $choices;
        $request['qty'] = $qty;
        $prepared = $type->processConfiguration(new Varien_Object($request), $product, Mage_Catalog_Model_Product_Type_Abstract::PROCESS_MODE_FULL);
        if (is_string($prepared)) {
            return array('status' => 'choose_options');
        }
        $quantities = array();
        $stocks = array();
        $seen = array();
        foreach ($prepared as $item) {
            if ((int)$item->getId() === (int)$product->getId()) {
                continue;
            }
            $selectionId = (int)$item->getSelectionId();
            if (!isset($owners[$selectionId]) || isset($seen[$selectionId])) {
                return null;
            }
            $seen[$selectionId] = true;
            $amount = (float)$item->getCartQty() * $qty;
            if (!is_finite($amount) || $amount <= 0 || $amount > 1000000) {
                return null;
            }
            $id = (int)$item->getId();
            if (!isset($stocks[$id])) {
                $stocks[$id] = Mage::getModel('cataloginventory/stock_item')->loadByProduct($item);
            }
            $stock = clone $stocks[$id];
            // Native purchase limits apply per bundle line, not to the combined stock requirement.
            if (!$stock->getId() || (!$stock->getIsQtyDecimal() && floor($amount) !== $amount)
                || $stock->checkQuoteItemQty($amount, $amount, (float)$item->getCartQty())->getHasError()) {
                return null;
            }
            $quantities[$id] = ($quantities[$id] ?? 0) + $amount;
        }
        if (count($seen) !== count($owners) || !$quantities) {
            return null;
        }
        $service = Mage::getModel('wgmulti/delivery_estimate');
        $min = $max = '';
        foreach ($quantities as $id => $amount) {
            $child = Mage::getModel('catalog/product')->setStoreId($product->getStoreId())->load($id);
            $result = $service->estimateRequiredStock($child, $amount);
            if (!$result || $result['status'] !== 'estimate') {
                return null;
            }
            $min = max($min, $result['min_date']);
            $max = max($max, $result['max_date']);
        }
        $calendar = Mage::getModel('wgmulti/delivery_calendar');
        $storeId = $product->getStoreId();
        $now = new DateTimeImmutable('now', new DateTimeZone(Mage::getStoreConfig('general/locale/timezone', $storeId)));
        $excluded = $calendar->excludedDates((string)Mage::getStoreConfig('catalog/wgmulti_delivery/excluded_dates', $storeId));
        list($minDays, $maxDays) = $calendar->remainingDays(array($min, $max), $now, $excluded);
        return array('status' => 'estimate', 'min_date' => $min, 'max_date' => $max, 'min_days' => $minDays, 'max_days' => $maxDays);
    }

    protected function validId($id): bool
    {
        return (is_string($id) || is_int($id)) && (bool)preg_match('/^[1-9]\d{0,9}$/D', (string)$id);
    }
}
