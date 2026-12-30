<div class="acceso">
  <div class="acceso-marca">
    <span class="marca-sello" aria-hidden="true">XC</span>
    <h1>Guarda estos códigos</h1>
    <p>Si pierdes tu celular, cada uno te deja entrar una vez. No se vuelven a mostrar.</p>
  </div>
  <form method="post" action="?p=codigos_respaldo" class="tarjeta form-grid">
    <?= campo_csrf() ?>
    <ul class="respaldos mono" id="respaldos"><?php foreach ($codigos as $c): ?><li><?= e($c) ?></li><?php endforeach; ?></ul>
    <p class="ayuda">Imprímelos o guárdalos en un lugar seguro, que no sea este mismo celular.</p>
    <button type="button" class="btn" id="imprimir"><?= icono('imprimir') ?> Imprimir</button>
    <button class="btn btn-primario btn-grande">Ya los guardé</button>
  </form>
</div>
<script nonce="<?= nonce() ?>">document.getElementById('imprimir').addEventListener('click', function () { window.print(); });</script>
