/* Escaner: módulo reutilizable para cualquier pantalla.
   - Lector USB/Bluetooth en modo teclado (escribe el código + Enter).
   - Cámara: lector nativo del navegador (BarcodeDetector) o ZXing, que se carga solo cuando hace falta.
   Uso:
     var e = Escaner.montar(input, {
       onCodigo: function (codigo) { ... },       // obligatorio
       boton: elementoBotonCamara,                // opcional
       aceptaLectura: function () { return true; }, // opcional: false = ignora lecturas de cámara
       puedeEnfocar: function () { return true; },  // opcional: false = no regresa el foco
       mantenerFoco: true,                         // opcional: un clic en zona vacía regresa el foco al campo
       onManual: function (texto) { ... }          // opcional: Enter de algo escrito a mano (no por el lector)
     });
     e.enfocar(); e.abrirCamara(); e.cerrarCamara(); e.esLector();
   Los buscadores con [data-escaner-camara] se montan solos (ver _buscador_escaneo.php). */
(function () {
  'use strict';

  /* ---------- Sonidos ---------- */
  var ctx = null;
  // Safari solo deja sonar si el audio se activó con un toque; también lo pausa al bloquear el teléfono.
  function activarSonido() {
    try {
      ctx = ctx || new (window.AudioContext || window.webkitAudioContext)();
      if (ctx.state !== 'running') ctx.resume().catch(function () {});
    } catch (e) {}
  }
  ['touchend', 'click', 'keydown'].forEach(function (ev) { document.addEventListener(ev, activarSonido, { passive: true }); });
  function beep(ok) {
    try {
      activarSonido();
      var o = ctx.createOscillator(), g = ctx.createGain();
      o.type = ok ? 'sine' : 'square';
      o.frequency.value = ok ? 1250 : 220;
      g.gain.value = 0.12;
      o.connect(g); g.connect(ctx.destination);
      o.start(); o.stop(ctx.currentTime + (ok ? 0.12 : 0.45));
    } catch (e) {}
    if (!ok && navigator.vibrate) navigator.vibrate([120, 60, 120]);
  }

  /* ---------- ZXing bajo demanda ---------- */
  var zxingCargando = null;
  function cargarZXing() {
    if (window.ZXing) return Promise.resolve();
    if (!zxingCargando) {
      zxingCargando = new Promise(function (resolve, reject) {
        var s = document.createElement('script');
        s.src = 'assets/vendor/zxing.min.js';
        s.onload = function () { resolve(); };
        s.onerror = function () { zxingCargando = null; reject(new Error('No se pudo cargar el lector de cámara.')); };
        document.head.appendChild(s);
      });
    }
    return zxingCargando;
  }

  /* ---------- Cámara (una sola para toda la página) ---------- */
  var cam = { el: null, video: null, aviso: null, stream: null, turno: 0, alLeer: null, alCerrar: null, reabrir: null, ultimo: { c: '', t: 0 } };
  // turno cambia al abrir o cerrar: descarta lo que llegue tarde (p. ej. el permiso de la cámara).
  // Alta resolución: Safari entrega 640x480 si no se pide, y así no se leen los códigos pequeños.
  var VIDEO = { video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } }, audio: false };
  var FORMATOS = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'itf', 'qr_code'];

  function crearVentana() {
    if (cam.el) return;
    var d = document.createElement('div');
    d.className = 'camara';
    d.hidden = true;
    d.innerHTML = '<video playsinline muted></video><div class="camara-guia"></div><div class="camara-aviso" role="status"></div><button type="button" class="btn">Cerrar cámara</button>';
    document.body.appendChild(d);
    cam.el = d;
    cam.video = d.querySelector('video');
    cam.aviso = d.querySelector('.camara-aviso');
    d.querySelector('button').addEventListener('click', cerrarCamara);
  }

  function leido(codigo) {
    var ahora = Date.now();
    if (codigo === cam.ultimo.c && ahora - cam.ultimo.t < 2500) { cam.ultimo.t = ahora; return; } // sigue a la vista: cuenta una sola vez
    // Si la pantalla no lo aceptó (estaba ocupada), no se da por leído: se vuelve a entregar en cuanto pueda.
    var recibe = cam.alLeer;
    if (!recibe || recibe(codigo) === false) return;
    cam.ultimo = { c: codigo, t: ahora };
  }

  // La cámara tapa la pantalla: el resultado también se muestra encima de ella. tono: 'ok', 'error' o ''.
  function avisoCamara(texto, tono) {
    if (!camaraAbierta()) return;
    cam.aviso.className = 'camara-aviso' + (tono ? ' es-' + tono : '');
    cam.aviso.textContent = texto;
  }

  // Lo mismo, a partir del resultado que la pantalla ya pintó (clase res-ok / res-error / res-espera).
  function avisoResultado(clase, el) {
    var t = el.querySelector('.res-titulo'), n = el.querySelector('.res-producto strong');
    var texto = (t ? t.textContent : el.textContent).trim() + (n ? ' · ' + n.textContent.trim() : '');
    avisoCamara(texto.slice(0, 160), clase.indexOf('res-ok') >= 0 ? 'ok' : (clase.indexOf('res-error') >= 0 ? 'error' : ''));
  }

  function mensaje(titulo, texto) { if (window.avisar) window.avisar(titulo, texto); else alert(titulo + '. ' + texto); }

  function errorCamara(e) {
    cerrarCamara();
    var texto = {
      NotAllowedError: 'No hay permiso para usar la cámara. En el iPhone: Ajustes → Apps → Safari → Cámara → Permitir. Después recarga la página.',
      NotFoundError: 'Este equipo no tiene cámara.',
      NotReadableError: 'Otra app está usando la cámara. Ciérrala e intenta otra vez.'
    }[e && e.name];
    mensaje('No se pudo abrir la cámara', texto || (e && e.message ? e.message : String(e)) + '. Revisa el permiso de cámara del navegador.');
  }

  function abrirCamara(alLeer, alCerrar) {
    crearVentana();
    if (camaraAbierta()) cerrarCamara();
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      mensaje('La cámara no está disponible', 'Este navegador no permite usar la cámara. La app debe abrirse con https.');
      if (alCerrar) alCerrar();
      return;
    }
    cam.alLeer = alLeer;
    cam.alCerrar = alCerrar || null;
    cam.ultimo = { c: '', t: 0 };
    encender();
  }

  function encender() {
    var mio = ++cam.turno, video = cam.video;
    var vigente = function () { return mio === cam.turno; };
    cam.el.hidden = false;
    avisoCamara('Apunta al código de barras', '');
    navigator.mediaDevices.getUserMedia(VIDEO).then(function (s) {
      if (!vigente()) { apagar(s); return; }   // se cerró antes de dar el permiso
      cam.stream = s;
      var detector = null;
      if ('BarcodeDetector' in window) {
        try { detector = new window.BarcodeDetector({ formats: FORMATOS }); } catch (e) { detector = null; }
      }
      if (detector) return leerNativo(detector, video, vigente);
      return cargarZXing().then(function () { if (vigente()) return leerZXing(video, vigente); });
    }).catch(function (e) { if (vigente()) errorCamara(e); });
  }

  function leerNativo(detector, video, vigente) {
    video.srcObject = cam.stream;
    return video.play().then(function () {
      (function ciclo() {
        if (!vigente()) return;
        detector.detect(video).then(function (r) {
          if (vigente() && r && r.length) leido(r[0].rawValue);
        }).catch(function () {}).then(function () { if (vigente()) setTimeout(ciclo, 180); });
      })();
    });
  }

  // Safari (iPhone) no trae lector propio: se usa ZXing cuadro por cuadro. No se usa su modo de
  // video (decodeFromConstraints) porque invierte los colores en casi todos los cuadros y no lee.
  function leerZXing(video, vigente) {
    var hints = new Map();
    var F = ZXing.BarcodeFormat;
    hints.set(ZXing.DecodeHintType.POSSIBLE_FORMATS, [F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.ITF, F.QR_CODE]);
    hints.set(ZXing.DecodeHintType.TRY_HARDER, true);
    var lector = new ZXing.MultiFormatReader();
    lector.setHints(hints);
    var lienzo = document.createElement('canvas');
    var g = lienzo.getContext('2d', { willReadFrequently: true });
    video.srcObject = cam.stream;
    return video.play().then(function () {
      (function ciclo() {
        if (!vigente()) return;
        if (video.readyState >= 2 && video.videoWidth) {
          // Solo la franja central, donde está la guía: más rápido y sin leer códigos vecinos
          var w = video.videoWidth, h = Math.round(video.videoHeight / 2);
          if (lienzo.width !== w || lienzo.height !== h) { lienzo.width = w; lienzo.height = h; }
          g.drawImage(video, 0, Math.round(video.videoHeight / 4), w, h, 0, 0, w, h);
          var r = null;
          try {
            r = lector.decodeWithState(new ZXing.BinaryBitmap(new ZXing.HybridBinarizer(new ZXing.HTMLCanvasElementLuminanceSource(lienzo))));
          } catch (e) {}   // sin código en este cuadro
          if (r) leido(r.getText());
        }
        setTimeout(ciclo, 120);
      })();
    });
  }

  function apagar(s) { s.getTracks().forEach(function (t) { t.stop(); }); }

  // Apaga la cámara y la ventana, sin olvidar quién la abrió (para volver a abrirla al desbloquear).
  function apagarVentana() {
    cam.turno++;
    if (cam.stream) { apagar(cam.stream); cam.stream = null; }
    if (cam.video) cam.video.srcObject = null;
    if (cam.el) cam.el.hidden = true;
  }

  function cerrarCamara() {
    apagarVentana();
    cam.reabrir = false;
    var cb = cam.alCerrar;
    cam.alLeer = null;
    cam.alCerrar = null;
    if (cb) cb();
  }

  // Al bloquear el iPhone o cambiar de app la imagen se congela: se apaga y se abre de nuevo al volver.
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { if (camaraAbierta() && cam.stream) { cam.reabrir = true; apagarVentana(); } }
    else if (cam.reabrir) { cam.reabrir = false; cam.ultimo.t = Date.now(); encender(); }   // no vuelve a contar el último código
  });

  function camaraAbierta() { return !!(cam.el && !cam.el.hidden); }

  /* ---------- Montar sobre un campo ---------- */
  function montar(input, op) {
    op = op || {};
    var acepta = op.aceptaLectura || function () { return true; };
    var puedeEnfocar = op.puedeEnfocar || function () { return true; };
    function enfocar() { if (puedeEnfocar()) { input.focus(); input.select(); } }
    function entregar(codigo) {
      codigo = (codigo || '').trim();
      if (codigo) op.onCodigo(codigo);
    }
    // Lector HID y teclado: el lector escribe el código en unos milisegundos y manda Enter.
    // Una persona escribe más lento (o pega): si la pantalla pasa onManual, ese Enter va ahí.
    var teclas = [], pegado = false;
    function esLector() {
      if (pegado || teclas.length < 3) return false;
      return (teclas[teclas.length - 1] - teclas[0]) / (teclas.length - 1) <= 35;
    }
    input.addEventListener('paste', function () { pegado = true; });
    input.addEventListener('input', function () { if (!input.value) { teclas = []; pegado = false; } });
    input.addEventListener('keydown', function (ev) {
      if (ev.key.length === 1) { if (!input.value) { teclas = []; pegado = false; } teclas.push(performance.now()); return; }
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      var v = input.value.trim(), lector = esLector();
      teclas = []; pegado = false;
      if (op.onManual && v && !lector) op.onManual(v);
      else entregar(v);
    });
    function abrir() {
      abrirCamara(function (c) { if (!acepta()) return false; entregar(c); }, enfocar);
    }
    if (op.boton) op.boton.addEventListener('click', abrir);
    if (op.mantenerFoco) {
      document.addEventListener('click', function (ev) {
        if (!puedeEnfocar() || camaraAbierta()) return;
        if (ev.target.closest('input, select, textarea, button, a, label, video, summary, details')) return;
        enfocar();
      });
      // Al cerrar el Menú el navegador regresa el foco a su botón: ahí el lector escribiría en vano y su Enter lo volvería a abrir.
      var hoja = document.getElementById('menu-mas');
      if (hoja) hoja.addEventListener('close', function () {
        if (document.activeElement && document.activeElement.hasAttribute('data-abrir-menu')) document.activeElement.blur();
        if (!camaraAbierta()) enfocar();
      });
    }
    return { enfocar: enfocar, abrirCamara: abrir, cerrarCamara: cerrarCamara, esLector: esLector };
  }

  /* ---------- Buscadores con escaneo (_buscador_escaneo.php) ---------- */
  // Al leer con la cámara: pone el código en el campo y dispara 'escaneo'.
  // Si la pantalla no cancela el evento (preventDefault), se envía el formulario.
  function montarBuscadores() {
    document.querySelectorAll('[data-escaner-camara]').forEach(function (b) {
      var input = document.getElementById(b.getAttribute('data-escaner-camara'));
      if (!input || input.dataset.escanerMontado) return;
      input.dataset.escanerMontado = '1';
      b.addEventListener('click', function () {
        abrirCamara(function (codigo) {
          cerrarCamara();
          input.value = codigo;
          var ev = new CustomEvent('escaneo', { detail: { codigo: codigo }, cancelable: true });
          if (input.dispatchEvent(ev) && input.form) {
            if (input.form.requestSubmit) input.form.requestSubmit(); else input.form.submit();
          }
        });
      });
      // Con lector HID el Enter envía el formulario normalmente; la pantalla puede interceptarlo con 'escaneo'.
      input.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Enter') return;
        var e2 = new CustomEvent('escaneo', { detail: { codigo: input.value.trim() }, cancelable: true });
        if (!input.dispatchEvent(e2)) ev.preventDefault();
      });
    });
  }

  window.Escaner = {
    beep: beep,
    montar: montar,
    abrirCamara: abrirCamara,
    cerrarCamara: cerrarCamara,
    aviso: avisoCamara,
    avisoResultado: avisoResultado,
    montarBuscadores: montarBuscadores
  };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', montarBuscadores);
  else montarBuscadores();
})();
