<?php

$installer = $this;
$installer->getConnection()->modifyColumn($installer->getTable('wgmulti/warehouse'), 'delivery_batch_day', array(
    'type' => Varien_Db_Ddl_Table::TYPE_TEXT, 'length' => 13,
    'nullable' => true, 'default' => null, 'comment' => 'Weekly batch weekdays, comma separated (ISO 1-7)',
));
