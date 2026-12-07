<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Sample additive migration 004: adds location_note column to stock_items.
 */
class Migration_Add_location_note extends CI_Migration
{
    public function up()
    {
        if ($this->db->table_exists('stock_items') && !$this->db->field_exists('location_note', 'stock_items')) {
            $this->dbforge->add_column('stock_items', array(
                'location_note' => array(
                    'type' => 'VARCHAR',
                    'constraint' => '120',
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
