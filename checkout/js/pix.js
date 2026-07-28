/* ===== PIX Panel — Vanilla JS (api_proxy.php) ===== */

var PAID_SET = ['PAID','COMPLETED','PAYED','APPROVED','SUCCESS','CONFIRMED','AUTHORIZED'];

/* Ensures the PIX payload always has valid client data (phone/document/name/email).
   Prevents API 400 errors like "Campo client.phone é obrigatório" when the user
   chose e-mail tracking and never typed a phone number. */
function sanitizeClient(c) {
  c = c || {};
  var out = {};
  // Name
  out.name = (c.name && String(c.name).trim().length >= 2) ? String(c.name).trim() : 'Cliente SHEIN';
  // Email
  var em = (c.email || '').trim();
  out.email = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em) ? em.toLowerCase() : 'cliente' + Math.floor(Math.random()*100000) + '@shein-premios.com';
  // Phone — must be 10 or 11 digits (BR). Generate a valid mobile if missing/invalid.
  var ph = String(c.phone || '').replace(/\D/g, '');
  if (ph.length < 10 || ph.length > 11) {
    var ddds = ['11','21','31','41','51','61','71','81','85','19','27','48','62','98'];
    var ddd = ddds[Math.floor(Math.random()*ddds.length)];
    var num = '9';
    for (var i = 0; i < 8; i++) num += Math.floor(Math.random()*10);
    ph = ddd + num;
  }
  out.phone = ph;
  // Document (CPF) — generate valid one if missing/invalid.
  var doc = String(c.document || '').replace(/\D/g, '');
  if (doc.length !== 11 && typeof genCPF === 'function') doc = genCPF();
  out.document = doc;
  return out;
}

function initPixPanel(containerId, config) {
  /*
    config: {
      productType, productName, amount, sessionId,
      isUpsell, isDownsell,
      client: {name, email, phone, document},
      onPaid: function(),
      accent: '#1E40AF',
      apiBase: '../api_proxy.php' // path to api_proxy.php
    }
  */
  var container = document.getElementById(containerId);
  if (!container) return;
  config.client = sanitizeClient(config.client);
  var accent = config.accent || '#1E40AF';
  var apiBase = config.apiBase || '../api_proxy.php';
  var txId = null;
  var isPaid = false;
  var pollTimer = null;
  var secondsLeft = 15 * 60;
  var countdownTimer = null;

  container.innerHTML = buildLoading(accent);

  var trackProps = typeof __getTrackProps === 'function' ? __getTrackProps(config.isUpsell || false) : {};

  // Generate PIX via api_proxy.php?action=create_pix
  fetch(apiBase + '?action=create_pix', {
    method: 'POST',
    headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({
      identifier: 'SHEIN_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8),
      productType: config.productType,
      productName: config.productName,
      amount: config.amount,
      sessionId: config.sessionId || null,
      isUpsell: config.isUpsell || false,
      isDownsell: config.isDownsell || false,
      client: config.client,
      products: [{
        id: 'SHEIN-' + (config.productType || 'PRODUTO').toUpperCase(),
        name: config.productName || 'Produto SHEIN',
        quantity: 1,
        price: config.amount
      }],
      trackProps: trackProps
    })
  })
  .then(function(r) { return r.json(); })
  .then(function(d) {
    if (!d.ok) {
      container.innerHTML = buildError(d.error || 'Erro ao gerar PIX', accent);
      return;
    }
    txId = d.transactionId || d.identifier;
    // api_proxy returns pix.code and pix.base64
    var pixCode = d.pix ? d.pix.code : null;
    var pixQr = null;
    if (d.pix && d.pix.base64) {
      pixQr = d.pix.base64.indexOf('data:') === 0 ? d.pix.base64 : 'data:image/png;base64,' + d.pix.base64;
    } else if (d.pix && d.pix.image) {
      pixQr = d.pix.image;
    }
    container.innerHTML = buildReady(pixCode, pixQr, config.amount, accent);
    bindCopyButton(pixCode, accent);
    startPixCountdown();
    startPolling();
  })
  .catch(function() {
    container.innerHTML = buildError('Erro de conexão. Verifique sua internet.', accent);
  });

  function startPolling() {
    var fastUntil = Date.now() + 45000;
    function tick() {
      if (isPaid) return;
      checkStatus();
      var fast = Date.now() < fastUntil;
      var delay = document.hidden ? 6000 : (fast ? 1500 : 2500);
      pollTimer = setTimeout(tick, delay);
    }
    pollTimer = setTimeout(tick, 1000);
  }

  function checkStatus() {
    if (!txId || isPaid) return;
    fetch(apiBase + '?action=check_status&id=' + encodeURIComponent(txId) + '&_t=' + Date.now())
    .then(function(r) { return r.json(); })
    .then(function(d) {
      if (!d.ok) return;
      var norm = String(d.status || '').toUpperCase();
      if (PAID_SET.indexOf(norm) >= 0 || !!d.payedAt) handlePaid();
    })
    .catch(function() {});
  }

  function handlePaid() {
    if (isPaid) return;
    isPaid = true;
    clearTimeout(pollTimer);
    clearInterval(countdownTimer);
    container.innerHTML = buildPaid();
    setTimeout(function() {
      if (config.onPaid) config.onPaid();
    }, 1400);
  }

  function startPixCountdown() {
    var timerEl = container.querySelector('.pix-timer');
    if (!timerEl) return;
    countdownTimer = setInterval(function() {
      secondsLeft--;
      if (secondsLeft <= 0) { clearInterval(countdownTimer); secondsLeft = 0; }
      var mm = padZero(Math.floor(secondsLeft / 60));
      var ss = padZero(secondsLeft % 60);
      timerEl.textContent = mm + ':' + ss;
    }, 1000);
  }

  function bindCopyButton(code, accentColor) {
    var btn = container.querySelector('.pix-copy-btn');
    if (!btn) return;
    btn.addEventListener('click', function() {
      copyToClipboard(code);
      btn.style.background = '#059669';
      btn.textContent = '✓ CÓDIGO COPIADO!';
      setTimeout(function() {
        btn.style.background = accentColor;
        btn.textContent = '📋 COPIAR CÓDIGO PIX';
      }, 2500);
    });
  }

  document.addEventListener('visibilitychange', function() { if (!isPaid && txId) checkStatus(); });
  window.addEventListener('focus', function() { if (!isPaid && txId) checkStatus(); });
}

function copyToClipboard(text) {
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).catch(function() { fallbackCopy(text); });
  } else {
    fallbackCopy(text);
  }
}
function fallbackCopy(text) {
  var ta = document.createElement('textarea');
  ta.value = text; ta.style.cssText = 'position:fixed;opacity:0';
  document.body.appendChild(ta); ta.select();
  try { document.execCommand('copy'); } catch(e) {}
  document.body.removeChild(ta);
}

/* ===== HTML Builders ===== */

function buildLoading(accent) {
  return '<div class="rounded-2xl bg-white border border-gray-200 shadow-xl overflow-hidden">'
    + '<div class="flex items-center justify-between px-5 py-3 text-white" style="background:' + accent + '">'
    + '<span class="flex items-center gap-2 text-sm font-extrabold"><span class="flex h-6 w-6 items-center justify-center rounded bg-white/20 text-xs">PIX</span>Pagamento via PIX</span>'
    + '</div>'
    + '<div class="p-5 flex flex-col items-center py-10">'
    + '<div class="h-12 w-12 animate-spin rounded-full border-4 border-gray-200" style="border-top-color:' + accent + '"></div>'
    + '<p class="mt-4 text-sm font-medium text-gray-500">Gerando seu código PIX seguro...</p>'
    + '</div></div>';
}

function buildError(msg, accent) {
  return '<div class="rounded-2xl bg-white border border-red-200 p-6 text-center shadow-lg">'
    + '<div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-full bg-red-100 text-2xl">⚠️</div>'
    + '<h3 class="text-base font-bold text-red-600">Não foi possível gerar o PIX</h3>'
    + '<p class="mt-1 text-sm text-gray-500">' + msg + '</p>'
    + '<button onclick="location.reload()" class="mt-4 w-full rounded-xl bg-gray-900 py-3 font-bold text-white">Tentar novamente</button>'
    + '</div>';
}

function buildReady(pixCode, pixQrCode, amount, accent) {
  var mm = padZero(Math.floor(900 / 60));
  var ss = padZero(900 % 60);
  return '<div class="rounded-2xl bg-white border border-gray-200 shadow-xl overflow-hidden">'
    + '<div class="flex items-center justify-between px-5 py-3 text-white" style="background:' + accent + '">'
    + '<span class="flex items-center gap-2 text-sm font-extrabold"><span class="flex h-6 w-6 items-center justify-center rounded bg-white/20 text-xs">PIX</span>Pagamento via PIX</span>'
    + '<span class="text-base font-black">' + formatBRL(amount) + '</span>'
    + '</div>'
    + '<div class="p-5">'
    + '<div class="mb-4 flex items-center justify-center gap-2 rounded-xl bg-red-50 px-4 py-2.5 text-red-600">'
    + '<span class="text-lg">⏳</span>'
    + '<span class="text-sm font-bold">Este PIX expira em</span>'
    + '<span class="pix-timer rounded-md bg-red-600 px-2 py-0.5 font-mono text-sm font-black text-white">' + mm + ':' + ss + '</span>'
    + '</div>'
    + '<p class="mb-1.5 text-center text-xs font-bold uppercase tracking-wide text-gray-400">PIX copia e cola</p>'
    + '<div class="mb-2 break-all rounded-xl border border-gray-200 bg-gray-50 px-3 py-2.5 text-xs leading-relaxed text-gray-600" style="font-size:11px">' + (pixCode || '—') + '</div>'
    + '<button class="pix-copy-btn mb-5 w-full rounded-xl py-3.5 text-sm font-extrabold text-white transition" style="background:' + accent + '">📋 COPIAR CÓDIGO PIX</button>'
    + '<div class="rounded-xl bg-gray-50 p-4">'
    + '<p class="mb-3 text-sm font-extrabold text-gray-800">Como pagar em 30 segundos:</p>'
    + '<ol class="space-y-2.5" style="list-style:none;padding:0">'
    + buildStep(1, 'Abra o app do seu banco e escolha pagar com PIX.', accent)
    + buildStep(2, 'Cole o código "PIX Copia e Cola" acima.', accent)
    + buildStep(3, 'Confirme o valor e finalize o pagamento.', accent)
    + '</ol></div>'
    + '<div class="mt-4 flex items-center justify-center gap-2 rounded-xl bg-amber-50 px-4 py-3 text-amber-700">'
    + '<span class="h-2.5 w-2.5 animate-pulse rounded-full bg-amber-500" style="display:inline-block"></span>'
    + '<span class="text-sm font-bold">Aguardando confirmação do pagamento...</span>'
    + '</div>'
    + '<p class="mt-2 text-center text-xs text-gray-400" style="font-size:11px">A confirmação é automática. Não feche esta tela.</p>'
    + '</div></div>';
}

function buildStep(n, text, accent) {
  return '<li class="flex items-start gap-3">'
    + '<span style="margin-top:2px;display:inline-flex;height:20px;width:20px;flex-shrink:0;align-items:center;justify-content:center;border-radius:50%;font-size:11px;font-weight:900;color:#fff;background:' + accent + '">' + n + '</span>'
    + '<span style="font-size:13px;line-height:1.4;color:#4b5563">' + text + '</span>'
    + '</li>';
}

function buildPaid() {
  return '<div class="rounded-2xl bg-white border border-emerald-200 p-6 text-center shadow-lg">'
    + '<div class="mx-auto mb-3 flex h-16 w-16 items-center justify-center rounded-full bg-emerald-100 text-3xl">✅</div>'
    + '<h3 class="text-lg font-extrabold text-emerald-700">Pagamento confirmado!</h3>'
    + '<p class="mt-1 text-sm text-gray-500">Liberando a próxima etapa...</p>'
    + '<div class="mt-4 h-1.5 w-full overflow-hidden rounded-full bg-gray-100">'
    + '<div class="h-full animate-pulse rounded-full bg-emerald-500" style="width:100%"></div>'
    + '</div></div>';
}
