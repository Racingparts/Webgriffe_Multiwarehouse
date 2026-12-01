<?php
/**
 * Created by PhpStorm.
 * User: alessandro
 * Date: 10/2/14
 * Time: 4:32 PM
 */ 
class Webgriffe_Multiwarehouse_Model_Warehouse extends Mage_Core_Model_Abstract
{

    protected function _beforeSave()
    {
        $calendar = Mage::getModel('wgmulti/delivery_calendar');
        $fields = array('delivery_days_min', 'delivery_days_max', 'delivery_batch_day', 'delivery_batch_cutoff');
        $keys = array_flip($fields);
        $changes = array_intersect_key($this->getData(), $keys);
        $saved = array();
        // Partial model updates must validate against stored values without rewriting omitted fields.
        if ($this->getId() && count($changes) < count($fields)) {
            $saved = array_intersect_key(Mage::getModel('wgmulti/warehouse')->load($this->getId())->getData(), $keys);
        }
        $delivery = array_replace(array_fill_keys($fields, null), $saved, $changes);
        if (!$calendar->validateInterval($delivery['delivery_days_min'], $delivery['delivery_days_max'])) {
            Mage::throwException(Mage::helper('wgmulti')->__('Enter both delivery limits as whole numbers from 0 to 365, with minimum not greater than maximum.'));
        }
        if (!$calendar->validWeekly($delivery['delivery_batch_day'], $delivery['delivery_batch_cutoff'])
            || ($calendar->weeklyDays($delivery['delivery_batch_day']) !== array()
                && $calendar->interval($delivery['delivery_days_min'], $delivery['delivery_days_max']) === null)) {
            Mage::throwException(Mage::helper('wgmulti')->__('Select weekly batch days, an HH:MM cutoff and both delivery limits, or leave both weekly fields blank.'));
        }
        if ($this->hasData('delivery_batch_day')) {
            $days = $calendar->weeklyDays($delivery['delivery_batch_day']);
            $this->setDeliveryBatchDay($days ? implode(',', $days) : null);
        }
        foreach ($fields as $field) {
            if ($this->getData($field) === '') {
                $this->setData($field, null);
            }
        }
        $this->setUpdatedAt(Mage::getSingleton('core/date')->gmtDate());
        if ($this->isObjectNew() && null === $this->getCreatedAt()) {
            $this->setCreatedAt(Mage::getSingleton('core/date')->gmtDate());
        }
        return parent::_beforeSave();
    }

    protected function _construct()
    {
        $this->_init('wgmulti/warehouse');
    }

    // Implement validation logic to be called before Admin Panel save action
    public function validate()
    {
        $collection = $this->getCollection()
            ->addFieldToFilter('id', array('neq' => $this->getId()))
            ->addFieldToFilter('code', $this->getCode());
        if ($collection->getSize() > 0) {
            return array(Mage::helper('wgmulti')->__('A Warehouse with the same Code already exists'));
        }
        return array();
    }

}
