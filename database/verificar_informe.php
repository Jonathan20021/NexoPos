<?php
/**
 * Verificación del informe de integración contra la base real.
 *
 *   php database/verificar_informe.php
 *
 * Imprime dos cosas para poder compararlas línea a línea:
 *   A) los datos CRUDOS, leídos con consultas propias y sencillas, sin pasar
 *      por la lógica del informe;
 *   B) lo que el informe concluye de cada tema (estado y detalle).
 * Si B dice algo que A no sostiene, el informe tiene un fallo.
 *
 * SOLO LEE: no escribe nada en la base. Solo se ejecuta por consola (cPanel →
 * Terminal o SSH). No imprime contraseñas, claves ni tokens; los correos salen
 * enmascarados.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/includes/informe_integracion.php';

$h = fn(string $t) => print("\n=== $t ===\n");
// Relleno por caracteres y no por bytes: con tildes, printf("%-38s") descuadra la columna.
$pad = fn(string $s, int $n) => $s . str_repeat(' ', max(1, $n - mb_strlen($s)));
$l = fn(string $k, $v) => print('  ' . $pad($k, 40) . (is_bool($v) ? ($v ? 'sí' : 'no') : (string) $v) . "\n");
$tab = fn(string $t) => act_tabla($t);
$col = fn(string $t, string $c) => act_columna($t, $c);
$mascara = function (?string $mail): string {
    $mail = (string) $mail;
    if (!str_contains($mail, '@')) return $mail === '' ? '(vacío)' : '(sin @)';
    [$u, $d] = explode('@', $mail, 2);
    return mb_substr($u, 0, 1) . str_repeat('*', max(1, mb_strlen($u) - 1)) . '@' . $d;
};
$filas = function (string $sql, array $p = []) {
    foreach (qAll($sql, $p) as $r) echo '  · ' . implode(' | ', array_map(fn($v) => $v === null ? '∅' : (string) $v, $r)) . "\n";
};

echo "Verificación del informe de integración · " . date('Y-m-d H:i') . " · base " . DB_NAME . "\n";
echo "Versión: " . trim(str_replace("\n", ' ', (string) @file_get_contents(dirname(__DIR__) . '/assets/version.txt'))) . "\n";

/* ============================================================ A */
echo "\n################  A) DATOS CRUDOS  ################\n";

$h('Empresa');
$e = qOne("SELECT * FROM empresa ORDER BY id LIMIT 1") ?: [];
foreach (['nombre', 'rnc', 'direccion', 'telefono', 'logo', 'tienda_activa', 'link_pago',
          'ecf_nombre_comercial', 'ecf_municipio', 'ecf_provincia', 'ecf_actividad_economica'] as $c) {
    if (array_key_exists($c, $e)) $l($c, $e[$c] === null || $e[$c] === '' ? '(vacío)' : $e[$c]);
}
$l('email', $mascara($e['email'] ?? ''));

$h('Contabilidad');
echo "  categorías financieras activas (tipo | cantidad):\n";
$filas("SELECT tipo, COUNT(*) FROM categorias_financieras WHERE activo = 1 GROUP BY tipo");
echo "  cuentas (nombre | tipo | saldo_inicial | balance):\n";
$filas("SELECT nombre, tipo, saldo_inicial, balance FROM cuentas_financieras WHERE activo = 1 ORDER BY tipo, nombre");
if ($tab('activos_fijos')) $l('activos fijos', qVal("SELECT COUNT(*) FROM activos_fijos"));

$h('NCF (tipo | prefijo | actual | hasta | vencimiento | activo)');
$filas("SELECT tipo, prefijo, secuencia_actual, secuencia_hasta, vencimiento, activo FROM ncf_secuencias ORDER BY prefijo, tipo");

$h('e-CF');
if ($tab('ecf_config')) {
    $c = qOne("SELECT activo, ambiente, envio_automatico, usuario, clave, url_produccion, device_id FROM ecf_config WHERE id = 1") ?: [];
    $l('activo (interruptor)', $c['activo'] ?? '∅');
    $l('ambiente', $c['ambiente'] ?? '∅');
    $l('envío automático', $c['envio_automatico'] ?? '∅');
    $l('usuario en la base', trim((string) ($c['usuario'] ?? '')) !== '');
    $l('clave en la base', trim((string) ($c['clave'] ?? '')) !== '');
    $l('usuario en config.local.php', defined('ECF_USUARIO') && ECF_USUARIO !== '');
    $l('clave en config.local.php', defined('ECF_CLAVE') && ECF_CLAVE !== '');
    $l('URL de producción', trim((string) ($c['url_produccion'] ?? '')) !== '' || (defined('ECF_URL_PRODUCCION') && ECF_URL_PRODUCCION !== ''));
    if ($tab('ecf_documentos')) {
        echo "  documentos últimos 30 días (estado | cantidad):\n";
        $filas("SELECT estado, COUNT(*) FROM ecf_documentos WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY estado");
        $l('documentos en total', qVal("SELECT COUNT(*) FROM ecf_documentos"));
    }
} else {
    $l('tabla ecf_config', 'no existe');
}
echo "  métodos de pago (nombre | dgii_tipo_pago | activo):\n";
$filas("SELECT nombre, dgii_tipo_pago, activo FROM metodos_pago ORDER BY id");

$h('Sucursales y cajas');
echo "  (nombre | dirección | teléfono | encargada | provincia e-CF | cajas)\n";
$filas("SELECT s.nombre, COALESCE(s.direccion,'(vacío)'), COALESCE(s.telefono,'(vacío)'), COALESCE(s.encargado,'(vacío)'),
               " . ($col('sucursales', 'ecf_provincia') ? "COALESCE(NULLIF(s.ecf_provincia,''),'(vacío)')" : "'n/a'") . ",
               (SELECT COUNT(*) FROM cajas c WHERE c.sucursal_id = s.id AND c.activo = 1) AS cajas
          FROM sucursales s WHERE s.activo = 1 ORDER BY s.nombre");

$h('Usuarios (usuario | correo | rol | super)');
foreach (qAll("SELECT u.usuario, u.email, r.nombre rol, r.es_super FROM usuarios u JOIN roles r ON r.id = u.rol_id WHERE u.activo = 1 ORDER BY u.usuario") as $u) {
    echo '  · ' . $u['usuario'] . ' | ' . $mascara($u['email']) . ' | ' . $u['rol'] . ' | ' . $u['es_super'] . "\n";
}
echo "  usuarios por sucursal (sucursal | usuarios activos):\n";
$filas("SELECT COALESCE(s.nombre,'(todas las sucursales)'), COUNT(*) FROM usuarios u LEFT JOIN sucursales s ON s.id = u.sucursal_id
         WHERE u.activo = 1 GROUP BY s.id, s.nombre ORDER BY 1");
$adm = qOne("SELECT password_hash FROM usuarios WHERE usuario = 'admin' AND activo = 1");
$l('admin con la contraseña de fábrica', $adm ? password_verify('admin123', (string) $adm['password_hash']) : 'no hay usuario admin');
$l('Resend configurado', function_exists('mail_configurado') && mail_configurado());
$l('APP_PUBLIC_URL', getenv('APP_PUBLIC_URL') ?: '(no definida)');

$h('Catálogo');
$l('productos activos (tipo producto)', qVal("SELECT COUNT(*) FROM productos WHERE activo = 1 AND tipo = 'producto'"));
$l('… sin marca', qVal("SELECT COUNT(*) FROM productos WHERE activo = 1 AND tipo = 'producto' AND marca_id IS NULL"));
$l('… sin ningún movimiento de inventario', qVal("SELECT COUNT(*) FROM productos p WHERE p.activo = 1 AND p.tipo = 'producto' AND NOT EXISTS (SELECT 1 FROM movimientos_inventario m WHERE m.producto_id = p.id)"));
$l('… con existencia > 0 en alguna sucursal', qVal("SELECT COUNT(DISTINCT s.producto_id) FROM inventario_stock s JOIN productos p ON p.id = s.producto_id WHERE p.activo = 1 AND p.tipo = 'producto' AND s.cantidad > 0"));
echo "  por marca (marca | productos | sin precio | sin costo | sin barras | sin categoría | sin movimientos):\n";
$filas("SELECT m.nombre, COUNT(p.id),
               COALESCE(SUM(p.precio_venta <= 0),0), COALESCE(SUM(p.precio_compra <= 0),0),
               COALESCE(SUM(p.id IS NOT NULL AND (p.codigo_barras IS NULL OR p.codigo_barras = '')),0), COALESCE(SUM(p.id IS NOT NULL AND p.categoria_id IS NULL),0),
               COALESCE(SUM(p.id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM movimientos_inventario x WHERE x.producto_id = p.id)),0)
          FROM marcas m LEFT JOIN productos p ON p.marca_id = m.id AND p.activo = 1 AND p.tipo = 'producto'
         WHERE m.activo = 1 GROUP BY m.id, m.nombre ORDER BY m.nombre");
if ($col('productos', 'tienda_id') && $tab('tiendas')) {
    echo "  productos por marca y tienda (marca | tienda | productos | sin movimientos ni existencia):\n";
    $filas("SELECT COALESCE(m.nombre,'(sin marca)'), COALESCE(t.nombre,'(sin tienda)'), COUNT(*),
                   COALESCE(SUM(NOT EXISTS (SELECT 1 FROM movimientos_inventario x WHERE x.producto_id = p.id)
                                AND NOT EXISTS (SELECT 1 FROM inventario_stock s WHERE s.producto_id = p.id AND s.cantidad > 0)),0)
              FROM productos p LEFT JOIN marcas m ON m.id = p.marca_id LEFT JOIN tiendas t ON t.id = p.tienda_id
             WHERE p.activo = 1 AND p.tipo = 'producto' GROUP BY m.id, m.nombre, t.id, t.nombre ORDER BY 1, 2");
}
echo "  proveedores (nombre | rnc | tipo_id" . ($col('proveedores', 'pais_origen') ? ' | país' : '') . "):\n";
$filas("SELECT nombre, COALESCE(rnc,''), tipo_id" . ($col('proveedores', 'pais_origen') ? ", COALESCE(pais_origen,'')" : '') . " FROM proveedores WHERE activo = 1 ORDER BY nombre");
if ($col('monedas', 'venta_auto')) {
    echo "  monedas (código | tasa | venta_auto | margen | activo):\n";
    $filas("SELECT codigo, tasa, venta_auto, venta_margen, activo FROM monedas WHERE es_base = 0");
}
if ($col('productos', 'regulado')) {
    $l('productos regulados', qVal("SELECT COUNT(*) FROM productos WHERE activo = 1 AND regulado = 1"));
    $l('… sin registro sanitario', qVal("SELECT COUNT(*) FROM productos WHERE activo = 1 AND regulado = 1 AND (registro_sanitario IS NULL OR registro_sanitario = '')"));
}

$h('Comercial');
$l('clientes (sin el genérico)', qVal("SELECT COUNT(*) FROM clientes WHERE activo = 1 AND id <> 1"));
$l('… sin cédula/RNC', qVal("SELECT COUNT(*) FROM clientes WHERE activo = 1 AND id <> 1 AND (rnc_cedula IS NULL OR rnc_cedula = '')"));
$l('… sin teléfono', qVal("SELECT COUNT(*) FROM clientes WHERE activo = 1 AND id <> 1 AND (telefono IS NULL OR telefono = '')"));
$l('… sin correo', qVal("SELECT COUNT(*) FROM clientes WHERE activo = 1 AND id <> 1 AND (email IS NULL OR email = '')"));
$l('usuarios no super sin comisión', qVal("SELECT COUNT(*) FROM usuarios u JOIN roles r ON r.id = u.rol_id WHERE u.activo = 1 AND r.es_super = 0 AND u.comision_pct <= 0"));
echo "  ventas por año (año | estado | cantidad):\n";
$filas("SELECT YEAR(fecha), estado, COUNT(*) FROM ventas GROUP BY YEAR(fecha), estado ORDER BY 1, 2");
if ($tab('metas_ventas')) $l('metas de venta vigentes', qVal("SELECT COUNT(*) FROM metas_ventas WHERE periodo_fin >= CURDATE()"));
if ($tab('cockpit_tipos')) {
    $l('tipos con tope de descuento', qVal("SELECT COUNT(*) FROM cockpit_tipos WHERE tope_desc_pct IS NOT NULL"));
    echo "  parámetros del cockpit:\n";
    $filas("SELECT clave, REPLACE(valor, '\n', ' / ') FROM cockpit_parametros ORDER BY clave");
}
if ($tab('kpi_campanas')) $l('campañas KPI', qVal("SELECT COUNT(*) FROM kpi_campanas"));
if ($tab('tiendas')) {
    echo "  marcas comerciales (nombre | logo | teléfono | dirección):\n";
    $filas("SELECT nombre, IF(COALESCE(logo,'')='','sin logo','logo'), IF(COALESCE(telefono,'')='','sin tel','tel'), IF(COALESCE(direccion,'')='','sin dir','dir') FROM tiendas WHERE activo = 1");
}

$h('RR.HH.');
if ($tab('empleados')) {
    echo "  empleados por estado:\n";
    $filas("SELECT estado, COUNT(*) FROM empleados GROUP BY estado");
    $l('… en plantilla sin cédula', qVal("SELECT COUNT(*) FROM empleados WHERE estado <> 'inactivo' AND (cedula IS NULL OR cedula = '')"));
    $l('… en plantilla sin salario', qVal("SELECT COUNT(*) FROM empleados WHERE estado <> 'inactivo' AND (salario IS NULL OR salario <= 0)"));
    $l('… sin fecha de ingreso', qVal("SELECT COUNT(*) FROM empleados WHERE estado <> 'inactivo' AND fecha_ingreso IS NULL"));
    $l('… sin departamento', qVal("SELECT COUNT(*) FROM empleados WHERE estado <> 'inactivo' AND departamento_id IS NULL"));
    $l('… cobra por transferencia sin cuenta', qVal("SELECT COUNT(*) FROM empleados WHERE estado <> 'inactivo' AND metodo_pago = 'transferencia' AND (cuenta_bancaria IS NULL OR cuenta_bancaria = '')"));
    $l('… sin código del reloj', $col('empleados', 'biotime_emp_code') ? qVal("SELECT COUNT(*) FROM empleados WHERE estado <> 'inactivo' AND (biotime_emp_code IS NULL OR biotime_emp_code = '')") : 'columna no existe');
}
if ($col('tss_parametros', 'confirmado_at')) $l('parámetros TSS sin confirmar', qVal("SELECT COUNT(*) FROM tss_parametros WHERE confirmado_at IS NULL"));
if ($tab('jornadas')) $l('horarios (jornadas)', qVal("SELECT COUNT(*) FROM jornadas"));
if ($tab('feriados')) {
    $l('feriados de este año', qVal("SELECT COUNT(*) FROM feriados WHERE YEAR(fecha) = YEAR(CURDATE())"));
    echo "  Semana Santa sembrada (fecha | nombre | automático):\n";
    $filas("SELECT fecha, nombre, automatico FROM feriados WHERE nombre IN ('Viernes Santo','Corpus Christi') ORDER BY fecha");
}
if ($tab('asistencia_marcas')) $filas("SELECT 'marcas del reloj, últimos 30 días', COUNT(*), COUNT(DISTINCT emp_code) FROM asistencia_marcas WHERE fecha >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)");
if (is_file(dirname(__DIR__) . '/includes/biotime.php')) {
    require_once dirname(__DIR__) . '/includes/biotime.php';
    $l('BioTime configurado', function_exists('bioConfigurado') && bioConfigurado());
}

$h('Cambios de base de datos (Administración → Actualizar base de datos)');
foreach (act_estado() as $p) foreach ($p['checks'] as $c) $l($c['nombre'], $c['ok'] ? 'aplicado' : 'FALTA');

/* ============================================================ B */
echo "\n################  B) LO QUE CONCLUYE EL INFORME  ################\n";
$d = ii_diagnostico();
$est = ii_estados();
foreach ($d['areas'] as $a) {
    $h($a['titulo']);
    foreach ($a['items'] as $it) {
        echo '  [' . $pad($est[$it['estado']][0] . ']', 15) . $it['tema'] . "\n      " . $it['detalle'] . "\n";
    }
}
$h('Por marca');
foreach ($d['marcas'] as $m) {
    printf("  [%s %s · %s productos (%s sin la marca asignada)%s\n", $pad($est[$m['estado']][0] . ']', 14), $m['nombre'], $m['productos'], $m['sin_marca_asignada'],
        $m['pendientes'] ? "\n      " . implode("\n      ", $m['pendientes']) : '');
}
$c = $d['resumen']['conteo'];
printf("\nResumen: avance %d%% · completo %d · incompleto %d · pendiente %d · por confirmar %d\n",
    $d['resumen']['avance'], $c[II_OK], $c[II_PARCIAL], $c[II_FALTA], $c[II_CONFIRMAR]);
