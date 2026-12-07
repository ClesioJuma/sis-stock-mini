<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Sample additive migration 002: adds expiry_date column to stock_items.
 * Copy to application/migrations/ to test v1.1.0 upgrade.
 */
class Migration_Add_expiry_date extends CI_Migration
{
    public function up()
    {
        if ($this->db->table_exists('stock_items') && !$this->db->field_exists('expiry_date', 'stock_items')) {
            $this->dbforge->add_column('stock_items', array(
                'expiry_date' => array(
                    'type' => 'DATE',
                    'null' => true,
                    'after' => 'unit',
                ),
            ));
        }
    }

    public function down()
    {
        // Forward-only migration policy: destructive rollback disabled.
    }
}
