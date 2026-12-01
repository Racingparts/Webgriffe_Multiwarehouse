<?php

$installer = $this;
$table = $installer->getTable('wgmulti/warehouse');
$columns = array(
    'delivery_batch_day' => array('type' => Varien_Db_Ddl_Table::TYPE_SMALLINT, 'unsigned' => true),
    'delivery_batch_cutoff' => array('type' => Varien_Db_Ddl_Table::TYPE_TEXT, 'length' => 5),
);
foreach ($columns as $field => $definition) {
    if (!$installer->getConnection()->tableColumnExists($table, $field)) {
        $installer->getConnection()->addColumn($table, $field,
            array_merge($definition, array('nullable' => true, 'default' => null, 'comment' => $field)));
    }
}
