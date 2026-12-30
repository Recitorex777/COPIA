<?php
/** Usuarios (5.10): lista con buscador y filtros; formulario para crear o editar. */
$r = $editar ?: ['id' => 0, 'nombre' => '', 'usuario' => '', 'email' => '', 'rol' => 'bodega', 'roles_extra' => '', 'activo' => 1];
$extra_sel = limpiar_roles_extra($r['roles_extra'] ?? '', (string)$r['rol']);
$q = is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '';
$soy_principal = es_admin_principal((int)$quien['id']);
$principal_id = admin_principal_id();
// Un administrador que no es el principal no puede dar ni quitar el rol de administrador.
$roles_elegibles = $soy_principal || ($r['id'] && in_array($r['rol'], ROLES_ADMIN, true) && (int)$r['id'] === (int)$quien['id']) ? NOMBRES_ROL : array_diff_key(NOMBRES_ROL, array_flip(ROLES_ADMIN));
?>
<div class="titulo-fila">
  <h1>Usuarios <span class="sutil"><?= $total ?> <?= $total === 1 ? 'cuenta' : 'cuentas' ?></span></h1>
  <div class="acciones"><a class="btn btn-primario" href="?p=usuarios&amp;nueva=1">+ Nueva cuenta</a></div>
</div>
<p class="sutil">Quién puede entrar al sistema y con qué rol. Solo el <strong>administrador principal</strong> crea o cambia cuentas de administrador.</p>

<?php if ($mostrar_form): ?>
<section class="tarjeta" style="margin-bottom:1rem">
  <h2><?= $r['id'] ? 'Editar cuenta de ' . e($r['nombre']) : 'Nueva cuenta' ?></h2>
  <form method="post" class="form-grid">
    <?= campo_csrf() ?>
    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <label>Nombre <input name="nombre" value="<?= e($r['nombre']) ?>" maxlength="100" required></label>
    <label>Usuario <input name="usuario" value="<?= e($r['usuario']) ?>" required autocapitalize="none" pattern="[a-zA-Z0-9._-]{3,50}"></label>
    <label>Correo (para alertas) <input name="email" type="email" maxlength="150" value="<?= e((string)$r['email']) ?>"></label>
    <label>WhatsApp (para alertas) <input name="telefono" type="tel" inputmode="tel" maxlength="20" placeholder="10 dígitos" value="<?= e((string)($r['telefono'] ?? '')) ?>"></label>
    <label>Rol
      <select name="rol" id="rol-principal"><?php foreach ($roles_elegibles as $k => $t): ?><option value="<?= $k ?>" <?= $r['rol'] === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select>
    </label>
    <fieldset id="roles-extra">
      <legend>También puede hacer lo de… <span class="sutil">(roles adicionales: sus permisos se suman)</span></legend>
      <?php foreach (ROLES_EXTRA as $k): ?>
        <label class="check" data-rol-extra="<?= $k ?>"><input type="checkbox" name="roles_extra[]" value="<?= $k ?>" <?= in_array($k, $extra_sel, true) ? 'checked' : '' ?>> <?= e(NOMBRES_ROL[$k]) ?></label>
      <?php endforeach; ?>
      <p class="ayuda" id="roles-extra-admin" hidden>Administrador y Admin CFO ya pueden hacer todo: no llevan roles adicionales.</p>
    </fieldset>
    <?php if ((int)$r['id'] && !reautenticado_reciente()): ?><label>Confirma con tu contraseña <?php parcial('reautenticar', ['opcional' => true]); ?></label><?php endif; ?>
    <script nonce="<?= e(csp_nonce()) ?>">
    (function () {
      // El rol principal no se repite como adicional; un administrador no lleva adicionales.
      var sel = document.getElementById('rol-principal'), admins = <?= json_encode(ROLES_ADMIN) ?>;
      function pintar() {
        var esAdmin = admins.indexOf(sel.value) >= 0;
        document.getElementById('roles-extra-admin').hidden = !esAdmin;
        document.querySelectorAll('[data-rol-extra]').forEach(function (l) {
          var ocultar = esAdmin || l.dataset.rolExtra === sel.value;
          l.hidden = ocultar;
          if (ocultar) l.querySelector('input').checked = false;
        });
      }
      sel.addEventListener('change', pintar); pintar();
    })();
    </script>
    <label>Contraseña <?= $r['id'] ? '(vacía = no cambiar)' : '(mínimo 10 caracteres)' ?> <input name="pass" type="password" minlength="10" autocomplete="new-password" <?= $r['id'] ? '' : 'required' ?>></label>
    <label class="check"><input type="checkbox" name="activo" <?= $r['activo'] ? 'checked' : '' ?> <?= (int)$r['id'] === (int)$quien['id'] ? 'disabled' : '' ?>> Activa</label>
    <?php if ((int)$r['id'] === (int)$quien['id']): ?><input type="hidden" name="activo" value="1"><?php endif; ?>
    <?php if (!$es_trabajador): ?>
      <label class="check"><input type="checkbox" name="trabajador" <?= $r['id'] ? '' : 'checked' ?>> Crear también como trabajador (aparece en Vendedor y Quién saca al registrar ventas)</label>
    <?php else: ?>
      <p class="sutil">Ya está en la lista de trabajadores.</p>
    <?php endif; ?>
    <?php if ($r['id']): ?><p class="sutil">Al desactivar la cuenta o cambiarle la contraseña, sus sesiones abiertas se cierran al instante.</p><?php endif; ?>
    <div><button class="btn btn-primario">Guardar</button> <a class="btn" href="?p=usuarios">Cancelar</a></div>
  </form>
  <?php if ($r['id'] && $soy_principal && (int)$r['id'] !== (int)$quien['id'] && dos_pasos_activo((int)$r['id'])): ?>
  <form method="post" class="fila-form" data-confirmar="¿Quitar la verificación en dos pasos de esta cuenta?" data-detalle="Se cierran sus sesiones y, al entrar, tendrá que activarla otra vez con su celular.">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="quitar_dos_pasos"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <span class="sutil">Tiene la verificación en dos pasos activa.</span> <button class="btn btn-chico">Quitarla (perdió el celular)</button>
  </form>
  <?php endif; ?>
  <details class="sutil" style="margin-top:.8rem">
    <summary>Qué puede hacer cada rol</summary>
    <ul>
      <li><strong>Administrador principal:</strong> el dueño. Todo; es el único que crea o cambia cuentas de Administrador y Admin CFO, pasa su cargo a otro y ve la Auditoría de lo que hace cada usuario.</li>
      <li><strong>Administrador:</strong> todo: dinero, cuentas (que no sean de administración), seguridad, configuración, cancelar ventas, deshacer movimientos, ajustes y aprobar conteos.</li>
      <li><strong>Admin CFO:</strong> lo mismo que Administrador, sin crear ni cambiar cuentas de Administrador o Admin CFO. Todo lo que hace queda en la Auditoría del principal.</li>
      <li><strong>Paquetero:</strong> escanea y verifica los productos de cada venta (alerta si es correcto, incorrecto o de más), empaca y entrega. No toca existencias fuera de la venta ni crea, cambia o cancela ventas.</li>
      <li><strong>Ventas:</strong> consulta el inventario disponible, crea notas de venta y clientes. El stock se aparta al registrar la nota. Ve solo las ventas que registró (los administradores ven todas). No ve costos ni utilidad, no cambia existencias ni cancela ventas.</li>
      <li><strong>Compras:</strong> solo consulta: inventario, agotados, stock bajo, mínimos y cantidades sugeridas (Por resurtir, con CSV) y alertas.</li>
      <li><strong>Bajador de inventario:</strong> solo bajas por escaneo, cada una con su motivo; no puede bajar lo apartado para pedidos. Ve solo su propio historial.</li>
      <li><strong>Inventarios:</strong> entradas, bajas, devoluciones, dañados, ajustes, Contar anaquel, alta y edición de productos, códigos y ubicaciones, historial. No ve costos ni precios, no cancela ventas ni administra usuarios.</li>
      <li><strong>Varios roles:</strong> si una persona hace dos trabajos, márcale roles adicionales; sus permisos se suman. Administrador y Admin CFO no llevan adicionales (ya tienen todo).</li>
      <li><strong>Full (Mercado Libre):</strong> el área de Full. Por modelo (SKU por cuenta, mínimos en Full), armar, preparar y enviar envíos a Full, retornos y ligar publicaciones. No ve precios ni ajustes.</li>
    </ul>
  </details>
</section>
<?php endif; ?>

<div class="barra-herramientas">
  <form method="get" class="buscador-escaneo" role="search">
    <input type="hidden" name="p" value="usuarios">
    <?php foreach (['rol', 'activo'] as $k): if (!is_scalar($_GET[$k] ?? null) || (string)$_GET[$k] === '') continue; ?>
      <input type="hidden" name="<?= $k ?>" value="<?= e((string)$_GET[$k]) ?>">
    <?php endforeach; ?>
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Busca por nombre, usuario o correo" autocomplete="off">
  </form>
  <?php parcial('filtros', ['conservar' => ['q'], 'filtros' => $filtros]); ?>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Nombre</th><th>Correo</th><th>Rol</th><th>Estado</th><th>Último acceso</th><th></th></tr></thead>
  <tbody>
  <?php if (!$rows): ?>
    <tr class="fila-vacia"><td colspan="6"><?php parcial('vacio', ['titulo' => 'Sin cuentas con esos filtros.', 'texto' => 'Quita los filtros o busca otro nombre.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($rows as $x): $yo = (int)$x['id'] === (int)$quien['id']; ?>
    <tr class="<?= $x['activo'] ? '' : 'tachado' ?>">
      <td class="celda-principal"><?= e($x['nombre']) ?><?= $yo ? ' <span class="sutil">(tú)</span>' : '' ?><div class="mov-sub mono"><?= e($x['usuario']) ?></div></td>
      <td data-etiqueta="Correo"><?= e((string)$x['email']) ?></td>
      <td data-etiqueta="Rol"><?= (int)$x['id'] === $principal_id ? '<strong>Administrador principal</strong>' : e(nombre_rol($x)) ?>
        <?php if ($soy_principal && $x['rol'] === 'admin' && $x['activo'] && (int)$x['id'] !== $principal_id): ?>
          <form method="post" class="en-linea" data-confirmar="¿Pasar el cargo de administrador principal a <?= e(($x['nombre'])) ?>?" data-detalle="Dejarás de poder cambiar cuentas de administrador.">
            <?= campo_csrf() ?><input type="hidden" name="accion" value="principal"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
            <button class="link">Hacer principal</button>
          </form>
        <?php endif; ?></td>
      <td data-etiqueta="Estado"><?= $x['activo'] ? 'Activa' . ((int)$x['sesiones'] ? ' · <span class="chip chip-mini">' . (int)$x['sesiones'] . ' abierta' . ((int)$x['sesiones'] === 1 ? '' : 's') . '</span>' : '') : '<span class="chip chip-mini">Inactiva</span>' ?></td>
      <td data-etiqueta="Último acceso"><?= $x['ultimo_acceso'] ? e(hace_tiempo($x['ultimo_acceso'])) : '<span class="sutil">Nunca</span>' ?></td>
      <td class="der celda-accion"><a href="?p=usuarios&amp;id=<?= (int)$x['id'] ?>">Editar</a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
