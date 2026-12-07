<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Sample additive migration 003: adds min_stock column to stock_items.
 */
class Migration_Add_min_stock extends CI_Migration
{
    public function up()
    {
        if ($this->db->table_exists('stock_items') && !$this->db->field_exists('min_stock', 'stock_items')) {
            $this->dbforge->add_column('stock_items', array(
                'min_stock' => array(
                    'type' => 'INT',
                    'constraint' => 11,
                    'default' => 10,
                    'null' => false,
                ),
            ));
        }
    }

    public function down()
    {
        // Forward-only migration policy: destructive rollback disabled.
    }
}
