<div class="acceso">
  <div class="acceso-marca">
    <span class="marca-sello" aria-hidden="true">XC</span>
    <h1>Verificación en 2 pasos</h1>
    <p><?= $configurar ? 'Los administradores la necesitan para entrar. Se configura una sola vez.' : 'Abre tu app de autenticación y escribe el código.' ?></p>
  </div>
  <form method="post" action="?p=verificar" class="tarjeta form-grid" autocomplete="off">
    <?= campo_csrf() ?>
    <?php if ($error): ?><div class="aviso aviso-error" role="alert"><?= icono('aviso') ?><span><?= e($error) ?></span></div><?php endif; ?>
    <?php if ($configurar): ?>
      <ol class="pasos-2p">
        <li>En tu celular abre <strong>Contraseñas</strong> (iPhone), <strong>Google Authenticator</strong> o <strong>Microsoft Authenticator</strong>.</li>
        <li>Agrega una cuenta y escanea este código:
          <div class="qr" id="qr" data-uri="<?= e($uri) ?>" role="img" aria-label="Código QR para la app de autenticación"></div>
          <p class="ayuda">¿Estás en ese mismo celular? <a href="<?= e($uri) ?>">Ábrelo en la app</a> o escribe esta clave:</p>
          <p class="mono clave-2p"><?= e(trim(chunk_split($clave, 4, ' '))) ?></p>
        </li>
        <li>Escribe el código de 6 dígitos que aparece.</li>
      </ol>
    <?php endif; ?>
    <label>Código <input name="codigo" class="mono codigo-2p" <?= $configurar ? 'inputmode="numeric" maxlength="7"' : 'maxlength="14" autocapitalize="characters"' ?> autocomplete="one-time-code" spellcheck="false" required<?= $configurar ? '' : ' autofocus' ?>></label>
    <button class="btn btn-primario btn-grande"><?= $configurar ? 'Activar y entrar' : 'Entrar' ?></button>
    <?php if (!$configurar): ?><p class="ayuda">¿No tienes tu celular? Escribe uno de tus códigos de respaldo (como ABCDE-FGH23). Si tampoco los tienes, otro administrador puede restablecerlo en Usuarios.</p><?php endif; ?>
    <p class="ayuda"><a href="?p=login">Volver a empezar</a></p>
  </form>
</div>
<?php if ($configurar): ?>
<script src="assets/vendor/zxing.min.js"></script>
<script nonce="<?= nonce() ?>">
(function () {
  var c = document.getElementById('qr');
  try {
    var svg = new ZXing.BrowserQRCodeSvgWriter().write(c.dataset.uri, 1, 1); // un punto por cuadro
    var n = +svg.getAttribute('width');
    svg.setAttribute('viewBox', '0 0 ' + n + ' ' + n);
    svg.style.width = n * 4 + 'px'; // múltiplo exacto: todos los cuadros salen iguales
    svg.setAttribute('shape-rendering', 'crispEdges');
    c.appendChild(svg);
  } catch (e) { c.hidden = true; }
})();
</script>
<?php endif; ?>
