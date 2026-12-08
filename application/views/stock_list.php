<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SIS Stock Mini — Controlo de Lotes (<?php echo htmlspecialchars($app_version, ENT_QUOTES, 'UTF-8'); ?>)</title>
    <link rel="stylesheet" href="<?php echo base_url('assets/vendor/bootstrap/css/bootstrap.min.css'); ?>">
    <style>
        body { padding-top: 20px; padding-bottom: 40px; background: #f7f9fb; }
        .badge-version { background-color: #2c3e50; font-size: 13px; padding: 5px 10px; }
        .panel-heading strong { font-size: 15px; }
    </style>
</head>
<body>
<div class="container">
    <div class="page-header" style="margin-top:0;">
        <div class="pull-right" style="margin-top:8px;">
            <span class="label badge-version">Versão: <?php echo htmlspecialchars($app_version, ENT_QUOTES, 'UTF-8'); ?></span>
            <span class="label label-info" style="font-size:13px;padding:5px 10px;">
                Schema BD: v<?php echo (int) $db_version; ?> / Disco: v<?php echo (int) $disk_version; ?>
            </span>
        </div>
        <h1>SIS Stock Mini <small>Lotes de Medicamentos (Dados Sintéticos)</small></h1>
    </div>

    <div class="well well-sm">
        <strong>Endpoints de Operação &amp; Deploy:</strong>
        <a href="<?php echo site_url('health'); ?>" class="btn btn-xs btn-success">GET /health</a>
        <a href="<?php echo site_url('migration/status'); ?>" class="btn btn-xs btn-info">GET /migration/status</a>
        <a href="<?php echo site_url('migration/sync'); ?>" class="btn btn-xs btn-primary">GET /migration/sync</a>
        <a href="<?php echo site_url('migration/safe_catchup'); ?>" class="btn btn-xs btn-warning">GET /migration/safe_catchup</a>
    </div>

    <?php if ($msg !== ''): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <?php if ($err !== ''): ?>
        <div class="alert alert-danger"><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if (!$table_ready): ?>
        <div class="alert alert-warning">
            <strong>Tabela <code>stock_items</code> ainda não criada.</strong>
            Execute <a href="<?php echo site_url('migration/sync'); ?>">/migration/sync</a> para aplicar a migração inicial.
        </div>
    <?php else: ?>
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Registar Novo Lote Sintético</strong></div>
            <div class="panel-body">
                <form method="post" action="<?php echo site_url('stock/create'); ?>" class="form-inline">
                    <div class="form-group" style="margin-right:8px;margin-bottom:8px;">
                        <label class="sr-only" for="medicine_name">Medicamento</label>
                        <select class="form-control" id="medicine_name" name="medicine_name" required>
                            <option value="">-- Medicamento --</option>
                            <option value="Paracetamol 500mg">Paracetamol 500mg</option>
                            <option value="Ibuprofeno 400mg">Ibuprofeno 400mg</option>
                            <option value="Amoxicilina 500mg">Amoxicilina 500mg</option>
                            <option value="Soro Fisiológico 0.9%">Soro Fisiológico 0.9%</option>
                            <option value="Metformina 850mg">Metformina 850mg</option>
                            <option value="Omeprazol 20mg">Omeprazol 20mg</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-right:8px;margin-bottom:8px;">
                        <label class="sr-only" for="batch_code">Lote</label>
                        <input type="text" class="form-control" id="batch_code" name="batch_code" value="LOTE-SYN-<?php echo date('His'); ?>" placeholder="Código Lote (ex.: LOTE-SYN-004)" required maxlength="50">
                    </div>
                    <div class="form-group" style="margin-right:8px;margin-bottom:8px;">
                        <label class="sr-only" for="quantity">Quantidade</label>
                        <input type="number" class="form-control" id="quantity" name="quantity" placeholder="Qtd" min="0" value="10" required style="width:90px;">
                    </div>
                    <div class="form-group" style="margin-right:8px;margin-bottom:8px;">
                        <label class="sr-only" for="unit">Unidade</label>
                        <select class="form-control" id="unit" name="unit" required style="width:120px;">
                            <option value="Caixa" selected>Caixa</option>
                            <option value="Frasco">Frasco</option>
                            <option value="Comprimido">Comprimido</option>
                            <option value="Ampola">Ampola</option>
                            <option value="Unidade">Unidade</option>
                        </select>
                    </div>
                    <?php if (in_array('expiry_date', $optional_columns, true)): ?>
                        <div class="form-group" style="margin-right:8px;margin-bottom:8px;">
                            <input type="date" class="form-control" name="expiry_date" title="Validade">
                        </div>
                    <?php endif; ?>
                    <?php if (in_array('min_stock', $optional_columns, true)): ?>
                        <div class="form-group" style="margin-right:8px;margin-bottom:8px;">
                            <input type="number" class="form-control" name="min_stock" placeholder="Stock mín." min="0" style="width:110px;">
                        </div>
                    <?php endif; ?>
                    <?php if (in_array('location_note', $optional_columns, true)): ?>
                        <div class="form-group" style="margin-right:8px;margin-bottom:8px;">
                            <input type="text" class="form-control" name="location_note" placeholder="Prateleira / Local" maxlength="120">
                        </div>
                    <?php endif; ?>
                    <?php if (in_array('supplier_code', $optional_columns, true)): ?>
                        <div class="form-group" style="margin-right:8px;margin-bottom:8px;">
                            <input type="text" class="form-control" name="supplier_code" placeholder="Cód. Fornecedor" maxlength="40">
                        </div>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary" style="margin-bottom:8px;">Adicionar Lote</button>
                </form>
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Lotes em Stock (<?php echo count($items); ?>)</strong></div>
            <div class="table-responsive">
                <table class="table table-striped table-bordered" style="margin-bottom:0;">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Medicamento</th>
                            <th>Lote</th>
                            <th>Quantidade</th>
                            <th>Unidade</th>
                            <?php if (in_array('expiry_date', $optional_columns, true)): ?><th>Validade</th><?php endif; ?>
                            <?php if (in_array('min_stock', $optional_columns, true)): ?><th>Stock Mín.</th><?php endif; ?>
                            <?php if (in_array('location_note', $optional_columns, true)): ?><th>Localização</th><?php endif; ?>
                            <?php if (in_array('supplier_code', $optional_columns, true)): ?><th>Fornecedor</th><?php endif; ?>
                            <th>Ajuste Rápido</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($items)): ?>
                            <tr><td colspan="10" class="text-center text-muted">Nenhum lote registado.</td></tr>
                        <?php else: ?>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td><?php echo (int) $item['id']; ?></td>
                                    <td><?php echo htmlspecialchars($item['medicine_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><code><?php echo htmlspecialchars($item['batch_code'], ENT_QUOTES, 'UTF-8'); ?></code></td>
                                    <td><strong><?php echo (int) $item['quantity']; ?></strong></td>
                                    <td><?php echo htmlspecialchars($item['unit'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <?php if (in_array('expiry_date', $optional_columns, true)): ?>
                                        <td><?php echo htmlspecialchars((string) $item['expiry_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <?php endif; ?>
                                    <?php if (in_array('min_stock', $optional_columns, true)): ?>
                                        <td><?php echo (int) $item['min_stock']; ?></td>
                                    <?php endif; ?>
                                    <?php if (in_array('location_note', $optional_columns, true)): ?>
                                        <td><?php echo htmlspecialchars((string) $item['location_note'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <?php endif; ?>
                                    <?php if (in_array('supplier_code', $optional_columns, true)): ?>
                                        <td><?php echo htmlspecialchars((string) $item['supplier_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <?php endif; ?>
                                    <td>
                                        <form method="post" action="<?php echo site_url('stock/adjust/' . (int) $item['id']); ?>" style="display:inline;">
                                            <input type="hidden" name="delta" value="-1">
                                            <button type="submit" class="btn btn-xs btn-default">-1</button>
                                        </form>
                                        <form method="post" action="<?php echo site_url('stock/adjust/' . (int) $item['id']); ?>" style="display:inline;">
                                            <input type="hidden" name="delta" value="1">
                                            <button type="submit" class="btn btn-xs btn-primary">+1</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <footer class="text-muted" style="margin-top:20px;font-size:12px;">
        SIS Stock Mini &middot; Stack PHP 7.0 + CodeIgniter 3 + MySQL 8 + Bootstrap 3 (offline) &middot;
        Versão em execução: <strong><?php echo htmlspecialchars($app_version, ENT_QUOTES, 'UTF-8'); ?></strong>
    </footer>
</div>
<script src="<?php echo base_url('assets/vendor/jquery/jquery.min.js'); ?>"></script>
<script src="<?php echo base_url('assets/vendor/bootstrap/js/bootstrap.min.js'); ?>"></script>
</body>
</html>
