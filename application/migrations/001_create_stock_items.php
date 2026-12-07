<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Initial schema migration creating stock_items with synthetic sample rows.
 */
class Migration_Create_stock_items extends CI_Migration
{
    public function up()
    {
        if (!$this->db->table_exists('stock_items')) {
            $this->dbforge->add_field(array(
                'id' => array(
                    'type' => 'INT',
                    'constraint' => 11,
                    'unsigned' => true,
                    'auto_increment' => true,
                ),
                'medicine_name' => array(
                    'type' => 'VARCHAR',
                    'constraint' => '120',
                    'null' => false,
                ),
                'batch_code' => array(
                    'type' => 'VARCHAR',
                    'constraint' => '50',
                    'null' => false,
                ),
                'quantity' => array(
                    'type' => 'INT',
                    'constraint' => 11,
                    'default' => 0,
                    'null' => false,
                ),
                'unit' => array(
                    'type' => 'VARCHAR',
                    'constraint' => '30',
                    'default' => 'Caixa',
                    'null' => false,
                ),
                'created_at' => array(
                    'type' => 'DATETIME',
                    'null' => true,
                ),
                'updated_at' => array(
                    'type' => 'DATETIME',
                    'null' => true,
                ),
            ));
            $this->dbforge->add_key('id', true);
            $this->dbforge->create_table('stock_items', true);
        }

        if ($this->db->count_all('stock_items') === 0) {
            $now = date('Y-m-d H:i:s');
            $this->db->insert_batch('stock_items', array(
                array(
                    'medicine_name' => 'Paracetamol 500mg',
                    'batch_code' => 'LOTE-SYN-001',
                    'quantity' => 120,
                    'unit' => 'Caixa',
                    'created_at' => $now,
                    'updated_at' => $now,
                ),
                array(
                    'medicine_name' => 'Amoxicilina 500mg',
                    'batch_code' => 'LOTE-SYN-002',
                    'quantity' => 85,
                    'unit' => 'Caixa',
                    'created_at' => $now,
                    'updated_at' => $now,
                ),
                array(
                    'medicine_name' => 'Soro Fisiológico 0.9%',
                    'batch_code' => 'LOTE-SYN-003',
                    'quantity' => 40,
                    'unit' => 'Frasco',
                    'created_at' => $now,
                    'updated_at' => $now,
                ),
            ));
        }
    }

    public function down()
    {
        // Forward-only migration policy: destructive rollback disabled.
    }
}
