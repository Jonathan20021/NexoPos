<?php
/**
 * Informe de integración: qué tiene el sistema y qué le falta a Importers
 * para dar la integración por cerrada.
 *
 * Todo lo que dice «falta» sale de la base EN VIVO —la que tenga el servidor
 * donde se genera—, no de una lista escrita a mano que envejece. Lo que no se
 * puede medir desde la base (el catálogo de cuentas del contador, los crons,
 * la certificación con la DGII) se marca «por confirmar» o «falta» con lo que
 * hay que entregar, y quién.
 *
 * Pantalla: Administración → Informe de integración (modules/admin/informe_integracion.php).
 * Word: ii_word() con includes/docx.php.
 */

const II_AUTOR   = 'Jonathan Sandoval';
const II_CARGO   = 'Software Architect';
const II_EMPRESA = 'Kyros Solutions';

const II_OK        = 'ok';
const II_FALTA     = 'falta';
const II_PARCIAL   = 'parcial';
const II_CONFIRMAR = 'confirmar';

/** Etiqueta y colores (fondo, texto) de cada estado, para la pantalla y el Word. */
function ii_estados(): array
{
    return [
        II_OK        => ['Completo',      'E7F6EC', '1E7B45', 'emerald'],
        II_PARCIAL   => ['Incompleto',    'FFF4E0', 'B54708', 'amber'],
        II_FALTA     => ['Pendiente',     'FDECEC', 'B42318', 'rose'],
        II_CONFIRMAR => ['Por confirmar', 'EEF2FF', '3B4A83', 'blue'],
    ];
}

/* ============================================================
 *  Logos
 * ============================================================ */

/** Carpeta del logo de Kyros subido desde la pantalla (assets/uploads no va al repositorio). */
function ii_dir_logos(): string { return dirname(__DIR__) . '/assets/uploads/informe'; }

/**
 * Logo de Kyros: el subido desde la pantalla, si alguien lo cambió, y si no el
 * del repositorio (assets/kyros-logo.png), que es el oficial.
 */
function ii_logo_kyros(): ?string
{
    foreach (glob(ii_dir_logos() . '/kyros-logo.*') ?: [] as $f) return $f;
    foreach (['assets/kyros-logo.png', 'assets/kyros-logo.jpg'] as $f) {
        if (is_file(dirname(__DIR__) . '/' . $f)) return dirname(__DIR__) . '/' . $f;
    }
    return null;
}

/** Logo del cliente: el de Configuración → Empresa, y si no hay, el de Importers del repositorio. */
function ii_logo_cliente(): ?string
{
    $logo = (string) setting('logo', '');
    if ($logo !== '' && is_file(dirname(__DIR__) . '/' . ltrim($logo, '/'))) return dirname(__DIR__) . '/' . ltrim($logo, '/');
    $f = dirname(__DIR__) . '/assets/logo-importers.png';
    return is_file($f) ? $f : null;
}

/* ============================================================
 *  Ayudas
 * ============================================================ */

function ii_item(string $tema, string $estado, string $detalle, string $necesitamos = '', string $responsable = ''): array
{
    return compact('tema', 'estado', 'detalle', 'necesitamos', 'responsable');
}

/** Lo que dejó el instalador y nadie cambió: en producción es un pendiente, no un dato. */
function ii_es_demo(?string $v): bool
{
    $v = mb_strtolower(trim((string) $v));
    if ($v === '') return false;
    foreach (['comercial dominicana srl', '1-31-12345-6', '131123456', '@nexopos.do', 'av. winston churchill #45',
              '809-555-0', 'distribuidora nacional srl', 'importadora del caribe'] as $demo) {
        if (str_contains($v, $demo)) return true;
    }
    return false;
}

/**
 * Revisa campos de una fila y separa los vacíos de los que siguen con el dato
 * de ejemplo del instalador: «falta» y «es de ejemplo» piden cosas distintas.
 * @return array{faltan:string[], ejemplo:string[]}
 */
function ii_campos(array $fila, array $campos): array
{
    $r = ['faltan' => [], 'ejemplo' => []];
    foreach ($campos as $col => $etiqueta) {
        $v = trim((string) ($fila[$col] ?? ''));
        if ($v === '') $r['faltan'][] = $etiqueta;
        elseif (ii_es_demo($v)) $r['ejemplo'][] = $etiqueta;
    }
    return $r;
}

/** «Falta: a, b. De ejemplo: c.» */
function ii_campos_txt(array $c): string
{
    $t = [];
    if ($c['faltan'])  $t[] = 'falta ' . implode(', ', $c['faltan']);
    if ($c['ejemplo']) $t[] = 'con dato de ejemplo: ' . implode(', ', $c['ejemplo']);
    return implode('; ', $t);
}

/** Una oficina o un almacén no vende: no se le pide caja ni personal de tienda. */
function ii_es_oficina(string $nombre): bool
{
    return (bool) preg_match('/oficina|almac[eé]n|bodega|dep[oó]sito|casa matriz|centro de distribuci/i', $nombre);
}

/**
 * «Santo Domingo» no es una dirección: es la ciudad. En el e-CF la dirección de
 * la sucursal sale tal cual como dirección del emisor.
 */
function ii_solo_ciudad(?string $dir): bool
{
    $d = trim((string) $dir);
    if ($d === '') return false;
    if (preg_match('/\d|#|calle|c\/|av\.?\s|avenida|autopista|carretera|km|plaza|mall|local|edif|esq|sector|ensanche|residencial|blvd|boulevard|centro comercial/i', $d)) return false;
    return count(preg_split('/\s+/', $d)) <= 4;
}

function ii_rnc_valido(?string $rnc): bool
{
    $d = preg_replace('/\D/', '', (string) $rnc);
    return strlen($d) === 9 || strlen($d) === 11;
}

function ii_col(string $tabla, string $col): bool  { return act_columna($tabla, $col); }
function ii_tab(string $tabla): bool               { return act_tabla($tabla); }

function ii_n($v): string { return number_format((float) $v, 0, '.', ','); }

/** Une una lista de nombres para un texto: «A, B y 3 más». */
function ii_lista(array $nombres, int $max = 6): string
{
    $nombres = array_values(array_filter(array_map('strval', $nombres), fn($s) => $s !== ''));
    if (!$nombres) return '';
    $vis = array_slice($nombres, 0, $max);
    $resto = count($nombres) - count($vis);
    return implode(', ', $vis) . ($resto > 0 ? ' y ' . $resto . ' más' : '');
}

/* ============================================================
 *  El diagnóstico
 * ============================================================ */

/**
 * @return array{fecha:string, areas:array, marcas:array, tiendas:array, sistema:array, resumen:array, entrega:array}
 */
function ii_diagnostico(): array
{
    $areas = [
        ['clave' => 'empresa',      'titulo' => 'Empresa y datos fiscales',              'items' => ii_area_empresa()],
        ['clave' => 'contabilidad', 'titulo' => 'Contabilidad y catálogo de cuentas',   'items' => ii_area_contabilidad()],
        ['clave' => 'fiscal',       'titulo' => 'Facturación, NCF y e-CF (DGII)',       'items' => ii_area_fiscal()],
        ['clave' => 'operacion',    'titulo' => 'Sucursales, cajas, usuarios y seguridad', 'items' => ii_area_operacion()],
        ['clave' => 'catalogo',     'titulo' => 'Catálogo, inventario y compras',       'items' => ii_area_catalogo()],
        ['clave' => 'comercial',    'titulo' => 'Ventas, clientes, promociones y metas', 'items' => ii_area_comercial()],
        ['clave' => 'rrhh',         'titulo' => 'Recursos humanos y nómina',            'items' => ii_area_rrhh()],
        ['clave' => 'integraciones','titulo' => 'Integraciones y tareas automáticas',   'items' => ii_area_integraciones()],
    ];
    $marcas  = ii_marcas();
    $tiendas = ii_tiendas();

    $conteo = [II_OK => 0, II_PARCIAL => 0, II_FALTA => 0, II_CONFIRMAR => 0];
    foreach ($areas as $a) foreach ($a['items'] as $it) $conteo[$it['estado']]++;
    foreach ($marcas as $m) $conteo[$m['estado']]++;
    $medibles = $conteo[II_OK] + $conteo[II_PARCIAL] + $conteo[II_FALTA];
    $avance = $medibles > 0 ? round(($conteo[II_OK] + 0.5 * $conteo[II_PARCIAL]) / $medibles * 100) : 0;

    return [
        'fecha'   => date('Y-m-d H:i'),
        'areas'   => $areas,
        'marcas'  => $marcas,
        'tiendas' => $tiendas,
        'sistema' => ii_sistema_en_numeros(),
        'resumen' => ['conteo' => $conteo, 'avance' => (int) $avance],
        'entrega' => ii_lista_entrega($areas, $marcas, $tiendas),
    ];
}

/* ---------- 1. Empresa ---------- */
function ii_area_empresa(): array
{
    $e = qOne("SELECT * FROM empresa ORDER BY id LIMIT 1") ?: [];
    $it = [];
    $nombre = trim((string) ($e['nombre'] ?? ''));
    $it[] = ii_item('Razón social', $nombre === '' ? II_FALTA : (ii_es_demo($nombre) ? II_FALTA : II_OK),
        $nombre === '' ? 'Sin registrar.' : (ii_es_demo($nombre) ? "Sigue el dato de ejemplo «{$nombre}»." : $nombre),
        'Razón social exacta como figura en el RNC (sale en facturas y reportes DGII).', 'Contabilidad');
    $rnc = trim((string) ($e['rnc'] ?? ''));
    $it[] = ii_item('RNC de la empresa', !ii_rnc_valido($rnc) || ii_es_demo($rnc) ? II_FALTA : II_OK,
        $rnc === '' ? 'Sin registrar.' : (ii_es_demo($rnc) ? "Sigue el RNC de ejemplo {$rnc}." : (ii_rnc_valido($rnc) ? $rnc : "«{$rnc}» no tiene 9 u 11 dígitos.")),
        'RNC de Importers TyE, S. A.', 'Contabilidad');
    $cc = ii_campos($e, ['direccion' => 'dirección', 'telefono' => 'teléfono', 'email' => 'correo']);
    $malos = count($cc['faltan']) + count($cc['ejemplo']);
    $it[] = ii_item('Dirección, teléfono y correo', $malos ? ($malos === 3 ? II_FALTA : II_PARCIAL) : II_OK,
        $malos ? ucfirst(ii_campos_txt($cc)) . '.' : 'Completos.',
        'Domicilio fiscal, teléfono y correo general de la empresa.', 'Dirección');
    $logo = (string) ($e['logo'] ?? '');
    $logoSistema = is_file(dirname(__DIR__) . '/assets/logo-importers.png');
    $tiendasConLogo = ii_tab('tiendas') ? (int) qVal("SELECT COUNT(*) FROM tiendas WHERE activo = 1 AND COALESCE(logo, '') <> ''") : 0;
    $it[] = ii_item('Logo de la empresa', ($logo !== '' || $logoSistema) ? II_OK : II_PARCIAL,
        ($logo !== '' ? 'Cargado en Configuración → Empresa.' : ($logoSistema ? 'Se usa el logo de Importers que trae el sistema.' : 'Sin logo.'))
        . ($tiendasConLogo ? ' Las facturas de cada marca comercial llevan el logo de su marca (' . $tiendasConLogo . ' con logo).' : ''),
        'Logo oficial en PNG con fondo transparente (alta resolución).', 'Dirección');
    if (array_key_exists('ecf_nombre_comercial', $e)) {
        // Municipio y provincia son los que ubican al emisor (la sucursal los hereda
        // de la empresa). Nombre comercial y actividad económica son opcionales en
        // el formato: si están vacíos el comprobante sale igual.
        $ubic = [];
        foreach (['ecf_municipio' => 'municipio', 'ecf_provincia' => 'provincia'] as $c => $et) {
            if (trim((string) ($e[$c] ?? '')) === '') $ubic[] = $et;
        }
        $opc = [];
        foreach (['ecf_nombre_comercial' => 'nombre comercial', 'ecf_actividad_economica' => 'actividad económica'] as $c => $et) {
            if (trim((string) ($e[$c] ?? '')) === '') $opc[] = $et;
        }
        $it[] = ii_item('Datos del emisor para e-CF', $ubic ? II_FALTA : II_OK,
            ($ubic ? 'Falta: ' . implode(', ', $ubic) . '. ' : 'Municipio y provincia cargados. ')
            . ($opc ? 'Opcionales vacíos (el comprobante sale igual): ' . implode(', ', $opc) . '.' : ''),
            'Municipio y provincia del domicilio fiscal; si se quieren en la factura, el nombre comercial y la actividad económica tal como figuran en la DGII.',
            'Contabilidad');
    }
    return $it;
}

/* ---------- 2. Contabilidad ---------- */
function ii_area_contabilidad(): array
{
    $it = [];
    // El sistema no lleva partida doble: deriva los asientos (Reportes → Contabilidad y
    // DGII) con nombres genéricos. Para entregarle al contador algo que cargue tal cual,
    // cada uno necesita el código de SU catálogo.
    $it[] = ii_item('Catálogo de cuentas contables', II_FALTA,
        'El sistema no tiene todavía el catálogo de cuentas de Importers. El libro diario sale con nombres genéricos de cuenta, sin códigos.',
        'Catálogo completo en Excel: código, nombre, tipo (activo, pasivo, capital, ingreso, costo, gasto), naturaleza y nivel. Indicar el software contable que usa el contador, para exportar en su formato.',
        'Contabilidad');
    $it[] = ii_item('Cuentas para cada asiento automático', II_FALTA,
        'El libro diario usa estas cuentas, que necesitan su código: Efectivo y bancos, Cuentas por cobrar, Inventario de mercancías, Ingresos por ventas, Devoluciones sobre ventas, ITBIS por pagar, ITBIS adelantado, Costo de ventas y Cuentas por pagar; y una cuenta por cada categoría de ingreso y gasto (nómina, TSS, alquiler…).',
        'Tabla «concepto del sistema → código de cuenta», validada por el contador.', 'Contabilidad');
    $it[] = ii_item('Resultados por marca (centros de costo)', II_CONFIRMAR,
        'El sistema ya separa ventas, costos y márgenes por marca y por tienda.',
        'Confirmar si la contabilidad lleva cada marca como centro de costo y con qué códigos, para que los asientos salgan separados.', 'Contabilidad');

    $cats = qAll("SELECT tipo, nombre FROM categorias_financieras WHERE activo = 1 ORDER BY tipo, nombre");
    $ing = array_column(array_filter($cats, fn($c) => $c['tipo'] === 'ingreso'), 'nombre');
    $gas = array_column(array_filter($cats, fn($c) => $c['tipo'] !== 'ingreso'), 'nombre');
    $it[] = ii_item('Categorías de ingresos y gastos', $cats ? II_CONFIRMAR : II_FALTA,
        $cats ? count($ing) . ' de ingreso (' . ii_lista($ing, 4) . ') y ' . count($gas) . ' de gasto (' . ii_lista($gas, 6) . ').' : 'No hay categorías.',
        'Que el contador confirme que estas categorías cuadran con su catálogo, y la cuenta de cada una.', 'Contabilidad');

    $cuentas = qAll("SELECT nombre, tipo, saldo_inicial FROM cuentas_financieras WHERE activo = 1 ORDER BY tipo, nombre");
    $bancos = array_filter($cuentas, fn($c) => $c['tipo'] !== 'efectivo');
    $sinSaldo = array_column(array_filter($bancos, fn($c) => (float) $c['saldo_inicial'] == 0.0), 'nombre');
    $it[] = ii_item('Cuentas de banco y caja', !$bancos ? II_FALTA : II_CONFIRMAR,
        count($cuentas) . ' cuenta(s): ' . ii_lista(array_map(fn($c) => $c['nombre'] . ' (' . $c['tipo'] . ')', $cuentas), 8) . '.'
        . ($sinSaldo ? ' Sin saldo inicial: ' . ii_lista($sinSaldo) . '.' : ''),
        'Cada cuenta bancaria real: banco, número, moneda y saldo a la fecha de arranque.', 'Contabilidad');

    $it[] = ii_item('Saldos de apertura', II_CONFIRMAR,
        'Para que los reportes cuadren con la contabilidad hace falta una fecha de corte común.',
        'Fecha de corte y saldos a esa fecha: bancos, cuentas por cobrar por cliente, cuentas por pagar por proveedor e inventario valorizado.', 'Contabilidad');

    if (ii_tab('activos_fijos')) {
        $n = (int) qVal("SELECT COUNT(*) FROM activos_fijos");
        $it[] = ii_item('Activos fijos', $n > 0 ? II_OK : II_CONFIRMAR,
            $n > 0 ? ii_n($n) . ' activo(s) registrados; el sistema calcula la depreciación mensual.' : 'No hay activos registrados. El módulo es opcional: la depreciación puede seguir llevándola el contador.',
            'Decidir si la depreciación se llevará en el sistema; si es así, el listado de activos: descripción, fecha de compra, costo, vida útil y sucursal.', 'Contabilidad');
    }
    return $it;
}

/* ---------- 3. Fiscal ---------- */
function ii_area_fiscal(): array
{
    $it = [];
    $hoy = date('Y-m-d');
    $nombres = ['B01' => 'Crédito fiscal', 'B02' => 'Consumidor final', 'B04' => 'Notas de crédito', 'B14' => 'Regímenes especiales',
                'B15' => 'Gubernamental', 'B16' => 'Exportaciones'];
    foreach (qAll("SELECT * FROM ncf_secuencias WHERE prefijo = 'B' AND activo = 1 ORDER BY tipo") as $s) {
        $hasta = (int) $s['secuencia_hasta'];
        $actual = (int) $s['secuencia_actual'];
        $quedan = max(0, $hasta - $actual + 1);
        $venc = $s['vencimiento'] ?: null;
        $demo = $hasta === 99999999 && $venc === '2027-12-31';
        if ($hasta <= 0 || $quedan === 0 || ($venc && $venc < $hoy)) $estado = II_FALTA;
        elseif ($demo) $estado = II_FALTA;
        elseif (($venc && $venc < date('Y-m-d', strtotime('+60 days'))) || ($hasta > 0 && $quedan < 0.1 * $hasta)) $estado = II_PARCIAL;
        else $estado = II_OK;
        $det = $demo ? 'Tiene el rango de ejemplo del instalador (hasta 99,999,999, vence 31-12-2027). Mientras el e-CF esté apagado, la caja factura con este tipo: saldrían comprobantes con numeración que la DGII no autorizó.'
             : ($hasta <= 0 ? 'Sin rango autorizado.' : 'Quedan ' . ii_n($quedan) . ' comprobantes' . ($venc ? ', vence ' . date('d/m/Y', strtotime($venc)) : ', sin fecha de vencimiento') . '.');
        $it[] = ii_item('NCF ' . $s['tipo'] . ' · ' . ($nombres[$s['tipo']] ?? $s['descripcion']), $estado, $det,
            'Rango autorizado por la DGII (desde, hasta y vencimiento) según la Oficina Virtual.', 'Contabilidad');
    }

    if (ii_tab('ecf_config') && function_exists('ecfConfig')) $it[] = ii_item_ecf();

    $sinTipo = qCol("SELECT nombre FROM metodos_pago WHERE activo = 1 AND (dgii_tipo_pago IS NULL OR dgii_tipo_pago = 0)");
    $it[] = ii_item('Métodos de pago con su tipo DGII', $sinTipo ? II_PARCIAL : II_OK,
        $sinTipo ? 'Sin tipo de pago DGII: ' . ii_lista($sinTipo) . '.' : 'Todos tienen su tipo para el 607.',
        'Confirmar cómo se declara cada forma de pago (efectivo, tarjeta, transferencia, crédito…).', 'Contabilidad');
    $it[] = ii_item('Alcance del 606, 607 y 608 bajo e-CF', II_CONFIRMAR,
        'Los tres formatos están implementados. Con facturación electrónica cambia lo que hay que declarar en el 607.',
        'Que el contador confirme qué sigue reportando cuando entre el e-CF.', 'Contabilidad');
    return $it;
}

/**
 * La facturación electrónica, tal como la deja configurada el sistema.
 *
 * Distingue cuatro situaciones porque piden cosas distintas: encendida (revisar
 * rechazos), lista para producción con el interruptor apagado a propósito (falta
 * la fecha de corte, que es del negocio), con credenciales solo de pruebas, o
 * sin credenciales. Las credenciales pueden estar en la base o en
 * config.local.php: ecfConfig() ya resuelve las dos.
 */
function ii_item_ecf(): array
{
    $c = ecfConfig();
    $activo = function_exists('ecfActivo') && ecfActivo();
    $cred = function_exists('ecfConfigurado') && ecfConfigurado();
    $prod = ($c['ambiente'] ?? 'stage') === 'produccion';

    $rangos = [];
    foreach (qAll("SELECT tipo, secuencia_actual, secuencia_hasta, vencimiento FROM ncf_secuencias
                    WHERE prefijo = 'E' AND activo = 1 AND secuencia_hasta > 0 ORDER BY tipo") as $r) {
        $vencido = $r['vencimiento'] && $r['vencimiento'] < date('Y-m-d');
        $agotado = (int) $r['secuencia_actual'] > (int) $r['secuencia_hasta'];
        $rangos[$r['tipo']] = $r['tipo'] . ' hasta ' . ii_n($r['secuencia_hasta'])
            . ' (quedan ' . ii_n(max(0, (int) $r['secuencia_hasta'] - (int) $r['secuencia_actual'] + 1)) . ')'
            . ($r['vencimiento'] ? ', vence ' . date('d/m/Y', strtotime($r['vencimiento'])) : '')
            . ($vencido ? ' — VENCIDO' : '') . ($agotado ? ' — AGOTADO' : '');
        if ($vencido || $agotado) unset($rangos[$r['tipo']]);
    }
    $txtRangos = $rangos ? 'Rangos autorizados: ' . implode('; ', $rangos) . '.' : 'Sin rangos autorizados cargados.';
    // E31 crédito fiscal, E32 consumo y E34 nota de crédito (con el e-CF, cada
    // devolución emite un E34: sin ese rango la devolución sale sin nota fiscal).
    $faltan = array_values(array_diff(['E31', 'E32', 'E34'], array_keys($rangos)));
    $pideRangos = $faltan ? 'Rango autorizado de ' . implode(', ', $faltan)
        . (in_array('E34', $faltan, true) ? ' (E34 es la nota de crédito electrónica: la necesitan las devoluciones)' : '') . '.' : '';

    $titulo = 'Facturación electrónica (e-CF) con LUGANIS';
    if ($activo) {
        $doc = ii_tab('ecf_documentos') ? qOne("SELECT COUNT(*) n, COALESCE(SUM(estado = 'aceptado'), 0) ok,
                    COALESCE(SUM(estado = 'rechazado'), 0) rech, COALESCE(SUM(estado IN ('pendiente', 'enviado', 'error')), 0) cola
               FROM ecf_documentos WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)") : null;
        $det = 'Encendida en ambiente de ' . ($prod ? 'producción' : 'PRUEBAS') . '. ' . $txtRangos
             . ($doc ? ' Últimos 30 días: ' . ii_n($doc['n']) . ' comprobante(s), ' . ii_n($doc['ok']) . ' aceptado(s), '
                     . ii_n($doc['rech']) . ' rechazado(s), ' . ii_n($doc['cola']) . ' en cola.' : '');
        $problema = !$prod || $faltan || ($doc && ((int) $doc['rech'] > 0 || (int) $doc['cola'] > 0));
        return ii_item($titulo, $problema ? II_PARCIAL : II_OK, $det,
            trim(($pideRangos ? $pideRangos . ' ' : '') . ($doc && (int) $doc['rech'] > 0 ? 'Revisar los rechazados en Finanzas → Facturación electrónica.' : '')),
            'Contabilidad y LUGANIS');
    }
    if ($cred && $prod) {
        return ii_item($titulo, $faltan && in_array('E32', $faltan, true) ? II_PARCIAL : II_CONFIRMAR,
            'Configurada para producción: credenciales de LUGANIS cargadas. ' . $txtRangos
            . ' El interruptor está apagado a propósito: mientras tanto el POS factura con NCF preimpreso.',
            'Fecha de corte para encenderla (decisión de Dirección y Contabilidad). ' . $pideRangos,
            'Dirección y Contabilidad');
    }
    if ($cred) {
        return ii_item($titulo, II_PARCIAL,
            'Credenciales cargadas, pero el ambiente es el de PRUEBAS. ' . $txtRangos,
            'Credenciales y URL de producción de LUGANIS (las de pruebas no sirven en producción). ' . $pideRangos,
            'Contabilidad y LUGANIS');
    }
    return ii_item($titulo, II_FALTA,
        'Integración hecha y probada contra el ambiente real de LUGANIS, pero sin credenciales cargadas en este servidor. ' . $txtRangos,
        'Credenciales de producción de LUGANIS y rangos autorizados por la DGII (E31, E32 y E34 como mínimo).', 'Contabilidad y LUGANIS');
}

/* ---------- 4. Operación y seguridad ---------- */
function ii_area_operacion(): array
{
    $it = [];
    $suc = qAll("SELECT * FROM sucursales WHERE activo = 1 ORDER BY nombre");
    // Si la sucursal no tiene provincia, el e-CF toma la de la empresa: solo falta si tampoco está ahí.
    $provEmpresa = trim((string) qVal("SELECT ecf_provincia FROM empresa ORDER BY id LIMIT 1")) !== '';
    // Agrupado por problema y no por sucursal: con doce sucursales, «y 8 más»
    // escondía justo lo que hay que pedir.
    $problemas = [];   // etiqueta → [sucursales]
    foreach ($suc as $s) {
        $campos = ['direccion' => 'dirección', 'telefono' => 'teléfono', 'encargado' => 'encargada'];
        if (array_key_exists('ecf_provincia', $s) && !$provEmpresa) $campos['ecf_provincia'] = 'provincia/municipio del e-CF';
        $cc = ii_campos($s, $campos);
        foreach ($cc['faltan'] as $et)  $problemas['Falta ' . $et][] = $s['nombre'];
        foreach ($cc['ejemplo'] as $et) $problemas[ucfirst($et) . ' de ejemplo'][] = $s['nombre'];
        if (ii_solo_ciudad($s['direccion'] ?? '')) $problemas['La dirección es solo la ciudad'][] = $s['nombre'];
    }
    $partes = [];
    foreach ($problemas as $et => $nombres) {
        $partes[] = $et . ' en ' . (count($nombres) === count($suc) ? 'todas (' . count($suc) . ')' : count($nombres) . ': ' . ii_lista($nombres, 12));
    }
    $it[] = ii_item('Sucursales', !$suc ? II_FALTA : ($problemas ? II_PARCIAL : II_OK),
        count($suc) . ' sucursal(es) activa(s).' . ($partes ? ' ' . implode('. ', $partes) . '.' : ' Completas.'),
        'Por sucursal: dirección completa (calle, número y sector: es la que sale en el comprobante fiscal), teléfono y encargada.', 'Operaciones');

    $sinCajaTodas = qCol("SELECT s.nombre FROM sucursales s WHERE s.activo = 1 AND NOT EXISTS (SELECT 1 FROM cajas c WHERE c.sucursal_id = s.id AND c.activo = 1)");
    $oficinas = array_values(array_filter($sinCajaTodas, 'ii_es_oficina'));
    $sinCaja = array_values(array_diff($sinCajaTodas, $oficinas));
    $it[] = ii_item('Cajas (terminales de venta)', $sinCaja ? II_FALTA : II_OK,
        ($sinCaja ? 'Tiendas sin caja: ' . ii_lista($sinCaja) . '.' : 'Todas las tiendas tienen caja.')
        . ($oficinas ? ' Sin caja por ser oficinas (no venden): ' . ii_lista($oficinas) . '.' : ''),
        'Cuántas cajas hay en cada tienda y cómo se llaman.', 'Operaciones');

    $usuarios = qAll("SELECT usuario, email FROM usuarios WHERE activo = 1");
    $malCorreo = array_column(array_filter($usuarios, fn($u) => trim((string) $u['email']) === '' || ii_es_demo($u['email'])), 'usuario');
    // El personal de tienda: usuarios atados a una sucursal que vende. Si no hay
    // ninguno, solo existen los administrativos y nadie puede abrir caja en tienda.
    $tiendasVenta = array_values(array_filter(qAll("SELECT s.id, s.nombre FROM sucursales s WHERE s.activo = 1
                                                      AND EXISTS (SELECT 1 FROM cajas c WHERE c.sucursal_id = s.id AND c.activo = 1)"),
                                              fn($s) => !ii_es_oficina($s['nombre'])));
    $tiendasSinPersonal = array_column(array_filter($tiendasVenta, fn($s) => !(int) qVal(
        "SELECT COUNT(*) FROM usuarios WHERE activo = 1 AND sucursal_id = ?", [(int) $s['id']])), 'nombre');
    $estadoUsu = $malCorreo ? II_FALTA : ($tiendasVenta && count($tiendasSinPersonal) === count($tiendasVenta) ? II_FALTA : ($tiendasSinPersonal ? II_PARCIAL : II_OK));
    $it[] = ii_item('Usuarios y personal de tienda', $estadoUsu,
        count($usuarios) . ' usuario(s) activos.' . ($malCorreo ? ' Sin correo o con el de ejemplo: ' . ii_lista($malCorreo) . '.' : '')
        . ($tiendasSinPersonal ? (count($tiendasSinPersonal) === count($tiendasVenta)
              ? ' Ninguna de las ' . count($tiendasVenta) . ' tiendas tiene todavía usuarios propios (cajeras o vendedoras): solo hay usuarios administrativos.'
              : ' Tiendas sin usuarios propios: ' . ii_lista($tiendasSinPersonal) . '.') : ''),
        'Lista del personal que usará el sistema: nombre, correo, sucursal y rol (cajera, encargada, almacén, contabilidad, RR.HH., dirección). El correo es obligatorio: ahí llega el código de acceso.',
        'Dirección');

    $admin = qOne("SELECT password_hash FROM usuarios WHERE usuario = 'admin' AND activo = 1");
    if ($admin) {
        $fabrica = password_verify('admin123', (string) $admin['password_hash']);
        $it[] = ii_item('Contraseña del usuario «admin»', $fabrica ? II_FALTA : II_OK,
            $fabrica ? 'Sigue siendo la de fábrica. Cualquiera que la conozca entra con acceso total.' : 'Cambiada.',
            'Cambiarla ya en Mi perfil y guardarla en un gestor de contraseñas.', 'Administración del sistema');
    }

    $correo = function_exists('mail_configurado') && mail_configurado();
    $it[] = ii_item('Correo saliente (Resend)', $correo ? II_OK : II_FALTA,
        $correo ? 'Configurado. Remitente: ' . MAIL_FROM . '.' : 'Sin configurar: no salen códigos de acceso, facturas por correo ni campañas.',
        'Dominio de correo verificado en Resend y la dirección remitente que se quiere usar.', 'Administración del sistema');
    // Los enlaces de los correos salen del dominio de la petición; bajo cron no
    // hay petición y se toman de APP_PUBLIC_URL (ver mkt_url_abs()).
    $publica = trim((string) getenv('APP_PUBLIC_URL'));
    $it[] = ii_item('Dirección web para correos programados', $publica !== '' ? II_OK : II_CONFIRMAR,
        $publica !== '' ? $publica : 'Los correos enviados desde una pantalla llevan bien sus enlaces. Los que salen por cron (campañas programadas) necesitan la variable APP_PUBLIC_URL, que no está definida.',
        'Solo si se usarán campañas programadas por cron: definir APP_PUBLIC_URL con el dominio (https://…).', 'Administración del sistema');
    return $it;
}

/* ---------- 5. Catálogo ---------- */
function ii_area_catalogo(): array
{
    $it = [];
    $tot = (int) qVal("SELECT COUNT(*) FROM productos WHERE activo = 1 AND tipo = 'producto'");
    $sinMarca = (int) qVal("SELECT COUNT(*) FROM productos WHERE activo = 1 AND tipo = 'producto' AND marca_id IS NULL");
    $desglose = '';
    if ($sinMarca && ii_col('productos', 'tienda_id') && ii_tab('tiendas')) {
        $partes = [];
        foreach (qAll("SELECT COALESCE(t.nombre, 'sin tienda') t, COUNT(*) n FROM productos p LEFT JOIN tiendas t ON t.id = p.tienda_id
                        WHERE p.activo = 1 AND p.tipo = 'producto' AND p.marca_id IS NULL GROUP BY t.id, t.nombre ORDER BY n DESC") as $r) {
            $partes[] = ii_n($r['n']) . ' en ' . ($r['t'] === 'sin tienda' ? 'ninguna tienda' : '«' . $r['t'] . '»');
        }
        $desglose = ' Por tienda: ' . implode(', ', $partes) . '.';
    }
    $it[] = ii_item('Productos con su marca', $tot === 0 ? II_FALTA : ($sinMarca > 0.5 * $tot ? II_FALTA : ($sinMarca ? II_PARCIAL : II_OK)),
        ii_n($tot) . ' productos activos' . ($sinMarca ? ', ' . ii_n($sinMarca) . ' sin marca.' . $desglose : ', todos con marca.'),
        'Asignar la marca a cada producto: los indicadores por marca (ventas, margen, cockpit) dependen de ella. El catálogo ya está cargado; no hay que reenviarlo.',
        'Kyros Solutions con las encargadas de marca');

    // «Nunca cargado» (ni un movimiento en el kárdex) es información que falta;
    // «agotado» (tuvo y se vendió) es operación normal y no se cuenta como pendiente.
    $nunca = (int) qVal("SELECT COUNT(*) FROM productos p WHERE p.activo = 1 AND p.tipo = 'producto'
                           AND NOT EXISTS (SELECT 1 FROM movimientos_inventario m WHERE m.producto_id = p.id)
                           AND NOT EXISTS (SELECT 1 FROM inventario_stock s WHERE s.producto_id = p.id AND s.cantidad > 0)");
    $agotados = (int) qVal("SELECT COUNT(*) FROM productos p WHERE p.activo = 1 AND p.tipo = 'producto'
                              AND EXISTS (SELECT 1 FROM movimientos_inventario m WHERE m.producto_id = p.id)
                              AND NOT EXISTS (SELECT 1 FROM inventario_stock s WHERE s.producto_id = p.id AND s.cantidad > 0)");
    $it[] = ii_item('Inventario inicial', $tot === 0 ? II_FALTA : ($nunca > 0.5 * $tot ? II_FALTA : ($nunca ? II_PARCIAL : II_OK)),
        $tot ? ii_n($nunca) . ' de ' . ii_n($tot) . ' productos nunca han tenido existencia cargada'
               . ($agotados ? '; además ' . ii_n($agotados) . ' están agotados (eso es operación, no falta de datos).' : '.') : 'Sin productos.',
        'Conteo físico de arranque por sucursal (el sistema tiene «Conteo físico» para hacerlo con el teléfono).', 'Operaciones');

    $provExtranjero = ii_col('proveedores', 'pais_origen');
    $prov = qAll("SELECT nombre, rnc, tipo_id" . ($provExtranjero ? ', pais_origen' : '') . " FROM proveedores WHERE activo = 1");
    // Una casa matriz del exterior no tiene RNC: solo se le pide al proveedor local.
    $esLocal = fn($p) => !$provExtranjero || trim((string) ($p['pais_origen'] ?? '')) === ''
        || preg_match('/dominicana|^rd$|^do$/i', trim((string) $p['pais_origen']));
    $provDemo = array_column(array_filter($prov, fn($p) => ii_es_demo($p['nombre'])), 'nombre');
    $provSinRnc = array_column(array_filter($prov, fn($p) => !ii_es_demo($p['nombre'])
        && $esLocal($p) && (int) ($p['tipo_id'] ?? 1) !== 3 && !ii_rnc_valido($p['rnc'])), 'nombre');
    $provMal = array_merge($provDemo, $provSinRnc);
    $it[] = ii_item('Proveedores', !$prov ? II_FALTA : ($provMal ? II_PARCIAL : II_OK),
        count($prov) . ' proveedor(es).' . ($provDemo ? ' De ejemplo del instalador: ' . ii_lista($provDemo) . '.' : '')
        . ($provSinRnc ? ' Locales sin RNC válido: ' . ii_lista($provSinRnc) . '.' : ''),
        'Proveedores locales con RNC (para el 606) y casas matrices del exterior' . ($provExtranjero ? ' con su país' : '') . ', condiciones de crédito y moneda.',
        'Contabilidad');

    if (ii_col('monedas', 'venta_auto')) {
        $usd = qOne("SELECT * FROM monedas WHERE codigo = 'USD'");
        $nUsd = ii_col('productos', 'moneda_id') ? (int) qVal("SELECT COUNT(*) FROM productos p JOIN monedas m ON m.id = p.moneda_id WHERE p.activo = 1 AND m.es_base = 0") : 0;
        $it[] = ii_item('Tasa del dólar', $usd ? II_CONFIRMAR : II_FALTA,
            $usd ? 'Tasa de venta ' . number_format((float) $usd['tasa'], 2) . ', ' . ((int) $usd['venta_auto'] ? 'automática (sigue al mercado' . ((float) $usd['venta_margen'] != 0 ? ' ' . sprintf('%+.2f%%', (float) $usd['venta_margen']) : '') . ')' : 'a mano')
                   . '. ' . ii_n($nUsd) . ' producto(s) con el precio en dólares.' : 'Sin dólar configurado.',
            'Confirmar si se cobra al dólar del mercado o con un margen encima, y qué marcas manejan precios en dólares.', 'Dirección');
    }

    if (ii_col('productos', 'regulado') && ii_col('productos', 'registro_sanitario')) {
        $reg = (int) qVal("SELECT COUNT(*) FROM productos WHERE activo = 1 AND regulado = 1");
        $sinReg = (int) qVal("SELECT COUNT(*) FROM productos WHERE activo = 1 AND regulado = 1 AND (registro_sanitario IS NULL OR registro_sanitario = '')");
        $it[] = ii_item('Registro sanitario (cosméticos)', $reg === 0 ? II_CONFIRMAR : ($sinReg ? II_PARCIAL : II_OK),
            $reg === 0 ? 'Ningún producto marcado como regulado.' : ii_n($sinReg) . ' de ' . ii_n($reg) . ' productos regulados sin número de registro.',
            'Qué líneas requieren registro de DIGEMAPS y el número y vencimiento de cada uno, para tener la evidencia lista ante una inspección.',
            'Encargadas de marca');
    }
    return $it;
}

/* ---------- 6. Comercial ---------- */
function ii_area_comercial(): array
{
    $it = [];
    $cli = qOne("SELECT COUNT(*) n,
                        COALESCE(SUM(rnc_cedula IS NULL OR rnc_cedula = ''), 0) sin_doc,
                        COALESCE(SUM(telefono IS NULL OR telefono = ''), 0) sin_tel,
                        COALESCE(SUM(email IS NULL OR email = ''), 0) sin_mail
                   FROM clientes WHERE activo = 1 AND id <> 1") ?: ['n' => 0];
    $n = (int) $cli['n'];
    $it[] = ii_item('Base de clientes', $n === 0 ? II_FALTA : (($cli['sin_mail'] + $cli['sin_tel']) > $n ? II_PARCIAL : II_OK),
        $n === 0 ? 'Sin clientes registrados.' : ii_n($n) . ' clientes; sin cédula/RNC: ' . ii_n($cli['sin_doc']) . ', sin teléfono: ' . ii_n($cli['sin_tel']) . ', sin correo: ' . ii_n($cli['sin_mail']) . '.',
        'Base de clientes de cada marca en Excel (nombre, cédula o RNC, teléfono, correo, fecha de nacimiento y si acepta promociones). El sistema la carga desde Dirección → Cargar datos históricos.',
        'Encargadas de marca');

    $ly0 = (date('Y') - 1) . '-01-01';
    $ly1 = (date('Y') - 1) . '-12-31';
    $ventasLy = (int) qVal("SELECT COUNT(*) FROM ventas WHERE estado <> 'anulada' AND fecha BETWEEN ? AND ?", [$ly0 . ' 00:00:00', $ly1 . ' 23:59:59']);
    $it[] = ii_item('Ventas del año anterior (' . (date('Y') - 1) . ')', $ventasLy > 0 ? II_OK : II_FALTA,
        $ventasLy > 0 ? ii_n($ventasLy) . ' ventas cargadas: «Año contra año» y el Promotion Cockpit pueden comparar.' : 'No hay ventas del año pasado: los comparativos contra el año anterior salen vacíos.',
        'Ventas del año anterior por marca, tienda y mes (o por ticket si se tiene), en Excel.', 'Dirección');

    if (ii_tab('metas_ventas')) {
        $metas = (int) qVal("SELECT COUNT(*) FROM metas_ventas WHERE periodo_fin >= CURDATE()");
        $it[] = ii_item('Metas de venta vigentes', $metas ? II_OK : II_FALTA,
            $metas ? ii_n($metas) . ' meta(s) vigentes.' : 'No hay metas vigentes: el avance de cada tienda y vendedora no se puede medir.',
            'Meta mensual por tienda (y por vendedora si aplica).', 'Dirección');
    }
    // Quien vende: un rol de caja o ventas, o alguien que ya haya facturado.
    $vendedores = qAll("SELECT u.usuario, u.comision_pct FROM usuarios u JOIN roles r ON r.id = u.rol_id
                         WHERE u.activo = 1 AND r.es_super = 0
                           AND (r.nombre REGEXP 'cajer|vend|venta|factur|tienda' OR EXISTS (SELECT 1 FROM ventas v WHERE v.usuario_id = u.id))");
    $sinComision = array_column(array_filter($vendedores, fn($u) => (float) $u['comision_pct'] <= 0), 'usuario');
    $it[] = ii_item('Comisiones de vendedoras', II_CONFIRMAR,
        !$vendedores ? 'Todavía no hay usuarios de venta (cajeras o vendedoras) a quienes asignar comisión.'
            : ($sinComision ? 'Usuarios de venta sin porcentaje de comisión: ' . ii_lista($sinComision) . '.' : 'Todos los usuarios de venta tienen su porcentaje.'),
        'Política de comisión por vendedora o por marca, y si se paga sobre venta neta.', 'Dirección');

    if (ii_tab('cockpit_tipos')) {
        $conTope = (int) qVal("SELECT COUNT(*) FROM cockpit_tipos WHERE tope_desc_pct IS NOT NULL");
        $metasDesc = (int) qVal("SELECT COUNT(*) FROM cockpit_parametros WHERE clave IN ('tasa_desc_objetivo', 'venta_promo_objetivo') AND valor <> ''");
        $mesFiscal = (string) qVal("SELECT valor FROM cockpit_parametros WHERE clave = 'mes_inicio_fiscal'");
        $it[] = ii_item('Promotion Cockpit: metas y año fiscal', ($conTope || $metasDesc) ? II_CONFIRMAR : II_FALTA,
            'Objetivos globales definidos: ' . $metasDesc . '. Topes de descuento por tipo: ' . $conTope . '. Año fiscal desde el mes ' . ($mesFiscal ?: '1') . '.',
            'Objetivo de descuento global y tope por tipo de promoción, y confirmar el mes de inicio del año fiscal de la marca.', 'Encargada de L\'Occitane');
    }
    if (ii_tab('kpi_campanas')) {
        $camp = (int) qVal("SELECT COUNT(*) FROM kpi_campanas");
        $inv = ii_tab('kpi_campana_inversiones') ? (int) qVal("SELECT COUNT(*) FROM kpi_campana_inversiones") : 0;
        $it[] = ii_item('Campañas con sus KPIs', $camp ? ($inv ? II_OK : II_PARCIAL) : II_FALTA,
            $camp ? ii_n($camp) . ' campaña(s), ' . ii_n($inv) . ' registro(s) de inversión.' : 'No hay campañas creadas (Holiday, Black Friday…).',
            'Calendario de campañas del año con fechas, SKUs foco, metas por canal e inversión de marketing; y los KPIs que no salen del POS (alcance, NPS, tráfico).',
            'Encargadas de marca');
    }
    $tienda = (int) setting('tienda_activa', 0) === 1;
    $it[] = ii_item('Tienda en línea', $tienda ? II_CONFIRMAR : II_CONFIRMAR,
        $tienda ? 'Activa.' . (setting('link_pago') ? ' Con link de pago.' : ' Sin link de pago configurado.') : 'Apagada.',
        'Decidir si se publica, qué marcas y productos salen, y el link o pasarela de pago.', 'Dirección');
    return $it;
}

/* ---------- 7. RR.HH. ---------- */
function ii_area_rrhh(): array
{
    $it = [];
    if (!ii_tab('empleados')) return $it;
    $e = qOne("SELECT COUNT(*) n,
                      COALESCE(SUM(cedula IS NULL OR cedula = ''), 0) sin_cedula,
                      COALESCE(SUM(salario IS NULL OR salario <= 0), 0) sin_salario,
                      COALESCE(SUM(fecha_ingreso IS NULL), 0) sin_ingreso,
                      COALESCE(SUM(departamento_id IS NULL), 0) sin_depto,
                      COALESCE(SUM(metodo_pago = 'transferencia' AND (cuenta_bancaria IS NULL OR cuenta_bancaria = '')), 0) sin_cuenta
                 FROM empleados WHERE estado <> 'inactivo'") ?: ['n' => 0];
    $n = (int) $e['n'];
    $huecos = [];
    foreach (['sin_cedula' => 'cédula', 'sin_salario' => 'salario', 'sin_ingreso' => 'fecha de ingreso', 'sin_depto' => 'departamento', 'sin_cuenta' => 'cuenta bancaria'] as $c => $et) {
        if ((int) $e[$c] > 0) $huecos[] = ii_n($e[$c]) . ' sin ' . $et;
    }
    $it[] = ii_item('Ficha de empleados', $n === 0 ? II_FALTA : ($huecos ? II_PARCIAL : II_OK),
        $n === 0 ? 'Sin empleados en plantilla.' : ii_n($n) . ' empleados en plantilla' . ($huecos ? '; ' . implode(', ', $huecos) . '.' : ', fichas completas.'),
        'Por persona: cédula, fecha de ingreso, salario, departamento y puesto, sucursal, banco y número de cuenta para el pago.', 'Recursos Humanos');

    if (ii_col('tss_parametros', 'confirmado_at')) {
        $sinConf = (int) qVal("SELECT COUNT(*) FROM tss_parametros WHERE confirmado_at IS NULL");
        $it[] = ii_item('Parámetros de TSS', $sinConf ? II_FALTA : II_OK,
            $sinConf ? 'Los porcentajes y topes de AFP, SFS, SRL e INFOTEP no han sido confirmados.' : 'Confirmados.',
            'Que el contador o RR.HH. confirme los porcentajes vigentes y el salario mínimo cotizable.', 'Recursos Humanos');
    }
    if (ii_tab('jornadas')) {
        $j = (int) qVal("SELECT COUNT(*) FROM jornadas");
        $it[] = ii_item('Horarios de trabajo', $j ? II_OK : II_FALTA,
            $j ? ii_n($j) . ' horario(s) definidos.' : 'No hay horarios: la asistencia no puede calcular tardanzas.',
            'Horario de cada tienda y oficina (entrada, salida, almuerzo, días libres).', 'Recursos Humanos');
    }
    if (ii_tab('feriados')) {
        $f = (int) qVal("SELECT COUNT(*) FROM feriados WHERE YEAR(fecha) = YEAR(CURDATE())");
        $it[] = ii_item('Feriados del año', $f ? II_OK : II_PARCIAL,
            $f ? ii_n($f) . ' feriado(s) de ' . date('Y') . '.' : 'No se han generado los feriados de ' . date('Y') . ' (RR.HH. → Feriados → «Generar los de ' . date('Y') . '»).',
            'Confirmar si la empresa da días adicionales (además de los de ley).', 'Recursos Humanos');
    }
    $bio = false;
    if (is_file(__DIR__ . '/biotime.php')) { require_once __DIR__ . '/biotime.php'; $bio = function_exists('bioConfigurado') && bioConfigurado(); }
    $sinCodigo = ii_col('empleados', 'biotime_emp_code') ? (int) qVal("SELECT COUNT(*) FROM empleados WHERE estado <> 'inactivo' AND (biotime_emp_code IS NULL OR biotime_emp_code = '')") : $n;
    // Lo que de verdad dice si el reloj se usa: cuántas personas ponchan.
    $uso = ii_tab('asistencia_marcas') ? qOne("SELECT COUNT(*) marcas, COUNT(DISTINCT emp_code) personas FROM asistencia_marcas
                                               WHERE fecha >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)") : null;
    $it[] = ii_item('Reloj biométrico (BioTime)', !$bio ? II_FALTA : ($sinCodigo || !$uso || (int) $uso['personas'] < 0.5 * max(1, $n) ? II_PARCIAL : II_OK),
        (!$bio ? 'Sin credenciales de BioTime en el servidor. ' : 'Conectado. ') . ii_n($sinCodigo) . ' empleado(s) sin su código del reloj.'
        . ($uso ? ' Últimos 30 días: ' . ii_n($uso['marcas']) . ' marcas de ' . ii_n($uso['personas']) . ' persona(s), de ' . ii_n($n) . ' en plantilla.' : ''),
        'Que todo el personal ponche a diario y el código de cada persona en el reloj; sin eso la asistencia marcaría ausencias falsas.', 'Recursos Humanos');
    return $it;
}

/* ---------- 8. Integraciones ---------- */
function ii_area_integraciones(): array
{
    $it = [];
    // Si la base va por detrás del código, partes del informe (cockpit, campañas,
    // tasa del dólar) ni siquiera se pueden medir: se dice antes que nada.
    if (function_exists('act_estado')) {
        $faltan = [];
        foreach (act_estado() as $p) foreach ($p['checks'] as $c) if (!$c['ok']) $faltan[] = $c['nombre'];
        $it[] = ii_item('Base de datos al día con el sistema', $faltan ? II_FALTA : II_OK,
            $faltan ? 'Faltan cambios de base de datos: ' . implode(', ', $faltan) . '. Mientras tanto, esas funciones no aparecen y este informe no puede medirlas.' : 'Al día.',
            'Aplicar Administración → Actualizar base de datos → «Respaldar y actualizar ahora» (lo hace Kyros; no requiere nada de Importers).',
            'Kyros Solutions');
    }
    return array_merge($it, [
        ii_item('Tareas programadas (cron)', II_CONFIRMAR,
            'El sistema funciona sin cron (se despierta con el uso), pero de madrugada solo trabaja si hay cron: cola del e-CF, campañas programadas, ponche del reloj y tasa del dólar.',
            'Dar de alta en cPanel → Cron Jobs: modules/finanzas/ecf_cron, modules/marketing/cron y modules/rrhh/ponche_cron (ver DESPLIEGUE.md).',
            'Administración del sistema'),
        ii_item('Respaldos fuera del servidor', II_CONFIRMAR,
            'El sistema guarda un respaldo antes de cada actualización y permite descargar uno completo en Administración → Respaldo.',
            'Definir quién descarga un respaldo semanal y dónde se guarda (fuera del hosting).', 'Administración del sistema'),
        ii_item('WhatsApp de cada marca', II_CONFIRMAR,
            'Los envíos por WhatsApp son asistidos (se abren desde el teléfono de quien envía).',
            'Número de WhatsApp de cada tienda o marca que se usará para los clientes.', 'Encargadas de marca'),
    ]);
}

/* ============================================================
 *  Por marca
 * ============================================================ */

/**
 * Clave para reconocer la misma marca escrita de dos formas: «L'OCCITANE EN
 * PROVENCE» (marca de producto) y «L'Occitane en Provence» (marca comercial)
 * son «loccitane»; «Trellis Home Decor», «trellis».
 */
function ii_clave_marca(string $nombre): string
{
    $s = mb_strtolower(trim($nombre));
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u', "'" => '', '’' => '', '`' => '']);
    $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s) ?? '';
    return (string) (preg_split('/\s+/', trim($s))[0] ?? '');
}

/**
 * Por marca. Importers lleva la marca en dos sitios: la marca del producto
 * (`marcas`) y la marca comercial con que se factura (`tiendas`). Un producto
 * puede tener una y no la otra —el catálogo de INGLOT entró con su tienda pero
 * sin marca—, así que cada marca reúne lo que tiene asignado y lo que está en
 * su tienda sin marca, y dice cuánto es de cada cosa. Una marca comercial sin
 * marca de producto también sale: si no, desaparecería del informe.
 */
function ii_marcas(): array
{
    $seg = ii_col('productos', 'segmento');
    $conTienda = ii_col('productos', 'tienda_id') && ii_tab('tiendas');
    $marcas  = qAll("SELECT id, nombre FROM marcas WHERE activo = 1 ORDER BY nombre");
    $tiendas = $conTienda ? qAll("SELECT id, nombre FROM tiendas WHERE activo = 1 ORDER BY nombre") : [];

    // El universo de marcas: las de producto, más las comerciales que no tengan una equivalente.
    $grupo = [];        // clave → fila
    $marcaClave = [];   // marca_id → clave
    $tiendaClave = [];  // tienda_id → clave
    foreach ($marcas as $m) {
        $k = ii_clave_marca($m['nombre']) ?: 'marca' . $m['id'];
        $grupo[$k] ??= ['nombre' => $m['nombre'], 'marca' => true, 'tienda' => null];
        $marcaClave[(int) $m['id']] = $k;
    }
    foreach ($tiendas as $t) {
        $k = ii_clave_marca($t['nombre']) ?: 'tienda' . $t['id'];
        $grupo[$k] ??= ['nombre' => $t['nombre'], 'marca' => false, 'tienda' => null];
        $grupo[$k]['tienda'] = $t['nombre'];
        $tiendaClave[(int) $t['id']] = $k;
    }
    $cero = ['productos' => 0, 'sin_marca_asignada' => 0, 'sin_precio' => 0, 'sin_costo' => 0, 'sin_barras' => 0,
             'sin_categoria' => 0, 'sin_existencia' => 0, 'sin_segmento' => 0, 'tickets_12m' => 0, 'neto_12m' => 0.0];
    foreach ($grupo as $k => $g) $grupo[$k] += $cero;

    // Productos agrupados por (marca, tienda). «Sin existencia» es nunca cargada:
    // ni un movimiento en el kárdex ni existencia en ninguna sucursal.
    $porGrupo = qAll(
        "SELECT p.marca_id, " . ($conTienda ? 'p.tienda_id' : 'NULL') . " tienda_id,
                COUNT(*) n,
                COALESCE(SUM(p.precio_venta <= 0), 0) sin_precio,
                COALESCE(SUM(p.precio_compra <= 0), 0) sin_costo,
                COALESCE(SUM(p.codigo_barras IS NULL OR p.codigo_barras = ''), 0) sin_barras,
                COALESCE(SUM(p.categoria_id IS NULL), 0) sin_categoria,
                COALESCE(SUM(NOT EXISTS (SELECT 1 FROM movimientos_inventario mi WHERE mi.producto_id = p.id)
                             AND NOT EXISTS (SELECT 1 FROM inventario_stock st WHERE st.producto_id = p.id AND st.cantidad > 0)), 0) sin_existencia,
                " . ($seg ? "COALESCE(SUM(p.segmento IS NULL OR p.segmento = ''), 0)" : '0') . " sin_segmento
           FROM productos p
          WHERE p.activo = 1 AND p.tipo = 'producto'
          GROUP BY p.marca_id" . ($conTienda ? ', p.tienda_id' : '')
    );
    $claveDe = function ($marcaId, $tiendaId) use ($marcaClave, $tiendaClave): ?string {
        if ($marcaId !== null && isset($marcaClave[(int) $marcaId])) return $marcaClave[(int) $marcaId];
        if ($tiendaId !== null && isset($tiendaClave[(int) $tiendaId])) return $tiendaClave[(int) $tiendaId];
        return null;
    };
    foreach ($porGrupo as $r) {
        $k = $claveDe($r['marca_id'], $r['tienda_id']);
        if ($k === null) continue;   // ni marca ni tienda: lo cuenta el apartado general
        $grupo[$k]['productos'] += (int) $r['n'];
        if ($r['marca_id'] === null) $grupo[$k]['sin_marca_asignada'] += (int) $r['n'];
        foreach (['sin_precio', 'sin_costo', 'sin_barras', 'sin_categoria', 'sin_existencia', 'sin_segmento'] as $c) $grupo[$k][$c] += (int) $r[$c];
    }
    foreach (qAll("SELECT p.marca_id, " . ($conTienda ? 'p.tienda_id' : 'NULL') . " tienda_id,
                          COUNT(DISTINCT v.id) tickets, COALESCE(SUM(vd.subtotal - vd.descuento), 0) neto
                     FROM ventas v JOIN venta_detalles vd ON vd.venta_id = v.id JOIN productos p ON p.id = vd.producto_id
                    WHERE v.estado <> 'anulada' AND v.fecha >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
                    GROUP BY p.marca_id" . ($conTienda ? ', p.tienda_id' : '')) as $r) {
        $k = $claveDe($r['marca_id'], $r['tienda_id']);
        if ($k === null) continue;
        $grupo[$k]['tickets_12m'] += (int) $r['tickets'];
        $grupo[$k]['neto_12m'] += (float) $r['neto'];
    }

    $out = [];
    foreach ($grupo as $g) {
        $n = $g['productos'];
        $pend = [];
        if ($n === 0) {
            $pend[] = 'Catálogo completo de productos (código, nombre, código de barras, categoría, costo y precio, con su moneda).';
        } else {
            if ($g['sin_marca_asignada'] > 0) $pend[] = ii_n($g['sin_marca_asignada']) . ' producto(s) cargados en la tienda «' . $g['tienda'] . '» sin la marca asignada: asignarla (el catálogo ya está, no hay que volver a enviarlo).';
            if ($g['sin_precio'] > 0)    $pend[] = 'Precio de venta de ' . ii_n($g['sin_precio']) . ' producto(s).';
            if ($g['sin_costo'] > 0)     $pend[] = 'Costo de ' . ii_n($g['sin_costo']) . ' producto(s) (sin costo no hay margen).';
            if ($g['sin_barras'] > 0)    $pend[] = 'Código de barras de ' . ii_n($g['sin_barras']) . ' producto(s) (o imprimir el interno desde el sistema).';
            if ($g['sin_categoria'] > 0) $pend[] = 'Categoría de ' . ii_n($g['sin_categoria']) . ' producto(s).';
            if ($g['sin_existencia'] > 0) $pend[] = 'Existencia inicial de ' . ii_n($g['sin_existencia']) . ' producto(s) que nunca se ha cargado: conteo físico.';
            if ($seg && $g['sin_segmento'] > 0 && $g['sin_segmento'] < $n) $pend[] = 'Segmento y línea de ' . ii_n($g['sin_segmento']) . ' producto(s) (para el Promotion Cockpit).';
        }
        if (!$g['marca'] && $g['tienda']) $pend[] = 'Crear la marca de productos «' . $g['tienda'] . '» (hoy existe solo como marca comercial de factura).';
        $estado = $n === 0 ? II_FALTA : ($pend ? II_PARCIAL : II_OK);
        $out[] = $g + ['estado' => $estado, 'pendientes' => $pend];
    }
    usort($out, fn($a, $b) => strcasecmp($a['nombre'], $b['nombre']));
    return $out;
}

/** Marcas comerciales (Tiendas): los datos que salen en la factura de cada una. */
function ii_tiendas(): array
{
    if (!ii_tab('tiendas')) return [];
    $out = [];
    foreach (qAll("SELECT * FROM tiendas WHERE activo = 1 ORDER BY orden, nombre") as $t) {
        $f = [];
        foreach (['logo' => 'logo', 'telefono' => 'teléfono', 'direccion' => 'dirección', 'politica_devolucion' => 'política de devolución'] as $c => $et) {
            if (trim((string) ($t[$c] ?? '')) === '') $f[] = $et;
        }
        $out[] = ['nombre' => $t['nombre'], 'faltan' => $f, 'estado' => $f ? (in_array('logo', $f, true) ? II_FALTA : II_PARCIAL) : II_OK];
    }
    return $out;
}

/* ============================================================
 *  Lo que ya tiene el sistema
 * ============================================================ */

function ii_sistema_en_numeros(): array
{
    $v = fn(string $sql) => (int) qVal($sql);
    $primera = qVal("SELECT MIN(fecha) FROM ventas WHERE estado = 'completada'");
    $build = '';
    $vf = dirname(__DIR__) . '/assets/version.txt';
    if (is_file($vf) && preg_match('/^build=(\d+)/m', (string) file_get_contents($vf), $m)) $build = $m[1];
    return [
        'Sucursales'          => $v("SELECT COUNT(*) FROM sucursales WHERE activo = 1"),
        'Marcas'              => count(ii_marcas()),
        'Productos activos'   => $v("SELECT COUNT(*) FROM productos WHERE activo = 1"),
        'Clientes'            => $v("SELECT COUNT(*) FROM clientes WHERE activo = 1 AND id <> 1"),
        'Usuarios'            => $v("SELECT COUNT(*) FROM usuarios WHERE activo = 1"),
        'Empleados'           => ii_tab('empleados') ? $v("SELECT COUNT(*) FROM empleados WHERE estado <> 'inactivo'") : 0,
        'Ventas registradas'  => $v("SELECT COUNT(*) FROM ventas WHERE estado = 'completada'"),
        '_desde'              => $primera ? date('d/m/Y', strtotime((string) $primera)) : null,
        '_build'              => $build,
    ];
}

/** Los módulos del sistema y cómo funcionan, en palabras de quien los usa. */
function ii_modulos(): array
{
    return [
        ['Punto de venta y caja', [
            'Venta rápida por búsqueda o escáner (pistola o cámara del teléfono), con promociones que se aplican solas y muestras a RD$0.00 con permiso.',
            'Comprobante fiscal (NCF) por venta: consumidor final, crédito fiscal, gubernamental y regímenes especiales; ticket térmico y factura en PDF con el logo de la marca.',
            'Cobro en efectivo, tarjeta, transferencia, crédito o mixto; efectivo en pesos o en dólares con el cambio en pesos.',
            'Apertura y cierre de caja por usuario y terminal, con cuadre de efectivo y diferencias.',
            'Modo sin internet: la caja sigue vendiendo y emitiendo el comprobante definitivo, y sincroniza sola al volver la conexión.',
            'Devoluciones, notas de crédito, cotizaciones que se convierten en factura y cuentas por cobrar con abonos.',
        ]],
        ['Inventario y almacén', [
            'Catálogo por marca, categoría y unidad, con precios en pesos o en dólares (la caja cobra en pesos a la tasa del día).',
            'Existencias por sucursal, kárdex de cada movimiento, conteo físico con el teléfono y etiquetas de código de barras.',
            'Traslados entre tiendas con solicitud, aprobación y recepción parcial; ninguna existencia baja sin motivo escrito y aprobado.',
            'Lotes y vencimientos (primero lo que antes vence) y registro sanitario para productos regulados.',
        ]],
        ['Compras e importaciones', [
            'Compras a suplidores con datos del 606, en pesos o en moneda extranjera, y cuentas por pagar con abonos y diferencia cambiaria.',
            'Liquidación de importaciones: reparte flete, seguro, aduana y gastos sobre cada producto y fija el costo real puesto en almacén.',
        ]],
        ['Finanzas, contabilidad y DGII', [
            'Ingresos y gastos por categoría, cuentas de banco y caja, conciliación bancaria y activos fijos con depreciación.',
            'Formatos 606, 607 y 608 para la DGII, resumen del IT-1 (ITBIS) y libro diario derivado de las operaciones para el contador.',
            'Facturación electrónica (e-CF) integrada con LUGANIS: tipos 31, 32, 33, 34, 44 y 45, con cola automática, reintentos, QR en el ticket y alertas. Se enciende con un interruptor en la fecha de corte que decida la empresa.',
            'Estado de resultados, flujo de efectivo, cuentas por cobrar y expediente de auditoría.',
        ]],
        ['Dirección', [
            'Panel de la dirección con ventas, margen e inventario por marca, tienda y sucursal.',
            'Año contra año, reportería de costos (incluye lo que se vende bajo costo) y mercancía en liquidación.',
            'Carga de datos históricos desde Excel (productos, clientes, ventas, inventario y embarques), con vista previa antes de guardar.',
        ]],
        ['Marketing, promociones y Promotion Cockpit', [
            'Promociones por marca, categoría, producto o temporada, con vigencia y canal (tienda, tienda en línea).',
            'Promotion Cockpit para L\'Occitane: venta bruta, descuento, venta neta y margen por tipo de promoción, este año contra el anterior, con gráficos interactivos, simulador y metas de descuento.',
            'KPIs de campañas (Holiday, Black Friday…) con inversión, metas por canal y exportación a Excel como la casa matriz.',
            'Campañas por correo automáticas, envíos asistidos por WhatsApp, segmentos de clientes y plantillas.',
        ]],
        ['Clientes y CRM', [
            'Ficha 360° del cliente con sus compras, saldo y seguimientos; validación de cédula/RNC y teléfono.',
            'Embudo de ventas, oportunidades, interacciones y tareas por sucursal.',
        ]],
        ['Recursos humanos y nómina', [
            'Empleados, departamentos y horarios; asistencia con tardanzas, feriados y descansos, y conexión con el reloj BioTime.',
            'Nómina quincenal con AFP, SFS, ISR y préstamos; TSS, pago de TSS e IR-3, regalía pascual, vacaciones y licencias.',
            'Prestaciones laborales al salir, amonestaciones con documento y préstamos con su tabla de cuotas.',
        ]],
        ['Tienda en línea', [
            'Catálogo público con los precios y promociones del sistema, carrito y pedidos que llegan a «Pedidos en línea» para facturar.',
        ]],
        ['Administración, seguridad y soporte', [
            'Usuarios, roles y más de 70 permisos; cada persona ve solo su sucursal y lo que su rol le abre.',
            'Verificación en dos pasos por correo, auditoría de todo lo que se hace, respaldo descargable y actualizador de la base con respaldo previo.',
            'Centro de notificaciones (stock bajo, tasa, NCF por vencer, e-CF, etc.), centro de reportes y centro de entrenamiento que se adapta al rol.',
            'Monedas con tasa del dólar automática y marcas comerciales con su propio logo y datos en la factura.',
        ]],
    ];
}

/* ============================================================
 *  Lista de entrega: lo pendiente agrupado por quién lo tiene
 * ============================================================ */

function ii_lista_entrega(array $areas, array $marcas, array $tiendas): array
{
    $por = [];
    foreach ($areas as $a) {
        foreach ($a['items'] as $it) {
            if ($it['estado'] === II_OK || $it['necesitamos'] === '') continue;
            $por[$it['responsable'] ?: 'Importers'][] = ['que' => $it['necesitamos'], 'tema' => $it['tema'], 'estado' => $it['estado']];
        }
    }
    foreach ($marcas as $m) {
        if ($m['estado'] === II_OK) continue;
        $por['Encargadas de marca'][] = ['que' => implode(' ', $m['pendientes']), 'tema' => 'Marca ' . $m['nombre'], 'estado' => $m['estado']];
    }
    if (!$tiendas) {
        $por['Dirección'][] = ['que' => 'Definir las marcas comerciales que facturan con su propia cara: logo, teléfono, dirección, política de devolución y pie de factura de cada una.',
                               'tema' => 'Marcas comerciales (factura)', 'estado' => II_FALTA];
    } else {
        foreach ($tiendas as $t) {
            if ($t['estado'] === II_OK) continue;
            $por['Encargadas de marca'][] = ['que' => 'Para la factura de ' . $t['nombre'] . ': ' . implode(', ', $t['faltan']) . '.', 'tema' => 'Factura de ' . $t['nombre'], 'estado' => $t['estado']];
        }
    }
    $orden = ['Kyros Solutions', 'Kyros Solutions con las encargadas de marca', 'Contabilidad', 'Contabilidad y LUGANIS', 'Dirección y Contabilidad', 'Dirección', 'Encargadas de marca', 'Encargada de L\'Occitane', 'Operaciones', 'Recursos Humanos', 'Administración del sistema'];
    uksort($por, fn($a, $b) => (array_search($a, $orden, true) === false ? 99 : array_search($a, $orden, true)) <=> (array_search($b, $orden, true) === false ? 99 : array_search($b, $orden, true)));
    return $por;
}

/* ============================================================
 *  El Word
 * ============================================================ */

/** Genera el informe en un archivo temporal y devuelve su ruta. */
function ii_word(array $d): string
{
    require_once __DIR__ . '/docx.php';
    $est = ii_estados();
    $cliente = trim((string) setting('nombre', '')) ?: 'Importers';
    if (ii_es_demo($cliente)) $cliente = 'Importers TyE, S. A.';
    $clienteFrase = rtrim($cliente, '.');   // «… de Importers TyE, S. A.. Lo que» no
    $fechaLarga = ii_fecha_larga(time());

    $w = new Docx(['titulo' => 'Informe de integración NexoPOS — ' . $cliente, 'asunto' => 'Estado del sistema e información pendiente',
                   'autor' => II_AUTOR, 'empresa' => II_EMPRESA]);
    $kyros = ii_logo_kyros();
    $w->encabezado($kyros, 'Informe de integración · ' . $cliente, 3.0);
    $w->pie(II_EMPRESA . ' · Preparado por ' . II_AUTOR . ', ' . II_CARGO);

    /* ---------- Portada ---------- */
    $w->espacio(30);
    if ($kyros) $w->imagen($kyros, 6.0, 'left');
    else        $w->parrafo([['t' => 'KYROS', 'b' => true, 'tam' => 30, 'color' => Docx::AZUL, 'espaciado' => 40], ['t' => '  SOLUTIONS', 'tam' => 12, 'color' => Docx::AZUL_MEDIO, 'espaciado' => 60]]);
    $w->espacio(70);
    $w->parrafo('INFORME DE INTEGRACIÓN', ['tam' => 11, 'b' => true, 'color' => Docx::AZUL_MEDIO, 'espaciado' => 40, 'despues' => 4]);
    $w->parrafo('NexoPOS para ' . $cliente, ['tam' => 28, 'b' => true, 'color' => Docx::AZUL, 'despues' => 8]);
    $w->parrafo('Lo que ya tiene el sistema, cómo funciona y la información que falta por parte de Importers para dar por finalizada la integración.',
                ['tam' => 13, 'color' => Docx::GRIS, 'despues' => 40]);
    $w->tabla([['t' => '', 'w' => 0.32], ['t' => '', 'w' => 0.68]], [
        [['t' => 'Preparado por', 'color' => Docx::GRIS], ['t' => II_AUTOR . "\n" . II_CARGO . ' · ' . II_EMPRESA, 'b' => true]],
        [['t' => 'Preparado para', 'color' => Docx::GRIS], ['t' => $cliente . ' — Dirección, Contabilidad y encargadas de marca', 'b' => true]],
        [['t' => 'Fecha', 'color' => Docx::GRIS], ['t' => $fechaLarga, 'b' => true]],
        [['t' => 'Fuente de los datos', 'color' => Docx::GRIS], ['t' => 'Base de datos del sistema al ' . date('d/m/Y H:i', strtotime($d['fecha'])) . ($d['sistema']['_build'] ? ' · versión ' . $d['sistema']['_build'] : ''), 'b' => true]],
    ], ['cabecera' => false, 'tam' => 10.5, 'bordes' => true]);
    $logoCli = ii_logo_cliente();
    if ($logoCli) { $w->espacio(24); $w->imagen($logoCli, 4.2, 'left'); }
    /* ---------- 1. Resumen ---------- */
    $c = $d['resumen']['conteo'];
    $w->titulo1('1. Resumen ejecutivo', true);
    $w->parrafo('NexoPOS ya opera las ventas, el inventario, las compras, las finanzas, la nómina y el marketing de ' . $clienteFrase
        . '. Lo que falta para cerrar la integración no es desarrollo: es información de la empresa que solo Importers puede entregar, y algunas decisiones.');
    $w->tabla([
        ['t' => 'Avance de la información', 'w' => 1.4], ['t' => 'Completo', 'w' => 1, 'alin' => 'center'], ['t' => 'Incompleto', 'w' => 1, 'alin' => 'center'],
        ['t' => 'Pendiente', 'w' => 1, 'alin' => 'center'], ['t' => 'Por confirmar', 'w' => 1, 'alin' => 'center'],
    ], [[
        ['t' => $d['resumen']['avance'] . ' %', 'b' => true, 'tam' => 16, 'color' => Docx::AZUL],
        ['t' => (string) $c[II_OK], 'b' => true, 'tam' => 14, 'fondo' => $est[II_OK][1], 'color' => $est[II_OK][2]],
        ['t' => (string) $c[II_PARCIAL], 'b' => true, 'tam' => 14, 'fondo' => $est[II_PARCIAL][1], 'color' => $est[II_PARCIAL][2]],
        ['t' => (string) $c[II_FALTA], 'b' => true, 'tam' => 14, 'fondo' => $est[II_FALTA][1], 'color' => $est[II_FALTA][2]],
        ['t' => (string) $c[II_CONFIRMAR], 'b' => true, 'tam' => 14, 'fondo' => $est[II_CONFIRMAR][1], 'color' => $est[II_CONFIRMAR][2]],
    ]]);
    $w->parrafo('El avance cuenta lo que se puede medir en la base (lo «incompleto» vale la mitad). Lo «por confirmar» son decisiones o datos que hay que validar en una reunión.',
                ['tam' => 9, 'color' => Docx::GRIS, 'i' => true]);

    $grupos = [];
    foreach ($d['areas'] as $a) foreach ($a['items'] as $it) {
        if ($it['estado'] !== II_FALTA) continue;
        $clave = $it['necesitamos'] ?: $it['detalle'];
        $grupos[$clave][] = $it['tema'];
    }
    $criticos = [];
    foreach ($grupos as $que => $temas) $criticos[] = [['t' => implode(', ', $temas) . ': ', 'b' => true], ['t' => $que]];
    if ($criticos) {
        $w->titulo3('Lo más importante para cerrar');
        $w->vinetas(array_slice($criticos, 0, 10));
    }
    $w->titulo3('El sistema en números');
    $s = $d['sistema'];
    $celdas = [];
    foreach ($s as $k => $v) if ($k[0] !== '_') $celdas[] = ['t' => [ii_n($v), $k]];
    if ($s['_desde']) $celdas[] = ['t' => [$s['_desde'], 'Primera venta']];
    $filasNum = [];
    foreach (array_chunk($celdas, 4) as $fila) {
        $fila = array_pad($fila, 4, ['t' => '']);
        $filasNum[] = array_map(fn($c) => $c['t'] === '' ? '' : ['t' => [[['t' => $c['t'][0], 'b' => true, 'tam' => 13, 'color' => Docx::AZUL]], [['t' => $c['t'][1], 'color' => Docx::GRIS, 'tam' => 8.5]]]], $fila);
    }
    $w->tabla([['t' => '', 'w' => 1], ['t' => '', 'w' => 1], ['t' => '', 'w' => 1], ['t' => '', 'w' => 1]], $filasNum, ['cabecera' => false]);

    /* ---------- 2. Lo que ya tiene ---------- */
    $w->titulo1('2. Lo que ya tiene el sistema y cómo funciona', true);
    $w->parrafo('NexoPOS es un sistema web: funciona desde el navegador en computadoras, tabletas y teléfonos, en todas las sucursales a la vez y con una sola base de datos. Cada persona entra con su usuario y ve solo lo que su rol le permite.');
    $w->recuadro([
        [['t' => 'Cómo se actualiza: ', 'b' => true], ['t' => 'cada mejora se publica en cPanel con «Update From Remote» y, si trae cambios de base de datos, el super administrador los aplica desde Administración → Actualizar base de datos, que guarda un respaldo antes de tocar nada.']],
    ], 'EEF2FF', Docx::AZUL_MEDIO, ['tam' => 9.5]);
    foreach (ii_modulos() as [$titulo, $funciones]) {
        $w->titulo2($titulo);
        $w->vinetas($funciones);
    }

    /* ---------- 3. Pendiente general ---------- */
    $w->titulo1('3. Información pendiente por parte de Importers', true);
    $w->parrafo('Cada tema dice cómo está hoy en el sistema, qué necesitamos y quién lo tiene. El estado se calcula con los datos reales de la base en la fecha de este informe.');
    foreach ($d['areas'] as $i => $a) {
        if (!$a['items']) continue;
        $w->titulo2('3.' . ($i + 1) . ' ' . $a['titulo']);
        $filas = [];
        foreach ($a['items'] as $it) {
            $e = $est[$it['estado']];
            $filas[] = [
                ['t' => $it['tema'], 'b' => true],
                ['t' => $e[0], 'fondo' => $e[1], 'color' => $e[2], 'b' => true, 'alin' => 'center'],
                $it['detalle'],
                ['t' => $it['estado'] === II_OK ? '—' : ($it['necesitamos'] . ($it['responsable'] ? "\n" . 'Responsable: ' . $it['responsable'] : ''))],
            ];
        }
        $w->tabla([['t' => 'Tema', 'w' => 0.2], ['t' => 'Estado', 'w' => 0.13, 'alin' => 'center'], ['t' => 'Cómo está hoy', 'w' => 0.32], ['t' => 'Qué necesitamos', 'w' => 0.35]], $filas, ['tam' => 8.5]);
    }

    /* ---------- 4. Por marca ---------- */
    $w->titulo1('4. Información pendiente por marca', true);
    $w->parrafo('El catálogo de cada marca, medido producto por producto. Cada marca reúne sus productos y los que están en su tienda (marca comercial) sin la marca asignada. «Sin existencia cargada» cuenta los productos que nunca han tenido inventario; un producto agotado no es un pendiente.');
    $filas = [];
    foreach ($d['marcas'] as $m) {
        $e = $est[$m['estado']];
        $num = fn($v) => ['t' => (int) $v > 0 ? ii_n($v) : '—', 'alin' => 'center', 'color' => (int) $v > 0 ? 'B42318' : Docx::GRIS];
        $filas[] = [['t' => $m['nombre'], 'b' => true], ['t' => ii_n($m['productos']), 'alin' => 'center'],
                    $num($m['sin_marca_asignada']), $num($m['sin_precio']), $num($m['sin_costo']), $num($m['sin_barras']), $num($m['sin_categoria']), $num($m['sin_existencia']),
                    ['t' => $e[0], 'fondo' => $e[1], 'color' => $e[2], 'b' => true, 'alin' => 'center']];
    }
    if ($filas) {
        $w->tabla([['t' => 'Marca', 'w' => 1.5], ['t' => 'Productos', 'w' => 0.85], ['t' => 'Sin marca asignada', 'w' => 0.9], ['t' => 'Sin precio', 'w' => 0.8], ['t' => 'Sin costo', 'w' => 0.8],
                   ['t' => 'Sin código de barras', 'w' => 0.95], ['t' => 'Sin categoría', 'w' => 0.9], ['t' => 'Sin existencia cargada', 'w' => 0.95], ['t' => 'Estado', 'w' => 1.0]],
                  $filas, ['tam' => 8.5]);
    } else {
        $w->parrafo('No hay marcas registradas en el sistema.', ['i' => true]);
    }
    foreach ($d['marcas'] as $m) {
        if (!$m['pendientes']) continue;
        $w->titulo3($m['nombre']);
        $w->vinetas($m['pendientes']);
    }
    $w->titulo2('Marcas comerciales (datos de la factura)');
    if (!$d['tiendas']) {
        $w->parrafo('Todavía no hay marcas comerciales: las facturas salen con los datos de la empresa. Para que la factura de cada marca salga con su logo, teléfono y política de devolución, hay que crearlas en Administración → Tiendas y marcas.');
    } else {
        $filas = [];
        foreach ($d['tiendas'] as $t) {
            $e = $est[$t['estado']];
            $filas[] = [['t' => $t['nombre'], 'b' => true], ['t' => $e[0], 'fondo' => $e[1], 'color' => $e[2], 'b' => true, 'alin' => 'center'],
                        $t['faltan'] ? 'Falta: ' . implode(', ', $t['faltan']) . '.' : 'Completa.'];
        }
        $w->tabla([['t' => 'Marca comercial', 'w' => 0.3], ['t' => 'Estado', 'w' => 0.17, 'alin' => 'center'], ['t' => 'Detalle', 'w' => 0.53]], $filas);
    }

    /* ---------- 5. Lista de entrega ---------- */
    $w->titulo1('5. Lista de entrega por responsable', true);
    $w->parrafo('El mismo pendiente, ordenado por quién tiene la información. Sirve como lista de verificación para la reunión de cierre.');
    foreach ($d['entrega'] as $resp => $items) {
        $w->titulo2($resp);
        $filas = [];
        foreach ($items as $x) {
            $e = $est[$x['estado']];
            $filas[] = [['t' => '☐', 'alin' => 'center', 'tam' => 11], ['t' => $x['tema'], 'b' => true], $x['que'], ['t' => $e[0], 'fondo' => $e[1], 'color' => $e[2], 'b' => true, 'alin' => 'center']];
        }
        $w->tabla([['t' => '', 'w' => 0.05], ['t' => 'Tema', 'w' => 0.25], ['t' => 'Qué entregar', 'w' => 0.53], ['t' => 'Estado', 'w' => 0.17, 'alin' => 'center']], $filas, ['tam' => 8.5]);
    }

    /* ---------- 6. Cómo entregar ---------- */
    $w->titulo1('6. Cómo entregar la información');
    $w->vinetas([
        [['t' => 'Catálogos, clientes, ventas históricas e inventario: ', 'b' => true], ['t' => 'en Excel. El sistema los carga desde Dirección → Cargar datos históricos, con vista previa y sin duplicar lo que ya existe.']],
        [['t' => 'Catálogo de cuentas y cuentas de cada asiento: ', 'b' => true], ['t' => 'en Excel, preparado o validado por el contador.']],
        [['t' => 'Rangos de NCF y e-CF: ', 'b' => true], ['t' => 'captura de la Oficina Virtual de la DGII o la carta de autorización; los de e-CF los gestiona LUGANIS.']],
        [['t' => 'Logos: ', 'b' => true], ['t' => 'PNG con fondo transparente, a buena resolución.']],
        [['t' => 'Decisiones (por confirmar): ', 'b' => true], ['t' => 'en una reunión de cierre de 45 minutos con Dirección y Contabilidad.']],
    ]);
    $w->espacio(10);
    $w->recuadro([
        [['t' => 'Este informe se genera desde el propio sistema ', 'b' => true], ['t' => '(Administración → Informe de integración). Se puede volver a descargar en cualquier momento: los estados se recalculan con la información que se vaya cargando.']],
    ], 'F3F4F6', Docx::GRIS, ['tam' => 9.5]);
    $w->espacio(16);
    $w->parrafo(II_AUTOR, ['b' => true, 'despues' => 0]);
    $w->parrafo(II_CARGO . ' · ' . II_EMPRESA, ['color' => Docx::GRIS]);

    $ruta = tempnam(sys_get_temp_dir(), 'informe_') . '.docx';
    $w->guardar($ruta);
    return $ruta;
}

function ii_fecha_larga(int $ts): string
{
    $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return (int) date('j', $ts) . ' de ' . $meses[(int) date('n', $ts) - 1] . ' de ' . date('Y', $ts);
}
