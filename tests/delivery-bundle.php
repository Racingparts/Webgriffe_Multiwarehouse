<?php

require dirname(__DIR__, 4) . '/public/app/Mage.php';
Mage::app('admin');
if (parse_url(Mage::app()->getStore('default')->getBaseUrl(), PHP_URL_HOST) !== 'dev.lmsperformance.eu') {
    throw new RuntimeException('Run bundle fixture tests only on LMS dev.');
}
Mage::app()->setIsSingleStoreModeAllowed(false)->reinitStores();
// Transactional fixtures are not indexed; this flag affects only this CLI process.
Mage::helper('catalog/product_flat')->disableFlatCollection();
$db = Mage::getSingleton('core/resource')->getConnection('core_write');
$manifest = Mage::getBaseDir('var') . '/tmp/wgmulti-delivery-bundle.json';
function bundleAssert($actual, $expected, $label)
{
    if ($actual !== $expected) { throw new RuntimeException($label . ': ' . json_encode($actual)); }
}
if (in_array('--index-browser', $argv, true)) {
    $data = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
    foreach ($data['products'] as $id) {
        $p = Mage::getModel('catalog/product')->load($id);
        if (strpos($p->getSku(), 'wgmulti_delivery_bundle_') !== 0) { throw new RuntimeException('Unrelated product.'); }
    }
    Mage::getResourceModel('catalog/product_flat_indexer')->updateProduct($data['products'], Mage::app()->getStore('default')->getId());
    echo "Only bundle browser fixtures indexed into the product flat table.\n";
    exit;
}
if (in_array('--cleanup-browser', $argv, true)) {
    if (!is_file($manifest)) { echo "No bundle fixtures remain.\n"; exit; }
    $data = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
    foreach (array_reverse($data['products']) as $id) {
        $p = Mage::getModel('catalog/product')->load($id);
        if ($p->getId()) {
            if (strpos($p->getSku(), 'wgmulti_delivery_bundle_') !== 0) { throw new RuntimeException('Unrelated product.'); }
            Mage::getResourceModel('catalog/product_flat_indexer')->removeProduct($id, Mage::app()->getStore('default')->getId());
            $p->delete();
        }
    }
    foreach ($data['warehouses'] as $id) {
        $w = Mage::getModel('wgmulti/warehouse')->load($id);
        if ($w->getId()) {
            if (strpos($w->getCode(), 'wgmulti_delivery_bundle_') !== 0) { throw new RuntimeException('Unrelated warehouse.'); }
            $w->delete();
        }
    }
    unlink($manifest);
    echo "Bundle fixtures removed.\n";
    exit;
}
$prepare = in_array('--prepare-browser', $argv, true);
if ($prepare && is_file($manifest)) { throw new RuntimeException('Clean up bundle fixtures first.'); }
function bundleProduct($suffix, $type = 'simple')
{
    return Mage::getModel('catalog/product')->setStoreId(0)->setTypeId($type)
        ->setAttributeSetId(Mage::getSingleton('eav/config')->getEntityType('catalog_product')->getDefaultAttributeSetId())
        ->setSku('wgmulti_delivery_bundle_' . $suffix)->setName('Bundle delivery test ' . $suffix)
        ->setWebsiteIds(array(Mage::app()->getStore('default')->getWebsiteId()))->setStatus(1)
        ->setVisibility($type === 'simple' ? 1 : 4)->setTaxClassId(0)->setPrice(1000)->setWeight(1)
        ->setStockData(array('use_config_manage_stock' => 0, 'manage_stock' => 0, 'is_in_stock' => 1, 'qty' => 0))
        ->setDeliveryDaysMin($type === 'simple' ? 3 : null)->setDeliveryDaysMax($type === 'simple' ? 5 : null);
}
function bundleParent($suffix, array $children)
{
    $p = bundleProduct($suffix, 'bundle')->setPriceType(0)->setSkuType(0)->setWeightType(0)->setPriceView(0)->setShipmentType(0);
    $options = $selections = array();
    foreach (array('select', 'checkbox', 'radio', 'multi') as $i => $type) {
        $options[$i] = array('title' => 'Delivery ' . $type, 'type' => $type, 'required' => $i === 0 ? 1 : 0,
            'position' => $i, 'delete' => 0);
        foreach ($children as $j => $child) {
            $selections[$i][$j] = array('product_id' => $child->getId(), 'selection_qty' => $i === 1 && $j === 0 ? 2 : 1,
                'selection_can_change_qty' => $i === 0 && $j === 0 ? 1 : 0, 'position' => $j,
                'is_default' => 0, 'delete' => 0, 'selection_price_type' => 0, 'selection_price_value' => 0);
        }
    }
    $p->setBundleOptionsData($options)->setBundleSelectionsData($selections)->setCanSaveBundleSelections(true);
    $old = Mage::registry('product');
    Mage::unregister('product'); Mage::register('product', $p);
    try { $p->save(); } finally { Mage::unregister('product'); if ($old) { Mage::register('product', $old); } }
    Mage::getSingleton('cataloginventory/stock_status')->updateStatus($p->getId());
    return $p;
}
function bundleLoad($id, $storeId = 1)
{
    Mage::app()->setCurrentStore('admin');
    $p = Mage::getModel('catalog/product')->setStoreId($storeId)->load($id);
    Mage::app()->setCurrentStore('default');
    return $p;
}
$db->beginTransaction();
try {
    $suffix = bin2hex(random_bytes(5));
    $a = bundleProduct($suffix . '_a')->save();
    $b = bundleProduct($suffix . '_b')->save();
    foreach (array($a, $b) as $p) { Mage::getSingleton('cataloginventory/stock_status')->updateStatus($p->getId()); }
    $warehouses = array();
    foreach (array(array(2, 1, 2), array(10, 5, 7)) as $i => $row) {
        $w = Mage::getModel('wgmulti/warehouse')->setCode('wgmulti_delivery_bundle_' . $suffix . '_' . $i)
            ->setName('Bundle test warehouse')->setPosition($i)->setDeliveryDaysMin($row[1])->setDeliveryDaysMax($row[2])->save();
        $warehouses[] = (int)$w->getId();
        Mage::getModel('wgmulti/warehouse_product')->setWarehouseId($w->getId())->setProductId($a->getId())->setQty($row[0])->save();
    }
    $parent = bundleParent($suffix . '_parent', array($a, $b));
    $foreign = bundleParent($suffix . '_foreign', array($a));
    $p = bundleLoad($parent->getId());
    $type = $p->getTypeInstance(true);
    $type->setStoreFilter($p->getStoreId(), $p);
    $optionIds = array_map('intval', $type->getOptionsCollection($p)->getAllIds());
    $ids = array();
    $collection = $type->getSelectionsCollection($optionIds, $p);
    foreach ($collection as $selection) {
        $ids[(int)$selection->getOptionId()][(int)$selection->getId()] = (int)$selection->getSelectionId();
    }
    if (!$ids) { throw new RuntimeException('Empty bundle selection fixture.'); }
    $select = $optionIds[0]; $checkbox = $optionIds[1]; $radio = $optionIds[2]; $multi = $optionIds[3];
    $selA = $ids[$select][$a->getId()]; $selB = $ids[$select][$b->getId()];
    $service = Mage::getModel('wgmulti/delivery_estimate');
    $estimate = function ($options, $qty = 1, $extra = array()) use ($service, $parent) {
        return $service->estimate(bundleLoad($parent->getId()), $qty, array(), array_merge(array('bundle_option' => $options), $extra));
    };
    bundleAssert($estimate(array())['status'] ?? null, 'choose_options', 'Bundle waits for required selection');
    $r = $estimate(array($select => $selA));
    bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(1, 2), 'Selected simple child warehouse');
    $r = $estimate(array($select => $selA), 3);
    bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(5, 7), 'Parent quantity multiplies component quantity');
    $r = $estimate(array($select => $selA), 1, array('bundle_option_qty' => array($select => 3)));
    bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(5, 7), 'Native editable component quantity');
    $r = $estimate(array($select => $selA, $checkbox => array($ids[$checkbox][$a->getId()])));
    bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(5, 7), 'Shared child stock aggregated across options');
    $r = $estimate(array($select => $selA, $radio => $ids[$radio][$b->getId()]));
    bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(3, 5), 'Selected radio child determines latest date');
    $r = $estimate(array($select => $selA, $multi => array($ids[$multi][$a->getId()], $ids[$multi][$b->getId()])));
    bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(3, 5), 'Multi-select components combined');
    bundleAssert($estimate(array($select => array($selA, $selB))), null, 'Single-choice option rejects multiple selections');
    bundleAssert($estimate(array($select => $selA, $checkbox => array($ids[$checkbox][$a->getId()], $ids[$checkbox][$a->getId()]))), null, 'Duplicate selections rejected');
    bundleAssert($estimate(array($select => $ids[$checkbox][$a->getId()])), null, 'Cross-option selection rejected');
    $foreignLoaded = bundleLoad($foreign->getId());
    $foreignType = $foreignLoaded->getTypeInstance(true);
    $foreignIds = $foreignType->getOptionsIds($foreignLoaded);
    $foreignSelection = $foreignType->getSelectionsCollection($foreignIds, $foreignLoaded)->getFirstItem()->getSelectionId();
    bundleAssert($estimate(array($select => $foreignSelection)), null, 'Foreign-parent selection rejected');
    bundleAssert($estimate(array($select => $selA), 1, array('bundle_option_qty' => array($select => array(2)))), null, 'Nested quantities rejected');
    bundleAssert($estimate(array($select => $selA), 13), null, 'Warehouse shortfall never promises delivery');
    bundleAssert($estimate(array($select => $selA), 1.5), null, 'Fractional bundle quantity rejected');
    $shared = array($select => $selA, $checkbox => array($ids[$checkbox][$a->getId()]));
    $stock = Mage::getModel('cataloginventory/stock_item')->loadByProduct($a);
    $stock->setUseConfigMinSaleQty(0)->setMinSaleQty(2)->save();
    bundleAssert($stock->checkQuoteItemQty(1, 3, 1)->getErrorCode(), 'qty_min', 'Native minimum rejects first component');
    bundleAssert($estimate($shared), null, 'Aggregated quantity cannot satisfy a component minimum');
    $r = $estimate($shared, 1, array('bundle_option_qty' => array($select => 2)));
    bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(5, 7), 'Valid component minima keep shared stock aggregated');
    $stock->setMinSaleQty(1)->setUseConfigMaxSaleQty(0)->setMaxSaleQty(2)->save();
    $r = $estimate($shared, 1, array('bundle_option_qty' => array($select => 2)));
    bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(5, 7), 'Aggregate may exceed a per-component maximum');
    bundleAssert($estimate($shared, 1, array('bundle_option_qty' => array($select => 3))), null, 'Component maximum enforced');
    $stock->setMaxSaleQty(10000)->setUseConfigEnableQtyInc(0)->setEnableQtyIncrements(1)
        ->setUseConfigQtyIncrements(0)->setQtyIncrements(2)->save();
    bundleAssert($estimate(array($select => $selA, $radio => $ids[$radio][$a->getId()])), null, 'Two invalid increments do not become valid by aggregation');
    $r = $estimate($shared, 1, array('bundle_option_qty' => array($select => 2)));
    bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(5, 7), 'Valid per-component increments accepted');
    $stock->setEnableQtyIncrements(0)->save();
    $stock = Mage::getModel('cataloginventory/stock_item')->loadByProduct($a);
    $stock->setUseConfigManageStock(0)->setManageStock(1)->setQty(2)->setIsInStock(1)->save();
    bundleAssert($estimate(array($select => $selA), 3), null, 'Core component stock shortfall');
    bundleAssert($estimate(array($select => $selA, $checkbox => array($ids[$checkbox][$a->getId()]))), null, 'Repeated component core stock aggregated');
    $stock->setManageStock(0)->save();
    $stock = Mage::getModel('cataloginventory/stock_item')->loadByProduct($parent);
    $stock->setUseConfigMaxSaleQty(0)->setMaxSaleQty(2)->save();
    bundleAssert($estimate(array($select => $selA), 3), null, 'Parent maximum sale quantity enforced');
    $stock->setMaxSaleQty(10000)->save();
    $scheduled = Mage::getModel('wgmulti/warehouse')->load($warehouses[1]);
    $scheduled->setDeliveryBatchDay(array(2, 5))->setDeliveryBatchCutoff('09:00')->save();
    $component = $service->estimate(bundleLoad($a->getId()), 3);
    $r = $estimate(array($select => $selA), 3);
    bundleAssert(array($r['min_date'] ?? null, $r['max_date'] ?? null), array($component['min_date'], $component['max_date']), 'Weekly component schedule used by bundle');
    $scheduled->setDeliveryBatchDay(array())->setDeliveryBatchCutoff('')->save();
    bundleLoad($b->getId(), 0)->setDeliveryDaysMin(null)->setDeliveryDaysMax(null)->save();
    bundleAssert($estimate(array($select => $selA))['status'] ?? null, 'estimate', 'Unselected unknown lead time ignored');
    bundleAssert($estimate(array($select => $selB)), null, 'Selected unknown lead time never uses parent interval');
    bundleLoad($b->getId(), 0)->setDeliveryDaysMin(3)->setDeliveryDaysMax(5)->save();
    if (Mage::helper('core')->isModuleEnabled('Zengento_Bundle')) {
        Mage::getSingleton('zengento_bundle/quantities')->replace(bundleLoad($parent->getId()), array(
            $selA => array('minimum' => 1, 'maximum' => 5, 'step' => 2),
            $ids[$checkbox][$a->getId()] => array('minimum' => 2, 'maximum' => 2, 'step' => 1),
        ));
        $r = $estimate(array($select => $selA), 1, array('bundle_selection_qty' => array($selA => 3)));
        bundleAssert(array($r['min_days'] ?? null, $r['max_days'] ?? null), array(5, 7), 'Zengento individual component quantity');
        bundleAssert($estimate(array($select => $selA), 1, array('bundle_selection_qty' => array($selA => 2)))['status'] ?? null, 'choose_options', 'Quantity-step rule enforced');
        bundleAssert($estimate(array($select => $selA, $checkbox => array($ids[$checkbox][$a->getId()])), 1,
            array('bundle_selection_qty' => array($ids[$checkbox][$a->getId()] => 3)))['status'] ?? null, 'choose_options', 'Fixed component quantity cannot be overridden');
        $option = Mage::getModel('catalog/product_option')->setProductId($parent->getId())->setStoreId(0)
            ->setTitle('Delivery fixture note')->setType('field')->setIsRequire(0)->setPrice(0)->setPriceType('fixed')->save();
        Mage::getSingleton('zengento_bundle/rules')->replace(bundleLoad($parent->getId()), array(
            $option->getId() => array('version' => 1, 'required' => true, 'match' => 'any',
                'conditions' => array(array('option_id' => $select, 'selection_ids' => array($selB)))),
        ));
        bundleAssert($estimate(array($select => $selB))['status'] ?? null, 'choose_options', 'Conditional required field enforced');
        $r = $estimate(array($select => $selB), 1, array('options' => array($option->getId() => 'Fixture text')));
        bundleAssert($r['status'] ?? null, 'estimate', 'Conditional text accepted by native bundle preparation');
    }
    if ($prepare) {
        $data = array('products' => array((int)$a->getId(), (int)$b->getId(), (int)$parent->getId(), (int)$foreign->getId()),
            'warehouses' => $warehouses, 'parent' => (int)$parent->getId(), 'select' => $select, 'checkbox' => $checkbox,
            'radio' => $radio, 'multi' => $multi, 'a' => (int)$a->getId(), 'b' => (int)$b->getId(), 'selections' => $ids);
        file_put_contents($manifest, json_encode($data, JSON_THROW_ON_ERROR));
        $db->commit();
        echo json_encode($data), "\n";
    } else { $db->rollBack(); }
    echo "PASS: bundle selections, quantities, shared stock, native validation and Zengento rules. No quotes, orders or emails.\n";
} catch (Throwable $e) {
    $db->rollBack();
    if ($prepare && is_file($manifest)) { unlink($manifest); }
    throw $e;
}
