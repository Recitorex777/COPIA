(function () {
  'use strict';
  var raiz = document.documentElement;
  var m = document.querySelector('meta[name="csrf"]');
  window.CSRF = m ? m.content : '';

  /* ---------- Tema claro / oscuro (se recuerda en este navegador) ---------- */
  function temaActual() {
    return raiz.dataset.tema || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'oscuro' : 'claro');
  }
  function pintarTema() {
    var oscuro = temaActual() === 'oscuro';
    document.querySelectorAll('[data-tema-txt]').forEach(function (s) { s.textContent = oscuro ? 'Modo claro' : 'Modo oscuro'; });
    if (raiz.dataset.tema) {
      document.querySelectorAll('meta[name="theme-color"]').forEach(function (x) { x.content = oscuro ? '#08080A' : '#F5F5F7'; x.removeAttribute('media'); });
    }
  }
  document.querySelectorAll('[data-tema-toggle]').forEach(function (b) {
    b.addEventListener('click', function () {
      var nuevo = temaActual() === 'oscuro' ? 'claro' : 'oscuro';
      raiz.dataset.tema = nuevo;
      try { localStorage.setItem('tema', nuevo); } catch (e) {}
      pintarTema();
    });
  });
  pintarTema();

  /* ---------- Diálogo propio (en lugar de confirm/alert) ----------
     preguntar({titulo, texto, si, no, peligro, soloAviso}) → Promise<bool>; avisar(titulo, texto) → Promise. */
  var dlg = document.getElementById('dialogo');
  window.preguntar = function (o) {
    o = o || {};
    if (!dlg || !dlg.showModal) {
      if (o.soloAviso) { window.alert((o.titulo || '') + '\n' + (o.texto || '')); return Promise.resolve(true); }
      return Promise.resolve(window.confirm((o.titulo || '') + '\n' + (o.texto || '')));
    }
    document.getElementById('dialogo-titulo').textContent = o.titulo || '';
    document.getElementById('dialogo-texto').textContent = o.texto || '';
    var ico = document.getElementById('dialogo-ico');
    ico.className = 'dialogo-ico' + (o.peligro ? ' peligro' : '');
    ico.innerHTML = o.icono === false ? '' : '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h0"/></svg>';
    var si = document.getElementById('dialogo-si'), no = document.getElementById('dialogo-no');
    si.textContent = o.si || 'Aceptar';
    si.className = 'btn ' + (o.peligro ? 'btn-peligro' : 'btn-primario');
    no.textContent = o.no || 'Cancelar';
    no.hidden = !!o.soloAviso;
    dlg.returnValue = '';
    return new Promise(function (resolve) {
      dlg.addEventListener('close', function fin() {
        dlg.removeEventListener('close', fin);
        resolve(dlg.returnValue === 'si');
      });
      dlg.showModal();
      setTimeout(function () { (o.soloAviso || !o.peligro ? si : no).focus(); }, 30);
    });
  };
  window.avisar = function (titulo, texto) { return window.preguntar({ titulo: titulo, texto: texto, soloAviso: true, si: 'Entendido' }); };

  // Formularios que piden confirmación: <form data-confirmar="¿…?" data-detalle="…" data-si="Sí, borrar">
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f.matches || !f.matches('form[data-confirmar]')) return;
    if (f.dataset.ok === '1') { delete f.dataset.ok; return; }
    ev.preventDefault();
    var boton = ev.submitter || null;
    window.preguntar({ titulo: f.dataset.confirmar, texto: f.dataset.detalle || '', si: f.dataset.si || 'Sí', peligro: f.dataset.peligro !== '0' }).then(function (ok) {
      if (!ok) return;
      f.dataset.ok = '1';
      if (f.requestSubmit) f.requestSubmit(boton && boton.form === f ? boton : undefined); else f.submit();
    });
  });

  // Utilidades compartidas por todas las pantallas.
  window.App = {
    // Escapa texto para meterlo en HTML.
    esc: function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; },
    // Llama a ?p=<pagina>. Con datos hace POST (con CSRF); sin datos, GET. Regresa el JSON o lanza el error del servidor.
    api: function (pagina, datos) {
      var opciones = { credentials: 'same-origin', headers: { 'X-CSRF': window.CSRF } };
      if (datos) {
        var fd = new FormData();
        Object.keys(datos).forEach(function (k) { if (datos[k] != null) fd.append(k, datos[k]); });
        opciones.method = 'POST';
        opciones.body = fd;
      }
      return fetch('?p=' + pagina, opciones).then(function (r) {
        return r.json().catch(function () { throw new Error('Respuesta inválida del servidor (¿se cerró la sesión?)'); })
          .then(function (j) {
            if (j.sesion === 'cerrada') { location.href = '?p=login'; throw new Error(j.error || 'Tu sesión se cerró.'); }
            if (!r.ok) throw new Error(j.error || 'Error ' + r.status); return j; });
      });
    }
  };

  // Cada 20 s: contadores del menú (alertas, por resurtir, ventas por validar) y si la sesión sigue abierta.
  // Este fetch no cuenta como uso de la pantalla. Si la sesión se cerró (desde Seguridad o por tiempo), va a la entrada.
  function revisarSesion() {
    if (document.hidden) return;
    fetch('?p=api_contadores', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (j.sesion === 'cerrada') { location.href = '?p=login'; return; }
      document.querySelectorAll('[data-contador]').forEach(function (b) {
        var n = j[b.dataset.contador];
        if (n == null) return;
        // Solo se muestra si hay algo pendiente (nunca un 0).
        b.textContent = n > 99 ? '99+' : (n > 0 ? n : '');
        b.hidden = !(n > 0);
      });
    }).catch(function () {});
  }
  // El Menú de arriba: se cierra con la X, con Escape o al tocar fuera.
  var hoja = document.getElementById('menu-mas');
  if (hoja) {
    document.querySelectorAll('[data-abrir-menu]').forEach(function (b) {
      b.addEventListener('click', function () { if (hoja.showModal) { hoja.showModal(); hoja.scrollTop = 0; } else location.href = '?p=ajustes'; });
    });
    hoja.querySelector('[data-cerrar-menu]').addEventListener('click', function () { hoja.close(); });
    hoja.addEventListener('click', function (ev) {
      if (ev.target !== hoja) return;
      var r = hoja.getBoundingClientRect();
      if (ev.clientX < r.left || ev.clientX > r.right || ev.clientY < r.top || ev.clientY > r.bottom) hoja.close();
    });
    window.addEventListener('pageshow', function (ev) { if (ev.persisted && hoja.open) hoja.close(); });   // al regresar con "Atrás"
  }

  // Menús desplegables de arriba (campanita, actividad): se cierran al tocar fuera o al abrir otro.
  document.addEventListener('click', function (ev) {
    document.querySelectorAll('details.desplegable[open]').forEach(function (d) {
      if (!d.contains(ev.target)) d.removeAttribute('open');
    });
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') document.querySelectorAll('details.desplegable[open]').forEach(function (d) { d.removeAttribute('open'); });
  });
  if (document.body.hasAttribute('data-con-sesion')) {
    setInterval(revisarSesion, 20000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) revisarSesion(); });
  }

  /* ---------- Envío al instante: se calcula mientras se escriben el peso y las medidas ---------- */
  document.querySelectorAll('[data-envio]').forEach(function (zona) {
    var f = zona.closest('form'), reloj = null, pedido = 0;
    var campos = ['peso_kg', 'largo_cm', 'ancho_cm', 'alto_cm'].map(function (n) { return f.elements[n]; }), destino = f.elements.zona_envio;
    function avisar(t) { var p = document.createElement('p'); p.className = 'ayuda ayuda-error'; p.textContent = t; zona.replaceChildren(p); }
    function calcular() {
      var params = new URLSearchParams({ p: 'api_envio' }), n = ++pedido;
      var corte = new AbortController(), limite = setTimeout(function () { corte.abort(); }, 10000);
      campos.forEach(function (c) { params.set(c.name, c.value.trim()); });
      if (destino) params.set('zona_envio', destino.value);
      fetch('?' + params, { credentials: 'same-origin', signal: corte.signal }).then(function (r) { return r.json(); }).then(function (j) {
        if (j.sesion === 'cerrada') { location.href = '?p=login'; return; }
        if (typeof j.html !== 'string') throw new Error(j.error || '');
        if (n === pedido) zona.innerHTML = j.html;
      }).catch(function () { if (n === pedido) avisar('No se pudo calcular el envío. Revisa tu conexión o recarga la página.'); })
        .then(function () { clearTimeout(limite); if (n === pedido) zona.style.opacity = ''; });
    }
    function pronto() { pedido++; zona.style.opacity = '.35'; clearTimeout(reloj); reloj = setTimeout(calcular, 200); }
    campos.forEach(function (c) { c.addEventListener('input', pronto); });
    if (destino) destino.addEventListener('change', pronto);
    if (!zona.querySelector('.datos') && campos.every(function (c) { return c.value.trim(); })) calcular();
    if (f.method === 'get') f.addEventListener('submit', function (ev) { ev.preventDefault(); clearTimeout(reloj); calcular(); });
  });

  /* ---------- Seguir capturando sin volver a hacer clic ---------- */
  // Al terminar de cargar: antes, el salto a #tarifas le quita el foco.
  window.addEventListener('load', function () {
    var c = document.querySelector('[data-enfocar]');
    if (c) setTimeout(function () { c.focus({ preventScroll: true }); }, 50);
  });

  // Búsqueda en vivo: <form data-vivo="id-de-la-zona">. Mientras se escribe, se trae la misma página
  // con el texto nuevo y se reemplaza solo esa zona. El Enter (o el lector) envía el formulario normal.
  document.querySelectorAll('form[data-vivo]').forEach(function (f) {
    var zona = document.getElementById(f.dataset.vivo), campo = f.querySelector('input[type=search]');
    if (!zona || !campo) return;
    var reloj = null, pedido = 0, ultimo = campo.value, giro = f.querySelector('.buscando');
    function cargar() {
      var params = new URLSearchParams(new FormData(f));
      params.delete('pag');
      Array.from(params.keys()).forEach(function (k) { if (params.get(k) === '') params.delete(k); });
      var url = '?' + params.toString(), n = ++pedido;
      if (giro) giro.hidden = false;
      fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
        if (n !== pedido) return; // llegó una respuesta vieja
        var nueva = new DOMParser().parseFromString(html, 'text/html').getElementById(f.dataset.vivo);
        if (!nueva) return;
        zona.innerHTML = nueva.innerHTML;
        history.replaceState(null, '', url);
        // Excel y CSV descargan justo lo que se está viendo
        document.querySelectorAll('[data-exportar]').forEach(function (a) {
          var u = new URLSearchParams(params), formato = new URLSearchParams(a.search).get('formato');
          u.set('p', 'exportar');
          if (formato) u.set('formato', formato);
          a.href = '?' + u.toString();
        });
      }).catch(function () {}).then(function () { if (n === pedido && giro) giro.hidden = true; });
    }
    campo.addEventListener('input', function () {
      if (campo.value === ultimo) return;
      ultimo = campo.value;
      clearTimeout(reloj);
      reloj = setTimeout(cargar, 250);
    });
    f.addEventListener('submit', function () { clearTimeout(reloj); pedido++; });
  });

  // Seleccionar todo en tablas con casillas
  document.querySelectorAll('[data-todos]').forEach(function (c) {
    c.addEventListener('change', function () {
      document.querySelectorAll('input[name="' + c.dataset.todos + '"]').forEach(function (x) { x.checked = c.checked; });
    });
  });

  // Renglones que abren una ficha (tr[data-href]); los clics en ligas, botones o formularios se respetan.
  document.addEventListener('click', function (ev) {
    var tr = ev.target.closest('tr[data-href]');
    if (!tr || ev.target.closest('a, button, input, select, label, form')) return;
    location.href = tr.getAttribute('data-href');
  });

  // Botón "Deshacer" de la tabla de movimientos (_tabla_movimientos.php)
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-deshacer]');
    if (!b) return;
    window.preguntar({ titulo: '¿Deshacer este movimiento?', texto: 'Se registra el movimiento contrario.', si: 'Deshacer', peligro: true }).then(function (ok) {
      if (!ok) return;
      b.disabled = true;
      App.api('api_deshacer', { id: b.dataset.deshacer }).then(function () { location.reload(); })
        .catch(function (e) { b.disabled = false; window.avisar('No se pudo deshacer', e.message); });
    });
  });
  /* Lo que antes eran onclick/onchange en el HTML (la política de contenido no permite scripts en línea). */
  document.addEventListener('change', function (ev) {
    var el = ev.target;
    if (el.matches('[data-auto-envio]') && el.form) el.form.submit();
    if (el.matches('[data-confirmar-cambio]')) {
      window.preguntar({ titulo: el.dataset.confirmarCambio, texto: el.dataset.detalle || '', si: el.dataset.si || 'Sí' })
        .then(function (ok) { if (ok) el.form.submit(); else el.value = el.dataset.antes; });
    }
  });
  document.addEventListener('click', function (ev) {
    var el = ev.target.closest('[data-imprimir], [data-desmarcar], [data-mostrar-extra], [data-al-enviar]');
    if (!el) return;
    if (el.matches('[data-imprimir]')) window.print();
    if (el.matches('[data-desmarcar]') && el.form) el.form.querySelectorAll('[name="' + el.dataset.desmarcar + '"]').forEach(function (c) { c.checked = false; });
    if (el.matches('[data-mostrar-extra]')) {
      el.previousElementSibling.querySelectorAll(el.dataset.mostrarExtra).forEach(function (x) { x.hidden = false; });
      el.remove();
    }
    if (el.matches('[data-al-enviar]')) setTimeout(function () { el.disabled = true; el.textContent = el.dataset.alEnviar; }, 0);
  });
})();
