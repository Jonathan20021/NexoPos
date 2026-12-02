<?php
/**
 * Administración → Informe de integración.
 *
 * Lo que ya tiene el sistema y lo que le falta a Importers para dar la
 * integración por cerrada, calculado con la base del servidor donde se abre
 * (includes/informe_integracion.php). Se lee aquí y se descarga en Word con el
 * logo de Kyros, firmado por quien lo prepara.
 */
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/informe_integracion.php';
require_perm('configuracion.ver');

// Logo de Kyros para el Word. Solo PNG o JPG: es lo que Word incrusta sin convertir.
if (isPost() && post('accion') === 'logo_kyros') {
    verify_csrf();
    require_perm('configuracion.editar');
    $f = $_FILES['logo'] ?? null;
    try {
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Elige un archivo de imagen.');
        if ($f['size'] > 3 * 1024 * 1024) throw new RuntimeException('La imagen supera los 3 MB.');
        $info = @getimagesize($f['tmp_name']);
        $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg'][$info[2] ?? 0] ?? null;
        if (!$ext) throw new RuntimeException('Usa un PNG (mejor con fondo transparente) o un JPG.');
        if (!is_dir(ii_dir_logos()) && !@mkdir(ii_dir_logos(), 0775, true)) throw new RuntimeException('No se pudo crear la carpeta del logo.');
        foreach (glob(ii_dir_logos() . '/kyros-logo.*') ?: [] as $viejo) @unlink($viejo);
        if (!move_uploaded_file($f['tmp_name'], ii_dir_logos() . '/kyros-logo.' . $ext)) throw new RuntimeException('No se pudo guardar el logo.');
        audit('configuracion', 'editar', 'Cargó el logo de Kyros para el informe de integración');
        flash('success', 'Logo de Kyros guardado. Ya sale en el Word.');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('modules/admin/informe_integracion.php');
}

$d = ii_diagnostico();

if (get('descargar') === '1') {
    $ruta = ii_word($d);
    audit('configuracion', 'ver', 'Descargó el informe de integración en Word');
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="Informe_integracion_NexoPOS_' . date('Y-m-d') . '.docx"');
    header('Content-Length: ' . filesize($ruta));
    readfile($ruta);
    @unlink($ruta);
    exit;
}

$est = ii_estados();
$c = $d['resumen']['conteo'];
$logoKyros = ii_logo_kyros();
$badge = fn(string $estado) => badge($est[$estado][0], $est[$estado][3]);

$acciones = '<a href="?descargar=1" class="btn btn-primary">' . icon('download', 'w-4 h-4') . ' Descargar en Word</a>';
layout_start('Informe de integración', 'Lo que ya tiene el sistema y lo que falta por parte de Importers', $acciones);
?>

<div class="grid grid-cols-2 lg:grid-cols-5 gap-4 mb-5">
  <div class="card p-5 col-span-2 lg:col-span-1">
    <p class="text-xs uppercase tracking-wider font-bold text-slate-400">Avance de la información</p>
    <p class="text-4xl font-extrabold text-slate-800 mt-1"><?= (int) $d['resumen']['avance'] ?>%</p>
    <div class="h-2 rounded-full bg-slate-100 mt-3 overflow-hidden"><div class="h-full bg-blue-600 rounded-full" style="width: <?= (int) $d['resumen']['avance'] ?>%"></div></div>
  </div>
  <?php foreach ([II_OK, II_PARCIAL, II_FALTA, II_CONFIRMAR] as $k): ?>
    <div class="card p-5">
      <p class="text-xs uppercase tracking-wider font-bold text-slate-400"><?= e($est[$k][0]) ?></p>
      <p class="text-3xl font-extrabold mt-1" style="color:#<?= e($est[$k][2]) ?>"><?= (int) $c[$k] ?></p>
    </div>
  <?php endforeach; ?>
</div>

<div class="card p-5 mb-5 flex flex-col md:flex-row md:items-center gap-4">
  <div class="flex-1 min-w-0">
    <p class="font-bold text-slate-800">Preparado por <?= e(II_AUTOR) ?> · <?= e(II_CARGO) ?>, <?= e(II_EMPRESA) ?></p>
    <p class="text-sm text-slate-500 mt-0.5">Datos de esta base al <?= e(date('d/m/Y h:i A', strtotime($d['fecha']))) ?>. Cada descarga recalcula los estados con lo que se haya cargado.</p>
  </div>
  <div class="flex items-center gap-3 shrink-0">
    <?php if ($logoKyros): ?>
      <span class="text-xs text-emerald-600 font-semibold flex items-center gap-1"><?= icon('check', 'w-4 h-4') ?> Logo de Kyros cargado</span>
    <?php else: ?>
      <span class="text-xs text-amber-600 font-semibold">Sin logo de Kyros: el Word lleva el nombre en texto</span>
    <?php endif; ?>
    <?php if (can('configuracion.editar')): ?>
      <form method="post" enctype="multipart/form-data" class="flex items-center gap-2">
        <?= csrf_field() ?><input type="hidden" name="accion" value="logo_kyros">
        <label class="btn btn-ghost btn-sm cursor-pointer"><?= icon('plus', 'w-3.5 h-3.5') ?> <?= $logoKyros ? 'Cambiar logo' : 'Subir logo de Kyros' ?>
          <input type="file" name="logo" accept="image/png,image/jpeg" class="hidden" onchange="this.form.submit()">
        </label>
      </form>
    <?php endif; ?>
  </div>
</div>

<?php foreach ($d['areas'] as $i => $a): if (!$a['items']) continue; ?>
  <div class="card mb-5 overflow-hidden">
    <div class="px-5 pt-5 pb-3"><h3 class="font-bold text-slate-800"><?= $i + 1 ?>. <?= e($a['titulo']) ?></h3></div>
    <div class="overflow-x-auto">
      <table class="data-table table-fixed min-w-[760px]">
        <thead><tr><th class="w-[20%]">Tema</th><th class="w-[13%]">Estado</th><th class="w-[33%]">Cómo está hoy</th><th class="w-[34%]">Qué necesitamos</th></tr></thead>
        <tbody>
          <?php foreach ($a['items'] as $it): ?>
            <tr>
              <td class="font-semibold text-slate-700 align-top"><?= e($it['tema']) ?></td>
              <td class="align-top"><?= $badge($it['estado']) ?></td>
              <td class="text-sm text-slate-600 align-top"><?= e($it['detalle']) ?></td>
              <td class="text-sm text-slate-600 align-top">
                <?php if ($it['estado'] !== II_OK): ?>
                  <?= e($it['necesitamos']) ?>
                  <?php if ($it['responsable']): ?><span class="block text-xs text-slate-400 mt-1">Responsable: <?= e($it['responsable']) ?></span><?php endif; ?>
                <?php else: ?><span class="text-slate-300">—</span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endforeach; ?>

<div class="card mb-5 overflow-hidden">
  <div class="px-5 pt-5 pb-3">
    <h3 class="font-bold text-slate-800">Por marca</h3>
    <p class="text-xs text-slate-400 mt-0.5">Productos activos de cada marca y lo que les falta</p>
  </div>
  <div class="overflow-x-auto">
    <table class="data-table">
      <thead><tr><th>Marca</th><th class="text-right">Productos</th><th class="text-right" title="En la tienda de la marca, pero sin la marca asignada">Sin marca asignada</th><th class="text-right">Sin precio</th><th class="text-right">Sin costo</th>
        <th class="text-right">Sin código de barras</th><th class="text-right">Sin categoría</th><th class="text-right" title="Productos a los que nunca se les ha registrado inventario">Sin existencia cargada</th>
        <th class="text-right">Ventas 12 meses</th><th>Estado</th></tr></thead>
      <tbody>
        <?php foreach ($d['marcas'] as $m):
          $n = fn($v) => (int) $v > 0 ? '<span class="text-rose-600 font-semibold">' . ii_n($v) . '</span>' : '<span class="text-slate-300">—</span>'; ?>
          <tr>
            <td class="font-semibold text-slate-700"><?= e($m['nombre']) ?></td>
            <td class="text-right tabular-nums"><?= ii_n($m['productos']) ?></td>
            <td class="text-right tabular-nums"><?= $n($m['sin_marca_asignada']) ?></td>
            <td class="text-right tabular-nums"><?= $n($m['sin_precio']) ?></td>
            <td class="text-right tabular-nums"><?= $n($m['sin_costo']) ?></td>
            <td class="text-right tabular-nums"><?= $n($m['sin_barras']) ?></td>
            <td class="text-right tabular-nums"><?= $n($m['sin_categoria']) ?></td>
            <td class="text-right tabular-nums"><?= $n($m['sin_existencia']) ?></td>
            <td class="text-right tabular-nums text-slate-500"><?= $m['tickets_12m'] ? money($m['neto_12m']) : '—' ?></td>
            <td><?= $badge($m['estado']) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$d['marcas']): ?><tr><td colspan="10" class="text-center text-slate-400 py-6">No hay marcas registradas.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card p-5 mb-5">
  <h3 class="font-bold text-slate-800 mb-3">Lista de entrega por responsable</h3>
  <div class="grid md:grid-cols-2 gap-4">
    <?php foreach ($d['entrega'] as $resp => $items): ?>
      <div class="rounded-xl border border-slate-200 p-4">
        <p class="font-semibold text-slate-700 mb-2"><?= e($resp) ?> <span class="text-xs text-slate-400 font-normal">· <?= count($items) ?></span></p>
        <ul class="space-y-2">
          <?php foreach ($items as $x): ?>
            <li class="text-sm flex gap-2">
              <span class="mt-0.5 shrink-0 w-3.5 h-3.5 rounded border border-slate-300"></span>
              <span class="text-slate-600"><strong class="text-slate-700"><?= e($x['tema']) ?>:</strong> <?= e($x['que']) ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<?php layout_end(); ?>
