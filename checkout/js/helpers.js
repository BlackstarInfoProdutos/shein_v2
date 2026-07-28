/* ===== Helpers do Funil PIX ===== */

function maskCPF(v) {
  var d = v.replace(/\D/g, '').slice(0, 11);
  return d
    .replace(/(\d{3})(\d)/, '$1.$2')
    .replace(/(\d{3})(\d)/, '$1.$2')
    .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
}

function isValidCPF(raw) {
  var cpf = raw.replace(/\D/g, '');
  if (cpf.length !== 11 || /^(\d)\1{10}$/.test(cpf)) return false;
  var s = 0;
  for (var i = 0; i < 9; i++) s += parseInt(cpf[i]) * (10 - i);
  var d1 = (s * 10) % 11; if (d1 === 10) d1 = 0;
  if (d1 !== parseInt(cpf[9])) return false;
  s = 0;
  for (var i = 0; i < 10; i++) s += parseInt(cpf[i]) * (11 - i);
  var d2 = (s * 10) % 11; if (d2 === 10) d2 = 0;
  return d2 === parseInt(cpf[10]);
}

function formatBRL(v) {
  return 'R$ ' + v.toFixed(2).replace('.', ',');
}

function padZero(n) {
  return n < 10 ? '0' + n : '' + n;
}

/* Countdown global */
function startCountdown(elementId, seconds, onExpire) {
  var el = document.getElementById(elementId);
  if (!el) return;
  var left = seconds;
  function tick() {
    if (left <= 0) {
      el.textContent = '00:00';
      if (onExpire) onExpire();
      return;
    }
    var mm = padZero(Math.floor(left / 60));
    var ss = padZero(left % 60);
    el.textContent = mm + ':' + ss;
    left--;
    setTimeout(tick, 1000);
  }
  tick();
}

/* CPF input mask */
function bindCpfMask(inputId) {
  var input = document.getElementById(inputId);
  if (!input) return;
  input.addEventListener('input', function() {
    this.value = maskCPF(this.value);
  });
}

/* Gera CPF válido aleatório (para PIX instantâneo sem formulário) */
function genCPF() {
  function r() { return Math.floor(Math.random() * 9); }
  var d = [];
  for (var i = 0; i < 9; i++) d.push(r());
  var s = 0; for (var i = 0; i < 9; i++) s += d[i] * (10 - i);
  var d1 = (s * 10) % 11; if (d1 === 10) d1 = 0; d.push(d1);
  s = 0; for (var i = 0; i < 10; i++) s += d[i] * (11 - i);
  var d2 = (s * 10) % 11; if (d2 === 10) d2 = 0; d.push(d2);
  return d.join('');
}

/* FAQ Accordion */
function initFaqAccordion() {
  document.querySelectorAll('.faq-toggle').forEach(function(btn) {
    btn.addEventListener('click', function() {
      var answer = this.nextElementSibling;
      var icon = this.querySelector('.faq-icon');
      var isOpen = answer.style.display === 'block';
      document.querySelectorAll('.faq-answer').forEach(function(a) { a.style.display = 'none'; });
      document.querySelectorAll('.faq-icon').forEach(function(i) { i.textContent = '+'; });
      if (!isOpen) {
        answer.style.display = 'block';
        if (icon) icon.textContent = '\u2212';
      }
    });
  });
}

/* UTM tracking - captura e salva UTMs do URL */
(function(){
  var STORAGE_KEY='funil_utms';
  var UTM_PARAMS=['utm_id','utm_source','utm_medium','utm_campaign','utm_content','utm_term','src','sck'];
  function getCookie(n){var m=document.cookie.match('(?:^|; )'+n.replace(/([.$?*|{}()\[\]\\/+^])/g,'\\$1')+'=([^;]*)');return m?decodeURIComponent(m[1]):'';}
  function getUrlParams(){var p={};try{new URLSearchParams(location.search).forEach(function(v,k){if(v)p[k]=v;});}catch(e){}return p;}
  function captureAndSave(){var stored={};try{stored=JSON.parse(localStorage.getItem(STORAGE_KEY)||'{}');}catch(e){stored={};}
    var u=getUrlParams(),changed=false;
    for(var i=0;i<UTM_PARAMS.length;i++){var k=UTM_PARAMS[i];if(u[k]){stored[k]=u[k];changed=true;}}
    if(u['fbclid']){stored['fbc']='fb.1.'+Date.now()+'.'+u['fbclid'];changed=true;}
    var fc=getCookie('_fbc');if(fc){stored['fbc']=fc;changed=true;}
    var fp=getCookie('_fbp');if(fp){stored['fbp']=fp;changed=true;}
    if(changed)localStorage.setItem(STORAGE_KEY,JSON.stringify(stored));return stored;}
  window.__getTrackProps=function(isUpsell){var s={};try{s=JSON.parse(localStorage.getItem(STORAGE_KEY)||'{}');}catch(e){s={};}
    var p={};p['isUpsell']=!!isUpsell;if(s['fbc'])p['fbc']=s['fbc'];if(s['fbp'])p['fbp']=s['fbp'];
    var utm=['utm_id','utm_source','utm_campaign','utm_medium','utm_content','utm_term'];
    for(var i=0;i<utm.length;i++){if(s[utm[i]])p[utm[i]]=s[utm[i]];}p['user_agent']=navigator.userAgent;return p;};
  captureAndSave();
})();
