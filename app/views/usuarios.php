<?php $r = $editar ?: ['id' => 0, 'nombre' => '', 'usuario' => '', 'email' => '', 'rol' => 'bodega', 'activo' => 1]; ?>
<div class="encabezado"><div><h1>Usuarios</h1><p class="bajada">Cada persona entra con su usuario y solo ve lo que su rol permite.</p></div></div>
<div class="dos-col">
<section class="tarjeta">
  <h2><?= $r['id'] ? 'Editar usuario' : 'Nuevo usuario' ?></h2>
  <form method="post" class="form-grid">
    <?= campo_csrf() ?>
    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <label>Nombre <input name="nombre" value="<?= e($r['nombre']) ?>" required></label>
    <label>Usuario <input name="usuario" value="<?= e($r['usuario']) ?>" required autocapitalize="none" pattern="[a-zA-Z0-9._\-]{3,50}"></label>
    <label>Correo (para alertas) <input name="email" type="email" value="<?= e($r['email']) ?>"></label>
    <label>Rol
      <select name="rol"><?php foreach (NOMBRES_ROL as $k => $t): ?><option value="<?= $k ?>" <?= $r['rol'] === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select>
    </label>
    <label>Contraseña <?= $r['id'] ? '(vacía = no cambiar)' : '' ?> <input name="pass" type="password" minlength="10" autocomplete="new-password" <?= $r['id'] ? '' : 'required' ?>></label>
    <label class="check"><input type="checkbox" name="activo" <?= $r['activo'] ? 'checked' : '' ?>> Activo</label>
    <div><button class="btn btn-primario">Guardar</button> <?php if ($r['id']): ?><a class="btn" href="?p=usuarios">Nuevo</a><?php endif; ?></div>
  </form>
  <?php if ($r['id'] && $r['rol'] === 'admin' && $r['totp_secreto'] !== null && (int)$r['id'] !== (int)usuario()['id']): ?>
  <form method="post" class="form-grid" style="margin-top:1.2rem" data-confirmar="¿Restablecer los 2 pasos de <?= e($r['nombre']) ?>?" data-detalle="Úsalo solo si perdió su celular y sus códigos. Se cierra su sesión y al entrar enlaza un celular de nuevo." data-si="Restablecer">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="restablecer_2p"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <div><button class="btn">Restablecer verificación en 2 pasos</button></div>
  </form>
  <?php endif; ?>
  <h3>Qué puede hacer cada rol</h3>
  <ul class="sutil">
    <li><strong>Administrador:</strong> todo, incluso importar, usuarios y deshacer cualquier movimiento.</li>
    <li><strong>Compras:</strong> ver inventario, entradas, verificar, crear y editar productos, alertas y mínimos sugeridos, precios y envíos.</li>
    <li><strong>Bodega:</strong> entradas, salidas, devoluciones, conteos, verificar, ver alertas y deshacer lo suyo de los últimos 15 minutos.</li>
    <li><strong>Paquetería:</strong> ver productos y stock, salidas, verificar y deshacer lo suyo de los últimos 15 minutos. No exporta ni ve movimientos.</li>
  </ul>
</section>
<section class="tarjeta">
  <h2>Equipo</h2>
  <div class="tabla-scroll"><table class="tabla">
    <thead><tr><th>Nombre</th><th>Usuario</th><th>Rol</th><th>Correo</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $x): ?>
      <tr class="<?= $x['activo'] ? '' : 'tachado' ?>">
        <td><?= e($x['nombre']) ?></td><td class="mono"><?= e($x['usuario']) ?></td><td><?= e(NOMBRES_ROL[$x['rol']]) ?><?php if ($x['rol'] === 'admin'): ?> <span class="chip chip-mini <?= $x['dos_pasos'] ? 'chip-ok' : 'chip-aviso' ?>"><?= $x['dos_pasos'] ? '2 pasos' : 'Falta 2 pasos' ?></span><?php endif; ?></td>
        <td><?= e($x['email']) ?></td><td class="der"><a href="?p=usuarios&id=<?= (int)$x['id'] ?>">Editar</a></td>
      </tr>
    <?php endforeach; ?>
  </tbody></table></div>
</section>
</div>
