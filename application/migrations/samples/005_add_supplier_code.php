<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Sample additive migration 005: adds supplier_code column to stock_items.
 */
class Migration_Add_supplier_code extends CI_Migration
{
    public function up()
    {
        if ($this->db->table_exists('stock_items') && !$this->db->field_exists('supplier_code', 'stock_items')) {
            $this->dbforge->add_column('stock_items', array(
                'supplier_code' => array(
                    'type' => 'VARCHAR',
                    'constraint' => '40',
                    'null' => true,
                ),
            ));
        }
    }

    public function down()
    {
        // Forward-only migration policy: destructive rollback disabled.
    }
}
