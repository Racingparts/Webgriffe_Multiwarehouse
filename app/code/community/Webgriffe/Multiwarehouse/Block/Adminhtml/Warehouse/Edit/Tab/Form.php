<?php
class Webgriffe_Multiwarehouse_Block_Adminhtml_Warehouse_Edit_Tab_Form
    extends Mage_Adminhtml_Block_Widget_Form
{
    protected function _prepareForm()
    {
        $id = $this->getRequest()->getParam('id');

        $form = new Varien_Data_Form();
        $this->setForm($form);

        $fieldsetBasic = $form->addFieldset('wgmulti_form_general', array('legend' => $this->__('General')));

        /**
         * If needed, write here any specific code before form initialization
         */
        if ($id) // existing item
        {
        }
        else // new item
        {
        }

        $fieldsetBasic->addField('code', 'text', array(
                'name' => 'code',
                'label' => $this->__('Code'),
                'class' => 'required-entry',
                'required' => true,
            ));

        $fieldsetBasic->addField('name', 'text', array(
                'name' => 'name',
                'label' => $this->__('Name'),
                'class' => 'required-entry',
                'required' => true,
            ));

        $fieldsetBasic->addField('position', 'text', array(
                'name' => 'position',
                'label' => $this->__('Position'),
                'class' => 'required-entry validate-number',
                'required' => true,
            ));

        $fieldsetBasic->addField('frontend_label', 'text', array(
                'name' => 'frontend_label',
                'label' => $this->__('Frontend label'),
            ));

        $fieldsetBasic->addField('frontend_label_css', 'text', array(
                'name' => 'frontend_label_css',
                'label' => $this->__('Frontend label css'),
            ));

        $fieldsetBasic->addField('frontend_list_label', 'text', array(
                'name' => 'frontend_list_label',
                'label' => $this->__('Frontend list label'),
            ));

        $fieldsetBasic->addField('frontend_list_label_css', 'text', array(
                'name' => 'frontend_list_label_css',
                'label' => $this->__('Frontend list label css'),
            ));

        $fieldsetBasic->addField('frontend_description', 'text', array(
                'name' => 'frontend_description',
                'label' => $this->__('Frontend description'),
            ));

        $delivery = $form->addFieldset('wgmulti_delivery', array('legend' => $this->__('Delivery estimate')));
        foreach (array('min' => 'Minimum delivery time (business days)', 'max' => 'Maximum delivery time (business days)') as $bound => $label) {
            $delivery->addField('delivery_days_' . $bound, 'text', array(
                'name' => 'delivery_days_' . $bound, 'label' => $this->__($label),
                'class' => 'validate-digits', 'required' => false,
                'note' => $this->__('Optional pair, 0-365 business days. Total time until delivery to the customer.'),
            ));
        }

        $days = array();
        foreach (array(1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday') as $day => $label) {
            $days[] = array('value' => $day, 'label' => $this->__($label));
        }
        $delivery->addField('delivery_batch_day', 'multiselect', array(
            'name' => 'delivery_batch_day', 'label' => $this->__('Weekly batch days'), 'values' => $days,
            'can_be_empty' => true, 'size' => 7,
            'note' => $this->__('Select one or more days. Leave the days and cutoff empty to disable weekly scheduling.'),
        ));
        $delivery->addField('delivery_batch_cutoff', 'text', array(
            'name' => 'delivery_batch_cutoff', 'label' => $this->__('Weekly batch cutoff'),
            'note' => $this->__('HH:MM in the store timezone, shared by all selected days. Delivery limits start from the next available batch.'),
        ));

        if (Mage::getSingleton('adminhtml/session')->getWarehouseData())
        {
            $form->setValues(Mage::getSingleton('adminhtml/session')->getWarehouseData());
            Mage::getSingleton('adminhtml/session')->setWarehouseData(null);
        }
        elseif (Mage::registry('item_data'))
        {
            $form->setValues(Mage::registry('item_data')->getData());
        }

        return parent::_prepareForm();
    }
}
